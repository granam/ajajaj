<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Kernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The production container compiles.
 *
 * Prod is the one environment nothing else exercises: the test kernel compiles a different
 * service set, so a service that exists only in prod — or a compiler pass that refuses one —
 * fails first during a deploy. `make ci` warms a prod cache for exactly this reason, but only
 * as its last step, minutes in and after everything else has passed; and `make test` alone,
 * which is what one runs while iterating, never touches prod at all.
 *
 * This is that check as a test, so it runs with the suite and fails in seconds.
 *
 * Two limits, stated because a green run here should not be read as more than it is.
 *
 * `MicroKernelTrait` resolves its route import and container loader by reflecting on the
 * kernel's own file, which for the anonymous subclass below is *this test file* rather than
 * `src/Kernel.php`. That is harmless while `Kernel` adds nothing of its own — it declares
 * neither `configureRoutes()` nor `configureContainer()`, taking both from the trait — but a
 * route registered there would be missing from what this compiles, and the test would still
 * pass. Adding one is the moment to boot a real kernel into a throwaway directory and
 * compare, or to give this test a named kernel class. (An attribute route is not the risk:
 * `#[Route]` on `Kernel` fails autowiring outright, which is loud.)
 *
 * And it compiles the prod *environment* against the *test* environment's variables, because
 * `tests/bootstrap.php` has already loaded those — so `when@prod` config is exercised while
 * a prod-only `%env(...)` with no value in the test layer would still compile here and fail
 * on deploy. That gap is why `make ci` keeps warming a real prod cache as well; this does
 * not replace it.
 *
 * Compiling is what is being tested: `StatelessResidentServicesPass` and the ordering passes
 * all throw while the container is built, so a real failure arrives as an exception from
 * `boot()` rather than as a false assertion. What is asserted afterwards only rules out the
 * degenerate pass — a `boot()` that threw nothing because it produced nothing.
 */
final class ProductionContainerCompilesTest extends TestCase
{
    /**
     * Prod is compiled into a directory of its own, never `var/cache/prod`.
     *
     * The real one belongs to the running application: overwriting it would hand the dev
     * stack a container built from this test's environment, and — because the image ships a
     * warmed prod cache — a test that quietly rebuilt it could mask a failure the deploy
     * would hit. A directory per run also means the compile is genuinely cold, which is the
     * only way it proves anything.
     */
    private string $cacheDir;

    private string $projectDir;

    private ?Kernel $kernel = null;

    protected function setUp(): void
    {
        $this->projectDir = \dirname(__DIR__, 2);
        $this->cacheDir = $this->projectDir . '/var/tmp/prod-compile-' . \bin2hex(\random_bytes(6));

        // A run killed before tearDown — a fatal, an OOM, Ctrl-C — leaves ~10 MB behind, and
        // `make clean-cache` removes var/cache and build but not var/tmp, so without this
        // they accumulate for ever. Swept here rather than in tearDown because the run that
        // has to clean them up is by definition not the one that made them.
        (new Filesystem())->remove(\glob($this->projectDir . '/var/tmp/prod-compile-*') ?: []);
    }

    protected function tearDown(): void
    {
        // shutdown() here rather than after the assertion: an assertion that throws would
        // otherwise skip it and hold the whole prod container — every bundle and its
        // references — alive for the rest of the suite, on a run that is already failing.
        $this->kernel?->shutdown();
        $this->kernel = null;

        // Filesystem::remove() rather than a hand-rolled walk, which ignored every rmdir
        // return: a compile that aborts mid-way leaves the container's .lock file held open,
        // and the final rmdir on a non-empty directory emits a warning — which this suite
        // turns into a failure attributed to whichever test runs next.
        (new Filesystem())->remove($this->cacheDir);
    }

    #[Test]
    public function the_production_container_compiles(): void
    {
        $this->kernel = new class ('prod', false, $this->cacheDir, $this->projectDir) extends Kernel {
            public function __construct(
                string $environment,
                bool $debug,
                private readonly string $isolatedDir,
                private readonly string $rootDir,
            ) {
                parent::__construct($environment, $debug);
            }

            /**
             * Stated rather than inherited. Symfony auto-detects it by reflecting on the
             * kernel's own file and walking up to the nearest composer.json — which for an
             * anonymous class means *this test file's* location, so moving the test would
             * silently change where the container is built from.
             */
            public function getProjectDir(): string
            {
                return $this->rootDir;
            }

            public function getCacheDir(): string
            {
                return $this->isolatedDir . '/cache';
            }

            public function getBuildDir(): string
            {
                return $this->isolatedDir . '/build';
            }

            public function getLogDir(): string
            {
                return $this->isolatedDir . '/log';
            }
        };

        $this->kernel->boot();

        // Asserted on the artefact rather than on a service id: prod makes almost everything
        // private and inlines it, so `has()` answers false for a healthy container and would
        // only pin whichever id happens to stay public today. A compiled container file is
        // what compiling produces, and it cannot exist unless every pass ran.
        self::assertNotSame(
            [],
            \glob($this->cacheDir . '/build/*Container*/*.php') ?: [],
            'The prod container compiled to no class files.',
        );

    }

}
