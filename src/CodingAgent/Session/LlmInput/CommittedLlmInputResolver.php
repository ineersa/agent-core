<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\LlmInput;

use Ineersa\AgentCore\Application\Replay\DTO\ReplayCursorDTO;
use Ineersa\AgentCore\Application\Replay\LlmInputDigestCodec;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\Exception\LlmInputReferenceRefusedException;
use Ineersa\AgentCore\Contract\LlmInputReferenceResolverInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\History\HistoryAnchorReplayPlan;
use Ineersa\CodingAgent\Session\JsonlPhysicalReadObservation;
use Ineersa\CodingAgent\Session\LlmInput\DTO\LlmInputReplayCacheEntryDTO;
use Ineersa\CodingAgent\Session\LlmInput\Exception\CanonicalHistoryReadException;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

/**
 * Rebuilds a referenced LLM input from the child-aware canonical archive.
 *
 * Cold replay selects what startup recovery selects for the start record's
 * turn anchor, planned from the committed records through the start record
 * only: later branches or discards cannot change what an issued reference
 * rebuilds. Both passes read the same pinned cut; the archive identity is
 * checked before and after, and the last record must be the reference's own
 * start record at its exact end offset, also on a cache hit. The input is
 * returned only after its digest matches. A warm mismatch replays cold once; a
 * cold mismatch refuses, never falling back to newer context.
 *
 * A failed read or a replaced archive is transient
 * (`CanonicalHistoryReadException`), so the same reference is retried. Records
 * that cannot be decoded, selected or applied refuse the reference with their
 * own error. Like startup replay, records of an incompatible schema major
 * version are skipped.
 *
 * Warm replay trusts the cached prefix: it checks the archive identity, the
 * cached start record, the appended suffix and the digest, but does not read
 * earlier records again. A prefix edited in place is therefore noticed only by
 * a cold replay, which every delivery at an already cached cut performs.
 *
 * Replay runs without any lock and, inside a Fiber, yields to the event loop at
 * record and message boundaries every `yieldBytes`. A single record is never
 * split, so the largest record bounds the longest uninterrupted slice.
 */
final readonly class CommittedLlmInputResolver implements LlmInputReferenceResolverInterface
{
    public function __construct(
        private RunHistorySourceProviderInterface $sources,
        private RunStateReducer $reducer,
        private LlmInputDigestCodec $codec,
        private LlmInputReplayCache $cache,
        private LoggerInterface $logger,
        private int $yieldBytes,
    ) {
    }

    public function resolve(ExecuteLlmStepReference $reference): ExecuteLlmStep
    {
        if (!$reference->isBoundToCanonicalStartRecord()) {
            throw new LlmInputReferenceRefusedException('LLM input reference is not bound to a canonical start record.');
        }
        if (LlmInputDigestCodec::VERSION !== $reference->digestVersion) {
            throw new LlmInputReferenceRefusedException(\sprintf('LLM input reference version %d is not supported.', $reference->digestVersion));
        }
        $source = $this->sources->historySource($reference->runId());
        if (!is_file($source->path)) {
            throw new LlmInputReferenceRefusedException('Canonical history for the LLM input reference is missing.');
        }
        $identity = $this->identity($source);
        if ($identity['end_offset'] < (int) $reference->endOffset) {
            throw new LlmInputReferenceRefusedException('Published canonical history ends before the referenced start record.');
        }

        $started = hrtime(true);
        $entry = $this->cache->checkout($reference->runId(), $identity['device'], $identity['inode'], (int) $reference->endOffset);
        $mode = null === $entry ? 'cold' : 'warm';
        $result = null === $entry ? null : $this->warm($source, $reference, $identity, $entry);
        if (null === $result) {
            $mode = null === $entry ? 'cold' : 'cold_after_warm';
            $result = $this->cold($source, $reference, $identity);
        }
        [$step, $published, $readBytes] = $result;
        $this->logger->debug('llm_input.reference_resolved', [
            'run_id' => $reference->runId(),
            'session_id' => $reference->runId(),
            'turn_no' => $reference->turnNo(),
            'component' => 'llm_input_reference',
            'event_type' => 'llm_input.reference_resolved',
            'mode' => $mode,
            'read_bytes' => $readBytes,
            'cache_published' => $published,
            'cache_estimated_bytes' => $this->cache->estimatedBytes(),
            'duration_ms' => round((hrtime(true) - $started) / 1e6, 3),
        ]);

        return $step;
    }

    /**
     * Applies the committed suffix to a private copy of the cached cursor. The
     * read starts at the cached start record, which must still be there.
     * Returns null, so the caller replays cold, when the cached cut no longer
     * matches, the suffix navigates history, or the digest differs.
     *
     * @param array{device: int, inode: int, end_offset: int} $identity
     *
     * @return array{ExecuteLlmStep, bool, int}|null
     */
    private function warm(RunHistorySourceDTO $source, ExecuteLlmStepReference $reference, array $identity, LlmInputReplayCacheEntryDTO $entry): ?array
    {
        $observation = new JsonlPhysicalReadObservation();
        $last = null;
        $tip = null;
        $outcome = 'linear';
        $suffix = function () use ($source, $reference, $entry, $observation, &$last, &$tip, &$outcome): \Generator {
            foreach ($this->records($source, $reference->runId(), $entry->lastRecordOffset, (int) $reference->endOffset, $observation) as [$event, $record, $offset, $length]) {
                if (null === $last && ($event->seq !== $entry->startSeq || RunEventTypeEnum::TurnAdvanced->value !== $event->type || $offset + $length !== $entry->endOffset)) {
                    $outcome = 'cached_cut_changed';

                    return;
                }
                $last = [$record, $offset, $offset + $length];
                if (RunEventTypeEnum::TurnAdvanced->value === $event->type) {
                    $tip = (int) ($event->payload['turn_no'] ?? $event->turnNo);
                }
                // The suffix is linear only while history stays at the newest
                // turn: a discard, a selection (which may suppress abandoned
                // launches) or a position away from it changes what the next
                // turn's anchor selects.
                if (RunEventTypeEnum::HistoryTailDiscarded->value === $event->type
                    || (RunEventTypeEnum::HistoryPositionSet->value === $event->type
                        && ('history_select' === ($event->payload['reason'] ?? null) || $tip !== (int) ($event->payload['position_turn_no'] ?? $event->turnNo)))) {
                    $outcome = 'navigation';

                    return;
                }
                if ($offset >= $entry->endOffset) {
                    yield $event;
                }
            }
        };
        $cursor = $entry->cursor;
        try {
            $this->reducer->advanceReplay($cursor, $suffix());
            if ('linear' === $outcome) {
                $this->assertStartRecord($reference, $last);
            }
        } catch (CanonicalHistoryReadException $exception) {
            throw $exception;
        } catch (\RuntimeException|\LogicException|\TypeError|\ValueError $exception) {
            // The cold replay decides whether the input itself is unusable.
            $this->logWarmFallback($reference, 'invalid_suffix', $exception);

            return null;
        }
        if ('linear' !== $outcome || null === $last) {
            $this->logWarmFallback($reference, $outcome);

            return null;
        }
        $this->assertSameArchive($source, $identity);

        [$step, $bytes] = $this->verify($reference, $cursor);
        if (null === $step) {
            $this->logWarmFallback($reference, 'digest_mismatch');

            return null;
        }

        return [$step, $this->publish($reference, $identity, $cursor, $last, $bytes), $observation->archiveBytesRead()];
    }

    private function logWarmFallback(ExecuteLlmStepReference $reference, string $reason, ?\Throwable $exception = null): void
    {
        $this->logger->info('llm_input.warm_replay_skipped', [
            'run_id' => $reference->runId(),
            'session_id' => $reference->runId(),
            'turn_no' => $reference->turnNo(),
            'component' => 'llm_input_reference',
            'event_type' => 'llm_input.warm_replay_skipped',
            'reason' => $reason,
            ...(null === $exception ? [] : ['error_message' => $exception->getMessage()]),
        ]);
    }

    /**
     * Two streaming passes over the same pinned cut: the anchor plan, then the
     * reducer over the records it selects.
     *
     * @param array{device: int, inode: int, end_offset: int} $identity
     *
     * @return array{ExecuteLlmStep, bool, int}
     */
    private function cold(RunHistorySourceDTO $source, ExecuteLlmStepReference $reference, array $identity): array
    {
        // One observation per pass: each must prove its own complete read.
        $planned = new JsonlPhysicalReadObservation();
        $observation = new JsonlPhysicalReadObservation();
        $events = function () use ($source, $reference, $planned): \Generator {
            foreach ($this->records($source, $reference->runId(), 0, (int) $reference->endOffset, $planned) as [$event]) {
                yield $event;
            }
        };
        try {
            $plan = HistoryAnchorReplayPlan::build($events(), (int) $reference->startSeq);
        } catch (LlmInputReferenceRefusedException|CanonicalHistoryReadException $exception) {
            throw $exception;
        } catch (\RuntimeException|\LogicException|\TypeError|\ValueError $exception) {
            // The pinned cut does not end at a turn record with the referenced
            // sequence; unless the archive was replaced meanwhile, that is final.
            $this->assertSameArchive($source, $identity);
            throw new LlmInputReferenceRefusedException('Canonical history cannot select the LLM input start record: '.$exception->getMessage(), previous: $exception);
        }
        $this->assertSameArchive($source, $identity);
        $last = null;
        $all = function () use ($source, $reference, $observation, &$last): \Generator {
            foreach ($this->records($source, $reference->runId(), 0, (int) $reference->endOffset, $observation) as [$event, $record, $offset, $length]) {
                $last = [$record, $offset, $offset + $length];
                yield $event;
            }
        };
        $cursor = $this->reducer->startReplay(RunState::queued($reference->runId()));
        try {
            $this->reducer->advanceReplay($cursor, $plan->select($all()));
        } catch (LlmInputReferenceRefusedException|CanonicalHistoryReadException $exception) {
            throw $exception;
        } catch (\RuntimeException|\LogicException|\TypeError|\ValueError $exception) {
            $this->assertSameArchive($source, $identity);
            throw new LlmInputReferenceRefusedException('Canonical history cannot be replayed: '.$exception->getMessage(), previous: $exception);
        }
        $this->assertSameArchive($source, $identity);
        $this->assertStartRecord($reference, $last);

        [$step, $bytes] = $this->verify($reference, $cursor);
        if (null === $step) {
            throw new LlmInputReferenceRefusedException('Replayed LLM input does not match the digest recorded for its start record.');
        }

        return [$step, $this->publish($reference, $identity, $cursor, $last, $bytes), $planned->archiveBytesRead() + $observation->archiveBytesRead()];
    }

    /**
     * Strictly decoded records of the pinned range. An undecodable record is
     * refused; a record of an incompatible schema major version is skipped, as
     * startup replay skips it, so the owner's input never held it. A failed
     * read is transient.
     *
     * @return \Generator<int, array{RunEvent, array<string, mixed>, int, int}>
     */
    private function records(RunHistorySourceDTO $source, string $runId, int $start, int $end, JsonlPhysicalReadObservation $observation): \Generator
    {
        $sinceYield = 0;
        foreach ($this->lines($source, $start, $end, $observation) as $location) {
            if (!str_ends_with($location['line'], "\n")) {
                if ($location['offset'] + $location['length'] < $end) {
                    throw $this->incompleteRead($start, $end, $observation);
                }
                throw new LlmInputReferenceRefusedException('The referenced end offset is not the end of the LLM input start record.');
            }
            try {
                $record = $source->log->decodeLine($location['line']);
            } catch (\JsonException $exception) {
                throw new LlmInputReferenceRefusedException(\sprintf('Canonical record at offset %d cannot be decoded: %s', $location['offset'], $exception->getMessage()), previous: $exception);
            }
            if (!\is_array($record)) {
                throw new LlmInputReferenceRefusedException(\sprintf('Canonical record at offset %d is not a compatible event.', $location['offset']));
            }
            if ($source->log->isIncompatibleSchemaVersion($record)) {
                $this->logger->warning('llm_input.incompatible_schema_record', [
                    'run_id' => $runId, 'session_id' => $runId, 'component' => 'llm_input_reference',
                    'event_type' => 'llm_input.incompatible_schema_record', 'offset' => $location['offset'],
                ]);
                unset($record);
                continue;
            }
            $event = $source->log->denormalizeRunEvent($record);
            if (null === $event || $event->runId !== $runId) {
                throw new LlmInputReferenceRefusedException(\sprintf('Canonical record at offset %d is not a compatible event.', $location['offset']));
            }
            yield [$event, RunEventTypeEnum::TurnAdvanced->value === $event->type ? $record : [], $location['offset'], $location['length']];
            unset($event, $record);
            $this->pause($sinceYield, $location['length']);
        }
    }

    /**
     * The reader's own failures are transient, and so is a read that ends
     * before the pinned cut: the reader reports a failed open or a short read
     * only through its observation. A consumer's exception is raised
     * in the consumer's frame, never inside this generator, so it is not caught.
     *
     * @return \Generator<int, array{offset: int, length: int, line: string}>
     */
    private function lines(RunHistorySourceDTO $source, int $start, int $end, JsonlPhysicalReadObservation $observation): \Generator
    {
        error_clear_last();
        try {
            foreach ($source->log->locatedLines($source->path, $start, $observation, $end) as $location) {
                yield $location;
                // Another Fiber may have failed meanwhile; keep only this read's error.
                error_clear_last();
            }
        } catch (\RuntimeException|\ErrorException $exception) {
            throw new CanonicalHistoryReadException('Canonical history cannot be read for the LLM input: '.$exception->getMessage(), previous: $exception);
        }
        if (!$observation->fullScan()) {
            throw $this->incompleteRead($start, $end, $observation);
        }
    }

    private function incompleteRead(int $start, int $end, JsonlPhysicalReadObservation $observation): CanonicalHistoryReadException
    {
        $error = error_get_last()['message'] ?? null;

        return new CanonicalHistoryReadException(\sprintf('Canonical history cannot be read for the LLM input: read %d of %d bytes from offset %d%s.', $observation->archiveBytesRead(), $end - $start, $start, null === $error ? '' : ' ('.$error.')'));
    }

    /** @return array{device: int, inode: int, end_offset: int} */
    private function identity(RunHistorySourceDTO $source): array
    {
        try {
            return $source->log->committedIdentity($source->path);
        } catch (\RuntimeException $exception) {
            throw new CanonicalHistoryReadException('Canonical history cannot be read for the LLM input: '.$exception->getMessage(), previous: $exception);
        }
    }

    /** @param array{array<string, mixed>, int, int}|null $last the last replayed record, its offset and its end */
    private function assertStartRecord(ExecuteLlmStepReference $reference, ?array $last): void
    {
        if (null === $last || $last[2] !== $reference->endOffset || !$reference->isCanonicalStartRecord($last[0])) {
            throw new LlmInputReferenceRefusedException('The record at the referenced end offset is not the LLM input start record.');
        }
    }

    /** @param array{device: int, inode: int, end_offset: int} $identity */
    private function assertSameArchive(RunHistorySourceDTO $source, array $identity): void
    {
        $current = $this->identity($source);
        if ($current['device'] !== $identity['device'] || $current['inode'] !== $identity['inode']) {
            // Transient: a retry resolves against the archive as it then exists.
            throw new CanonicalHistoryReadException('Canonical history was replaced while the LLM input was replayed.');
        }
    }

    /** @return array{ExecuteLlmStep|null, int} the step when its digest matches, and the bytes hashed */
    private function verify(ExecuteLlmStepReference $reference, ReplayCursorDTO $cursor): array
    {
        $step = new ExecuteLlmStep($reference->runId(), $reference->turnNo(), $reference->stepId(), $reference->attempt(), $reference->idempotencyKey(), $reference->toolsRef, $this->reducer->finishReplay($cursor)->messages);
        $sinceYield = 0;
        $hashed = 0;
        $digest = $this->codec->digest($step, function (int $bytes) use (&$sinceYield, &$hashed): void {
            $this->pause($sinceYield, $bytes - $hashed);
            $hashed = $bytes;
        });

        return [$digest->digest === $reference->digest ? $step : null, $digest->byteCount];
    }

    /** @param array{device: int, inode: int, end_offset: int} $identity
     * @param array{array<string, mixed>, int, int} $last */
    private function publish(ExecuteLlmStepReference $reference, array $identity, ReplayCursorDTO $cursor, array $last, int $estimatedBytes): bool
    {
        return $this->cache->publish($reference->runId(), new LlmInputReplayCacheEntryDTO($identity['device'], $identity['inode'], (int) $reference->endOffset, $last[1], (int) $reference->startSeq, $cursor, $estimatedBytes));
    }

    /** Suspends the current Fiber once `yieldBytes` were processed since the last yield. */
    private function pause(int &$sinceYield, int $bytes): void
    {
        $sinceYield += $bytes;
        if ($sinceYield < $this->yieldBytes || null === \Fiber::getCurrent()) {
            return;
        }
        $sinceYield = 0;
        $suspension = EventLoop::getSuspension();
        // defer, not queue: queued callbacks run before timers and I/O, so they
        // would resume this Fiber without letting other Fibers in.
        EventLoop::defer(static fn () => $suspension->resume());
        $suspension->suspend();
    }
}
