<?php

declare(strict_types=1);

// Kept as Flex generates it, for tooling that looks for it. NOT what the production
// image preloads: it early-returns for the cli/phpdbg/embed SAPIs, and FrankenPHP's
// preloading pass counts as one, so going through it preloads almost nothing.
// docker-entrypoint.sh points opcache.preload at the generated container preload in
// APP_BUILD_DIR instead — see Ajajaj\Kernel::getBuildDir().

$buildDir = $_ENV['APP_BUILD_DIR'] ?? $_SERVER['APP_BUILD_DIR'] ?? null;
$environment = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'prod';

$containerPreload = is_string($buildDir) && $buildDir !== ''
    ? $buildDir . '/' . $environment . '/Ajajaj_KernelProdContainer.preload.php'
    : dirname(__DIR__) . '/var/cache/' . $environment . '/Ajajaj_KernelProdContainer.preload.php';

if (file_exists($containerPreload)) {
    require $containerPreload;
}
