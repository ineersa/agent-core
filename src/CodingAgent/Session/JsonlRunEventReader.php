<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\AgentCore\Domain\Event\RunEvent;
use Psr\Log\LoggerInterface;

/**
 * Decoded reads of one run's events.jsonl for the session and child-run stores.
 *
 * Skips incompatible schema versions with a diagnostic and rejects corrupt or
 * foreign records. The owning store binds the path, the run identity and the
 * names under which its diagnostics are logged.
 *
 * @internal
 */
final readonly class JsonlRunEventReader
{
    /** @param array<string, mixed> $logContext run identity and component of the owning store */
    public function __construct(
        private JsonlRunEventLog $eventLog,
        private LoggerInterface $logger,
        private string $path,
        private string $runId,
        private string $runLabel,
        private string $eventPrefix,
        private string $incompatibleSchemaEvent,
        private array $logContext,
    ) {
    }

    public function first(): ?RunEvent
    {
        foreach ($this->decoded('firstFor') as $event) {
            return $event;
        }

        return null;
    }

    public function latestSequence(): ?int
    {
        foreach ($this->reverse() as $event) {
            return $event->seq;
        }

        return null;
    }

    /** @return list<RunEvent> */
    public function all(): array
    {
        return $this->eventLog->sortBySeq(iterator_to_array($this->decoded('allFor'), false));
    }

    /**
     * Streams events one JSONL line at a time without materializing the full list.
     *
     * Reads indexed physical locations within the committed cut. Missing or invalid
     * disposable indexes first rebuild scalar metadata in one streaming pass.
     *
     * @return \Generator<int, RunEvent>
     */
    public function range(int $startSeq, int $endSeq): \Generator
    {
        if ($startSeq < 1 || $endSeq < $startSeq) {
            return;
        }

        foreach ($this->eventLog->indexedLines($this->path, $this->runId, $startSeq, $endSeq) as $line) {
            $event = $this->eventFromLine($line);
            if (null !== $event) {
                yield $event;
            }
        }
    }

    /** @return \Generator<int, RunEvent> */
    public function reverse(string $method = 'reverseFor'): \Generator
    {
        return $this->decoded($method, reverse: true);
    }

    /** @return \Generator<int, RunEvent> */
    private function decoded(string $method, bool $reverse = false): \Generator
    {
        $observation = new JsonlPhysicalReadObservation();
        $decodedEventCount = 0;

        try {
            $lines = $reverse
                ? $this->eventLog->reverseLines($this->path, $observation)
                : $this->eventLog->forwardLines($this->path, $observation);
            foreach ($lines as $line) {
                $event = $this->eventFromLine($line);
                if (null === $event) {
                    continue;
                }

                ++$decodedEventCount;
                yield $event;
            }
        } finally {
            // Release the line reader first: closing it records an early exit.
            unset($lines);
            $this->logger->debug('Event store physical JSONL read', [
                ...$this->logContext,
                'event_type' => $this->eventPrefix.'.physical_read',
                'method' => $method,
                'archive_bytes_read' => $observation->archiveBytesRead(),
                'lines_yielded' => $observation->linesYielded(),
                'decoded_event_count' => $decodedEventCount,
                'full_scan' => $observation->fullScan(),
                'early_exit' => $observation->earlyExit(),
                'reached_eof' => $observation->reachedEof(),
            ]);
        }
    }

    private function eventFromLine(string $line): ?RunEvent
    {
        $trimmedLine = trim($line);
        if ('' === $trimmedLine) {
            return null;
        }

        try {
            $payload = $this->eventLog->decodeLine($trimmedLine);
        } catch (\JsonException $e) {
            throw new \RuntimeException(\sprintf('Corrupt event JSONL line for %s "%s" — not parseable as JSON: %s', $this->runLabel, $this->runId, $e->getMessage()), previous: $e);
        }

        if (!\is_array($payload)) {
            $this->logger->warning('Skipped non-associative line in event JSONL', [
                ...$this->logContext,
                'event_type' => $this->eventPrefix.'.non_associative_line',
            ]);

            return null;
        }

        $event = $this->eventLog->denormalizeRunEvent($payload);
        if (null === $event) {
            if (!$this->eventLog->isIncompatibleSchemaVersion($payload)) {
                throw new \RuntimeException(\sprintf('Corrupt event JSONL for %s "%s": denormalization returned null for compatible or missing schema', $this->runLabel, $this->runId));
            }

            $this->logger->warning('Skipping incompatible schema version in event JSONL', [
                ...$this->logContext,
                'schema_version' => $payload['schema_version'] ?? null,
                'event_type' => $this->incompatibleSchemaEvent,
            ]);

            return null;
        }

        if ($event->runId !== $this->runId) {
            throw new \RuntimeException(\sprintf('RunEvent integrity error at seq %d: embedded runId "%s" does not match %s "%s".', $event->seq, $event->runId, $this->runLabel, $this->runId));
        }

        return $event;
    }
}
