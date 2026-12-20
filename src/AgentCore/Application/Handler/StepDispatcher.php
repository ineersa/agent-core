<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Handler;

use Ineersa\AgentCore\Contract\CanonicalStartRecordBoundEffectInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteCompactionStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Message\ExecuteShellToolCall;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class StepDispatcher
{
    public function __construct(
        private MessageBusInterface $commandBus,
        private MessageBusInterface $executionBus,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events,
    ) {
    }

    /** @param list<object> $actions */
    public function dispatchCoordinationActions(array $actions, ?VerifiedTransitionDTO $verified): void
    {
        foreach ($actions as $action) {
            // Unrouted local coordinators complete before canonical publication.
            // Messenger keeps these synchronous handler arguments out of transport serialization.
            $this->commandBus->dispatch($action, [new HandlerArgumentsStamp([$verified])]);
        }
    }

    /** @param list<object> $effects */
    public function dispatchEffects(array $effects): void
    {
        // Check every effect before sending any, so a refusal never leaves a partial send.
        foreach ($effects as $effect) {
            $message = $effect instanceof Envelope ? $effect->getMessage() : $effect;
            if ($message instanceof CanonicalStartRecordBoundEffectInterface && !$message->isBoundToCanonicalStartRecord()) {
                $reason = 'Refusing to send an effect that is not bound to its canonical start record.';
                $this->logger->warning('runtime.effects_refused', [
                    'run_id' => $message->runId(),
                    'session_id' => $message->runId(),
                    'component' => 'step_dispatcher',
                    'event_type' => 'runtime.effects_refused',
                    'message_type' => $message::class,
                    'error_message' => $reason,
                ]);
                $this->notifyFailures([], [$message->runId() => \count($effects)]);
                throw new \RuntimeException($reason);
            }
        }
        /** @var array<array-key, int> $accepted */
        $accepted = [];
        /** @var array<array-key, int> $failed */
        $failed = [];
        foreach ($effects as $effect) {
            $message = $effect instanceof Envelope ? $effect->getMessage() : $effect;
            if (!$message instanceof AbstractAgentBusMessage) {
                throw new \RuntimeException('Unsupported owner transition message.');
            }
            $bus = $message instanceof ExecuteLlmStep || $message instanceof ExecuteLlmStepReference || $message instanceof ExecuteToolCall || $message instanceof ExecuteShellToolCall || $message instanceof ExecuteCompactionStep
                ? $this->executionBus : $this->commandBus;
            try {
                $bus->dispatch($effect);
                $accepted[$message->runId()] = ($accepted[$message->runId()] ?? 0) + 1;
            } catch (\Throwable $exception) {
                $failed[$message->runId()] = ($failed[$message->runId()] ?? 0) + 1;
                $this->logger->warning('runtime.effect_send_failed', [
                    'run_id' => $message->runId(),
                    'session_id' => $message->runId(),
                    'component' => 'step_dispatcher',
                    'event_type' => 'runtime.effect_send_failed',
                    'message_type' => $message::class,
                    'exception_class' => $exception::class,
                ]);
            }
        }
        $this->notifyFailures($accepted, $failed);
    }

    /**
     * @param array<array-key, int> $accepted
     * @param array<array-key, int> $failed
     */
    private function notifyFailures(array $accepted, array $failed): void
    {
        foreach ($failed as $runId => $count) {
            $runId = (string) $runId;
            try {
                $this->events->dispatch(new EffectDispatchFailedEvent($runId, $accepted[$runId] ?? 0, $count));
            } catch (\Throwable $exception) {
                $this->logger->warning('runtime.effect_send_failure_notification_failed', [
                    'run_id' => $runId,
                    'session_id' => $runId,
                    'component' => 'step_dispatcher',
                    'event_type' => 'runtime.effect_send_failure_notification_failed',
                    'exception_class' => $exception::class,
                ]);
            }
        }
    }
}
