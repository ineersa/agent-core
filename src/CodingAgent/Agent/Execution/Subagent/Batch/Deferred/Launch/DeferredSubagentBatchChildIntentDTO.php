<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch;

/**
 * Ordered durable child reservation intent for deferred batch launch (Piece 4A).
 *
 * Launch model/reasoning are concrete values from prepare-time resolvers
 * (subagent resolveLaunchIdentity); not an external trust boundary.
 */
final readonly class DeferredSubagentBatchChildIntentDTO
{
    public function __construct(
        public int $batchIndex,
        public string $childRunId,
        public string $artifactId,
        public string $agentName,
        public string $task,
        public string $launchModel,
        public string $launchReasoning,
        public ?int $resumeAfterSequence = null,
    ) {
    }
}
