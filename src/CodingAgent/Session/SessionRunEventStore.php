<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactEntryDTO;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\Contract\RunSequenceAllocatorInterface;
use Ineersa\CodingAgent\Session\History\RunPresentationProjectorFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * File-backed EventStoreInterface implementation.
 *
 * Stores RunEvent entries as append-only JSONL. The events of a session are at
 * .hatfield/sessions/<runId>/events.jsonl, those of a child run at
 * .hatfield/sessions/<parentRunId>/artifacts/agents/<artifactId>/events.jsonl.
 * A child run never gets a session directory of its own.
 *
 * Sequence allocation uses a per-run {@see FileRunSequenceAllocator::COUNTER_BASENAME} file.
 * events.jsonl is never scanned during normal prepared transition append (only bootstrap when cursor is missing).
 *
 * Append/sequence/bootstrap mechanics and the decode/denormalize/schema/sort
 * primitives are delegated to {@see JsonlRunEventLog} and
 * {@see JsonlRunEventReader}; this class finds the log of a run.
 *
 * Canonical reads stream physical JSONL lines. allFor() still returns the complete
 * decoded event list required by the current API, but it no longer duplicates the
 * whole file text via file_get_contents()+explode(). There is no process-local
 * decoded snapshot cache: compaction and other writers can mutate the file outside
 * this process, and retaining every decoded body after resume kept obsolete
 * pre-compaction payloads hot for the TUI lifetime.
 */
final class SessionRunEventStore implements PreparedTransitionEventStoreInterface, RunHistorySourceProviderInterface
{
    private readonly JsonlRunEventLog $eventLog;

    /** @var array<string, true> canonical session IDs confirmed in the session table */
    private array $sessionRuns = [];

    public function __construct(
        private readonly HatfieldSessionStore $hatfieldSessionStore,
        private readonly AgentChildRunDirectory $children,
        private readonly SessionAgentArtifactPathResolver $artifactPaths,
        EventPayloadNormalizer $eventPayloadNormalizer,
        LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        RunSequenceAllocatorInterface $sequenceAllocator,
        RunPresentationProjectorFactory $presentations,
        private readonly RunLockManager $readLocks,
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

        $runId = $events[0]->runId;

        // The first event of a child run creates its directory. A session directory exists before its first event.
        return $this->eventLog->appendMany($this->eventsPath($runId), $events, expectedPredecessor: $predecessorSeq, dirMode: null === $this->child($runId) ? null : SessionAgentArtifactPathResolver::DIR_PERMISSIONS);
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

    /**
     * Reads the durable events after a cursor, without decoding the ones before it.
     *
     * It waits for a writer without blocking the cooperative worker. A scan that ended before it reached the cursor or
     * the start of the log throws: the caller would move its cursor past events it never saw.
     *
     * @return list<RunEvent> Events with seq > $cursor, sorted ascending. Sequence holes are preserved.
     */
    public function readAfterSeq(string $runId, int $cursor): array
    {
        return $this->readLocks->synchronized($runId, function () use ($runId, $cursor): array {
            // A failed startup reconciliation must not consume the only cursor
            // wakeup against an old cut. Let Messenger retry the existing message.
            (new JsonlAppendJournal())->assertReady($this->eventsPath($runId));
            $events = [];
            $tail = $this->reader($runId)->reverse('readAfterSeq');
            foreach ($tail as $event) {
                if ($event->seq <= $cursor) {
                    return array_reverse($events);
                }

                $events[] = $event;
            }
            // Only a run that has not started has no log yet. It has no cursor either.
            if (!$tail->getReturn() && (0 !== $cursor || [] !== $events || is_file($this->eventsPath($runId)))) {
                throw new \RuntimeException(\sprintf('The event log of run "%s" could not be read back to event %d.', $runId, $cursor));
            }

            return array_reverse($events);
        });
    }

    private function reader(string $runId): JsonlRunEventReader
    {
        $child = $this->child($runId);

        return new JsonlRunEventReader($this->eventLog, $this->logger, $this->eventsPath($runId), $runId, [
            'run_id' => $runId,
            'component' => 'session.event_store',
            ...null === $child ? [] : ['parent_run_id' => $child->parentRunId, 'artifact_id' => $child->artifactId],
        ]);
    }

    private function eventsPath(string $runId): string
    {
        $child = $this->child($runId);

        return null === $child
            ? $this->hatfieldSessionStore->resolveSessionEventsPath($runId)
            : $this->artifactPaths->eventsPath($child->parentRunId, $child->artifactId);
    }

    private function child(string $runId): ?AgentArtifactEntryDTO
    {
        if (isset($this->sessionRuns[$runId])) {
            return null;
        }

        // Child run IDs are UUIDs, so an existing session row is never a child.
        // Only the canonical numeric spelling names that row ("01" may be a
        // child ID). Unknown runs are not remembered: another process may
        // reserve them as children later.
        if ((string) (int) $runId === $runId && $this->hatfieldSessionStore->exists($runId)) {
            $this->sessionRuns[$runId] = true;

            return null;
        }

        return $this->children->locate($runId);
    }
}
