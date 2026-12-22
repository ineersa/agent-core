<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Durable idempotent one-child launch using deferred batch supervision.
 *
 * The tool reserves its deterministic child identity after argument validation.
 * A replayed call continues where the first attempt stopped, with the same batch and child run.
 */
final readonly class DeferredSubagentBatchLaunchService
{
    public function __construct(
        private DeferredSubagentBatchPreparationService $preparation,
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredSubagentBatchIdentityFactory $identityFactory,
        private AgentArtifactRegistry $artifactRegistry,
        private SubagentChildRunArtifactFinalizer $artifactFinalizer,
        private RunOperationalStatusReaderInterface $statuses,
        private AgentRunnerInterface $agentRunner,
        private StackToolExecutionContextAccessor $contextAccessor,
        private AgentsConfig $agentsConfig,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    public function launch(string $agentName, string $task, ?string $model = null, ?string $reasoning = null): DeferredToolCompletionOutcome
    {
        $context = $this->contextAccessor->requireCurrent();
        $parentRunId = $context->runId();
        $toolCallId = $context->toolCallId();
        $lifecycleId = $this->identityFactory->batchLifecycleId($parentRunId, $toolCallId);

        $definition = $this->preparation->requireLaunchableDefinition($parentRunId, $agentName);
        $reserved = $this->batchRepository->findByParentRunAndToolCall($parentRunId, $toolCallId);
        $intent = $this->preparation->childIntent($context, $definition, $agentName, $task, $model, $reasoning, $reserved?->child());
        $batch = $this->batchRepository->reserveBatch(
            $lifecycleId,
            $parentRunId,
            $context->turnNo(),
            $toolCallId,
            $context->orderIndex(),
            $this->clock->now()->modify(\sprintf('+%d seconds', $this->agentsConfig->subagentToolTimeoutSeconds)),
            $intent,
            $context->parentModel(),
        );
        if ($batch->parentTurnNo !== $context->turnNo() || $batch->parentOrderIndex !== $context->orderIndex()) {
            throw new ToolCallException('Child invocation does not match its tool context.', retryable: false);
        }
        if (DeferredSubagentBatchLaunchStatusEnum::Failed === $batch->launchStatus) {
            throw new ToolCallException('Subagent batch launch previously failed for this tool call.', retryable: false);
        }

        // Launched: never prepare or start again. Interrupted while still Reserved: do not
        // start; registration of the deferred outcome completes the interruption delivery.
        if (DeferredSubagentBatchLaunchStatusEnum::Launched === $batch->launchStatus || null !== $batch->interruptionKind) {
            return new DeferredToolCompletionOutcome($lifecycleId);
        }

        $startedAt = $this->clock->now();
        // An operational status means that an earlier attempt already started the child.
        if (null === $this->statuses->findOperationalStatus($intent->childRunId)) {
            $identity = new ChildRunIdentityDTO($parentRunId, $intent->childRunId, $intent->artifactId, $agentName, $task);
            try {
                $this->artifactRegistry->create($parentRunId, $intent->artifactId, $intent->childRunId, $agentName);
                $input = $this->preparation->startInput($identity, $definition, $intent, $context->launchContext());
                $startedAt = $this->clock->now();
                $this->agentRunner->start($input);
            } catch (\Throwable $e) {
                $this->abort($identity, $toolCallId, $e);
                $this->batchRepository->applyLaunchFailurePreparation($parentRunId, $toolCallId, $lifecycleId);

                $detail = DiagnosticMessageSanitizer::sanitize($e->getMessage());

                throw new ToolCallException('' === $detail ? 'Subagent batch launch failed.' : \sprintf('Subagent batch launch failed: %s', $detail), retryable: false, previous: $e);
            }
        }

        try {
            $this->batchRepository->applyLaunchSuccessState($parentRunId, $toolCallId, $lifecycleId, $startedAt);
        } catch (\Throwable $persistFailure) {
            // The child runs. Its first observed commit marks the launch instead.
            $this->logger->warning('deferred_subagent_batch.launch_success_persist_failed', [
                'run_id' => $parentRunId,
                'tool_call_id' => $toolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.launch_success_persist_failed',
                'exception_class' => $persistFailure::class,
            ]);
        }

        return new DeferredToolCompletionOutcome($lifecycleId);
    }

    /**
     * Cancels a child that already runs and records the launch failure once. A
     * terminal artifact keeps its outcome. A failing abort is logged only, so
     * the caller still reports the launch failure itself.
     */
    private function abort(ChildRunIdentityDTO $identity, string $toolCallId, \Throwable $cause): void
    {
        try {
            $this->logger->warning('child_run.launch_aborted', [
                'run_id' => $identity->parentRunId,
                'component' => 'agent.execution',
                'event_type' => 'child_run.launch_aborted',
                'exception_class' => $cause::class,
            ]);

            $status = $this->artifactRegistry->get($identity->parentRunId, $identity->artifactId)?->status;
            if (!\in_array($status, [AgentArtifactStatusEnum::Pending, AgentArtifactStatusEnum::Running], true)) {
                return;
            }

            if (AgentArtifactStatusEnum::Running === $status) {
                $this->agentRunner->cancel($identity->childRunId, 'Subagent launch aborted after failure.');
            }

            $this->artifactFinalizer->apply(new ChildRunTerminalOutcomeDTO(
                $identity,
                AgentArtifactStatusEnum::Failed,
                summary: 'Child run failed to start.',
                failureReason: $cause->getMessage(),
            ));
        } catch (\Throwable $abortFailure) {
            $this->logger->warning('deferred_subagent_batch.launch_abort_failed', [
                'run_id' => $identity->parentRunId,
                'tool_call_id' => $toolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.launch_abort_failed',
                'exception_class' => $abortFailure::class,
            ]);
        }
    }
}
