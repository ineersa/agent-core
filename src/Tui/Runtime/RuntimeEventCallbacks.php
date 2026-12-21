<?php

declare(strict_types=1);

namespace Ineersa\Tui\Runtime;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Psr\Log\LoggerInterface;

/**
 * Shared nullable-callback dispatch for runtime events, used by both
 * RuntimeEventPoller (parent run) and SubagentLiveChildViewPoller
 * (child live view).
 *
 * Dispatch canonical human_input.requested events to their callback.
 * Each callback is invoked inside its own try/catch so one bad callback
 * never drops later events in the same batch. Log identity (message,
 * component, event_type) is poller-specific so the structured logs keep
 * their exact fields per poller.
 */
final readonly class RuntimeEventCallbacks
{
    /** @var \Closure(RuntimeEvent): void|null */
    private readonly ?\Closure $onHumanInputRequested;

    /**
     * @param ?callable(RuntimeEvent): void $onHumanInputRequested
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $logMessage,
        private readonly string $component,
        private readonly string $eventType,
        ?callable $onHumanInputRequested = null,
    ) {
        $this->onHumanInputRequested = null !== $onHumanInputRequested ? \Closure::fromCallable($onHumanInputRequested) : null;
    }

    /**
     * Dispatch canonical human input to the registered callback.
     */
    public function dispatch(RuntimeEvent $event, string $runId): void
    {
        if (null === $this->onHumanInputRequested || RuntimeEventTypeEnum::HumanInputRequested->value !== $event->type) {
            return;
        }

        try {
            ($this->onHumanInputRequested)($event);
        } catch (\Throwable $e) {
            $this->logger->warning($this->logMessage, [
                'component' => $this->component,
                'event_type' => $this->eventType,
                'run_id' => $runId,
                'callback' => 'onHumanInputRequested',
                'runtime_event_type' => $event->type,
                'seq' => $event->seq,
                'exception_class' => $e::class,
                'exception_message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Drain {@see AgentSessionClient::events()} into a list, normalizing the
     * Traversable case shared by both pollers.
     *
     * @return list<RuntimeEvent>
     */
    public static function eventList(AgentSessionClient $client, string $runId, int $afterSeq = 0): array
    {
        $events = $client->events($runId, $afterSeq);
        if ($events instanceof \Traversable) {
            return iterator_to_array($events, false);
        }

        return $events;
    }
}
