<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion;

use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Message\CompleteDeferredToolCall;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer;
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
        private SubagentChildRunHandoffRenderer $handoffRenderer,
        private DeferredSubagentBatchIdentityFactory $identities,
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
        ChildRunTerminalOutcomeDTO $outcome,
        string $presentation,
        bool $isError,
        ?array $errorEnvelope,
        array $progress,
    ): void {
        // Repeating this after a crash is harmless: the outcome follows from the stored interruption or the ended child,
        // the handoff written first for that outcome is reused, and the child cannot be resumed before the mark below.
        $lifecycleId = $batch->lifecycleId;
        $parentRunId = $batch->parentRunId;
        $parentToolCallId = $batch->parentToolCallId;
        $identity = $outcome->identity;
        $agentId = $batch->child()->agentId;
        if (AgentArtifactStatusEnum::Cancelled === $outcome->status) {
            $this->logger->info('subagent_execution.cancelled', [
                'component' => 'agent.execution',
                'event_type' => 'subagent_execution.cancelled',
                'agent_name' => $identity->displayName,
                'artifact_id' => $identity->artifactId,
            ]);
        }
        $handoffId = $this->identities->handoffId($lifecycleId, $outcome->status);
        $handoff = $this->artifactRegistry->storeHandoff($parentRunId, $identity->artifactId, $handoffId, $this->handoffRenderer->buildHandoffMarkdown(
            status: $outcome->status,
            summary: $outcome->summary,
            failureReason: $outcome->failureReason,
            agentId: $agentId,
            agentName: $identity->displayName,
            childPresentation: $outcome->childPresentation,
        ));
        $map = $this->completionMap($outcome, $handoff, $handoffId, $agentId);
        if (true === $map['handoff_omitted'] && null !== $agentId) {
            // Without the handoff id, retrieval returns the latest handoff after a resume.
            $presentation .= \sprintf("\nRetrieve this exact handoff: agent_retrieve agent_id=%s mode=handoff_history handoff_id=%s", $agentId, $handoffId);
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
                'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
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
            $this->markTerminalEnqueued($batch, $outcome);

            return;
        }

        // The call already has its result, or it got another one and never registered.
        if (DeferredToolCompletionStatusEnum::Pending !== $deferredStatus) {
            $this->markTerminalEnqueued($batch, $outcome);

            return;
        }

        // The card takes its final state from the snapshot.
        $details = [...$errorEnvelope['details'] ?? [], 'subagent_progress' => $progress];
        if (\is_string($map['handoff'])) {
            $details['handoff_markdown'] = $map['handoff'];
            if (!$isError && AgentArtifactStatusEnum::Completed === $outcome->status) {
                $details['handoff_summary'] = \sprintf('Subagent %s completed.', $identity->displayName).(null === $agentId ? '' : "\nagent_id: ".$agentId);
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

        $this->markTerminalEnqueued($batch, $outcome);
    }

    /** @return array<string, mixed> */
    private function completionMap(ChildRunTerminalOutcomeDTO $outcome, string $handoff, string $handoffId, ?string $agentId): array
    {
        $diagnostic = $outcome->failureReason ?? (AgentArtifactStatusEnum::Cancelled === $outcome->status ? $outcome->summary : null);
        $message = null === $diagnostic ? null : mb_substr($diagnostic, 0, 500);
        $map = [
            ...null !== $agentId ? ['agent_id' => $agentId] : [],
            'status' => $outcome->status->value,
            'handoff' => '' === trim($handoff) ? null : $handoff,
            'handoff_omitted' => false,
            ...null !== $message ? ['message' => $message] : [],
        ];
        if (null !== $map['handoff'] && !$this->outputCap->fitsDocumentMap($map, 50_000)) {
            $map = ['handoff' => null, 'handoff_omitted' => true] + $map + [
                'mode' => 'handoff_history',
                'handoff_id' => $handoffId,
                'retrieval_hint' => 'Use agent_retrieve with this agent_id to inspect the handoff.',
            ];
        }

        return $map;
    }

    private function markTerminalEnqueued(DeferredSubagentBatchProjectionDTO $batch, ChildRunTerminalOutcomeDTO $outcome): void
    {
        $this->batchRepository->markTerminalCompletionEnqueued(
            batchLifecycleId: $batch->lifecycleId,
            enqueuedAt: $this->clock->now(),
            expectedProjectionVersion: $batch->projectionVersion,
            outcome: $outcome->status,
            summary: $outcome->summary,
            failureReason: $outcome->failureReason,
        );
    }
}
