<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion;

use Doctrine\ORM\OptimisticLockException;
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
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunHandoffRenderer;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\SubagentToolHandler;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Tool\OutputCap;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

use function Symfony\Component\String\u;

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
        private SubagentChildRunHandoffRenderer $handoffRenderer,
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
        $metadata = $this->deferredToolCompletionRepository->findMetadataByDeferredId($lifecycleId);
        $deferredStatus = $metadata?->status;
        $identity = $publication->identity;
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

        $details = $errorEnvelope['details'] ?? null;
        if (\in_array($metadata->reference->toolName, [SubagentToolHandler::NAME, AgentResumeToolHandler::NAME], true)) {
            $completed = AgentArtifactStatusEnum::Completed === $publication->status;
            $result = [
                'artifact_id' => $identity->artifactId,
                'agent_run_id' => $identity->childRunId,
                'status' => $publication->status->value,
                'handoff' => $completed ? $publication->summary : null,
                'handoff_omitted' => false,
            ];
            if (!$completed) {
                $result['message'] = $presentation;
            }
            $path = $this->outputCap->resolveCapPath($metadata->reference->toolName, [], $isError);
            $cap = min(50000, $this->outputCap->resolveCap($path));
            if ($this->handoffRenderer->isOmissionNotice($presentation, $identity->artifactId) || u(SubagentChildRunHandoffRenderer::encodeDirectResult($result))->length() > $cap) {
                $result = SubagentChildRunHandoffRenderer::omitDirectHandoff($result);
                if (!$completed && null !== $publication->failureReason) {
                    $preview = $result + ['diagnostic' => u($publication->failureReason)->truncate(160, '…')->toString()];
                    if (u(SubagentChildRunHandoffRenderer::encodeDirectResult($preview))->length() <= $cap) {
                        $result = $preview;
                    }
                }
            }
            $presentation = SubagentChildRunHandoffRenderer::encodeDirectResult($result);
            $details = $result + ($details ?? []);
        }

        try {
            $this->commandBus->dispatch(new CompleteDeferredToolCall(
                deferredId: $lifecycleId,
                content: [['type' => 'text', 'text' => $presentation]],
                details: $details,
                isError: $isError,
                error: $errorEnvelope['error'] ?? null,
            ));
        } catch (ExceptionInterface $exception) {
            throw new \RuntimeException('Failed to dispatch deferred subagent batch completion.', previous: $exception);
        }

        $this->markTerminalEnqueued($lifecycleId, $parentRunId, $parentToolCallId, $expectedProjectionVersion);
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
