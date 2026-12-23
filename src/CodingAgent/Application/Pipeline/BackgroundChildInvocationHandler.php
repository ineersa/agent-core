<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Application\Message\DTO\BackgroundChildInvocationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\MarkChildBackgroundedDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final readonly class BackgroundChildInvocationHandler implements RunMessageHandler
{
    public function __construct(private DeferredSubagentBatchRepository $batches, private DeferredToolCompletionRepositoryInterface $deferred, private ToolCallResultHandler $results, private ClockInterface $clock, private RunLockManager $locks, private MessageBusInterface $commandBus, private LoggerInterface $logger)
    {
    }

    public function supports(object $message): bool
    {
        return $message instanceof BackgroundChildInvocationDTO;
    }

    public function handle(object $message, RunState $state): HandlerResult
    {
        if (!$message instanceof BackgroundChildInvocationDTO) {
            throw new \InvalidArgumentException('Unsupported child background message.');
        }

        return $this->detach($message, $state);
    }

    private function detach(BackgroundChildInvocationDTO $message, RunState $state): HandlerResult
    {
        if (false !== ($state->pendingToolCalls[$message->toolCallId] ?? null)) {
            // Repeated requests and calls whose wait already settled are no-ops.
            return new HandlerResult();
        }
        if (null === $this->batches->findBackgroundCandidate($state->runId, $message->lifecycleId, $message->toolCallId)) {
            // The picker is a snapshot: completion/interruption may have won.
            return new HandlerResult();
        }
        $batch = $this->batches->findByParentRunAndToolCall($state->runId, $message->toolCallId);
        if (null === $batch) {
            throw new \LogicException('Eligible child background batch is missing.');
        }
        if ($batch->parentTurnNo !== $state->turnNo) {
            // A request from an older owner turn cannot detach current work.
            return new HandlerResult();
        }
        $correlation = $this->deferred->findByDeferredId($batch->lifecycleId);
        if (null === $correlation) {
            throw new \LogicException('Eligible child background registration is missing.');
        }
        $child = $batch->child();
        $active = null === $child->childLifecycleProjection || !$child->childLifecycleProjection->childStatus->isTerminal();
        if (!$active) {
            // Natural completion won the race; let the existing lifecycle deliver it.
            return new HandlerResult(postCommitActions: [new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId)]);
        }
        $message = 'Child invocation moved to background. The same child keeps running under its original deadline. Its handoff will arrive automatically. Do not poll; end your turn if no independent work remains.';
        $agentId = $child->agentId;
        $ack = ToolCallResultFactory::fromDeferredCorrelationAndCompletion($correlation, [['type' => 'text', 'text' => \sprintf("%s\n%s%s", $message, $child->agentName, null === $agentId ? '' : ' agent_id: '.$agentId)]], ['backgrounded' => true], structuredContent: [
            ...null === $agentId ? [] : ['agent_id' => $agentId],
            'status' => 'backgrounded',
            'message' => $message,
        ]);
        $result = $this->results->handle($ack, $state);

        if (null !== $batch->deadlineAt) {
            // The commit completes the registration, and a redelivery after a crash of the tool worker does not announce
            // a completed one. An after-commit action cannot carry the delay.
            $this->locks->afterRelease($state->runId, function () use ($state, $batch): void {
                try {
                    $delayMs = max(0, ($batch->deadlineAt->getTimestamp() - $this->clock->now()->getTimestamp()) * 1000);
                    $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId), [new DelayStamp($delayMs)]);
                } catch (\Throwable $exception) {
                    // Thrown here, it would keep back the committed work that is sent after it. The next start schedules again.
                    $this->logger->warning('child_background.deadline_send_failed', ['run_id' => $state->runId, 'session_id' => $state->runId, 'component' => 'child_background', 'event_type' => 'child_background.deadline_send_failed', 'exception_class' => $exception::class, 'exception_message' => $exception->getMessage()]);
                }
            });
        }

        // Commit wait detachment and batch settlement in the same transaction;
        // only the lifecycle wakeup and successors wait for lock release.
        return new HandlerResult($result->nextState, $result->events, $result->effects, $result->postCommitEffects, [
            new DispatchLocalMetadataMessageDTO(new MarkChildBackgroundedDTO($batch->lifecycleId, $this->clock->now())),
            ...$result->postCommitActions,
            new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId),
        ]);
    }
}
