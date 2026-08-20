<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// The schema is built once here rather than per test: DAMA wraps every test in a
// transaction and rolls it back, so each test still sees a clean database without paying
// for a rebuild.
//
// Migrations rather than schema:create, so the suite exercises the same path production
// takes. A migration that works only against a freshly generated schema is one that will
// fail on deploy, and only running migrations here catches that.
$console = \sprintf('php "%s/bin/console" --env=test --quiet', dirname(__DIR__));

passthru($console . ' doctrine:database:create --if-not-exists');
// migrations:reset drops the schema and replays every migration onto it, so the two
// steps Doctrine needed are one command here.
passthru($console . ' migrations:reset --no-interaction');
