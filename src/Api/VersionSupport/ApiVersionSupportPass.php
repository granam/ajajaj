<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport;

use Ajajaj\DependencyInjection\CompileTimeDeclarationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Builds the declarations while the container compiles, so an operation left unable to produce
 * the default version fails the build instead of the first request that reaches it.
 */
class ApiVersionSupportPass extends CompileTimeDeclarationPass
{
    public const string TAG = 'ajajaj.api.version_declaration';

    public function process(ContainerBuilder $container): void
    {
        new DeclaredApiVersionSupport($this->declarations($container, self::TAG, DeclaresApiVersions::class));
    }

    protected function whereDeclarationStateBelongs(): string
    {
        return 'the ProducibleVersions list it returns';
    }
}
