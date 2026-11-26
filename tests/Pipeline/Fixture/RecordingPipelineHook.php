<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pipeline\Fixture;

use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineHook;
use Ajajaj\Pipeline\PipelineStage;
use Ajajaj\Worker\SafeToKeepBetweenRequests;

/**
 * A hook that records that its stage ran, and optionally alters the criteria.
 *
 * Registered only in the test environment. The static recorder would be a bug in any real
 * hook — under worker mode it would leak across requests — but here the process is
 * single-request and per-test, and it is the only way to observe a hook the container
 * built rather than one the test constructed.
 */
class RecordingPipelineHook implements PipelineHook
{
    /** @var list<string> */
    #[SafeToKeepBetweenRequests]
    public static array $stagesRun = [];

    /** @var \Closure(PipelineContext): void|null */
    #[SafeToKeepBetweenRequests]
    public static ?\Closure $onBuild = null;

    /** @var \Closure(PipelineContext): void|null */
    #[SafeToKeepBetweenRequests]
    public static ?\Closure $onRender = null;

    public function __construct(
        private readonly PipelineStage $stage,
    ) {}

    public static function reset(): void
    {
        self::$stagesRun = [];
        self::$onBuild = null;
        self::$onRender = null;
    }

    public function stage(): PipelineStage
    {
        return $this->stage;
    }

    public function name(): string
    {
        return 'test_recording_' . $this->stage->value;
    }

    public function after(): array
    {
        return [];
    }

    public function before(): array
    {
        return [];
    }

    public function isDeterministic(): bool
    {
        return true;
    }

    public function handle(PipelineContext $context): void
    {
        self::$stagesRun[] = $this->stage->value;

        if ($this->stage === PipelineStage::Build && self::$onBuild !== null) {
            (self::$onBuild)($context);
        }

        if ($this->stage === PipelineStage::Render && self::$onRender !== null) {
            (self::$onRender)($context);
        }
    }
}
