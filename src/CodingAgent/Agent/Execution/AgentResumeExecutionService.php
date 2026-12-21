<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactEntryDTO;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Tool\DTO\AgentResumeArgumentsDTO;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Continues existing terminal child runs via follow_up + deferred batch wait.
 *
 * The tool checks eligibility and reserves its batch before sending follow_up.
 * Replayed intents reuse the batch and the same follow_up command identity.
 */
final class AgentResumeExecutionService
{
    private const int ABSOLUTE_CONTEXT_TOKEN_CEILING = 200_000;

    public function __construct(
        private readonly AgentArtifactRegistry $artifactRegistry,
        private readonly DeferredSubagentBatchRepository $batchRepository,
        private readonly DeferredSubagentChildRepository $childRepository,
        private readonly DeferredSubagentBatchIdentityFactory $identityFactory,
        private readonly MessageBusInterface $commandBus,
        private readonly RunOperationalStatusReaderInterface $operationalStatusReader,
        private readonly EventStoreInterface $eventStore,
        private readonly RunLockManager $runLockManager,
        private readonly RunRelationshipReaderInterface $relationshipReader,
        private readonly AgentDepthGuard $depthGuard,
        private readonly StackToolExecutionContextAccessor $contextAccessor,
        private readonly AgentsConfig $agentsConfig,
        private readonly LoggerInterface $logger,
        private readonly ToolBatchStoreInterface $toolBatches,
        private readonly NormalizerInterface $normalizer,
        private readonly DenormalizerInterface $denormalizer,
        private readonly ValidatorInterface $validator,
        private readonly AgentResumeCommandReader $resumeCommands,
    ) {
    }

    public function resume(string $parentRunId, AgentResumeArgumentsDTO $task): DeferredToolCompletionOutcome
    {
        $toolContext = $this->contextAccessor->requireCurrent();
        if ($parentRunId !== $toolContext->runId()) {
            throw new ToolCallException('agent_resume parent run id does not match active tool context.', retryable: false);
        }

        $toolCallId = $toolContext->toolCallId();
        $lifecycleId = $this->identityFactory->batchLifecycleId($parentRunId, $toolCallId);
        $projection = $this->batchRepository->findByParentRunAndToolCall($parentRunId, $toolCallId);
        if (null === $projection) {
            $this->relationshipReader->requireKnownTopLevel($parentRunId);
            $depthBlock = $this->depthGuard->checkLaunchAllowed();
            if (null !== $depthBlock) {
                throw new ToolCallException($depthBlock, retryable: false);
            }
            $entry = $this->resolveTargetIdentity($parentRunId, $task);
            $this->assertCanonicalSameChildBatchPermission($parentRunId, $toolContext->turnNo(), $toolContext->stepId() ?? '', $toolCallId, $entry, $task->agent_id);
            $intent = $this->resolveAndValidateTarget($parentRunId, $task);
            $projection = $this->batchRepository->reserveBatch(
                $lifecycleId, $parentRunId, $toolContext->turnNo(), $toolCallId, $toolContext->orderIndex(),
                Clock::get()->now()->modify(\sprintf('+%d seconds', $this->agentsConfig->subagentToolTimeoutSeconds)),
                $intent, $toolContext->parentModel(),
            );
        }
        if ($projection->lifecycleId !== $lifecycleId
            || $projection->parentTurnNo !== $toolContext->turnNo()
            || $projection->parentOrderIndex !== $toolContext->orderIndex()) {
            throw new ToolCallException('Prepared agent_resume reservation does not match its active tool context.', retryable: false);
        }

        $child = $this->requirePreparedChild($projection);
        if (DeferredSubagentBatchLaunchStatusEnum::Failed === $projection->launchStatus) {
            throw new ToolCallException('agent_resume batch launch previously failed for this tool call.', retryable: false);
        }
        if (DeferredSubagentBatchLaunchStatusEnum::Launched === $projection->launchStatus) {
            // Already launched for this invocation: never followUp again.
            return new DeferredToolCompletionOutcome($lifecycleId);
        }

        $requestedTask = trim($task->task);
        if ('' === $requestedTask) {
            throw new ToolCallException('agent_resume task must be non-empty.', retryable: false);
        }
        if ($requestedTask !== trim($child->task)) {
            throw new ToolCallException('agent_resume task does not match its prepared reservation.', retryable: false);
        }
        if ($this->artifactRegistry->findByAgentId($parentRunId, $task->agent_id)?->artifactId !== $child->artifactId) {
            throw new ToolCallException('agent_resume agent_id does not match its prepared reservation.', retryable: false);
        }

        $stepId = 'agent-resume-'.$lifecycleId;
        $commandKey = hash('sha256', $child->childRunId.'|'.$stepId);
        // A crash can lose local success recording after the child has accepted
        // or consumed follow_up. Its exact canonical command is execution
        // evidence for this intent; unrelated child status is not.
        $event = $this->resumeCommands->find($child->childRunId, $commandKey);
        if (null !== $event) {
            if (RunEventTypeEnum::AgentCommandRejected->value === $event->type) {
                throw new ToolCallException('The resume follow_up command was rejected.', retryable: false);
            }
            $this->batchRepository->applyLaunchSuccessState($parentRunId, $toolCallId, $lifecycleId, $event->createdAt);

            return new DeferredToolCompletionOutcome($lifecycleId);
        }

        $entry = $this->artifactRegistry->get($parentRunId, $child->artifactId);
        if (null === $entry || $entry->agentRunId !== $child->childRunId) {
            throw new ToolCallException(\sprintf('Prepared agent_resume child "%s" is unavailable.', $task->agent_id), retryable: false);
        }
        $priorStatus = $entry->status;

        // Interruption can commit after local reservation and before launch.
        // Read fresh intent before changing the artifact or dispatching follow-up.
        if (null !== $this->batchRepository->findByLifecycleId($lifecycleId)?->interruptionKind) {
            return new DeferredToolCompletionOutcome($lifecycleId);
        }

        try {
            $this->artifactRegistry->update(
                parentRunId: $parentRunId,
                artifactId: $child->artifactId,
                status: AgentArtifactStatusEnum::Running,
                startedAt: Clock::get()->now(),
            );
        } catch (\Throwable $markRunningFailure) {
            throw new ToolCallException('agent_resume could not mark the child running.', retryable: false, previous: $markRunningFailure);
        }
        try {
            // The continuation belongs to the current parent lifetime before anything runs in it, so
            // cancellation, steering and child notices reach it. Without that binding nothing is
            // dispatched and the child returns to its prior terminal state; a binding left by a
            // dispatch that then failed authorizes nothing, because no control accepts a terminal child.
            $this->artifactRegistry->bindToCurrentParentLifetime($parentRunId, $child->artifactId);
        } catch (\Throwable $bindingFailure) {
            $this->revertRunningMark($parentRunId, $toolCallId, $child, $priorStatus);
            throw new ToolCallException('agent_resume could not bind the continuation to the current parent lifetime.', retryable: false, previous: $bindingFailure);
        }
        try {
            $message = new AgentMessage(
                role: 'user',
                content: [['type' => 'text', 'text' => $requestedTask]],
                metadata: ['agent_task' => ['artifact_id' => $child->artifactId]],
            );
            $this->commandBus->dispatch(new ApplyCommand(
                runId: $child->childRunId,
                turnNo: 0,
                stepId: $stepId,
                attempt: 1,
                idempotencyKey: $commandKey,
                kind: CoreCommandKind::FollowUp,
                payload: ['message' => $this->normalizer->normalize($message)],
            ));
        } catch (\Throwable $followUpFailure) {
            // Failed followUp restores the child's prior terminal artifact status (best-effort).
            $this->revertRunningMark($parentRunId, $toolCallId, $child, $priorStatus);
            if ($followUpFailure instanceof ToolCallException) {
                throw $followUpFailure;
            }

            throw new ToolCallException('agent_resume failed to follow_up the child.', retryable: false, previous: $followUpFailure);
        }

        try {
            $this->batchRepository->applyLaunchSuccessState(
                $parentRunId,
                $toolCallId,
                $lifecycleId,
                Clock::get()->now(),
            );
        } catch (\Throwable $persistFailure) {
            // follow_up already dispatched; leave the Reserved batch recoverable for the
            // deferred recovery path instead of incorrectly failing the parent tool call.
            $this->logger->warning('agent_resume.launch_success_persist_failed', [
                'run_id' => $parentRunId,
                'session_id' => $parentRunId,
                'tool_call_id' => $toolCallId,
                'lifecycle_id' => $lifecycleId,
                'component' => 'agent.execution',
                'event_type' => 'agent_resume.launch_success_persist_failed',
                'exception_class' => $persistFailure::class,
            ]);
        }

        return new DeferredToolCompletionOutcome($lifecycleId);
    }

    /** Best-effort return to the prior terminal status when a continuation did not start; a failed revert is logged, never hidden. */
    private function revertRunningMark(string $parentRunId, string $toolCallId, DeferredSubagentChildProjectionDTO $child, AgentArtifactStatusEnum $priorStatus): void
    {
        try {
            $this->artifactRegistry->update(
                parentRunId: $parentRunId,
                artifactId: $child->artifactId,
                status: $priorStatus,
            );
        } catch (\Throwable $revertFailure) {
            $this->logger->warning('agent_resume.artifact_running_revert_failed', [
                'run_id' => $parentRunId,
                'tool_call_id' => $toolCallId,
                'child_run_id' => $child->childRunId,
                'artifact_id' => $child->artifactId,
                'prior_status' => $priorStatus->value,
                'component' => 'agent.execution',
                'event_type' => 'agent_resume.artifact_running_revert_failed',
                'exception_class' => $revertFailure::class,
            ]);
        }
    }

    /**
     * Same-child duplicates are refused from the registered tool batch order.
     * The earliest call naming a resolved child may resume; later calls naming
     * that child stay refused even after the winner finishes.
     *
     * One pass reads sibling invocations together and indexes the parent registry once.
     * Only identities are compared here, and no cooperative wait follows the
     * registry read, so one read is consistent for this decision. Eligibility
     * is re-read fresh in resolveAndValidateTarget() before reservation.
     */
    private function assertCanonicalSameChildBatchPermission(
        string $runId,
        int $turnNo,
        string $stepId,
        string $toolCallId,
        AgentArtifactEntryDTO $entry,
        string $agentId,
    ): void {
        if ('' === trim($stepId)) {
            throw new ToolCallException('agent_resume requires an active tool batch step.', retryable: false);
        }

        $schedule = $this->toolBatches->loadSchedule($runId, $turnNo, $stepId);
        if (null === $schedule) {
            throw new ToolCallException('agent_resume requires a registered tool batch.', retryable: false);
        }
        if (!\array_key_exists($toolCallId, $schedule->expectedOrder)) {
            throw new ToolCallException('agent_resume is not a member of the registered tool batch.', retryable: false);
        }

        // Every stored invocation is decoded with its integrity checks, but the
        // schedule stays authoritative for membership and order.
        $calls = $this->toolBatches->loadCalls($runId, $turnNo, $stepId);
        $registry = $this->artifactRegistry->indexByAgentId($runId);
        $winnerToolCallId = null;
        $winnerOrder = null;
        foreach ($schedule->expectedOrder as $candidateToolCallId => $orderIndex) {
            $call = $calls[$candidateToolCallId] ?? null;
            if (null === $call || AgentResumeToolHandler::NAME !== $call->toolName) {
                continue;
            }
            try {
                $arguments = $this->denormalizer->denormalize($call->args, AgentResumeArgumentsDTO::class);
                $errors = $this->validator->validate($arguments);
                if (\count($errors) > 0) {
                    throw new ValidationFailedException($arguments, $errors);
                }
            } catch (SerializerExceptionInterface|ValidationFailedException $error) {
                // Malformed sibling arguments cannot win; keep scanning the batch.
                $this->logger->debug('agent_resume.batch_sibling_args_unreadable', [
                    'run_id' => $runId,
                    'tool_call_id' => $candidateToolCallId,
                    'component' => 'agent.execution',
                    'event_type' => 'agent_resume.batch_sibling_args_unreadable',
                    'exception_class' => $error::class,
                ]);
                continue;
            }
            try {
                $candidate = $this->resolveTargetIdentity($runId, $arguments, $registry);
            } catch (ToolCallException $error) {
                // Unresolvable siblings stay out of the canonical winner set.
                $this->logger->debug('agent_resume.batch_sibling_identity_unresolved', [
                    'run_id' => $runId,
                    'tool_call_id' => $candidateToolCallId,
                    'component' => 'agent.execution',
                    'event_type' => 'agent_resume.batch_sibling_identity_unresolved',
                    'exception_class' => $error::class,
                ]);
                continue;
            }
            if ($candidate->artifactId !== $entry->artifactId) {
                continue;
            }
            if (null === $winnerOrder || $orderIndex < $winnerOrder || ($orderIndex === $winnerOrder && $candidateToolCallId < (string) $winnerToolCallId)) {
                $winnerOrder = $orderIndex;
                $winnerToolCallId = $candidateToolCallId;
            }
        }

        if (null === $winnerToolCallId) {
            throw new ToolCallException('agent_resume could not resolve a canonical batch winner for this child.', retryable: false);
        }
        if ($winnerToolCallId !== $toolCallId) {
            throw new ToolCallException(\sprintf('Duplicate agent_resume for child "%s" in this tool batch. Only the first call may continue it.', $agentId), retryable: false);
        }
    }

    private function childIntentFor(AgentArtifactEntryDTO $entry, AgentResumeArgumentsDTO $task, int $terminalSequence): DeferredSubagentBatchChildIntentDTO
    {
        $childRow = $this->childRepository->findByChildRunId($entry->agentRunId);
        $launchModel = $childRow?->launchModel;
        $launchReasoning = $childRow?->launchReasoning;
        if (null === $launchModel || '' === trim($launchModel) || null === $launchReasoning || '' === trim($launchReasoning)) {
            $projectionModel = $childRow?->childLifecycleProjection?->model;
            $projectionReasoning = $childRow?->childLifecycleProjection?->reasoning;
            $launchModel = (null !== $projectionModel && '' !== trim($projectionModel)) ? $projectionModel : 'unknown/model';
            $launchReasoning = (null !== $projectionReasoning && '' !== trim($projectionReasoning)) ? $projectionReasoning : 'medium';
        }

        return new DeferredSubagentBatchChildIntentDTO(
            batchIndex: 1,
            childRunId: $entry->agentRunId,
            artifactId: $entry->artifactId,
            agentName: $entry->agentName,
            task: trim($task->task),
            launchModel: $launchModel,
            launchReasoning: $launchReasoning,
            resumeAfterSequence: $terminalSequence,
        );
    }

    private function requirePreparedChild(DeferredSubagentBatchProjectionDTO $projection): DeferredSubagentChildProjectionDTO
    {
        if (1 !== \count($projection->children)) {
            throw new ToolCallException('Prepared agent_resume reservation must contain exactly one child.', retryable: false);
        }

        return $projection->children[0];
    }

    /** @param array<string, AgentArtifactEntryDTO>|null $registry one indexed read for a winner-selection pass; null reads the registry */
    private function resolveTargetIdentity(string $parentRunId, AgentResumeArgumentsDTO $task, ?array $registry = null): AgentArtifactEntryDTO
    {
        $entry = null === $registry
            ? $this->artifactRegistry->findByAgentId($parentRunId, $task->agent_id)
            : $registry[$task->agent_id] ?? null;

        return $entry ?? throw new ToolCallException(\sprintf('Unknown agent_id "%s" in the current parent session.', $task->agent_id), retryable: false);
    }

    private function resolveAndValidateTarget(string $parentRunId, AgentResumeArgumentsDTO $task): DeferredSubagentBatchChildIntentDTO
    {
        if ('' === trim($task->task)) {
            throw new ToolCallException('agent_resume task must be non-empty.', retryable: false);
        }

        $entry = $this->resolveTargetIdentity($parentRunId, $task);

        // A parent reattach starts a new parent lifetime, but the same parent keeps its own children: the launch
        // lifetime is not an eligibility rule for continuation. The continuation is bound to the current lifetime
        // when it starts, so cancellation and steering reach it while it runs.
        if (\in_array($entry->status, [AgentArtifactStatusEnum::Running, AgentArtifactStatusEnum::NeedsClarification], true)) {
            throw new ToolCallException(\sprintf('Child "%s" is already in flight (status=%s).', $task->agent_id, $entry->status->value), retryable: false);
        }

        if (!\in_array($entry->status, [
            AgentArtifactStatusEnum::Completed,
            AgentArtifactStatusEnum::Failed,
            AgentArtifactStatusEnum::Cancelled,
        ], true)) {
            throw new ToolCallException(\sprintf('Child "%s" is not resumable from status "%s".', $task->agent_id, $entry->status->value), retryable: false);
        }

        try {
            $state = $this->runLockManager->synchronized($entry->agentRunId, function () use ($entry, $parentRunId): RunOperationalStatusDTO {
                $status = $this->operationalStatusReader->findOperationalStatus($entry->agentRunId)
                    ?? $this->reattachTerminalStatus($parentRunId, $entry);
                if (null === $status) {
                    throw new \RuntimeException('Operational child status is unavailable; recovery required.');
                }
                // Resume is an explicit lifecycle boundary, not a status poll.
                // A failed post-append projection write can leave a terminal row
                // behind newer canonical work. Read only the actual archive tail,
                // under owner serialization, never the sequence allocation cursor.
                if ($status->status->isTerminal()) {
                    $latest = $this->eventStore->latestSequenceFor($entry->agentRunId);
                    if (null === $latest || $latest !== $status->lastEventSequence) {
                        throw new \RuntimeException('Operational child status is not current; recovery required.');
                    }
                }

                return $status;
            });
        } catch (\Throwable $e) {
            throw new ToolCallException(\sprintf('Child "%s" is unusable for resume.', $task->agent_id), retryable: false, previous: $e);
        }

        if (\in_array($state->status, [RunStatus::Cancelling], true)) {
            throw new ToolCallException(\sprintf('Child "%s" is mid-cancel and cannot be resumed yet.', $task->agent_id), retryable: false);
        }

        if (!$state->status->isTerminal()) {
            throw new ToolCallException(\sprintf('Child "%s" is not terminal (status=%s). Wait for completion before resuming.', $task->agent_id, $state->status->value), retryable: false);
        }

        $this->assertContextBudgetAllowsResume($entry, $task->agent_id);

        return $this->childIntentFor($entry, $task, $state->lastEventSequence);
    }

    /**
     * Controller startup intentionally clears the owner session's disposable operational rows, so after the
     * same parent reattaches, a child launched in an earlier lifetime has none left. Only then, and only for
     * this parent's own terminal child, the durable deferred child projection is the terminal evidence; the
     * caller still checks its committed cursor against the actual canonical tail. A present row, a current-lifetime
     * gap, unknown lifetime evidence, or any doubt keeps failing closed.
     */
    private function reattachTerminalStatus(string $parentRunId, AgentArtifactEntryDTO $entry): ?RunOperationalStatusDTO
    {
        // Positive evidence of an earlier lifetime only; unknown evidence (missing or corrupt lifetime
        // metadata, no current lifetime, no binding) fails closed exactly like a current-lifetime gap.
        if (null === $this->artifactRegistry->knownPriorLifetimeOf($parentRunId, $entry->artifactId)) {
            return null;
        }

        $child = $this->childRepository->findByChildRunId($entry->agentRunId);
        $projection = $child?->childLifecycleProjection;
        if (null === $child || null === $projection || $child->artifactId !== $entry->artifactId
            || $this->childRepository->findParentRunId($entry->agentRunId) !== $parentRunId
            || !$projection->childStatus->isTerminal() || $projection->childStatus->value !== $child->terminalStatus) {
            return null;
        }

        return new RunOperationalStatusDTO($projection->childStatus, $projection->lastCommittedSeq);
    }

    private function assertContextBudgetAllowsResume(AgentArtifactEntryDTO $entry, string $agentId): void
    {
        $child = $this->childRepository->findByChildRunId($entry->agentRunId);
        $projection = $child?->childLifecycleProjection;
        $latestInputTokens = null === $projection ? 0 : $projection->latestInputTokens;
        $contextWindow = null === $projection ? null : $projection->contextWindow;
        $threshold = null !== $contextWindow && $contextWindow > 0
            ? min((int) floor(0.75 * $contextWindow), self::ABSOLUTE_CONTEXT_TOKEN_CEILING)
            : self::ABSOLUTE_CONTEXT_TOKEN_CEILING;

        if ($latestInputTokens >= $threshold) {
            throw new ToolCallException(\sprintf('Refusing to resume child "%s": child context is near the limit (%d latest input tokens; threshold %d). Launch a fresh subagent instead.', $agentId, $latestInputTokens, $threshold), retryable: false);
        }
    }
}
