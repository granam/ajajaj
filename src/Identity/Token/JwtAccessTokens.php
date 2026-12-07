<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\Exceptions\AccessTokenRejected;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Lcobucci\JWT\Validation\Validator;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Signs with the keys Lexik is configured with, through lcobucci/jwt directly: Lexik's released
 * encoder checks `exp` against `time()`, which a MockClock cannot move.
 */
readonly class JwtAccessTokens implements AccessTokens
{
    /**
     * Asymmetric only: Lexik's HMAC mode signs with the private key's text as the secret.
     */
    private const array SIGNERS = [
        'ES256' => Signer\Ecdsa\Sha256::class,
        'ES384' => Signer\Ecdsa\Sha384::class,
        'ES512' => Signer\Ecdsa\Sha512::class,
        'RS256' => Signer\Rsa\Sha256::class,
        'RS384' => Signer\Rsa\Sha384::class,
        'RS512' => Signer\Rsa\Sha512::class,
    ];

    /**
     * RFC 7518 §3.4 binds each ECDSA algorithm to one curve; lcobucci checks only the key size.
     */
    private const array CURVES = [
        'ES256' => 'prime256v1',
        'ES384' => 'secp384r1',
        'ES512' => 'secp521r1',
    ];

    private Signer $signer;

    private ?string $curve;

    public function __construct(
        private KeyLoaderInterface $keys,
        string $signatureAlgorithm,
        private ClockInterface $clock,
        private int $lifetimeSeconds,
        private int $clockSkewSeconds,
    ) {
        $signerClass = self::SIGNERS[$signatureAlgorithm] ?? throw new \InvalidArgumentException(\sprintf(
            'Access tokens cannot be signed with "%s"; configure one of %s.',
            $signatureAlgorithm,
            \implode(', ', \array_keys(self::SIGNERS)),
        ));

        $this->signer = new $signerClass();
        $this->curve = self::CURVES[$signatureAlgorithm] ?? null;
    }

    public function issue(User $user): IssuedToken
    {
        $userId = $user->getId() ?? throw new \LogicException('A token can only be issued to a stored user.');
        self::forgetOpenSslErrors();

        // Whole seconds, because a JWT date is a number of seconds and a fraction would be
        // published as a float some clients refuse.
        $issuedAt = new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp());
        $expiresAt = $issuedAt->modify(\sprintf('+%d seconds', $this->lifetimeSeconds));

        $token = new Builder(new JoseEncoder(), ChainedFormatter::default())
            ->relatedTo($userId->toRfc4122())
            ->issuedAt($issuedAt)
            ->canOnlyBeUsedAfter($issuedAt)
            ->expiresAt($expiresAt)
            ->getToken($this->signer, $this->signingKey());

        return new IssuedToken($token->toString(), $expiresAt, $this->lifetimeSeconds);
    }

    public function userIdIn(string $token): string
    {
        // Loaded before parsing, so a missing key fails as itself rather than as a rejected
        // token: a deployment without keys must not look like a bad client.
        self::forgetOpenSslErrors();
        $verificationKeys = $this->verificationKeys();

        if ($token === '') {
            throw new AccessTokenRejected('The token is empty.');
        }

        try {
            $parsed = new Parser(new JoseEncoder())->parse($token);
        } catch (JwtException $unreadable) {
            throw new AccessTokenRejected('The token is not a JWT.', previous: $unreadable);
        }

        if (!$parsed instanceof UnencryptedToken) {
            throw new AccessTokenRejected('The token is not a signed JWT.');
        }

        $validAt = new StrictValidAt($this->clock, new \DateInterval(\sprintf('PT%dS', $this->clockSkewSeconds)));
        $validator = new Validator();
        $verified = false;

        foreach ($verificationKeys as $position => $key) {
            try {
                $verified = $validator->validate($parsed, new SignedWith($this->signer, $key), $validAt);
            } catch (InvalidKeyProvided $unusable) {
                // A retired key of another type or size, kept through a change of algorithm, fits
                // no token this signer checks; one that cannot be read is a misconfiguration.
                if ($position === 0 || !$this->isReadable($key)) {
                    throw $unusable;
                }
            }

            if ($verified) {
                break;
            }
        }

        if (!$verified) {
            throw new AccessTokenRejected('The token is forged, expired or not yet valid.');
        }

        $subject = $parsed->claims()->get('sub');

        if (!\is_string($subject) || !Uuid::isValid($subject)) {
            throw new AccessTokenRejected('The token names no user.');
        }

        return $subject;
    }

    private function signingKey(): InMemory
    {
        $key = $this->present($this->keys->loadKey(KeyLoaderInterface::TYPE_PRIVATE), 'secret');
        $passphrase = (string) $this->keys->getPassphrase();

        if ($this->curve !== null) {
            $this->assertCurve($key, $passphrase);
        }

        return InMemory::plainText($key, $passphrase);
    }

    private function isReadable(InMemory $publicKey): bool
    {
        $readable = \openssl_pkey_get_public($publicKey->contents()) !== false;
        // A successful read queues errors too: PHP first tries the PEM as a certificate.
        self::forgetOpenSslErrors();

        return $readable;
    }

    /**
     * OpenSSL keeps its errors per process, and lcobucci reads them all into its next message:
     * on a resident worker, left over from another request.
     */
    private static function forgetOpenSslErrors(): void
    {
        while (\openssl_error_string() !== false) {
            continue;
        }
    }

    /**
     * `lexik:jwt:generate-keypair` makes ES256 keys on secp256k1, which any standard verifier
     * refuses; signing with one must fail here rather than in a client.
     */
    private function assertCurve(string $key, string $passphrase): void
    {
        $privateKey = \openssl_pkey_get_private($key, $passphrase);
        self::forgetOpenSslErrors();

        if ($privateKey === false) {
            throw new \RuntimeException(
                'The secret key for access tokens cannot be read as a private key with the configured passphrase (AJAJAJ_JWT_PASSPHRASE).',
            );
        }

        $details = \openssl_pkey_get_details($privateKey);
        $ecdsa = \is_array($details) && \is_array($details['ec'] ?? null) ? $details['ec'] : null;
        $curve = $ecdsa['curve_name'] ?? null;

        if ($curve !== $this->curve) {
            throw new \RuntimeException(\sprintf(
                'The secret key for access tokens is %s, not on %s as their algorithm requires; generate one with bin/generate-jwt-keys.sh.',
                match (true) {
                    $ecdsa === null => 'not an ECDSA key',
                    \is_string($curve) => 'on ' . $curve,
                    default => 'on an unnamed curve',
                },
                $this->curve,
            ));
        }
    }

    /**
     * The current key first, then the retired ones `additional_public_keys` keeps valid while
     * tokens they signed are still in circulation.
     *
     * @return non-empty-list<InMemory>
     */
    private function verificationKeys(): array
    {
        $keys = [InMemory::plainText($this->present($this->keys->loadKey(KeyLoaderInterface::TYPE_PUBLIC), 'public'))];

        foreach ($this->keys->getAdditionalPublicKeys() as $retired) {
            $keys[] = InMemory::plainText($this->present($retired, 'additional public'));
        }

        return $keys;
    }

    /**
     * @return non-empty-string
     */
    private function present(mixed $key, string $which): string
    {
        // Lexik hands back a configured path unchanged when no file is there.
        if (!\is_string($key) || !\str_contains($key, '-----BEGIN ')) {
            throw new \RuntimeException(\sprintf('The %s key for access tokens is neither a readable file nor a PEM key.', $which));
        }

        return $key;
    }
}
