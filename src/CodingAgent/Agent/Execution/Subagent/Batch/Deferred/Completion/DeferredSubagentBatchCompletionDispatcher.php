<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion;

use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Message\CompleteDeferredToolCall;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\DTO\SubagentChildRunArtifactPublicationDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Tool\OutputCap;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Shared completion dispatch for deferred batches: generic deferred-status check,
 * CompleteDeferredToolCall dispatch, and durable terminal-enqueued marker.
 */
final readonly class DeferredSubagentBatchCompletionDispatcher
{
    public function __construct(
        private DeferredToolCompletionRepositoryInterface $deferredToolCompletionRepository,
        private DeferredSubagentBatchRepository $batchRepository,
        private MessageBusInterface $commandBus,
        private LoggerInterface $logger,
        private ToolLaunchInputStoreInterface $launchInputStore,
        private SubagentChildRunArtifactFinalizer $artifactFinalizer,
        private OutputCap $outputCap,
        private AgentArtifactRegistry $artifactRegistry,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array{error: array<string, mixed>, details: array<string, mixed>}|null $errorEnvelope
     * @param array<string, mixed>                                                   $progress
     */
    public function dispatchSingleCompletion(
        DeferredSubagentBatchProjectionDTO $batch,
        ChildRunTerminalOutcomeDTO $artifactOutcome,
        string $presentation,
        bool $isError,
        ?array $errorEnvelope,
        array $progress,
    ): void {
        // Repeating this after a crash is harmless: the outcome follows from the stored interruption or the ended child,
        // the publication reuses the handoff of this invocation, and the child cannot be resumed before the mark below.
        $publication = $this->artifactFinalizer->preparePublication($artifactOutcome, $batch->lifecycleId);
        if (AgentArtifactStatusEnum::Cancelled === $publication->status) {
            $this->artifactFinalizer->logChildCancelled($publication->identity);
        }
        $this->artifactFinalizer->publish($publication);

        $lifecycleId = $batch->lifecycleId;
        $parentRunId = $batch->parentRunId;
        $parentToolCallId = $batch->parentToolCallId;
        $identity = $publication->identity;
        $agentId = $this->artifactRegistry->agentIdOf($identity->parentRunId, $identity->artifactId);
        $map = $this->completionMap($publication, $agentId);
        if (true === $map['handoff_omitted'] && null !== $agentId) {
            // Without the handoff id, retrieval returns the latest handoff after a resume.
            $presentation .= null !== $publication->handoffId
                ? \sprintf("\nRetrieve this exact handoff: agent_retrieve agent_id=%s mode=handoff_history handoff_id=%s", $agentId, $publication->handoffId)
                : \sprintf("\nRetrieve this handoff: agent_retrieve agent_id=%s mode=handoff", $agentId);
        }
        $deferredStatus = $this->deferredToolCompletionRepository->status($lifecycleId);
        // Registration makes execution redelivery independent of launch input.
        try {
            $this->launchInputStore->delete($parentRunId, $parentToolCallId);
        } catch (\Throwable $exception) {
            $this->logger->warning('deferred_subagent_batch.launch_input_cleanup_failed', [
                'batch_lifecycle_id' => $lifecycleId,
                'run_id' => $parentRunId,
                'session_id' => $parentRunId,
                'tool_call_id' => $parentToolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.launch_input_cleanup_failed',
                'exception_class' => $exception::class,
            ]);
        }

        if (null !== $batch->backgroundedAt) {
            $this->commandBus->dispatch(new DeliverBackgroundCompletionDTO(
                $parentRunId, 'background-child-result-'.$lifecycleId, $presentation,
                origin: [
                    'kind' => 'subagent',
                    'tool_call_id' => $parentToolCallId,
                    'lifecycle_id' => $lifecycleId,
                    'children' => [[
                        'run_id' => $identity->childRunId,
                        'artifact_id' => $identity->artifactId,
                    ]],
                ],
            ));
            $this->markTerminalEnqueued($batch);

            return;
        }

        if (DeferredToolCompletionStatusEnum::Completed === $deferredStatus) {
            $this->markTerminalEnqueued($batch);

            return;
        }

        // The card takes its final state from the snapshot.
        $details = [...$errorEnvelope['details'] ?? [], 'subagent_progress' => $progress];
        if (\is_string($map['handoff'])) {
            $details['handoff_markdown'] = $map['handoff'];
            if (!$isError && AgentArtifactStatusEnum::Completed === $publication->status) {
                $details['handoff_summary'] = \sprintf("Subagent %s completed.\nagent_id: %s", $identity->displayName, $agentId);
            }
        }
        $this->commandBus->dispatch(new CompleteDeferredToolCall(
            deferredId: $lifecycleId,
            content: [['type' => 'text', 'text' => $presentation]],
            details: $details,
            isError: $isError,
            error: $errorEnvelope['error'] ?? null,
            structuredContent: $map,
        ));

        $this->markTerminalEnqueued($batch);
    }

    /** @return array<string, mixed> */
    private function completionMap(SubagentChildRunArtifactPublicationDTO $publication, ?string $agentId): array
    {
        $diagnostic = $publication->failureReason ?? (AgentArtifactStatusEnum::Cancelled === $publication->status ? $publication->summary : null);
        $message = null === $diagnostic ? null : mb_substr($diagnostic, 0, 500);
        $map = [
            ...null !== $agentId ? ['agent_id' => $agentId] : [],
            'status' => $publication->status->value,
            'handoff' => '' === trim($publication->handoffContent) ? null : $publication->handoffContent,
            'handoff_omitted' => false,
            ...null !== $message ? ['message' => $message] : [],
        ];
        if (null !== $map['handoff'] && !$this->outputCap->fitsDocumentMap($map, 50_000)) {
            $map['handoff'] = null;
            $map['handoff_omitted'] = true;
            $map['mode'] = null === $publication->handoffId ? 'handoff' : 'handoff_history';
            if (null !== $publication->handoffId) {
                $map['handoff_id'] = $publication->handoffId;
            }
            $map['retrieval_hint'] = 'Use agent_retrieve with this agent_id to inspect the handoff.';
        }

        return $map;
    }

    private function markTerminalEnqueued(DeferredSubagentBatchProjectionDTO $batch): void
    {
        $this->batchRepository->markTerminalCompletionEnqueued(
            batchLifecycleId: $batch->lifecycleId,
            enqueuedAt: $this->clock->now(),
            expectedProjectionVersion: $batch->projectionVersion,
        );
    }
}
