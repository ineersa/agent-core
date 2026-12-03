<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Passive, bounded retention: never observe or supervise another controller's jobs. */
#[AsPeriodicTask(frequency: 300, schedule: 'default')]
final class BackgroundProcessCleanupTask
{
    public const int RETENTION_SECONDS = 86400;
    public const int BATCH_SIZE = 500;

    private ?\DateTimeImmutable $afterFinishedAt = null;
    private int $afterId = 0;

    public function __construct(
        private readonly ProcessStore $store,
        private readonly BackgroundProcessManager $manager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $cutoff = Clock::get()->now()->modify('-'.self::RETENTION_SECONDS.' seconds');
        $records = $this->store->expiredSnapshots($cutoff, $this->afterFinishedAt, $this->afterId, self::BATCH_SIZE);
        $removed = 0;
        foreach ($records as $record) {
            // Advance even on refusals: a locked or unsafe prefix must not starve
            // later jobs. Cursor recovery across controller restarts is not durable.
            $this->afterFinishedAt = $record->finishedAt;
            $this->afterId = $record->id;
            try {
                if ($this->manager->cleanupFinishedRecord($record->id, $record->sessionId, $cutoff)) {
                    ++$removed;
                }
            } catch (\Throwable $exception) {
                // Retain failed records for the next sweep without blocking others.
                $this->logger->warning('background_process.retention_failed', [
                    'component' => 'tool.background_process', 'event_type' => 'background_process.retention_failed',
                    'run_id' => $record->sessionId, 'session_id' => $record->sessionId,
                    'record_id' => $record->id, 'exception' => $exception, 'message' => $exception->getMessage(),
                ]);
            }
        }
        if (\count($records) < self::BATCH_SIZE) {
            $this->afterFinishedAt = null;
            $this->afterId = 0;
        }
        $this->logger->info('background_process.retention_completed', [
            'component' => 'tool.background_process', 'event_type' => 'background_process.retention_completed',
            'run_id' => null, 'session_id' => null, 'candidate_count' => \count($records), 'removed_count' => $removed,
        ]);
    }
}
