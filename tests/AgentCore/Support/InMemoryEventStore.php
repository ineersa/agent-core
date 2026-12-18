<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Support;

use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;

/** Non-journaled unit fixture. Durable recovery proofs use configured persistent stores. */
final class InMemoryEventStore implements PreparedTransitionEventStoreInterface
{
    public int $allForCalls = 0;

    public int $firstForCalls = 0;

    public int $rangeForCalls = 0;

    /** @var array<string, list<RunEvent>> */
    private array $eventsByRun = [];

    /** @var array<string, int> */
    private array $highWaterByRun = [];

    /** @var array<string, VerifiedTransitionDTO> */
    private array $pending = [];

    /**
     * Test-only: insert a persisted row with explicit seq (gaps/historical logs).
     */
    public function seed(RunEvent $event): void
    {
        $this->eventsByRun[$event->runId] ??= [];
        $this->eventsByRun[$event->runId][] = $event;
        $this->highWaterByRun[$event->runId] = max($this->highWaterByRun[$event->runId] ?? 0, $event->seq);
    }

    public function appendTransition(array $events, array $work): array
    {
        $runId = $work['run_id'];
        $this->assertTransitionReady($runId);
        $persisted = [];
        foreach ($events as $event) {
            $persisted[] = $this->persist($event);
        }
        $work = CanonicalStartRecordTestBinder::bind($work, $persisted);
        $this->pending[$runId] = new VerifiedTransitionDTO(
            hash('sha256', serialize([$work, $persisted])),
            $work,
            array_map(static fn (RunEvent $event): int => $event->seq, $persisted),
        );

        return $persisted;
    }

    public function assertTransitionReady(string $runId): void
    {
    }

    public function verifiedPendingTransition(string $runId): ?VerifiedTransitionDTO
    {
        return $this->pending[$runId] ?? null;
    }

    public function verifiedPendingBatch(string $runId, VerifiedTransitionDTO $verified): array
    {
        $pending = $this->verifiedPendingTransition($runId);
        if (null === $pending || $pending->identity !== $verified->identity) {
            throw new \RuntimeException('Fixture transition identity mismatch.');
        }

        $wanted = array_fill_keys($pending->eventSequences, true);
        $out = [];
        foreach ($this->eventsByRun[$runId] ?? [] as $event) {
            if (isset($wanted[$event->seq])) {
                $out[] = $event;
            }
        }

        return $out;
    }

    public function finalizeVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        if (($this->pending[$runId]->identity ?? null) !== $verified->identity) {
            throw new \RuntimeException('Fixture transition identity mismatch.');
        }
        unset($this->pending[$runId]);
    }

    public function assertVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        if (($this->pending[$runId]->identity ?? null) !== $verified->identity) {
            throw new \RuntimeException('Fixture transition identity changed.');
        }
    }

    public function latestSequenceFor(string $runId): ?int
    {
        return $this->highWaterByRun[$runId] ?? null;
    }

    public function firstFor(string $runId): ?RunEvent
    {
        ++$this->firstForCalls;
        $events = $this->eventsByRun[$runId] ?? [];
        usort($events, static fn (RunEvent $l, RunEvent $r): int => $l->seq <=> $r->seq);

        return $events[0] ?? null;
    }

    public function rangeFor(string $runId, int $startSeq, int $endSeq): iterable
    {
        ++$this->rangeForCalls;
        $events = $this->eventsByRun[$runId] ?? [];
        usort($events, static fn (RunEvent $l, RunEvent $r): int => $l->seq <=> $r->seq);

        foreach ($events as $event) {
            if ($event->seq >= $startSeq && $event->seq <= $endSeq) {
                yield $event;
            }
        }
    }

    public function reverseFor(string $runId): iterable
    {
        $events = $this->allFor($runId);
        for ($index = \count($events) - 1; $index >= 0; --$index) {
            yield $events[$index];
        }
    }

    public function allFor(string $runId): array
    {
        ++$this->allForCalls;
        $events = $this->eventsByRun[$runId] ?? [];
        usort($events, static fn (RunEvent $l, RunEvent $r): int => $l->seq <=> $r->seq);

        return $events;
    }

    private function persist(RunEvent $event): RunEvent
    {
        $next = ($this->highWaterByRun[$event->runId] ?? 0) + 1;
        $this->highWaterByRun[$event->runId] = $next;
        $persisted = new RunEvent(
            runId: $event->runId,
            seq: $next,
            turnNo: $event->turnNo,
            type: $event->type,
            payload: $event->payload,
            createdAt: $event->createdAt,
        );
        $this->eventsByRun[$event->runId] ??= [];
        $this->eventsByRun[$event->runId][] = $persisted;

        return $persisted;
    }
}
