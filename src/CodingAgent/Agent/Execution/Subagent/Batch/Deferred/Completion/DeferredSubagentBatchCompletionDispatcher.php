<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion;

use Doctrine\ORM\OptimisticLockException;
use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Message\CompleteDeferredToolCall;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DTO\DeferredSubagentCompletionSourceDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\DTO\SubagentChildRunArtifactPublicationDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Tool\OutputCap;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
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
    ) {
    }

    /** @param array{error: array<string, mixed>, details: array<string, mixed>}|null $errorEnvelope */
    public function dispatchSingleCompletion(
        DeferredSubagentBatchProjectionDTO $batch,
        ChildRunTerminalOutcomeDTO $artifactOutcome,
        string $presentation,
        bool $isError,
        ?array $errorEnvelope,
    ): void {
        // Persist the original invocation result before the artifact permits resume.
        // Only rendered handoff content is retained, not a second child transcript.
        $batch = $this->batchRepository->freezeCompletionSource(
            $batch->lifecycleId,
            new DeferredSubagentCompletionSourceDTO(
                $this->artifactFinalizer->preparePublication($artifactOutcome, $batch->lifecycleId),
                $presentation, $isError, $errorEnvelope,
            ),
            $batch->projectionVersion,
        );
        $this->retryFrozenCompletion($batch);
    }

    public function retryFrozenCompletion(DeferredSubagentBatchProjectionDTO $batch): bool
    {
        $source = $batch->completionSource;
        if (null === $source) {
            return false;
        }
        if (null !== $batch->terminalCompletionEnqueuedAt) {
            return true;
        }

        $publication = $source->artifactPublication;
        if (AgentArtifactStatusEnum::Cancelled === $publication->status) {
            $this->artifactFinalizer->logChildCancelled($publication->identity);
        }
        // Exact immutable publication is idempotent even after resume. Never rebuild
        // this source from the artifact's latest handoff or the rebound child row.
        $this->artifactFinalizer->publish($publication);
        $this->dispatchCompletion(
            $batch->lifecycleId, $batch->parentRunId, $batch->parentToolCallId,
            $batch->projectionVersion, $source->presentation, $source->isError, $source->errorEnvelope,
            $publication,
        );

        return true;
    }

    /**
     * @param array{error: array<string, mixed>, details: array<string, mixed>}|null $errorEnvelope
     */
    private function dispatchCompletion(
        string $lifecycleId,
        string $parentRunId,
        string $parentToolCallId,
        int $expectedProjectionVersion,
        string $presentation,
        bool $isError,
        ?array $errorEnvelope,
        SubagentChildRunArtifactPublicationDTO $publication,
    ): void {
        $identity = $publication->identity;
        $map = $this->completionMap($publication);
        if (true === $map['handoff_omitted']) {
            // Without the handoff id, retrieval returns the latest handoff after a resume.
            $presentation .= null !== $publication->handoffId
                ? \sprintf("\nRetrieve this exact handoff: agent_retrieve artifact_id=%s mode=handoff_history handoff_id=%s", $identity->artifactId, $publication->handoffId)
                : \sprintf("\nRetrieve this handoff: agent_retrieve artifact_id=%s mode=handoff", $identity->artifactId);
        }
        $deferredStatus = $this->deferredToolCompletionRepository->status($lifecycleId);
        if (null === $deferredStatus) {
            $this->logger->info('deferred_subagent_batch.completion_waiting_for_registration', [
                'batch_lifecycle_id' => $lifecycleId,
                'parent_run_id' => $parentRunId,
                'tool_call_id' => $parentToolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.completion_waiting_for_registration',
            ]);

            return;
        }

        // Registration makes execution redelivery independent of launch input.
        // Single-child completion is retained on the original batch before publication.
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

        $batch = $this->batchRepository->findByLifecycleId($lifecycleId);
        if (null !== $batch?->backgroundedAt) {
            // Resume can rebind the live child row after artifact publication.
            // Retried handoffs retain the frozen invocation's child identity.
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
            $this->markTerminalEnqueued($lifecycleId, $parentRunId, $parentToolCallId, $expectedProjectionVersion);

            return;
        }

        if (DeferredToolCompletionStatusEnum::Completed === $deferredStatus) {
            $this->markTerminalEnqueued($lifecycleId, $parentRunId, $parentToolCallId, $expectedProjectionVersion);

            return;
        }

        $fork = ChildLaunchToolName::FORK === $this->deferredToolCompletionRepository->findByDeferredId($lifecycleId)?->toolName;
        $details = $errorEnvelope['details'] ?? [];
        if (!$fork && \is_string($map['handoff'])) {
            $details['handoff_markdown'] = $map['handoff'];
            if (!$isError && AgentArtifactStatusEnum::Completed === $publication->status) {
                $details['handoff_summary'] = \sprintf("Subagent %s completed.\nArtifact: %s", $identity->displayName, $identity->artifactId);
            }
        }
        try {
            $this->commandBus->dispatch(new CompleteDeferredToolCall(
                deferredId: $lifecycleId,
                content: [['type' => 'text', 'text' => $presentation]],
                details: [] === $details ? null : $details,
                isError: $isError,
                error: $errorEnvelope['error'] ?? null,
                structuredContent: $fork ? null : $map,
            ));
        } catch (ExceptionInterface $exception) {
            throw new \RuntimeException('Failed to dispatch deferred subagent batch completion.', previous: $exception);
        }

        $this->markTerminalEnqueued($lifecycleId, $parentRunId, $parentToolCallId, $expectedProjectionVersion);
    }

    /** @return array<string, mixed> */
    private function completionMap(SubagentChildRunArtifactPublicationDTO $publication): array
    {
        $identity = $publication->identity;
        $diagnostic = $publication->failureReason ?? (AgentArtifactStatusEnum::Cancelled === $publication->status ? $publication->summary : null);
        $message = null === $diagnostic ? null : mb_substr($diagnostic, 0, 500);
        $map = [
            'artifact_id' => $identity->artifactId,
            'agent_run_id' => $identity->childRunId,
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
            $map['retrieval_hint'] = 'Use agent_retrieve with this artifact_id to inspect the handoff.';
        }

        return $map;
    }

    private function markTerminalEnqueued(
        string $lifecycleId,
        string $parentRunId,
        string $parentToolCallId,
        int $expectedProjectionVersion,
    ): void {
        try {
            $this->batchRepository->markTerminalCompletionEnqueued(
                batchLifecycleId: $lifecycleId,
                enqueuedAt: new \DateTimeImmutable(),
                expectedProjectionVersion: $expectedProjectionVersion,
            );
        } catch (OptimisticLockException $exception) {
            $this->logger->warning('deferred_subagent_batch.terminal_completion_marker_conflict', [
                'batch_lifecycle_id' => $lifecycleId,
                'parent_run_id' => $parentRunId,
                'tool_call_id' => $parentToolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.terminal_completion_marker_conflict',
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }
    }
}
