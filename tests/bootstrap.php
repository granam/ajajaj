<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__) . '/.env');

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
passthru($console . ' ajajaj:migrations:reset --no-interaction');
// The keys access tokens are signed with; CI starts from a checkout that has none.
passthru(\escapeshellarg(dirname(__DIR__) . '/bin/generate-jwt-keys.sh'), $keysGenerated);

if ($keysGenerated !== 0) {
    \fwrite(\STDERR, 'No signing keys for access tokens: bin/generate-jwt-keys.sh failed.' . \PHP_EOL);

    exit(1);
}
