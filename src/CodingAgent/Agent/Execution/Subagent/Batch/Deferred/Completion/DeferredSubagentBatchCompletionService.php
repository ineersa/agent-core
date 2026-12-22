<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion;

use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer;
use Ineersa\CodingAgent\Session\History\RunPresentationDTO;
use Ineersa\CodingAgent\Session\History\RunPresentationReader;
use Psr\Log\LoggerInterface;

/**
 * Builds the outcome of one invocation: the child's own terminal state, or the interruption that replaced it.
 */
final readonly class DeferredSubagentBatchCompletionService
{
    public function __construct(
        private SubagentChildRunHandoffRenderer $handoffRenderer,
        private DeferredSubagentBatchCompletionDispatcher $completionDispatcher,
        private AgentArtifactRegistry $artifactRegistry,
        private RunPresentationReader $presentationReader,
        private LoggerInterface $logger,
    ) {
    }

    /** @param array<string, mixed> $progress */
    public function completeIfTerminal(DeferredSubagentBatchProjectionDTO $batch, array $progress): void
    {
        $projection = $batch->child()->childLifecycleProjection;
        if (null === $projection || !$projection->childStatus->isTerminal()) {
            return;
        }

        $identity = $this->identity($batch);
        // A child that reached a terminal status ran, so its reservation exists.
        $agentId = $this->artifactRegistry->agentIdOf($identity->parentRunId, $identity->artifactId)
            ?? throw new \LogicException('Terminal child has no agent artifact reservation.');

        [$outcome, $presentation] = match ($projection->childStatus) {
            RunStatus::Completed => $this->completed($identity, $agentId, $projection),
            RunStatus::Failed => $this->failed($identity, $agentId, $projection),
            default => [
                new ChildRunTerminalOutcomeDTO(
                    identity: $identity,
                    status: AgentArtifactStatusEnum::Cancelled,
                    summary: 'Child run was cancelled.',
                    childPresentation: $this->childPresentation($identity),
                    terminalEventCursor: $projection->lastCommittedSeq,
                ),
                $this->handoffRenderer->formatChildCancelledMessage($identity->displayName, $agentId),
            ],
        };

        $this->completionDispatcher->dispatchSingleCompletion(
            batch: $batch,
            artifactOutcome: $outcome,
            presentation: $presentation,
            isError: false,
            errorEnvelope: null,
            progress: $progress,
        );
    }

    /** @param array<string, mixed> $progress */
    public function completeInterrupted(DeferredSubagentBatchProjectionDTO $batch, DeferredSubagentInterruptionKindEnum $kind, array $progress): void
    {
        $identity = $this->identity($batch);
        // Interruption can precede the child's reservation; it then has no agent_id.
        $agentId = $this->artifactRegistry->agentIdOf($identity->parentRunId, $identity->artifactId);
        $childPresentation = $this->childPresentation($identity);

        if (DeferredSubagentInterruptionKindEnum::Timeout === $kind) {
            $timeoutSeconds = null === $batch->deadlineAt ? 1
                : max(1, $batch->deadlineAt->getTimestamp() - ($batch->startedAt ?? $batch->createdAt)->getTimestamp());
            $outcome = new ChildRunTerminalOutcomeDTO(
                identity: $identity,
                status: AgentArtifactStatusEnum::Failed,
                failureReason: 'Child run timed out.',
                summary: 'Timed out after '.$timeoutSeconds.'s.',
                childPresentation: $childPresentation,
            );
            $presentation = $this->handoffRenderer->formatTimeoutResult($identity->displayName, $timeoutSeconds, $identity->taskSummary, $agentId);
        } else {
            $outcome = new ChildRunTerminalOutcomeDTO(
                identity: $identity,
                status: AgentArtifactStatusEnum::Cancelled,
                summary: 'Cancelled by parent run.',
                childPresentation: $childPresentation,
            );
            $presentation = $this->handoffRenderer->formatParentCancelledSingleMessage($identity->displayName, $agentId);
        }

        $cancelled = DeferredSubagentInterruptionKindEnum::ParentCancelled === $kind ? ['cancelled' => true] : [];
        $this->completionDispatcher->dispatchSingleCompletion(
            batch: $batch,
            artifactOutcome: $outcome,
            presentation: $presentation,
            isError: true,
            errorEnvelope: [
                'error' => ['type' => ToolCallException::class, 'message' => $presentation, 'retryable' => false, 'hint' => null, ...$cancelled],
                'details' => ['error_type' => ToolCallException::class, 'retryable' => false, 'hint' => null, ...$cancelled],
            ],
            progress: $progress,
        );
    }

    /** @return array{ChildRunTerminalOutcomeDTO, string} */
    private function completed(ChildRunIdentityDTO $identity, string $agentId, DeferredChildRunLifecycleProjectionDTO $projection): array
    {
        $text = trim($projection->assistantResultText ?? '');
        $summary = '' !== $text ? $text : 'Completed with status completed.';

        return [
            new ChildRunTerminalOutcomeDTO(
                identity: $identity,
                status: AgentArtifactStatusEnum::Completed,
                summary: $summary,
                terminalEventCursor: $projection->lastCommittedSeq,
            ),
            $this->handoffRenderer->formatCompletedResult($identity->displayName, $agentId, $projection->model, $projection->reasoning, $summary),
        ];
    }

    /** @return array{ChildRunTerminalOutcomeDTO, string} */
    private function failed(ChildRunIdentityDTO $identity, string $agentId, DeferredChildRunLifecycleProjectionDTO $projection): array
    {
        $reason = $projection->errorMessage ?? 'Run failed without error message.';

        return [
            new ChildRunTerminalOutcomeDTO(
                identity: $identity,
                status: AgentArtifactStatusEnum::Failed,
                failureReason: $reason,
                summary: $reason,
                childPresentation: $this->childPresentation($identity),
                terminalEventCursor: $projection->lastCommittedSeq,
            ),
            $this->handoffRenderer->formatFailedResult($identity->displayName, $agentId, $projection->model, $projection->reasoning, $reason),
        ];
    }

    private function identity(DeferredSubagentBatchProjectionDTO $batch): ChildRunIdentityDTO
    {
        $child = $batch->child();

        return new ChildRunIdentityDTO(
            parentRunId: $batch->parentRunId,
            childRunId: $child->childRunId,
            artifactId: $child->artifactId,
            displayName: $child->agentName,
            taskSummary: $child->task,
        );
    }

    /** Bounded partial context for a child that did not complete, read from its canonical events. */
    private function childPresentation(ChildRunIdentityDTO $identity): ?RunPresentationDTO
    {
        try {
            return $this->presentationReader->read($identity->childRunId, 0, 800);
        } catch (\Throwable $e) {
            // Intentional local degradation: handoff still writes failure/cancel summary;
            // partial context is best-effort from canonical child events.
            $this->logger->warning('deferred_subagent.child_state_load_failed', [
                'event_type' => 'deferred_subagent.child_state_load_failed',
                'component' => 'agent.execution',
                'parent_run_id' => $identity->parentRunId,
                'child_run_id' => $identity->childRunId,
                'artifact_id' => $identity->artifactId,
                'exception_class' => $e::class,
            ]);

            return null;
        }
    }
}
