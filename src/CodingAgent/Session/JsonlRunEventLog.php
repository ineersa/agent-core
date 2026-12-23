<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Schema\SchemaVersion;
use Ineersa\CodingAgent\Session\Contract\RunSequenceAllocatorInterface;
use Ineersa\CodingAgent\Session\DTO\PendingToolInvocationDTO;
use Ineersa\CodingAgent\Session\History\RunPresentationDTO;
use Ineersa\CodingAgent\Session\History\RunPresentationProjector;
use Ineersa\CodingAgent\Session\History\RunPresentationProjectorFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

/**
 * JSONL run-event log engine of {@see SessionRunEventStore}.
 *
 * Owns the mechanics that need only a path: per-run Symfony lock acquisition/release,
 * sequence allocation with bootstrap, persisted RunEvent reconstruction,
 * canonical normalize+encode+append, JSON line decoding, denormalization,
 * the schema-major compatibility check, and seq sorting.
 *
 * Decoded reads go through {@see JsonlRunEventReader}.
 * Canonical publication finalizes only through verified transition identity.
 *
 * @internal
 */
final class JsonlRunEventLog
{
    private readonly RunHistoryIndex $historyIndex;

    public function __construct(
        private readonly EventPayloadNormalizer $eventPayloadNormalizer,
        private readonly LockFactory $lockFactory,
        private readonly RunSequenceAllocatorInterface $sequenceAllocator,
        private readonly EventLogMaxSeqBootstrapReader $bootstrapReader,
        private readonly LoggerInterface $logger,
        private readonly RunPresentationProjectorFactory $presentations,
    ) {
        $this->historyIndex = new RunHistoryIndex($lockFactory, $logger);
    }

    /**
     * Allocates a contiguous seq block and stages already-validated events under the run lock.
     *
     * @param list<RunEvent> $events
     *
     * @return list<RunEvent>
     */
    public function appendMany(
        string $path,
        array $events,
        int $expectedPredecessor,
        ?int $dirMode = null,
    ): array {
        $runId = $events[0]->runId ?? null;
        if (!\is_string($runId) || '' === $runId) {
            throw new \InvalidArgumentException('Prepared transition requires run identity.');
        }
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);

        try {
            (new JsonlAppendJournal())->assertReady($path);
            $predecessorSeq = 0;
            foreach ($this->reverseLines($path) as $line) {
                $predecessor = $this->decodeLine($line);
                if (!\is_array($predecessor) || ($predecessor['run_id'] ?? null) !== $runId || !\is_int($predecessor['seq'] ?? null)) {
                    throw new \RuntimeException('Invalid canonical transition predecessor identity.');
                }
                $predecessorSeq = $predecessor['seq'];
                break;
            }
            if ($expectedPredecessor !== $predecessorSeq) {
                throw new \RuntimeException('Canonical transition predecessor sequence changed.');
            }
            $seqBlock = $this->sequenceAllocator->allocateBlock(
                FileRunSequenceAllocator::counterPathForEventsLog($path),
                \count($events),
                fn (): int => $this->bootstrapReader->readMaxSeq($path),
            );
            $persisted = [];

            foreach ($events as $index => $event) {
                $persistedEvent = $this->withSeq($event, $seqBlock[$index]);
                $persisted[] = $persistedEvent;
            }

            if (null !== $dirMode) {
                (new Filesystem())->mkdir(\dirname($path), $dirMode);
            }
            $records = (function () use ($persisted): iterable {
                foreach ($persisted as $event) {
                    yield json_encode($this->eventPayloadNormalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR)."\n";
                }
            })();
            (new JsonlAppendJournal())->append($path, $records, $runId, $predecessorSeq);

            return $persisted;
        } finally {
            $lock->release();
        }
    }

    public function verifiedPendingTransition(string $path, string $runId): ?VerifiedTransitionDTO
    {
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);
        try {
            $pending = (new JsonlAppendJournal())->verifiedPending($path);
            if (null !== $pending && $pending->runId !== $runId) {
                throw new \RuntimeException('Prepared transition run identity mismatch.');
            }

            return $pending;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<RunEvent>
     */
    public function verifiedPendingBatch(string $path, string $runId, VerifiedTransitionDTO $verified): array
    {
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);
        try {
            if ($verified->runId !== $runId) {
                throw new \RuntimeException('Prepared transition run identity mismatch.');
            }

            $records = (new JsonlAppendJournal())->verifiedStagedRecords($path, $verified->identity);
            $events = [];
            foreach ($records as $record) {
                $line = rtrim($record, "\r\n");
                if ('' === $line) {
                    throw new \RuntimeException('Verified staged batch contains a blank record.');
                }
                $payload = $this->decodeLine($line);
                if (!\is_array($payload)) {
                    throw new \RuntimeException('Verified staged batch contains a non-object record.');
                }
                if (($payload['run_id'] ?? null) !== $runId) {
                    throw new \RuntimeException('Verified staged batch run identity mismatch.');
                }
                if ($this->isIncompatibleSchemaVersion($payload)) {
                    throw new \RuntimeException('Verified staged batch schema is incompatible.');
                }
                $event = $this->denormalizeRunEvent($payload);
                if (null === $event) {
                    throw new \RuntimeException('Verified staged batch could not be decoded.');
                }
                $events[] = $event;
            }

            $sequences = $verified->eventSequences;
            if (array_map(static fn (RunEvent $event): int => $event->seq, $events) !== $sequences) {
                throw new \RuntimeException('Verified staged batch sequences do not match captured identities.');
            }

            return $events;
        } finally {
            $lock->release();
        }
    }

    public function assertVerifiedTransition(string $path, string $runId, VerifiedTransitionDTO $verified): void
    {
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);
        try {
            if ($verified->runId !== $runId) {
                throw new \RuntimeException('Prepared transition run identity mismatch.');
            }
            (new JsonlAppendJournal())->assertVerified($path, $verified->identity);
        } finally {
            $lock->release();
        }
    }

    public function finalizeVerifiedTransition(string $path, string $runId, VerifiedTransitionDTO $verified, bool $committed): void
    {
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);
        try {
            if ($verified->runId !== $runId) {
                throw new \RuntimeException('Prepared transition run identity mismatch.');
            }
            (new JsonlAppendJournal())->finalizeVerified($path, $verified->identity, $committed);
            if ($committed) {
                $this->historyIndex->updateAfterCommit($this, $path, $runId);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Explicit repair of an unclean-shutdown tail: bytes after the last newline are
     * saved beside the log, then cut. Complete records are never changed, and an
     * invalid last complete record stays a hard error.
     *
     * @return array{bytes: int, last_seq: int, next_seq: int, saved_path: string}|null null when no incomplete tail exists
     */
    public function cutIncompleteTail(string $path, string $runId): ?array
    {
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);
        try {
            // A prepared append owns the bytes after its offset; only its journal completes or refuses them.
            if (is_file($path.'.append.pending.json')) {
                throw new \RuntimeException('Canonical log has a pending append; its recovery must finish before a tail can be cut.');
            }
            $last = null;
            $tail = null;
            foreach ($this->locatedLines($path) as $location) {
                if (!str_ends_with($location['line'], "\n")) {
                    $tail = $location;
                    break;
                }
                $last = $location['line'];
            }
            if (null === $tail) {
                return null;
            }
            $lastSeq = 0;
            if (null !== $last) {
                try {
                    $record = $this->decodeLine($last);
                } catch (\JsonException $exception) {
                    throw new \RuntimeException('The last complete canonical record is invalid; repair cuts only an incomplete tail.', 0, $exception);
                }
                if (!\is_array($record) || ($record['run_id'] ?? null) !== $runId || !\is_int($record['seq'] ?? null)) {
                    throw new \RuntimeException('The last complete canonical record is invalid; repair cuts only an incomplete tail.');
                }
                $lastSeq = $record['seq'];
            }

            // An interrupted earlier repair may already have saved this exact tail.
            $savedPath = $path.'.incomplete-tail-'.$tail['offset'];
            if (!is_file($savedPath) || file_get_contents($savedPath) !== $tail['line']) {
                if (is_file($savedPath)) {
                    throw new \RuntimeException('A different saved tail already exists at '.$savedPath);
                }
                (new Filesystem())->dumpFile($savedPath, $tail['line']);
            }
            error_clear_last();
            $handle = @fopen($path, 'r+b');
            if (false === $handle) {
                throw new \RuntimeException(rtrim('Cannot open canonical log to cut its incomplete tail: '.(error_get_last()['message'] ?? ''), ': '));
            }
            try {
                if (!ftruncate($handle, $tail['offset'])) {
                    throw new \RuntimeException('Cannot cut the incomplete canonical tail.');
                }
            } finally {
                fclose($handle);
            }

            // Sequences are reserved before their append, so a cursor ahead of the log
            // leaves only a hole, which replay allows. A cursor behind it would reuse
            // sequences, and an unreadable one would stop every append.
            $counter = FileRunSequenceAllocator::counterPathForEventsLog($path);
            $cursor = is_file($counter) ? trim((string) file_get_contents($counter)) : '';
            if ('' !== $cursor && (!ctype_digit($cursor) || (int) $cursor < $lastSeq)) {
                (new Filesystem())->dumpFile($counter, $lastSeq."\n");
                $cursor = (string) $lastSeq;
            }

            return ['bytes' => \strlen($tail['line']), 'last_seq' => $lastSeq, 'next_seq' => ('' === $cursor ? $lastSeq : (int) $cursor) + 1, 'saved_path' => $savedPath];
        } finally {
            $lock->release();
        }
    }

    public function assertTransitionReady(string $path, string $runId): void
    {
        $lock = $this->lockFactory->createLock('hatfield-run-'.$runId);
        $lock->acquire(true);
        try {
            (new JsonlAppendJournal())->assertReady($path);
        } finally {
            $lock->release();
        }
    }

    /**
     * Streams non-empty lines from the file tail toward its head. A partial final
     * line is yielded unchanged so callers preserve their normal corruption policy.
     *
     * When {@see JsonlPhysicalReadObservation} is provided, records bytes returned by
     * underlying fread calls. full_scan means the consumer did not stop early and the
     * scanner reached start-of-file; archive_bytes_read may still include unread prefix
     * bytes from the last fetched chunk after an early stop. Size comes from fstat() on
     * the opened handle (not pathname filesize): a failed handle stat or seek is not a
     * successful empty or completed scan. fread() returning fewer bytes than requested
     * (including an empty string) is also not a completed scan; already-yielded complete
     * lines are kept, and an incomplete trailing prefix is not emitted.
     *
     * @return \Generator<int, string>
     */
    public function reverseLines(string $path, ?JsonlPhysicalReadObservation $observation = null): iterable
    {
        error_clear_last();
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            $reason = error_get_last()['message'] ?? '';
            $observation?->finish(reachedEof: false, earlyExit: false);
            // PHP's reason decides where there is one: file_exists() is also false in a directory without
            // access, and the first append may create the log right after this open.
            if ('' === $reason ? file_exists($path) : !str_ends_with($reason, 'No such file or directory')) {
                throw new \RuntimeException(rtrim(\sprintf('Cannot open the event log "%s": %s', $path, $reason), ': '));
            }

            // Only a run that has not started has no log.
            return;
        }

        $earlyExit = true;
        try {
            $stat = fstat($handle);
            if (false === $stat || !\array_key_exists('size', $stat)) {
                $earlyExit = false;
                $observation?->finish(reachedEof: false, earlyExit: false);

                return;
            }

            $size = $stat['size'];
            if (\is_int($size) && is_file($path.'.append.pending.json')) {
                $size = (new JsonlAppendJournal())->readableOffset($path, $size);
            }
            if (!\is_int($size) || $size < 0) {
                $earlyExit = false;
                $observation?->finish(reachedEof: false, earlyExit: false);

                return;
            }

            if (0 === $size) {
                $earlyExit = false;
                $observation?->finish(reachedEof: true, earlyExit: false);

                return;
            }

            $position = $size;
            // Retain an unfinished record as reverse-ordered bounded fragments.
            // Repeatedly prepending chunks would copy and split a large record
            // again on every read. Materialize only when its delimiter is found.
            $fragments = [];
            while ($position > 0) {
                $length = min(8192, $position);
                $position -= $length;
                if (-1 === fseek($handle, $position)) {
                    $earlyExit = false;
                    $observation?->finish(reachedEof: false, earlyExit: false);

                    return;
                }
                $chunk = fread($handle, $length);
                if (false === $chunk) {
                    $earlyExit = false;
                    $observation?->finish(reachedEof: false, earlyExit: false);

                    return;
                }

                $bytesRead = \strlen($chunk);
                $observation?->addBytes($bytesRead);
                if ($bytesRead !== $length) {
                    $earlyExit = false;
                    $observation?->finish(reachedEof: false, earlyExit: false);

                    return;
                }

                $lines = explode("\n", $chunk);
                if (1 === \count($lines)) {
                    $fragments[] = $chunk;

                    continue;
                }

                $prefix = array_shift($lines);
                $fragments[] = array_pop($lines);
                $lines[] = implode('', array_reverse($fragments));
                $fragments = [$prefix];
                for ($index = \count($lines) - 1; $index >= 0; --$index) {
                    $line = rtrim($lines[$index], "\r");
                    if ('' !== trim($line)) {
                        $observation?->addLineYielded();
                        yield $line;
                    }
                }
                unset($lines, $line);
            }

            $tail = implode('', array_reverse($fragments));
            if ('' !== trim($tail)) {
                $observation?->addLineYielded();
                yield $tail;
            }

            $earlyExit = false;
            // Logical end of a reverse scan is start-of-file (position 0), not feof().
            $observation?->finish(reachedEof: true, earlyExit: false);
        } finally {
            fclose($handle);
            if ($earlyExit) {
                $observation?->finish(reachedEof: false, earlyExit: true);
            }
        }
    }

    /**
     * Streams every physical JSONL line forward without materializing the whole file.
     *
     * Empty lines are yielded unchanged so callers keep their existing blank-line policy.
     * A partial final line is also yielded unchanged. When observation is provided,
     * records bytes returned by fgets. Completion requires reaching the validated
     * committed byte cut; a false fgets caused by a read error is not a full scan.
     *
     * @return \Generator<int, string>
     */
    public function forwardLines(string $path, ?JsonlPhysicalReadObservation $observation = null): iterable
    {
        foreach ($this->locatedLines($path, 0, $observation) as $record) {
            yield $record['line'];
        }
    }

    /** @return \Generator<int, array{offset: int, length: int, line: string}> */
    public function locatedLines(string $path, int $startOffset = 0, ?JsonlPhysicalReadObservation $observation = null, ?int $endOffset = null): iterable
    {
        error_clear_last();
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            $reason = error_get_last()['message'] ?? '';
            $observation?->finish(reachedEof: false, earlyExit: false);
            // PHP's reason decides where there is one: file_exists() is also false in a directory without
            // access, and the first append may create the log right after this open.
            if ('' === $reason ? file_exists($path) : !str_ends_with($reason, 'No such file or directory')) {
                throw new \RuntimeException(rtrim(\sprintf('Cannot open the event log "%s": %s', $path, $reason), ': '));
            }

            // Only a run that has not started has no log.
            return;
        }

        $earlyExit = true;
        try {
            $stat = fstat($handle);
            if (false === $stat) {
                throw new \RuntimeException('Cannot inspect canonical reader cut.');
            }
            $cut = (new JsonlAppendJournal())->readableOffset($path, $stat['size']);
            if (null !== $endOffset) {
                if ($endOffset < $startOffset || $endOffset > $cut) {
                    throw new \RuntimeException('Requested suffix exceeds the committed cut.');
                }
                $cut = $endOffset;
            }
            if ($startOffset < 0 || $startOffset > $cut || -1 === fseek($handle, $startOffset)) {
                throw new \RuntimeException('Cannot seek committed canonical records.');
            }
            $position = $startOffset;
            $offset = $position;
            $line = '';
            // PHP allocates fgets(length)'s requested buffer, even for short lines.
            // Passing the whole remaining archive defeats streaming memory bounds.
            while ($position < $cut && false !== ($chunk = fgets($handle, min(8193, $cut - $position + 1)))) {
                $position += \strlen($chunk);
                $observation?->addBytes(\strlen($chunk));
                $line .= $chunk;
                if (str_ends_with($chunk, "\n")) {
                    $observation?->addLineYielded();
                    yield ['offset' => $offset, 'length' => \strlen($line), 'line' => $line];
                    $line = '';
                    $offset = $position;
                }
            }
            if ('' !== $line) {
                $observation?->addLineYielded();
                yield ['offset' => $offset, 'length' => \strlen($line), 'line' => $line];
            }

            $earlyExit = false;
            $observation?->finish(reachedEof: $position === $cut, earlyExit: false);
        } finally {
            fclose($handle);
            if ($earlyExit) {
                $observation?->finish(reachedEof: false, earlyExit: true);
            }
        }
    }

    /** @return array{device: int, inode: int, end_offset: int} */
    public function committedIdentity(string $path): array
    {
        error_clear_last();
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            throw new \RuntimeException(rtrim('Cannot open canonical archive: '.(error_get_last()['message'] ?? ''), ': '));
        }
        try {
            $stat = fstat($handle);
            if (false === $stat) {
                throw new \RuntimeException('Cannot inspect canonical archive identity.');
            }

            return ['device' => $stat['dev'], 'inode' => $stat['ino'], 'end_offset' => (new JsonlAppendJournal())->readableOffset($path, $stat['size'])];
        } finally {
            fclose($handle);
        }
    }

    /** @param iterable<array{offset: int, length: int}> $locations
     * @return \Generator<int, string> */
    public function linesAt(string $path, iterable $locations, JsonlPhysicalReadObservation $observation): iterable
    {
        error_clear_last();
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            throw new \RuntimeException(rtrim('Cannot open indexed canonical records: '.(error_get_last()['message'] ?? ''), ': '));
        }
        $completed = false;
        try {
            $stat = fstat($handle);
            if (false === $stat) {
                throw new \RuntimeException('Cannot inspect indexed canonical records.');
            }
            $cut = (new JsonlAppendJournal())->readableOffset($path, $stat['size']);
            $end = 0;
            $contiguous = true;
            foreach ($locations as $location) {
                if ($location['offset'] < 0 || $location['length'] < 1 || $location['offset'] + $location['length'] > $cut
                    || -1 === fseek($handle, $location['offset'])) {
                    throw new \RuntimeException('Indexed record lies outside the committed archive.');
                }
                $line = '';
                while (\strlen($line) < $location['length']) {
                    $chunk = fgets($handle, min(8193, $location['length'] - \strlen($line) + 1));
                    if (false === $chunk) {
                        throw new \RuntimeException('Cannot read indexed canonical record.');
                    }
                    $observation->addBytes(\strlen($chunk));
                    $line .= $chunk;
                    // A corrupt length must not allocate/read the entire archive.
                    if (str_ends_with($chunk, "\n")) {
                        break;
                    }
                }
                if (\strlen($line) !== $location['length'] || !str_ends_with($line, "\n")) {
                    throw new \RuntimeException('Indexed canonical record is incomplete.');
                }
                $contiguous = $contiguous && $location['offset'] === $end;
                $end = $location['offset'] + $location['length'];
                $observation->addLineYielded();
                yield $line;
            }
            $completed = true;
            $observation->finish(reachedEof: $contiguous && $end === $cut, earlyExit: false);
        } finally {
            fclose($handle);
            if (!$completed) {
                $observation->finish(reachedEof: false, earlyExit: true);
            }
        }
    }

    /** @return iterable<string> */
    public function indexedLines(string $path, string $runId, int $startSeq, int $endSeq): iterable
    {
        return $this->historyIndex->records($this, $path, $runId, $startSeq, $endSeq);
    }

    public function presentationProjector(): RunPresentationProjector
    {
        return $this->presentations->create();
    }

    public function presentationSummary(string $path, string $runId, int $sequence): RunPresentationDTO
    {
        return $this->historyIndex->presentationSummary($this, $path, $runId, $sequence);
    }

    public function pendingToolInvocation(string $path, string $runId, string $toolCallId, bool $requireCurrentStep = true): ?PendingToolInvocationDTO
    {
        return $this->historyIndex->pendingToolInvocation($this, $path, $runId, $toolCallId, $requireCurrentStep);
    }

    /** @return array<string, mixed>|null */
    public function submissionReceipt(string $path, string $runId, string $identity): ?array
    {
        $sequence = $this->historyIndex->submissionSequence($this, $path, $runId, $identity);
        if (null === $sequence) {
            return null;
        }
        foreach ($this->indexedLines($path, $runId, $sequence, $sequence) as $line) {
            $record = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            $receipt = $record['payload']['submission_receipt'] ?? null;
            if (\is_array($receipt) && ($receipt['identity'] ?? null) === $identity) {
                return $receipt;
            }
        }
        throw new \RuntimeException('Agent submission index does not resolve its canonical receipt.');
    }

    public function hasSubmissionDecision(string $path, string $runId, string $identity): bool
    {
        return null !== $this->historyIndex->submissionSequence($this, $path, $runId, $identity);
    }

    /** @return array{sequence: int, end_offset: int, anchor: int}|null */
    public function historyCut(string $path, string $runId, ?int $positionTurnNo = null): ?array
    {
        return $this->historyIndex->cut($this, $path, $runId, $positionTurnNo);
    }

    public function hasForwardTail(string $path, string $runId, int $positionTurnNo): bool
    {
        return $this->historyIndex->hasForwardTail($this, $path, $runId, $positionTurnNo);
    }

    /** @param list<string> $keys
     * @return array<string, int>
     */
    public function latestCommandSequences(string $path, string $runId, array $keys, int $sequence): array
    {
        return $this->historyIndex->latestCommandSequences($path, $runId, $keys, $sequence);
    }

    /** @return \Generator<int, RunEvent> */
    public function selectedEvents(string $path, string $runId, int $sequence, int $anchor): \Generator
    {
        $decoded = false;
        foreach ($this->historyIndex->locatedRecords($this, $path, $runId, 1, $sequence, $anchor, true) as [, $record]) {
            if ($this->isIncompatibleSchemaVersion($record)) {
                $this->logger->warning('session_replay.incompatible_schema_record', [
                    'run_id' => $runId, 'session_id' => $runId, 'component' => 'session_replay',
                    'event_type' => 'session_replay.incompatible_schema_record', 'sequence' => $record['seq'],
                ]);
                unset($record);
                continue;
            }
            $event = $this->denormalizeRunEvent($record);
            if (null === $event) {
                throw new \RuntimeException('Canonical replay record cannot be decoded.');
            }
            $decoded = true;
            unset($record);
            yield $event;
            unset($event);
        }
        if (!$decoded) {
            throw new \RuntimeException('Known canonical history has no compatible replay records.');
        }
    }

    /**
     * Decodes one JSONL line. Throws {@see \JsonException} on malformed JSON.
     *
     * @return mixed decoded value; callers decide how to treat non-associative lines
     */
    public function decodeLine(string $line): mixed
    {
        return json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function denormalizeRunEvent(array $payload): ?RunEvent
    {
        return $this->eventPayloadNormalizer->denormalizeRunEvent($payload);
    }

    /**
     * Major schema version mismatch: skip line with a per-store diagnostic (forward-compat read policy).
     *
     * @param array<string, mixed> $payload
     */
    public function isIncompatibleSchemaVersion(array $payload): bool
    {
        $schemaVersion = $payload['schema_version'] ?? null;
        if (!\is_string($schemaVersion)) {
            return false;
        }

        $expectedMajor = explode('.', SchemaVersion::CURRENT, 2)[0];
        $candidateMajor = explode('.', $schemaVersion, 2)[0];

        return '' !== $candidateMajor && $candidateMajor !== $expectedMajor;
    }

    /**
     * @param list<RunEvent> $events
     *
     * @return list<RunEvent>
     */
    public function sortBySeq(array $events): array
    {
        usort($events, static fn (RunEvent $left, RunEvent $right): int => $left->seq <=> $right->seq);

        return $events;
    }

    private function withSeq(RunEvent $event, int $seq): RunEvent
    {
        return new RunEvent(
            runId: $event->runId,
            seq: $seq,
            turnNo: $event->turnNo,
            type: $event->type,
            payload: $event->payload,
            createdAt: $event->createdAt,
            hasTimestamp: $event->hasTimestamp,
        );
    }
}
