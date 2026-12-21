<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Stream;

use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Bridges application-level LLM retries to a transient runtime event.
 *
 * Emits seq=0 events so the TUI can show retry progress without durable
 * transcript history.
 */
final class LlmRequestRetryDispatchObserver implements LlmRequestRetryObserverInterface
{
    /**
     * @param bool $consumerStdoutEvents whether this process is a consumer worker whose stdout is the controller pipe
     */
    public function __construct(
        private readonly RuntimeEventSinkInterface $stdoutSink,
        #[Autowire('%env(bool:HATFIELD_CONSUMER_STDOUT_EVENTS)%')]
        private readonly bool $consumerStdoutEvents,
    ) {
    }

    public function onRequestRetry(string $runId, ?string $stepId, array $retry): void
    {
        $payload = [
            'attempt' => $retry['attempt'],
            'max_attempts' => $retry['max_attempts'],
            'delay_ms' => $retry['delay_ms'],
            'reason' => $retry['reason'],
            'error_category' => $retry['error_category'],
            'error_type' => $retry['error_type'],
        ];
        if (null !== $stepId) {
            $payload['step_id'] = $stepId;
        }

        $event = new RuntimeEvent(
            type: RuntimeEventTypeEnum::LlmRequestRetrying->value,
            runId: $runId,
            seq: 0,
            payload: $payload,
        );

        if ($this->consumerStdoutEvents) {
            $this->stdoutSink->emit($event);
        }
    }
}
