<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Session\Contract\RunSequenceAllocatorInterface;
use Ineersa\CodingAgent\Session\EventLogMaxSeqBootstrapReader;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\History\RunPresentationProjectorFactory;
use Ineersa\CodingAgent\Session\JsonlAppendJournal;
use Ineersa\CodingAgent\Session\JsonlRunEventLog;
use Ineersa\CodingAgent\Session\JsonlRunEventReader;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Parent-scoped EventStoreInterface implementation for child agent runs.
 *
 * Writes and reads RunEvent entries at the parent-scoped artifact path:
 *
 *   .hatfield/sessions/<parentRunId>/artifacts/agents/<artifactId>/events.jsonl
 *
 * Sequence allocation uses {@see FileRunSequenceAllocator::COUNTER_BASENAME} next to that log.
 * Uses Symfony Lock via the injected {@see LockFactory} (typically flock-backed) keyed by the child agentRunId to
 * protect concurrent appends.  Reuses EventPayloadNormalizer for
 * canonical event serialization.
 *
 * Does NOT create top-level .hatfield/sessions/<agentRunId>/
 * directories — child events are entirely parent-scoped.
 *
 * Validates that embedded runId in each event matches the bound
 * agentRunId. Mismatches throw on append.  allFor() only returns
 * events for the bound agentRunId; other run IDs return an empty list.
 *
 * Path resolution and validation are delegated to
 * {@see SessionAgentArtifactPathResolver}.
 *
 * Append/sequence/bootstrap mechanics and the decode/denormalize/schema/sort
 * primitives are delegated to {@see JsonlRunEventLog} and
 * {@see JsonlRunEventReader}; this class owns the bound-run validation, the child
 * artifact path and the locked recovery read.
 */
final class AgentChildRunEventStore implements PreparedTransitionEventStoreInterface
{
    private readonly JsonlRunEventLog $eventLog;

    public function __construct(
        private readonly SessionAgentArtifactPathResolver $pathResolver,
        EventPayloadNormalizer $eventPayloadNormalizer,
        LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        RunSequenceAllocatorInterface $sequenceAllocator,
        private readonly string $parentRunId,
        private readonly string $agentRunId,
        private readonly string $artifactId,
        RunPresentationProjectorFactory $presentations,
        private readonly RunLockManager $readLocks,
        EventLogMaxSeqBootstrapReader $bootstrapReader = new EventLogMaxSeqBootstrapReader(),
    ) {
        $this->pathResolver->validatePathComponent($parentRunId, 'parentRunId');
        $this->pathResolver->validatePathComponent($artifactId, 'artifactId');
        $this->eventLog = new JsonlRunEventLog($eventPayloadNormalizer, $lockFactory, $sequenceAllocator, $bootstrapReader, $logger, $presentations);
    }

    /**
     * Recovery-only tail read of durable child events.jsonl (not for steady-state supervision).
     *
     * The first decoded record with seq <= $cursor stops the tail read; records before it are intentionally not decoded.
     *
     * @return list<RunEvent> Events with seq > $cursor, sorted ascending. Sequence holes are preserved.
     */
    public function readAfterSeq(int $cursor): array
    {
        $path = $this->eventsPath();

        return $this->readLocks->synchronized($this->agentRunId, function () use ($path, $cursor): array {
            // A failed startup reconciliation must not consume the only cursor
            // wakeup against an old cut. Let Messenger retry the existing message.
            (new JsonlAppendJournal())->assertReady($path);
            $events = [];
            foreach ($this->reader()->reverse('readAfterSeq') as $event) {
                if ($event->seq <= $cursor) {
                    break;
                }

                $events[] = $event;
            }

            return array_reverse($events);
        });
    }

    public function appendTransition(array $events, int $predecessorSeq): array
    {
        if ([] === $events) {
            throw new \InvalidArgumentException('Cannot stage an empty transition.');
        }
        foreach ($events as $event) {
            if ($event->runId !== $events[0]->runId || $event->runId !== $this->agentRunId) {
                throw new \InvalidArgumentException('Transition events have inconsistent run identity.');
            }
        }

        return $this->eventLog->appendMany($this->eventsPath(), $events, runLabel: 'child run', dirMode: SessionAgentArtifactPathResolver::DIR_PERMISSIONS, expectedPredecessor: $predecessorSeq);
    }

    public function verifiedPendingTransition(string $runId): ?VerifiedTransitionDTO
    {
        if ($runId !== $this->agentRunId) {
            throw new \InvalidArgumentException('Child pending transition identity mismatch.');
        }

        return $this->eventLog->verifiedPendingTransition($this->eventsPath(), $runId);
    }

    public function verifiedPendingBatch(string $runId, VerifiedTransitionDTO $verified): array
    {
        if ($runId !== $this->agentRunId) {
            throw new \InvalidArgumentException('Child pending batch identity mismatch.');
        }

        return $this->eventLog->verifiedPendingBatch($this->eventsPath(), $runId, $verified);
    }

    public function finalizeVerifiedTransition(string $runId, VerifiedTransitionDTO $verified, bool $committed): void
    {
        if ($runId !== $this->agentRunId) {
            throw new \InvalidArgumentException('Child finalization identity mismatch.');
        }
        $this->eventLog->finalizeVerifiedTransition($this->eventsPath(), $runId, $verified, $committed);
    }

    public function assertVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        if ($runId !== $this->agentRunId) {
            throw new \InvalidArgumentException('Child transition identity mismatch.');
        }
        $this->eventLog->assertVerifiedTransition($this->eventsPath(), $runId, $verified);
    }

    public function assertTransitionReady(string $runId): void
    {
        if ($runId !== $this->agentRunId) {
            throw new \InvalidArgumentException('Child transition identity mismatch.');
        }
        $this->eventLog->assertTransitionReady($this->eventsPath(), $runId);
    }

    public function historySource(): RunHistorySourceDTO
    {
        return new RunHistorySourceDTO($this->eventLog, $this->eventsPath());
    }

    public function latestSequenceFor(string $runId): ?int
    {
        return $runId === $this->agentRunId ? $this->reader()->latestSequence() : null;
    }

    public function firstFor(string $runId): ?RunEvent
    {
        return $runId === $this->agentRunId ? $this->reader()->first() : null;
    }

    /**
     * @return \Generator<int, RunEvent>
     */
    public function rangeFor(string $runId, int $startSeq, int $endSeq): iterable
    {
        if ($runId === $this->agentRunId) {
            yield from $this->reader()->range($startSeq, $endSeq);
        }
    }

    /**
     * @return \Generator<int, RunEvent>
     */
    public function reverseFor(string $runId): iterable
    {
        if ($runId === $this->agentRunId) {
            yield from $this->reader()->reverse();
        }
    }

    /**
     * @return list<RunEvent>
     */
    public function allFor(string $runId): array
    {
        return $runId === $this->agentRunId ? $this->reader()->all() : [];
    }

    private function reader(): JsonlRunEventReader
    {
        return new JsonlRunEventReader(
            $this->eventLog,
            $this->logger,
            $this->eventsPath(),
            $this->agentRunId,
            runLabel: 'child run',
            eventPrefix: 'child_event_store',
            incompatibleSchemaEvent: 'child_event_store.incompatible_schema',
            logContext: [
                'run_id' => $this->agentRunId,
                'parent_run_id' => $this->parentRunId,
                'artifact_id' => $this->artifactId,
                'component' => 'agent.artifact',
            ],
        );
    }

    private function eventsPath(): string
    {
        return $this->pathResolver->eventsPath($this->parentRunId, $this->artifactId);
    }
}
