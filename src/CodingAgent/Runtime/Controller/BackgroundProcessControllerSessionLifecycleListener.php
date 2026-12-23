<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Controller;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Stops session processes while retaining their execution evidence for replay.
 *
 * Shutdown handles the ordinary end of controller ownership. Starting repairs
 * rows and exact sidecars left behind when a prior controller crashed.
 */
final class BackgroundProcessControllerSessionLifecycleListener
{
    public function __construct(
        private readonly BackgroundProcessCompletionPoller $completionPoller,
        private readonly ProcessStore $store,
        private readonly BackgroundProcessManager $manager,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: ControllerSessionStartingEvent::class)]
    public function onSessionStarting(ControllerSessionStartingEvent $event): void
    {
        $this->cleanup($event->sessionId, 'starting');
    }

    #[AsEventListener(event: ControllerSessionShutdownEvent::class)]
    public function onSessionShutdown(ControllerSessionShutdownEvent $event): void
    {
        // Consumers stop first and can use up the whole deadline. Jobs still share
        // one second to clean up after TERM; the parent's 7s stop budget covers it.
        $deadlineNanoseconds = null === $event->deadline ? null
            : hrtime(true) + (int) (max(1.0, $event->deadline - microtime(true)) * 1_000_000_000);
        $this->cleanup($event->sessionId, 'shutdown', $event->permanentDeletion, $deadlineNanoseconds);
    }

    private function cleanup(string $controllerSessionId, string $phase, bool $permanentDeletion = false, ?int $deadlineNanoseconds = null): void
    {
        $startedAt = hrtime(true);
        $cleaned = 0;
        $failed = 0;
        $scopeCount = 0;

        try {
            $sessionIds = $this->completionPoller->resolveOwnedSessionIds($controllerSessionId);
        } catch (\Throwable $exception) {
            ++$failed;
            $sessionIds = [$controllerSessionId];
            $this->logger->warning('background_process.session_cleanup_child_scope_failed', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.session_cleanup_child_scope_failed',
                'lifecycle_phase' => $phase,
                'exception_class' => $exception::class,
                'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
            ]);
        }

        $records = [];
        foreach ($sessionIds as $sessionId) {
            ++$scopeCount;
            try {
                array_push($records, ...$this->store->sessionSnapshots($sessionId));
            } catch (\Throwable $exception) {
                ++$failed;
                $this->logger->warning('background_process.session_cleanup_scope_failed', [
                    'component' => 'tool.background_process',
                    'event_type' => 'background_process.session_cleanup_scope_failed',
                    'lifecycle_phase' => $phase,
                    'scope_kind' => $sessionId === $controllerSessionId ? 'parent' : 'child',
                    'exception_class' => $exception::class,
                    'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
                ]);
            }
        }

        // Signal every job before waiting for any: the manager keeps the grace
        // deadline of each signalled job, so the second pass waits one shared grace.
        foreach ([false, true] as $waitForExit) {
            foreach ($records as $index => $entity) {
                $sessionId = $entity->sessionId;
                try {
                    if (null === $entity->finishedAt) {
                        $this->manager->stopByRecordId($entity->id, $sessionId, $waitForExit, $deadlineNanoseconds);
                    }
                    if (!$waitForExit) {
                        continue;
                    }

                    if ($permanentDeletion && !$this->manager->cleanupFinishedRecord($entity->id, $sessionId)) {
                        ++$failed;
                        $this->logger->warning('background_process.session_cleanup_row_failed', [
                            'component' => 'tool.background_process',
                            'event_type' => 'background_process.session_cleanup_row_failed',
                            'lifecycle_phase' => $phase,
                            'scope_kind' => $sessionId === $controllerSessionId ? 'parent' : 'child',
                            'failure_kind' => 'sidecar_validation',
                        ]);

                        continue;
                    }

                    ++$cleaned;
                } catch (\Throwable $exception) {
                    // A job that could not be signalled is reported once and not waited for.
                    unset($records[$index]);
                    ++$failed;
                    $this->logger->warning('background_process.session_cleanup_row_failed', [
                        'component' => 'tool.background_process',
                        'event_type' => 'background_process.session_cleanup_row_failed',
                        'lifecycle_phase' => $phase,
                        'scope_kind' => $sessionId === $controllerSessionId ? 'parent' : 'child',
                        'failure_kind' => 'operation_exception',
                        'exception_class' => $exception::class,
                        'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
                    ]);
                }
            }
        }

        try {
            $failed += $this->manager->cleanupSessionSidecars($sessionIds, $permanentDeletion, $deadlineNanoseconds);
        } catch (\Throwable $exception) {
            ++$failed;
            $this->logger->warning('background_process.session_cleanup_scan_failed', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.session_cleanup_scan_failed',
                'session_id' => $controllerSessionId,
                'run_id' => $controllerSessionId,
                'lifecycle_phase' => $phase,
                'exception_class' => $exception::class,
                'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
            ]);
        }

        $this->logger->info('background_process.session_cleanup_completed', [
            'component' => 'tool.background_process',
            'event_type' => 'background_process.session_cleanup_completed',
            'session_id' => $controllerSessionId,
            'run_id' => $controllerSessionId,
            'duration_ms' => (hrtime(true) - $startedAt) / 1_000_000,
            'lifecycle_phase' => $phase,
            'scope_count' => $scopeCount,
            'cleaned_count' => $cleaned,
            'failed_count' => $failed,
        ]);
    }
}
