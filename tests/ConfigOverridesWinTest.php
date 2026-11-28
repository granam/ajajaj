<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Ajajaj\Kernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A port or a shop re-points a service id from `config/overrides/`, so that directory has to
 * beat every file the core ships, the environment's own service file included.
 *
 * Booted on a project directory of its own: writing the files into this checkout would change
 * the configuration every other test compiles.
 */
class ConfigOverridesWinTest extends TestCase
{
    private const string OVERRIDABLE = 'ajajaj.test.overridable';

    private string $projectDirectory;

    protected function setUp(): void
    {
        $this->projectDirectory = \sys_get_temp_dir() . '/ajajaj-overrides-' . \bin2hex(\random_bytes(8));

        $this->write('config/bundles.php', \sprintf(
            "<?php return [%s::class => ['all' => true]];\n",
            FrameworkBundle::class,
        ));
        $this->write('config/packages/framework.yaml', "framework:\n    secret: probe\n");
        $this->write('config/services.yaml', self::definitionOf(\stdClass::class));
        $this->write('config/services_probe.yaml', self::definitionOf(\SplStack::class));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->projectDirectory);
    }

    #[Test]
    public function an_override_replaces_what_the_environment_service_file_declared(): void
    {
        $this->write('config/overrides/port.yaml', self::definitionOf(\ArrayObject::class));

        self::assertInstanceOf(\ArrayObject::class, $this->bootedService(self::OVERRIDABLE));
    }

    #[Test]
    public function a_project_without_overrides_keeps_its_own_definitions(): void
    {
        self::assertInstanceOf(\SplStack::class, $this->bootedService(self::OVERRIDABLE));
    }

    /**
     * The id arrives as an argument because PHPStan checks a literal one against the core's
     * compiled container, and this container is the test's own.
     */
    private function bootedService(string $serviceId): object
    {
        $kernel = new class ('probe', true, $this->projectDirectory) extends Kernel {
            public function __construct(string $environment, bool $debug, private readonly string $directory)
            {
                parent::__construct($environment, $debug);
            }

            public function getProjectDir(): string
            {
                return $this->directory;
            }

            // The parent's honours APP_BUILD_DIR, which the dev image points into the checkout.
            public function getBuildDir(): string
            {
                return $this->directory . '/build';
            }
        };

        try {
            $kernel->boot();

            return $kernel->getContainer()->get($serviceId);
        } finally {
            $kernel->shutdown();
            \restore_exception_handler();
        }
    }

    /** @param class-string $class */
    private static function definitionOf(string $class): string
    {
        return \sprintf("services:\n    %s:\n        class: %s\n        public: true\n", self::OVERRIDABLE, $class);
    }

    private function write(string $path, string $content): void
    {
        new Filesystem()->dumpFile($this->projectDirectory . '/' . $path, $content);
    }
}
