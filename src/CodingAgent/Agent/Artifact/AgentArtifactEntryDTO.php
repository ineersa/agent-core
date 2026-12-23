<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

/**
 * One child run as its parent's tools see it, read from the child's row and its latest invocation.
 */
final readonly class AgentArtifactEntryDTO
{
    /**
     * @param ?string $agentId null for a child launched by 0.4.4 or older
     * @param string  $summary short text of the latest outcome; the handoff file has all of it
     */
    public function __construct(
        public string $artifactId,
        public string $parentRunId,
        public string $agentRunId,
        public string $agentName,
        public ?string $agentId,
        public AgentArtifactStatusEnum $status,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $startedAt = null,
        public ?\DateTimeImmutable $completedAt = null,
        public string $summary = '',
        public string $failureReason = '',
    ) {
    }
}
