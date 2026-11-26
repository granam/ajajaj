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

/**
 * An exception without a declared type, which only code outside src/ can ship. It is rendered
 * inside kernel.exception, where a second exception would cost the client the whole answer.
 */
class Rfc9457ProblemRendererTest extends TestCase
{
    #[Test]
    public function an_exception_without_a_declared_type_is_still_a_whole_problem(): void
    {
        $logger = self::recordingLogger();
        $renderer = new Rfc9457ProblemRenderer(new DeclaredProblemTypeRegistry([]), $logger);

        $body = $renderer->render(
            new ExampleProblem(ProblemMetadata::forParameter('limit', 5000)),
            includeInternals: false,
        );

        self::assertSame('/errors/bad-request', $body['type']);
        self::assertSame('Bad Request', $body['title']);
        self::assertSame(400, $body['status']);
        self::assertSame('Something is wrong.', $body['detail']);
        self::assertEquals(
            (object) ['given' => ['parameter' => 'limit', 'value' => 5000]],
            $body['metadata'],
        );
        self::assertCount(1, $logger->messages);
        self::assertStringContainsString(ExampleProblem::class, $logger->messages[0]);
    }

    #[Test]
    public function members_without_a_declared_type_are_published_too(): void
    {
        $renderer = new Rfc9457ProblemRenderer(new DeclaredProblemTypeRegistry([]));

        $body = $renderer->render(
            new RequestHasSeveralProblems([new ExampleProblem(), new ExampleProblem()]),
            includeInternals: false,
        );

        self::assertIsArray($body['errors']);
        self::assertSame(['/errors/bad-request', '/errors/bad-request'], \array_column($body['errors'], 'type'));
    }

    /** @return AbstractLogger&object{messages: list<string>} */
    private static function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
    }
}
