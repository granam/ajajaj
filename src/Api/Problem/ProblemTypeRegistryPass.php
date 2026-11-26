<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\DependencyInjection\CompileTimeDeclarationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class ProblemTypeRegistryPass extends CompileTimeDeclarationPass
{
    public const string TAG = 'ajajaj.api.problem_type_declaration';

    public function process(ContainerBuilder $container): void
    {
        // Constructing it is the check, made while compiling rather than on the first error.
        new DeclaredProblemTypeRegistry($this->declarations($container, self::TAG, DeclaresProblemTypes::class));
    }

    protected function whereDeclarationStateBelongs(): string
    {
        return 'the problem types it returns';
    }
}
