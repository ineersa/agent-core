<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Ineersa\AgentCore\Application\Handler\EffectDispatchFailedEvent;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;

/** Shows work that was not sent, or whose input could not be read, through the existing transient notification flow. */
final readonly class EffectDispatchFailureSubscriber
{
    public function __construct(
        private InMemoryRuntimeEventSink $sink,
        private StdoutRuntimeEventSink $stdoutSink,
        private LoggerInterface $logger,
        #[Autowire('%env(bool:HATFIELD_CONSUMER_STDOUT_EVENTS)%')]
        private bool $consumerStdoutEvents,
    ) {
    }

    #[AsEventListener]
    public function onFailure(EffectDispatchFailedEvent $failure): void
    {
        $this->notify($failure->runId, 'dispatch_failed', \sprintf('Dispatch failed: Messenger accepted %d request(s); %d send(s) failed. Some work may still run. Use /repair explicitly to retry; external effects may repeat.', $failure->accepted, $failure->failed), ['accepted_dispatches' => $failure->accepted, 'failed_dispatches' => $failure->failed]);
    }

    /**
     * Only a referenced LLM step ends without a result when its history cannot
     * be read. Retries stay silent; once they run out the owner state is left
     * alone, so the interrupted step remains eligible for /repair.
     */
    #[AsEventListener]
    public function onWorkerFailure(WorkerMessageFailedEvent $failure): void
    {
        $reference = $failure->getEnvelope()->getMessage();
        if ($failure->willRetry() || !$reference instanceof ExecuteLlmStepReference) {
            return;
        }
        $exception = $failure->getThrowable();
        if ($exception instanceof HandlerFailedException) {
            $exception = $exception->getPrevious() ?? $exception;
        }
        $this->logger->error('llm_input.reference_retries_exhausted', [
            'run_id' => $reference->runId(),
            'session_id' => $reference->runId(),
            'turn_no' => $reference->turnNo(),
            'step_id' => $reference->stepId(),
            'component' => 'llm_input_reference',
            'event_type' => 'llm_input.reference_retries_exhausted',
            'exception_class' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);
        $this->notify($reference->runId(), 'llm_input_unavailable', \sprintf('The model request was not sent: %s Retries are exhausted and the step is still open. Use /repair to request it again.', $exception->getMessage()), ['turn_no' => $reference->turnNo(), 'step_id' => $reference->stepId()]);
    }

    /** @param array<string, mixed> $metadata */
    private function notify(string $runId, string $kind, string $text, array $metadata): void
    {
        $event = new RuntimeEvent(RuntimeEventTypeEnum::ModelNotification->value, $runId, 0, [
            'id' => Uuid::v7()->toRfc4122(),
            'source' => 'runtime',
            'kind' => $kind,
            'severity' => 'error',
            'delivery' => 'transcript',
            'text' => $text,
            'metadata' => $metadata,
        ]);
        if ($this->consumerStdoutEvents) {
            $this->stdoutSink->emit($event);
        } else {
            $this->sink->emit($event);
        }
    }
}
