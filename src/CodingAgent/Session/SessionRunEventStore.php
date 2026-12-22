<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Session\Contract\RunSequenceAllocatorInterface;
use Ineersa\CodingAgent\Session\History\RunPresentationProjectorFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * File-backed EventStoreInterface implementation.
 *
 * Stores RunEvent entries as append-only JSONL at
 * .hatfield/sessions/<runId>/events.jsonl.
 *
 * Sequence allocation uses a per-run {@see FileRunSequenceAllocator::COUNTER_BASENAME} file.
 * events.jsonl is never scanned during normal prepared transition append (only bootstrap when cursor is missing).
 *
 * Append/sequence/bootstrap mechanics and the decode/denormalize/schema/sort
 * primitives are delegated to {@see JsonlRunEventLog} and
 * {@see JsonlRunEventReader}; this class owns the session path resolution.
 *
 * Canonical reads stream physical JSONL lines. allFor() still returns the complete
 * decoded event list required by the current API, but it no longer duplicates the
 * whole file text via file_get_contents()+explode(). There is no process-local
 * decoded snapshot cache: compaction and other writers can mutate the file outside
 * this process, and retaining every decoded body after resume kept obsolete
 * pre-compaction payloads hot for the TUI lifetime.
 */
final class SessionRunEventStore implements PreparedTransitionEventStoreInterface
{
    private readonly JsonlRunEventLog $eventLog;

    public function __construct(
        private readonly HatfieldSessionStore $hatfieldSessionStore,
        EventPayloadNormalizer $eventPayloadNormalizer,
        LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        RunSequenceAllocatorInterface $sequenceAllocator,
        RunPresentationProjectorFactory $presentations,
        EventLogMaxSeqBootstrapReader $bootstrapReader = new EventLogMaxSeqBootstrapReader(),
    ) {
        $this->eventLog = new JsonlRunEventLog($eventPayloadNormalizer, $lockFactory, $sequenceAllocator, $bootstrapReader, $logger, $presentations);
    }

    public function appendTransition(array $events, int $predecessorSeq): array
    {
        if ([] === $events) {
            throw new \InvalidArgumentException('Cannot stage an empty transition.');
        }
        foreach ($events as $event) {
            if ($event->runId !== $events[0]->runId) {
                throw new \InvalidArgumentException('Transition events have inconsistent run identity.');
            }
        }

        return $this->eventLog->appendMany($this->eventsPath($events[0]->runId), $events, expectedPredecessor: $predecessorSeq);
    }

    public function verifiedPendingTransition(string $runId): ?VerifiedTransitionDTO
    {
        return $this->eventLog->verifiedPendingTransition($this->eventsPath($runId), $runId);
    }

    public function verifiedPendingBatch(string $runId, VerifiedTransitionDTO $verified): array
    {
        return $this->eventLog->verifiedPendingBatch($this->eventsPath($runId), $runId, $verified);
    }

    public function finalizeVerifiedTransition(string $runId, VerifiedTransitionDTO $verified, bool $committed): void
    {
        $this->eventLog->finalizeVerifiedTransition($this->eventsPath($runId), $runId, $verified, $committed);
    }

    public function assertVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        $this->eventLog->assertVerifiedTransition($this->eventsPath($runId), $runId, $verified);
    }

    public function assertTransitionReady(string $runId): void
    {
        $this->eventLog->assertTransitionReady($this->eventsPath($runId), $runId);
    }

    public function latestSequenceFor(string $runId): ?int
    {
        return $this->reader($runId)->latestSequence();
    }

    public function historySource(string $runId): RunHistorySourceDTO
    {
        return new RunHistorySourceDTO($this->eventLog, $this->eventsPath($runId));
    }

    public function hasForwardTail(string $runId, int $positionTurnNo): bool
    {
        return $this->eventLog->hasForwardTail($this->eventsPath($runId), $runId, $positionTurnNo);
    }

    public function firstFor(string $runId): ?RunEvent
    {
        return $this->reader($runId)->first();
    }

    /**
     * @return \Generator<int, RunEvent>
     */
    public function rangeFor(string $runId, int $startSeq, int $endSeq): iterable
    {
        yield from $this->reader($runId)->range($startSeq, $endSeq);
    }

    /**
     * @return \Generator<int, RunEvent>
     */
    public function reverseFor(string $runId): iterable
    {
        yield from $this->reader($runId)->reverse();
    }

    /**
     * @return list<RunEvent>
     */
    public function allFor(string $runId): array
    {
        return $this->reader($runId)->all();
    }

    private function reader(string $runId): JsonlRunEventReader
    {
        return new JsonlRunEventReader(
            $this->eventLog,
            $this->logger,
            $this->eventsPath($runId),
            $runId,
            runLabel: 'run',
            eventPrefix: 'session.event_store',
            incompatibleSchemaEvent: 'session.incompatible_schema_skipped',
            logContext: ['run_id' => $runId, 'component' => 'session.event_store'],
        );
    }

    private function eventsPath(string $runId): string
    {
        return $this->hatfieldSessionStore->resolveSessionEventsPath($runId);
    }
}
