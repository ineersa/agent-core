<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Amp\DeferredFuture;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use PHPUnit\Framework\Assert;
use Revolt\EventLoop;

/**
 * What a test observes of an ACP session that runs on the event loop: the events it logs and the reports the
 * loop delivers late. Every wait yields to the loop, so the observation itself is what is awaited; the deadline
 * only bounds a hang.
 */
final class AcpSessionObservation
{
    public function __construct(
        private readonly TestLogger $logger,
    ) {
    }

    /**
     * A future that failed with nobody awaiting it reports that on the next tick of the loop, once it is
     * collected. Running that tick here attributes such a report to the test that left it, not to a later one.
     */
    public function settleReports(): void
    {
        gc_collect_cycles();

        $tick = new DeferredFuture();
        EventLoop::queue(static fn () => $tick->complete(null));
        $tick->getFuture()->await();
    }

    public function assertLogged(string $eventType): void
    {
        Assert::assertTrue($this->isLogged($eventType), \sprintf('The "%s" event was not logged.', $eventType));
    }

    /**
     * A fiber a turn cancelled reports through steps the loop runs one after another, so the record itself is
     * awaited.
     */
    public function awaitLogged(string $eventType): void
    {
        $this->awaitState(
            fn () => $this->isLogged($eventType),
            \sprintf('The "%s" event was not logged.', $eventType),
        );
    }

    /**
     * Yields to the loop until the state is observed. What is awaited comes through steps the loop runs one after
     * another, the report of a fibre or a callback the session deferred, so the state itself is awaited; the
     * deadline only bounds a hang.
     */
    public function awaitState(callable $observed, string $failure): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            if ($observed()) {
                return;
            }
            \Amp\delay(0.01);
        } while (hrtime(true) < $deadline);

        Assert::fail($failure);
    }

    private function isLogged(string $eventType): bool
    {
        foreach ($this->logger->records as $record) {
            if ($eventType === ($record['context']['event_type'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
