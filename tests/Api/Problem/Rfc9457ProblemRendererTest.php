<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem;

use Ajajaj\Api\Problem\DeclaredProblemTypeRegistry;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\Rfc9457ProblemRenderer;
use Ajajaj\Exceptions\RequestHasSeveralProblems;
use Ajajaj\Tests\Api\Problem\Fixture\ExampleProblem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * An exception without a declared type, which only code outside src/ can ship. It is rendered
 * inside kernel.exception, where a second exception would replace the answer the client was due.
 */
class Rfc9457ProblemRendererTest extends TestCase
{
    #[Test]
    public function an_exception_without_a_declared_type_is_still_a_whole_problem(): void
    {
        $logger = self::recordingLogger();
        $renderer = new Rfc9457ProblemRenderer(new DeclaredProblemTypeRegistry([]), $logger);

        $body = $renderer->render(
            new ExampleProblem(ProblemMetadata::forParameter('limit', 5000), status: 404),
            includeInternals: false,
        );

        self::assertSame('/errors/not-found', $body['type']);
        self::assertSame('Not Found', $body['title']);
        self::assertSame(404, $body['status']);
        self::assertSame('Something is wrong.', $body['detail']);
        self::assertEquals(
            (object) ['given' => ['parameter' => 'limit', 'value' => 5000]],
            $body['metadata'],
        );
        self::assertSame([LogLevel::ERROR], $logger->levels);
        self::assertStringContainsString(ExampleProblem::class, $logger->messages[0]);
    }

    #[Test]
    public function members_without_a_declared_type_are_published_too(): void
    {
        $logger = self::recordingLogger();
        $renderer = new Rfc9457ProblemRenderer(new DeclaredProblemTypeRegistry([]), $logger);

        $body = $renderer->render(
            new RequestHasSeveralProblems([new ExampleProblem(status: 404), new ExampleProblem(status: 409)]),
            includeInternals: false,
        );

        self::assertSame('/errors/bad-request', $body['type']);
        self::assertIsArray($body['errors']);
        self::assertSame(
            ['/errors/not-found', '/errors/conflict'],
            \array_column($body['errors'], 'type'),
        );
        self::assertSame([LogLevel::ERROR, LogLevel::ERROR, LogLevel::ERROR], $logger->levels);
        self::assertStringContainsString(RequestHasSeveralProblems::class, $logger->messages[0]);
        self::assertStringContainsString(ExampleProblem::class, $logger->messages[1]);
        self::assertStringContainsString(ExampleProblem::class, $logger->messages[2]);
    }

    /** @return AbstractLogger&object{levels: list<mixed>, messages: list<string>} */
    private static function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
                $this->messages[] = (string) $message;
            }
        };
    }
}
