<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;

/**
 * Test-only sink that records the runtime events a producer emits.
 *
 * Producers write transient events to the consumer stdout pipe; a test
 * constructs the producer with this sink and the consumer gate on instead.
 */
final class RecordingRuntimeEventSink implements RuntimeEventSinkInterface
{
    /** @var list<RuntimeEvent> */
    private array $events = [];

    public function emit(RuntimeEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * Remove and return the recorded events of one run, in emission order;
     * an empty run ID takes every recorded event.
     *
     * @return list<RuntimeEvent>
     */
    public function drain(string $runId): array
    {
        $taken = [];
        $kept = [];
        foreach ($this->events as $event) {
            if ('' === $runId || $event->runId === $runId) {
                $taken[] = $event;
            } else {
                $kept[] = $event;
            }
        }
        $this->events = $kept;

        return $taken;
    }
}
