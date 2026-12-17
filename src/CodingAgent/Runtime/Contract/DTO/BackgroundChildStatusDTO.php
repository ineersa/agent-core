<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Contract\DTO;

use DateTimeImmutable as ImmutableDateTime;

final readonly class BackgroundChildStatusDTO
{
    public function __construct(
        public string $runId,
        public string $artifactId,
        public string $name,
        public string $task,
        public string $model,
        public string $reasoning,
        public string $status,
        public bool $backgrounded,
        public int $latestInputTokens = 0,
        public int $contextWindow = 0,
        public ?string $agentId = null,
        public ?ImmutableDateTime $startedAt = null,
        public ?ImmutableDateTime $finishedAt = null,
    ) {
    }
}
