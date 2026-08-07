<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

interface Pipeline
{
    public function run(PipelineStage $stage, PipelineContext $context): void;
}
