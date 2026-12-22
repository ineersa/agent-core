<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection;

use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;

/**
 * A child as one invocation sees it.
 */
final readonly class DeferredSubagentChildProjectionDTO
{
    public function __construct(
        public string $childRunId,
        public string $artifactId,
        public string $agentName,
        public string $task,
        public string $launchModel,
        public string $launchReasoning,
        public int $childEventCursor,
        public ?DeferredChildRunLifecycleProjectionDTO $childLifecycleProjection,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $terminalCompletedAt,
        public ?string $terminalStatus,
        public int $projectionVersion,
        public ?string $agentId = null,
    ) {
    }
}
