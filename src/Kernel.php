<?php

declare(strict_types=1);

namespace Ajajaj;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }

    /**
     * Read-only build artefacts: the compiled container, routing and metadata caches.
     * Baked into the production image and never written at runtime, which is what
     * lets opcache cache them under validate_timestamps=0.
     *
     * Symfony's default returns getCacheDir(), which puts these in the same directory
     * as the cache pools — and the pools must stay writable. Separating them keeps the
     * mutable half on a volume while this half stays immutable inside the image.
     *
     * Returns the inherited default unless APP_BUILD_DIR is set, so a plain checkout
     * and the dev container keep Symfony's single-directory behaviour.
     */
    public function getBuildDir(): string
    {
        $buildDir = $_ENV['APP_BUILD_DIR'] ?? $_SERVER['APP_BUILD_DIR'] ?? null;

        if (!is_string($buildDir) || $buildDir === '') {
            return $this->getCacheDir();
        }

        return $buildDir . '/' . $this->environment;
    }
}
