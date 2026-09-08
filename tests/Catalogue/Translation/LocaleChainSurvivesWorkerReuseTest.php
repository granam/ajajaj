<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Two requests answered by one resident kernel, which is what production is.
 *
 * `KernelBrowser` reboots between requests by default, and that default is precisely why
 * no other test here can see this: a fresh container per request means a cold cache, so a
 * service memoising database state looks correct in every environment that runs
 * assertions. `disableReboot()` removes the reboot and nothing else, leaving
 * `Kernel::handle()` to drive `boot()` and the services resetter — the same path
 * `FrankenPhpWorkerRunner` drives in prod, where worker mode is only ever enabled.
 *
 * This asserts through the HTTP response rather than on the resolver, so it pins the
 * behaviour a client actually observes: the published `fallback` naming the locale the
 * translation really came from. A test reaching for the service would keep passing if the
 * resolver were replaced by one with the same defect.
 */
final class LocaleChainSurvivesWorkerReuseTest extends WebTestCase
{
    private function residentClient(): KernelBrowser
    {
        $client = self::createClient();
        // One kernel, one container, one resolver across both requests. Verified to be the
        // line that carries this file: with the reboot left on, both tests below pass
        // against the unfixed resolver.
        $client->disableReboot();

        return $client;
    }

    private function givenCatalogue(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $czech = new Locale('cs', default: true);
        $entityManager->persist($czech);
        $entityManager->persist(new Locale('sk', parent: $czech));
        $entityManager->persist(new Locale('pl'));

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $product->translate('pl', 'Krem kolagenowy', 'krem-kolagenowy', 'Opis.');
        $entityManager->persist($product);

        $entityManager->flush();
    }

    private function fallbackLocaleFor(KernelBrowser $client, string $requested): ?string
    {
        $client->request('GET', '/products/1560', server: [
            'HTTP_ACCEPT_LANGUAGE' => $requested,
            'HTTP_ACCEPT' => 'application/vnd.ajajaj.v1+json',
        ]);

        $response = $client->getResponse();
        self::assertSame(200, $response->getStatusCode(), ResponseBody::of($response));

        $fallback = ResponseBody::json($response)['fallback'] ?? [];
        self::assertIsArray($fallback);

        $name = $fallback['name'] ?? null;
        self::assertTrue($name === null || \is_string($name));

        return $name;
    }

    /**
     * An operator correcting a fallback chain must see the correction on the next request,
     * not whenever the worker happens to recycle.
     */
    #[Test]
    public function a_re_parented_locale_takes_effect_on_the_next_request(): void
    {
        $client = $this->residentClient();
        $this->givenCatalogue();

        self::assertSame('cs', $this->fallbackLocaleFor($client, 'sk'));

        // No entity manager clear, unlike the sibling test: the kernel's reset pass clears
        // Doctrine's registry too, so the re-read below is genuinely from the database
        // rather than the identity map handing back the pre-UPDATE association.
        self::getContainer()->get(EntityManagerInterface::class)
            ->getConnection()
            ->executeStatement("UPDATE locale SET parent_code = 'pl' WHERE code = 'sk'");

        self::assertSame('pl', $this->fallbackLocaleFor($client, 'sk'));
    }

    /**
     * The other direction: a locale that did not exist when the first request warmed the
     * table. Its parent hop is what a stale table drops, and dropping it is silent — the
     * response is a well-formed 200 naming the shop default instead.
     *
     * A plain tag rather than a regional one, deliberately. `Accept-Language: csb-PL` would
     * be the more natural way to write this and would fail for an unrelated reason:
     * `getPreferredLanguage()` normalises a hyphenated tag to Symfony's underscored form,
     * which matches no stored code. That defect is real and tracked separately; asserting
     * it here would tie a worker-lifetime test to a locale-parsing one, so that whichever
     * is fixed first the other's test starts failing for a reason it does not describe.
     */
    #[Test]
    public function a_locale_added_after_the_first_request_still_reaches_its_parent(): void
    {
        $client = $this->residentClient();
        $this->givenCatalogue();

        self::assertSame('cs', $this->fallbackLocaleFor($client, 'sk'));

        self::getContainer()->get(EntityManagerInterface::class)
            ->getConnection()
            ->executeStatement("INSERT INTO locale (code, parent_code, is_default) VALUES ('csb', 'pl', false)");

        self::assertSame('pl', $this->fallbackLocaleFor($client, 'csb'));
    }
}
