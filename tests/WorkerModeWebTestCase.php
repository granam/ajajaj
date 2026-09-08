<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A web test whose kernel stays booted between requests, as production's does.
 *
 * `KernelBrowser` reboots per request by default, so every request gets a fresh container
 * — the opposite of worker mode, and the reason a service memoising request state looks
 * correct in every environment that runs assertions. Extending this makes the suite's
 * default match how the code is actually served.
 *
 * What this does *not* do is find such bugs on its own: catching one needs a second
 * request that observes state changed after the first, and a test making a single request
 * cannot show anything either way. Measured, not assumed — with the reboot disabled
 * globally and the locale cache defect reintroduced, all 517 other tests still passed.
 * The guarantee comes from `StatelessResidentServicesPass`; this removes the
 * environmental difference that would otherwise mask what a test like
 * `LocaleChainSurvivesWorkerReuseTest` proves.
 *
 * A test that genuinely needs a cold kernel per request calls `enableReboot()` on its
 * client and says why — it is asserting something about a fresh boot rather than opting
 * out of a constraint production imposes.
 */
abstract class WorkerModeWebTestCase extends WebTestCase
{
    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $server
     */
    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        $client = parent::createClient($options, $server);
        $client->disableReboot();

        return $client;
    }
}
