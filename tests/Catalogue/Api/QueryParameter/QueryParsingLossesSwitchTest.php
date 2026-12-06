<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api\QueryParameter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

class QueryParsingLossesSwitchTest extends TestCase
{
    private const string VARIABLE = 'AJAJAJ_REFUSE_QUERY_PARSING_LOSSES';

    /**
     * @return iterable<string, array{string, string|null, bool}>
     */
    public static function environments(): iterable
    {
        yield 'dev, unset' => ['dev', null, true];
        yield 'test, unset' => ['test', null, true];
        yield 'prod, unset' => ['prod', null, false];
        yield 'prod, empty as in .env.dist' => ['prod', '', false];
        yield 'dev, empty as in .env.dist' => ['dev', '', true];
        yield 'prod, turned on' => ['prod', '1', true];
        yield 'dev, turned off' => ['dev', '0', false];
        yield 'test, empty as in .env.dist' => ['test', '', true];
        yield 'test, turned off' => ['test', '0', false];
    }

    #[Test]
    #[DataProvider('environments')]
    public function the_switch_parameter_is_on_by_default_in_dev_and_test_only(string $environment, ?string $value, bool $expected): void
    {
        $saved = [$_ENV[self::VARIABLE] ?? null, $_SERVER[self::VARIABLE] ?? null, \getenv(self::VARIABLE)];

        try {
            $this->setVariable($value);
            $container = new ContainerBuilder();
            (new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 4) . '/config/packages'), $environment))
                ->load('query_parsing_losses.yaml');
            $container->compile(resolveEnvPlaceholders: true);

            self::assertSame($expected, $container->getParameter('ajajaj.catalogue.refuse_query_parsing_losses'));
        } finally {
            unset($_ENV[self::VARIABLE], $_SERVER[self::VARIABLE]);
            if ($saved[0] !== null) {
                $_ENV[self::VARIABLE] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_SERVER[self::VARIABLE] = $saved[1];
            }
            \putenv($saved[2] === false ? self::VARIABLE : self::VARIABLE . '=' . $saved[2]);
        }
    }

    private function setVariable(?string $value): void
    {
        if ($value === null) {
            unset($_ENV[self::VARIABLE], $_SERVER[self::VARIABLE]);
            \putenv(self::VARIABLE);

            return;
        }

        $_ENV[self::VARIABLE] = $_SERVER[self::VARIABLE] = $value;
        \putenv(self::VARIABLE . '=' . $value);
    }
}
