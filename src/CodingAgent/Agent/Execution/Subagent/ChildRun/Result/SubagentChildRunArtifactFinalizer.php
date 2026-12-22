<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result;

use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\DTO\SubagentChildRunArtifactPublicationDTO;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class SubagentChildRunArtifactFinalizer
{
    public function __construct(
        private readonly AgentArtifactRegistry $artifactRegistry,
        private readonly SubagentChildRunHandoffRenderer $handoffRenderer,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function apply(ChildRunTerminalOutcomeDTO $outcome): void
    {
        $this->publish($this->preparePublication($outcome));
    }

    /** @param string|null $sourceId the invocation; it has one handoff, so a repeated publication reuses the one written before */
    public function preparePublication(ChildRunTerminalOutcomeDTO $outcome, ?string $sourceId = null): SubagentChildRunArtifactPublicationDTO
    {
        $identity = $outcome->identity;
        $handoffId = null === $sourceId ? null : Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), $sourceId)->toRfc4122();

        return new SubagentChildRunArtifactPublicationDTO(
            identity: $identity,
            status: $outcome->status,
            summary: $outcome->summary,
            failureReason: $outcome->failureReason,
            handoffContent: (null === $handoffId ? null : $this->artifactRegistry->findHandoff($identity->parentRunId, $identity->artifactId, $handoffId))
                ?? $this->handoffRenderer->buildHandoffMarkdown(
                    status: $outcome->status,
                    summary: $outcome->summary,
                    failureReason: $outcome->failureReason,
                    agentId: $this->artifactRegistry->agentIdOf($identity->parentRunId, $identity->artifactId),
                    agentName: $identity->displayName,
                    childPresentation: $outcome->childPresentation,
                ),
            handoffId: $handoffId,
        );
    }

    public function publish(SubagentChildRunArtifactPublicationDTO $publication): void
    {
        $identity = $publication->identity;
        // Outcome and immutable handoff are checked/persisted under one parent lock.
        $this->artifactRegistry->update(
            parentRunId: $identity->parentRunId,
            artifactId: $identity->artifactId,
            status: $publication->status,
            completedAt: $this->clock->now(),
            summary: $publication->summary,
            failureReason: $publication->failureReason,
            handoffContent: $publication->handoffContent,
            handoffId: $publication->handoffId,
        );
    }

    public function logChildCancelled(ChildRunIdentityDTO $identity): void
    {
        $this->logger->info('subagent_execution.cancelled', [
            'component' => 'agent.execution',
            'event_type' => 'subagent_execution.cancelled',
            'agent_name' => $identity->displayName,
            'artifact_id' => $identity->artifactId,
        ]);
    }
}
