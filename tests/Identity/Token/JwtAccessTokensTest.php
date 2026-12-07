<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity\Token;

use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\Exceptions\AccessTokenRejected;
use Ajajaj\Identity\Token\JwtAccessTokens;
use Ajajaj\Tests\FixedClock;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\RawKeyLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

class JwtAccessTokensTest extends TestCase
{
    private const int LIFETIME = 600;

    /** @var array{private: string, public: string} */
    private static array $keyPair;

    /** @var array{private: string, public: string} */
    private static array $otherKeyPair;

    private MockClock $clock;

    private User $user;

    public static function setUpBeforeClass(): void
    {
        self::$keyPair = self::newKeyPair();
        self::$otherKeyPair = self::newKeyPair();
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(FixedClock::instant());
        $this->user = new User('editor@example.test', 'hash', FixedClock::instant());
        new \ReflectionProperty(User::class, 'id')->setValue($this->user, Uuid::v4());
    }

    #[Test]
    public function an_issued_token_names_its_user(): void
    {
        $tokens = $this->tokens(self::$keyPair);

        self::assertSame(
            $this->user->getId()?->toRfc4122(),
            $tokens->userIdIn($tokens->issue($this->user)->token),
        );
    }

    /**
     * Roles in the token would outlive their revocation until it expired, which is the
     * Medusa design docs/auth.md refuses.
     */
    #[Test]
    public function a_token_carries_who_and_when_and_nothing_a_holder_may_do(): void
    {
        $token = $this->tokens(self::$keyPair)->issue($this->user)->token;

        $claims = \json_decode(self::base64UrlDecode(\explode('.', $token)[1]), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($claims));
        \ksort($claims);

        self::assertSame(['exp', 'iat', 'nbf', 'sub'], \array_keys($claims));
        self::assertSame(FixedClock::instant()->getTimestamp() + self::LIFETIME, $claims['exp']);
    }

    #[Test]
    public function a_token_works_until_its_lifetime_ends_and_not_after(): void
    {
        $tokens = $this->tokens(self::$keyPair);
        $token = $tokens->issue($this->user)->token;

        $this->clock->sleep(self::LIFETIME - 1);
        $tokens->userIdIn($token);

        $this->clock->sleep(2);
        $this->expectException(AccessTokenRejected::class);
        $tokens->userIdIn($token);
    }

    #[Test]
    public function a_token_issued_in_the_future_is_refused(): void
    {
        $tokens = $this->tokens(self::$keyPair);
        $token = $tokens->issue($this->user)->token;

        $this->clock->modify('-1 minute');

        $this->expectException(AccessTokenRejected::class);
        $tokens->userIdIn($token);
    }

    #[Test]
    public function a_token_signed_with_another_key_is_refused(): void
    {
        $forged = $this->tokens(self::$otherKeyPair)->issue($this->user)->token;

        $this->expectException(AccessTokenRejected::class);
        $this->tokens(self::$keyPair)->userIdIn($forged);
    }

    #[Test]
    public function a_token_whose_claims_were_edited_is_refused(): void
    {
        $tokens = $this->tokens(self::$keyPair);
        [$header, , $signature] = \explode('.', $tokens->issue($this->user)->token);
        $edited = self::base64UrlEncode((string) \json_encode([
            'sub' => Uuid::v4()->toRfc4122(),
            'iat' => FixedClock::instant()->getTimestamp(),
            'nbf' => FixedClock::instant()->getTimestamp(),
            'exp' => FixedClock::instant()->getTimestamp() + self::LIFETIME,
        ]));

        $this->expectException(AccessTokenRejected::class);
        $tokens->userIdIn($header . '.' . $edited . '.' . $signature);
    }

    /**
     * An ES256 signature that is not 64 bytes fails while being decoded, before any key is used.
     */
    #[Test]
    public function a_token_whose_signature_has_the_wrong_length_is_refused(): void
    {
        $tokens = $this->tokens(self::$keyPair);
        [$header, $claims] = \explode('.', $tokens->issue($this->user)->token);

        $this->expectException(AccessTokenRejected::class);
        $tokens->userIdIn($header . '.' . $claims . '.AAAA');
    }

    #[Test]
    public function an_unreadable_retired_key_is_reported_rather_than_skipped(): void
    {
        $signedBeforeRotation = $this->tokens(self::$otherKeyPair)->issue($this->user)->token;

        $retiredKeyFile = \tempnam(\sys_get_temp_dir(), 'truncated-jwt-key-');
        \assert(\is_string($retiredKeyFile));
        \file_put_contents($retiredKeyFile, \substr(self::$otherKeyPair['public'], 0, 60));

        try {
            $rotated = new JwtAccessTokens(
                new RawKeyLoader(self::$keyPair['private'], self::$keyPair['public'], null, [$retiredKeyFile]),
                'ES256',
                $this->clock,
                self::LIFETIME,
                0,
            );

            $this->expectException(InvalidKeyProvided::class);
            $rotated->userIdIn($signedBeforeRotation);
        } finally {
            \unlink($retiredKeyFile);
        }
    }

    #[Test]
    public function an_unsigned_token_is_refused(): void
    {
        $unsigned = self::base64UrlEncode('{"alg":"none","typ":"JWT"}') . '.'
            . self::base64UrlEncode((string) \json_encode([
                'sub' => $this->user->getId()?->toRfc4122(),
                'iat' => FixedClock::instant()->getTimestamp(),
                'nbf' => FixedClock::instant()->getTimestamp(),
                'exp' => FixedClock::instant()->getTimestamp() + self::LIFETIME,
            ])) . '.';

        $this->expectException(AccessTokenRejected::class);
        $this->tokens(self::$keyPair)->userIdIn($unsigned);
    }

    #[Test]
    public function text_that_is_not_a_token_is_refused(): void
    {
        $this->expectException(AccessTokenRejected::class);
        $this->tokens(self::$keyPair)->userIdIn('ajajaj_0123456789abcdef');
    }

    /**
     * After a key rotation the retired public key is listed in `additional_public_keys`, so
     * tokens it signed keep working until they expire.
     */
    #[Test]
    public function a_token_signed_by_a_retired_key_is_accepted_while_that_key_is_listed(): void
    {
        $signedBeforeRotation = $this->tokens(self::$otherKeyPair)->issue($this->user)->token;

        $retiredKeyFile = \tempnam(\sys_get_temp_dir(), 'retired-jwt-key-');
        \assert(\is_string($retiredKeyFile));
        \file_put_contents($retiredKeyFile, self::$otherKeyPair['public']);

        try {
            $rotated = new JwtAccessTokens(
                new RawKeyLoader(self::$keyPair['private'], self::$keyPair['public'], null, [$retiredKeyFile]),
                'ES256',
                $this->clock,
                self::LIFETIME,
                0,
            );

            self::assertSame($this->user->getId()?->toRfc4122(), $rotated->userIdIn($signedBeforeRotation));
        } finally {
            \unlink($retiredKeyFile);
        }
    }

    #[Test]
    public function a_retired_key_of_another_type_leaves_a_refusal_a_refusal(): void
    {
        $tokens = $this->tokens(self::$keyPair);
        $expired = $tokens->issue($this->user)->token;
        $this->clock->sleep(self::LIFETIME + 1);

        $retiredKeyFile = \tempnam(\sys_get_temp_dir(), 'retired-rsa-key-');
        \assert(\is_string($retiredKeyFile));
        \file_put_contents($retiredKeyFile, self::newKeyPair(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048])['public']);

        try {
            $afterAnAlgorithmChange = new JwtAccessTokens(
                new RawKeyLoader(self::$keyPair['private'], self::$keyPair['public'], null, [$retiredKeyFile]),
                'ES256',
                $this->clock,
                self::LIFETIME,
                0,
            );

            $this->expectException(AccessTokenRejected::class);
            $afterAnAlgorithmChange->userIdIn($expired);
        } finally {
            \unlink($retiredKeyFile);
        }
    }

    #[Test]
    public function a_retired_key_of_another_size_leaves_a_refusal_a_refusal(): void
    {
        $tokens = $this->tokens(self::$keyPair);
        $expired = $tokens->issue($this->user)->token;
        $this->clock->sleep(self::LIFETIME + 1);

        $retiredKeyFile = \tempnam(\sys_get_temp_dir(), 'retired-p384-key-');
        \assert(\is_string($retiredKeyFile));
        \file_put_contents($retiredKeyFile, self::newKeyPair(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'])['public']);

        try {
            $afterAnAlgorithmChange = new JwtAccessTokens(
                new RawKeyLoader(self::$keyPair['private'], self::$keyPair['public'], null, [$retiredKeyFile]),
                'ES256',
                $this->clock,
                self::LIFETIME,
                0,
            );

            $this->expectException(AccessTokenRejected::class);
            $afterAnAlgorithmChange->userIdIn($expired);
        } finally {
            \unlink($retiredKeyFile);
        }
    }

    /**
     * Lexik hands back a configured path unchanged when no file is there.
     */
    #[Test]
    public function a_missing_key_file_is_reported_as_configuration_not_as_a_bad_token(): void
    {
        $withoutKeys = new JwtAccessTokens(
            new RawKeyLoader('/nowhere/private.pem', '/nowhere/public.pem'),
            'ES256',
            $this->clock,
            self::LIFETIME,
            0,
        );

        $this->expectExceptionMessage('neither a readable file nor a PEM key');
        $withoutKeys->userIdIn('not.a.token');
    }

    #[Test]
    public function signing_with_an_es256_key_on_another_curve_is_refused(): void
    {
        $this->expectExceptionMessage('not on prime256v1');

        $this->tokens(self::newKeyPair(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp256k1']))
            ->issue($this->user);
    }

    #[Test]
    public function a_symmetric_algorithm_is_refused_when_the_service_is_built(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new JwtAccessTokens(
            new RawKeyLoader(self::$keyPair['private'], self::$keyPair['public']),
            'HS256',
            $this->clock,
            self::LIFETIME,
            0,
        );
    }

    /**
     * @param array{private: string, public: string} $keyPair
     */
    private function tokens(array $keyPair): JwtAccessTokens
    {
        return new JwtAccessTokens(
            new RawKeyLoader($keyPair['private'], $keyPair['public']),
            'ES256',
            $this->clock,
            self::LIFETIME,
            0,
        );
    }

    /**
     * @param array<string, int|string> $options
     *
     * @return array{private: string, public: string}
     */
    private static function newKeyPair(array $options = ['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']): array
    {
        $key = \openssl_pkey_new($options);
        \assert($key !== false);
        \openssl_pkey_export($key, $private);
        $details = \openssl_pkey_get_details($key);
        \assert(\is_array($details) && \is_string($private) && \is_string($details['key']));

        return ['private' => $private, 'public' => $details['key']];
    }

    private static function base64UrlEncode(string $data): string
    {
        return \rtrim(\strtr(\base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        return (string) \base64_decode(\strtr($data, '-_', '+/'), true);
    }
}
