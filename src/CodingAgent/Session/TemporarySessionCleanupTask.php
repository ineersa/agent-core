<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Passive retention for temporary sessions their client never deleted (crash, kill).
 *
 * Age only, never liveness: a temporary session left open and idle for longer
 * than the retention window is removed while still open. `updated_at` moves with
 * accepted user input and metadata writes, so an idle open session is one nobody
 * is typing into. Each deletion re-checks that age, because accepted input may
 * have refreshed a later candidate while an earlier one was being deleted.
 */
#[AsPeriodicTask(frequency: 1800, schedule: 'default')]
final class TemporarySessionCleanupTask
{
    public const int RETENTION_SECONDS = 86400;
    public const int BATCH_SIZE = 500;

    public function __construct(
        private readonly HatfieldSessionRepository $sessions,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $cutoff = Clock::get()->now()->modify('-'.self::RETENTION_SECONDS.' seconds');
        $expired = $this->sessions->findTemporaryUpdatedBefore($cutoff, self::BATCH_SIZE);
        $removed = 0;
        $skipped = 0;
        foreach ($expired as $row) {
            $sessionId = (string) $row['id'];
            // Also covers the owning client having deleted it since the candidate read.
            if (!$this->sessions->isTemporaryUpdatedBefore((int) $sessionId, $cutoff)) {
                ++$skipped;
                continue;
            }
            try {
                $this->sessionStore->deleteSession($sessionId, allowMissing: true);
                ++$removed;
            } catch (\Throwable $exception) {
                // Intentional local degradation: one undeletable row must not
                // block the rest of the batch. Failures stay at the head of the
                // next run until they succeed or the batch is entirely failing.
                $this->logger->warning('temporary_session.retention_delete_failed', [
                    'component' => 'session.retention',
                    'event_type' => 'temporary_session.retention_delete_failed',
                    'run_id' => $sessionId,
                    'session_id' => $sessionId,
                    'exception' => $exception,
                ]);
            }
        }

        $this->logger->info('temporary_session.retention_completed', [
            'component' => 'session.retention',
            'event_type' => 'temporary_session.retention_completed',
            'run_id' => null,
            'session_id' => null,
            'candidate_count' => \count($expired),
            'removed_count' => $removed,
            'skipped_count' => $skipped,
        ]);
    }
}
