<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\History\HistorySelectionServiceInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\RefreshRunContext;
use Ineersa\AgentCore\Domain\Run\GeneratedContext;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Application\Message\DTO\RefreshCodeModeRuntimeContextDTO;
use Ineersa\CodingAgent\Application\Message\RepairDeferredChildObligationDTO;
use Ineersa\CodingAgent\Application\Message\RepairDeferredChildrenDTO;
use Ineersa\CodingAgent\Application\Message\RepairSession;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\SessionRepairRefusalReasonEnum;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Ineersa\CodingAgent\Runtime\Protocol\RunHistoryPositionChangedEventFactory;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapProducer;
use Ineersa\CodingAgent\Session\Repair\RepairResultNormalizer;
use Ineersa\CodingAgent\Session\Repair\SessionRepairServiceInterface;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeRuntimeContextBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SessionMaintenanceHandler
{
    public function __construct(
        private HistorySelectionServiceInterface $history,
        private SessionRepairServiceInterface $repair,
        private InMemoryRuntimeEventSink $sink,
        private StdoutRuntimeEventSink $stdoutSink,
        #[Autowire('%env(bool:HATFIELD_CONSUMER_STDOUT_EVENTS)%')]
        private bool $consumerStdoutEvents,
        private LoggerInterface $logger,
        private ActiveRunContextInterface $registry,
        private RunMessageProcessor $processor,
        private OwnerRunInitializationMiddleware $initialization,
        private PendingTransitionRecovery $recovery,
        private DeferredSubagentBatchRepository $deferredBatches,
        private SessionBootstrapProducer $bootstrap,
        private RunLockManager $locks,
        private ToolSetResolverInterface $toolSets,
        private CodeModeRuntimeContextBuilder $codeModeContext,
        private RunRelationshipReaderInterface $relationships,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function attach(AttachRun $command): void
    {
        $this->locks->synchronized($command->runId, function () use ($command): void {
            try {
                $state = $this->bootstrap->prepare($command->runId);
                if (RunStatus::WaitingHuman === $state->status || [] !== $state->pendingHumanInputRequests) {
                    $step = 'attach-cancel-'.$command->commandId;
                    $this->processor->process('attach', new ApplyCommand($command->runId, $state->turnNo, $step, 1, $step, 'cancel', ['reason' => 'Outstanding human questions cancelled on session attach.']));
                }
                // Do not retain the old context beside the refreshed owner state.
                unset($state);
                // Attaching is maintenance, not a turn: its context refresh runs no after-turn work, automatic
                // compaction included. A session over the compaction threshold is compacted before its next
                // model request instead.
                $this->processor->process('attach', new RefreshRunContext($command->runId, $command->messages), dispatchAfterTurnHooks: false);
                $descriptor = $this->bootstrap->seal();
                // A slow controller must never hold the owner transition lock while
                // receiving the token. The body remains in the private bounded spool.
                $this->locks->afterRelease($command->runId, fn () => $this->emit(new RuntimeEvent(type: RuntimeEventTypeEnum::BootstrapAvailable->value, runId: $command->runId, seq: 0, payload: $descriptor->toArray() + ['request_id' => $command->commandId])));
            } catch (\Throwable $exception) {
                // The attach reply is this failure. Redelivery would repeat the same
                // refusal, so the waiting client receives the original cause once.
                $this->logger->warning('session.attach.failed', ['run_id' => $command->runId, 'session_id' => $command->runId, 'component' => 'session.maintenance', 'event_type' => 'session.attach.failed', 'exception_class' => $exception::class, 'exception_message' => $exception->getMessage()]);
                $this->emit(new RuntimeEvent(type: RuntimeEventTypeEnum::ProtocolError->value, runId: $command->runId, seq: 0, payload: ['error' => $exception->getMessage(), 'exception_class' => $exception::class, 'command_id' => $command->commandId]));
            } finally {
                $this->bootstrap->release();
            }
        });
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function select(SelectHistoryEntry $command): RuntimeEvent
    {
        try {
            $event = $this->locks->synchronized($command->runId, function () use ($command): RuntimeEvent {
                $this->initialization->initializeForOwner($command->runId, $command);
                // The context the session runs with now is not part of the conversation a position holds: the
                // rebuild brings back the one of the selected turn, so it is taken before, and given back after.
                $context = GeneratedContext::current($this->registry->requireLoaded($command->runId)->messages);
                $result = $this->history->selectEntry($command->runId, $command->turnNo, $command->commandId, $command->role);
                if ([] !== $context) {
                    // A selection is maintenance too: its context refresh runs no after-turn work, exactly as
                    // the selection itself runs none.
                    $this->processor->process('select-history', new RefreshRunContext($command->runId, $context), dispatchAfterTurnHooks: false);
                }

                return RunHistoryPositionChangedEventFactory::create($command->runId, $result['positionEventSeq'], $result['rebuiltState']->turnNo, $result['selectedPromptTurnNo'], $result['editorPromptText']);
            });
        } catch (\Throwable $exception) {
            $this->logger->warning('history.selection.failed', ['run_id' => $command->runId, 'component' => 'session.maintenance', 'event_type' => 'history.selection.failed', 'exception_class' => $exception::class]);
            $event = new RuntimeEvent(type: RuntimeEventTypeEnum::ProtocolError->value, runId: $command->runId, seq: 0, payload: ['error' => 'History select failed.', 'exception_class' => $exception::class]);
        }
        $this->emit($event);

        return $event;
    }

    /**
     * Replaces the run's code_mode_runtime context when the functions it lists changed, through the same context
     * refresh attach and history selection use. The MCP functions of `direct` servers exist only once discovery
     * wrote the catalog, after the context was first built, so a final catalog write and each turn's end ask for it.
     *
     * Only between turns, so a request never sees its context change, and only when the text differs, so an
     * unchanged function set never breaks the cached prompt prefix. Agent children keep the block built at their
     * launch: their scripts still define every permitted function, only the listing can be missing.
     */
    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function refreshCodeModeRuntimeContext(RefreshCodeModeRuntimeContextDTO $command): void
    {
        $runId = $command->runId;
        $this->locks->synchronized($runId, function () use ($runId, $command): void {
            try {
                if ($this->relationships->isAgentChild($runId)) {
                    return;
                }
                $this->initialization->initializeForOwner($runId, $command);
                $state = $this->registry->requireLoaded($runId);
                // Between turns only: the end of the running turn asks again.
                if (!$state->status->isTerminal() || \in_array(false, $state->pendingToolCalls, true)) {
                    return;
                }
                $text = $this->codeModeContext->build($this->toolSets->resolve('registered', $state->turnNo, $runId)->allowListNames);
            } catch (\RuntimeException $exception) {
                // Intentional degradation: a run that is gone, or was never started, has no context to refresh.
                $this->logger->info('code_mode.runtime_context.refresh_skipped', ['run_id' => $runId, 'session_id' => $runId, 'component' => 'session.maintenance', 'event_type' => 'code_mode.runtime_context.refresh_skipped', 'exception_class' => $exception::class, 'exception_message' => $exception->getMessage()]);

                return;
            }

            $context = GeneratedContext::current($state->messages);
            $refreshed = [];
            $placed = '' === $text;
            foreach ($context as $message) {
                if (CodeModeRuntimeContextBuilder::SOURCE === ($message->metadata['source'] ?? null)) {
                    if (($message->content[0]['text'] ?? null) === $text) {
                        return;
                    }
                    continue;
                }
                // Where a new session's client puts it: before the scratch directory, after the rest.
                if (!$placed && 'scratch_directory' === ($message->metadata['source'] ?? null)) {
                    $refreshed[] = $this->codeModeRuntimeMessage($text);
                    $placed = true;
                }
                $refreshed[] = $message;
            }
            if (!$placed) {
                $refreshed[] = $this->codeModeRuntimeMessage($text);
            }
            if ($refreshed === $context) {
                return;
            }
            // Maintenance, not a turn: as attach's refresh, it runs no after-turn work.
            $this->processor->process('code-mode-runtime', new RefreshRunContext($runId, $refreshed), dispatchAfterTurnHooks: false);
        });
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function repair(RepairSession $command): RepairResult
    {
        try {
            // Reconcile a previous stage before integrity checks, without
            // admitting empty or corrupt history into the owner registry.
            $this->recovery->recover($command->runId);
            // An unclean shutdown can leave a torn last record that blocks every
            // read. Only explicit repair sets it aside, before any integrity check.
            $tailRepair = $this->repair->cutIncompleteTail($command->runId, $command->apply);
            $result = null !== $tailRepair && !$command->apply
                ? new RepairResult(false, false, $tailRepair, tailRepair: $tailRepair)
                : $this->repair->integrityRefusal($command->runId);
            if (null === $result) {
                $this->initialization->initializeForOwner($command->runId, $command);
                $plan = $this->prepareDeferredChildMaintenance($command);
                if ($plan instanceof RepairResult) {
                    $result = $plan;
                } else {
                    $actions = [];
                    if ($command->apply && [] !== $plan['obligations']) {
                        $actions[] = new RepairDeferredChildrenDTO($command->runId, $command->commandId, $plan['obligations']);
                    }
                    $result = $this->repair->repair($command->runId, $command->apply, $command->commandId, $actions);
                    if (null === $result->refusalReason) {
                        $result = $this->mergeDeferredChildPlan($result, $plan);
                    }
                }
            }
            if (null !== $tailRepair) {
                $result = new RepairResult($result->repairableStaleCancellationDetected, $result->staleCancellationRepaired, $result->message, $result->refusalReason, $result->activeOperationsRedriven, $tailRepair);
            }
        } catch (\Throwable $exception) {
            $this->emit(new RuntimeEvent(type: RuntimeEventTypeEnum::SessionRepairCompleted->value, runId: $command->runId, seq: 0, payload: ['commandId' => $command->commandId, 'commandType' => 'repair', 'status' => 'failed', 'exception_class' => $exception::class, 'error' => $exception->getMessage()]));
            throw $exception;
        }
        $this->emit(new RuntimeEvent(type: RuntimeEventTypeEnum::SessionRepairCompleted->value, runId: $command->runId, seq: 0, payload: RepairResultNormalizer::toArray($result) + ['commandId' => $command->commandId, 'commandType' => 'repair', 'status' => 'completed']));

        return $result;
    }

    /**
     * @return array{obligations: list<RepairDeferredChildObligationDTO>, message: ?string, activeOperationsRedriven: int}|RepairResult
     */
    private function prepareDeferredChildMaintenance(RepairSession $command): array|RepairResult
    {
        $obligations = [];
        $redriven = 0;
        $message = null;
        foreach ($this->deferredBatches->findSettledHeadersWithUnfinishedChildren($command->runId) as $batch) {
            // A settled parent can retain a stale child projection. Reconcile
            // canonical facts without another cancellation or parent delivery.
            if ($command->apply) {
                $obligations[] = new RepairDeferredChildObligationDTO(RepairDeferredChildObligationDTO::KIND_SETTLE, $batch->lifecycleId, $batch->parentTurnNo);
                ++$redriven;
            }
            $message = $command->apply ? 'Deferred child lifecycle reconciliation requested.' : 'Deferred child lifecycle projections would be reconciled.';
        }

        $parent = $this->registry->requireLoaded($command->runId);
        if (RunStatus::Running !== $parent->status) {
            return ['obligations' => $obligations, 'message' => $message, 'activeOperationsRedriven' => $redriven];
        }

        foreach (array_keys($parent->pendingToolCalls) as $toolCallId) {
            $batch = $this->deferredBatches->findByParentRunAndToolCall($command->runId, $toolCallId);
            if (null === $batch || $batch->parentTurnNo !== $parent->turnNo || DeferredSubagentBatchLaunchStatusEnum::Launched !== $batch->launchStatus || null !== $batch->terminalCompletionEnqueuedAt) {
                continue;
            }
            // Launch/startup already queued the deadline message. Leave expired
            // work to that timeout owner rather than restarting its execution.
            if (null !== $batch->deadlineAt && $batch->deadlineAt <= Clock::get()->now()) {
                continue;
            }
            // Cancellation and timeout retain their existing lifecycle owner.
            // Never retry a child whose batch is already being interrupted.
            if (null !== $batch->interruptionKind) {
                $obligations[] = new RepairDeferredChildObligationDTO(RepairDeferredChildObligationDTO::KIND_INTERRUPT, $batch->lifecycleId, $batch->parentTurnNo);
                if ($command->apply) {
                    ++$redriven;
                    $message = 'Deferred child interruption redispatch requested.';
                }
                continue;
            }

            $allTerminal = true;
            $unfinished = [];
            foreach ($batch->children as $child) {
                if (DeferredSubagentChildLaunchStatusEnum::Launched !== $child->launchStatus) {
                    $allTerminal = false;
                    continue;
                }
                $refusal = $this->repair->integrityRefusal($child->childRunId);
                if (null !== $refusal) {
                    return $refusal;
                }
                // Admit the existing child through the audited cold-owner entry.
                // Preview every child before capturing cancellation for this batch.
                $childCommand = new RepairSession($child->childRunId, $command->apply, $command->commandId);
                $this->initialization->initializeForOwner($child->childRunId, $childCommand);
                $state = $this->registry->requireLoaded($child->childRunId);
                if ($state->isStreaming) {
                    return new RepairResult(
                        repairableStaleCancellationDetected: false,
                        staleCancellationRepaired: false,
                        message: 'Session repair refused: active streaming detected.',
                        refusalReason: SessionRepairRefusalReasonEnum::ActiveStreaming,
                    );
                }
                if ($state->status->isTerminal()) {
                    continue;
                }
                $allTerminal = false;
                if (RunStatus::WaitingHuman === $state->status) {
                    continue;
                }
                // Parent maintenance cancels unfinished children rather than
                // repeating their external operations to obtain another outcome.
                $unfinished[] = $child->childRunId;
            }
            if ([] !== $unfinished) {
                $message = $command->apply ? 'Deferred children cancelled by session repair.' : 'Deferred children would be cancelled by session repair.';
                foreach ($unfinished as $childRunId) {
                    $obligations[] = new RepairDeferredChildObligationDTO(RepairDeferredChildObligationDTO::KIND_CANCEL, $batch->lifecycleId, $batch->parentTurnNo, $childRunId);
                }
            }
            if ($command->apply) {
                // Reconcile terminal children whose final observation was lost
                // at shutdown or during repair, then settle the existing parent
                // tool call. Completed siblings retain their natural outcomes.
                $obligations[] = new RepairDeferredChildObligationDTO(RepairDeferredChildObligationDTO::KIND_SETTLE, $batch->lifecycleId, $batch->parentTurnNo);
                if ($allTerminal) {
                    ++$redriven;
                    $message = 'Deferred child result delivery requested.';
                }
            }
        }

        return ['obligations' => $obligations, 'message' => $message, 'activeOperationsRedriven' => $redriven];
    }

    /**
     * @param array{obligations: list<RepairDeferredChildObligationDTO>, message: ?string, activeOperationsRedriven: int} $plan
     */
    private function mergeDeferredChildPlan(RepairResult $result, array $plan): RepairResult
    {
        if (null === $plan['message'] && 0 === $plan['activeOperationsRedriven']) {
            return $result;
        }
        // Required local obligations ran from the verified journal. Transport
        // sends may still await lock release; do not report queue acceptance here.
        $message = $plan['message'] ?? $result->message;
        $redriven = $result->activeOperationsRedriven + $plan['activeOperationsRedriven'];

        return new RepairResult($result->repairableStaleCancellationDetected, $result->staleCancellationRepaired, $message, $result->refusalReason, $redriven);
    }

    private function codeModeRuntimeMessage(string $text): AgentMessage
    {
        return new AgentMessage('user-context', [['type' => 'text', 'text' => $text]], metadata: ['source' => CodeModeRuntimeContextBuilder::SOURCE]);
    }

    private function emit(RuntimeEvent $event): void
    {
        if ($this->consumerStdoutEvents) {
            $this->stdoutSink->emit($event);
        } else {
            $this->sink->emit($event);
        }
    }
}
