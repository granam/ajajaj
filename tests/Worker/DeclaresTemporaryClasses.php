<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Classes of a project built on this core: outside `Ajajaj\` and outside `vendor/`, which no
 * checked-in fixture can be, since the only autoload root for tests is `Ajajaj\Tests\`.
 */
trait DeclaresTemporaryClasses
{
    private ?string $temporaryProject = null;

    private ?string $temporaryNamespace = null;

    protected function tearDown(): void
    {
        if ($this->temporaryProject !== null) {
            (new Filesystem())->remove($this->temporaryProject);
            $this->temporaryProject = null;
            $this->temporaryNamespace = null;
        }
    }

    private function temporaryProject(): string
    {
        if ($this->temporaryProject === null) {
            $directory = \sys_get_temp_dir() . '/ajajaj-shop-' . \bin2hex(\random_bytes(6));
            (new Filesystem())->mkdir($directory);
            $this->temporaryProject = (string) \realpath($directory);
        }

        return $this->temporaryProject;
    }

    private function temporaryNamespace(): string
    {
        return $this->temporaryNamespace ??= 'TemporaryShop' . \bin2hex(\random_bytes(6));
    }

    /**
     * @param string $name        relative to the temporary namespace, e.g. `Cart\CartMemo`
     * @param string $declaration what follows the class name: parents and the body
     * @param string $attributes  what precedes the `class` keyword
     */
    private function declareClass(
        string $name,
        string $declaration,
        string $directory = '',
        string $attributes = '',
    ): string {
        $class = $this->temporaryNamespace() . '\\' . $name;
        $position = (int) \strrpos($class, '\\');
        $shortName = \substr($class, $position + 1);
        $folder = \rtrim($this->temporaryProject() . '/' . $directory, '/');
        $file = $folder . '/' . $shortName . '.php';

        (new Filesystem())->dumpFile($file, \sprintf(
            "<?php\nnamespace %s;\n%s\nclass %s %s\n",
            \substr($class, 0, $position),
            $attributes,
            $shortName,
            $declaration,
        ));

        require $file;

        return $class;
    }
}
