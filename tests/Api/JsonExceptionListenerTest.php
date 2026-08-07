<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\JsonExceptionListener;
use Ajajaj\Api\Problem\Rfc9457ProblemRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What an error tells the outside world.
 *
 * Worth testing precisely because it is invisible when correct: nothing fails if the debug
 * gate is removed, and the first sign would be an internal path or a connection string in
 * someone else's log. Both branches are asserted so that widening what is published has to
 * be a deliberate act with a failing test attached.
 */
final class JsonExceptionListenerTest extends TestCase
{
    private const TYPE_BASE_URL = 'https://ajajaj.example/errors';

    /**
     * @return array<string, mixed>
     */
    private function render(\Throwable $exception, bool $debug): array
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/products'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );

        (new JsonExceptionListener(new Rfc9457ProblemRenderer(self::TYPE_BASE_URL), $debug))($event);

        return \json_decode($event->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function it_publishes_no_exception_details_outside_debug(): void
    {
        $problem = $this->render(new BadRequestHttpException('Cannot sort products by "price".'), debug: false);

        self::assertArrayNotHasKey('exception', $problem);
        self::assertSame(400, $problem['status']);
    }

    /**
     * The class name and source path are genuinely useful while developing, and genuinely
     * an information leak in production — so they are tied to debug rather than removed.
     */
    #[Test]
    public function it_publishes_the_class_and_source_line_in_debug(): void
    {
        $problem = $this->render(new BadRequestHttpException('Cannot sort products by "price".'), debug: true);

        self::assertSame(BadRequestHttpException::class, $problem['exception']['class']);
        self::assertStringContainsString('JsonExceptionListenerTest.php:', $problem['exception']['file']);
    }

    /**
     * A client asked for something we do not offer, so the message was written to be read
     * by a client — it is the whole value of a 400 over a bare status code.
     */
    #[Test]
    public function an_http_exception_keeps_its_message_outside_debug(): void
    {
        $problem = $this->render(
            new BadRequestHttpException('Cannot sort products by "price". Available: code, createdAt.'),
            debug: false,
        );

        self::assertSame('Cannot sort products by "price". Available: code, createdAt.', $problem['detail']);
    }

    /**
     * The leak this exists to prevent. A connection failure carries the DSN — user,
     * password and host — and nothing outside debug may see it. Verified against a real
     * production container as well: the same failure published only the generic line.
     */
    #[Test]
    public function an_unexpected_exception_reveals_nothing_about_itself_outside_debug(): void
    {
        $leaky = new \RuntimeException(
            'An exception occurred in the driver: SQLSTATE[08006] could not connect to '
            . 'postgresql://secretuser:hunter2@db-primary.internal:5432/shop',
        );

        $problem = $this->render($leaky, debug: false);

        self::assertSame('An internal error occurred.', $problem['detail']);
        self::assertStringNotContainsString('hunter2', \json_encode($problem, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('db-primary.internal', \json_encode($problem, \JSON_THROW_ON_ERROR));
        self::assertSame(500, $problem['status']);
    }

    #[Test]
    public function an_unexpected_exception_keeps_its_message_in_debug(): void
    {
        $problem = $this->render(new \RuntimeException('Something specific broke.'), debug: true);

        self::assertSame('Something specific broke.', $problem['detail']);
    }

    /**
     * RFC 9457 asks for this media type specifically. A client distinguishing an error
     * body from a resource body reads the content type, not the shape.
     */
    #[Test]
    public function it_answers_with_the_problem_details_media_type(): void
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/products'),
            HttpKernelInterface::MAIN_REQUEST,
            new BadRequestHttpException('No.'),
        );

        (new JsonExceptionListener(new Rfc9457ProblemRenderer(self::TYPE_BASE_URL), false))($event);

        self::assertSame(
            'application/problem+json',
            $event->getResponse()->headers->get('Content-Type'),
        );
    }
}
