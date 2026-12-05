<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Session\Event\SessionDeletedEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\TemporarySessionCleanupTask;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * @covers \Ineersa\CodingAgent\Session\TemporarySessionCleanupTask
 */
final class TemporarySessionCleanupTaskTest extends IsolatedKernelTestCase
{
    private ClockInterface $previousClock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousClock = Clock::get();
        Clock::set(new MockClock('2026-12-05 12:00:00'));
    }

    protected function tearDown(): void
    {
        Clock::set($this->previousClock);
        parent::tearDown();
    }

    public function testRetentionRemovesOnlyTemporarySessionsOlderThanOneDay(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $logger = new TestLogger();
        $expiredKept = $store->createSession('expired kept');
        $expiredTemporary = $store->createSession('expired temporary', temporary: true);
        $expiredDraft = $store->createSession(draft: true, temporary: true);
        Clock::get()->sleep(23 * 3600);
        $freshTemporary = $store->createSession('fresh temporary', temporary: true);

        // Exactly one day old is still inside the retention window.
        Clock::get()->sleep(3600);
        (new TemporarySessionCleanupTask($repository, $store, $logger))();

        $this->assertNotNull($store->findSession($expiredTemporary));

        Clock::get()->sleep(1);
        (new TemporarySessionCleanupTask($repository, $store, $logger))();

        $this->assertNull($store->findSession($expiredTemporary));
        $this->assertNull($store->findSession($expiredDraft));
        $this->assertDirectoryDoesNotExist($store->resolveSessionsBasePath().'/'.$expiredTemporary);
        $this->assertDirectoryDoesNotExist($store->resolveSessionsBasePath().'/'.$expiredDraft);
        $this->assertNotNull($store->findSession($expiredKept), 'Ordinary sessions are never retention targets');
        $this->assertNotNull($store->findSession($freshTemporary));
        $this->assertSame([
            ['candidate_count' => 0, 'removed_count' => 0],
            ['candidate_count' => 2, 'removed_count' => 2],
        ], array_map(
            static fn (array $record): array => array_intersect_key($record['context'], ['candidate_count' => true, 'removed_count' => true]),
            $logger->records,
        ));
    }

    public function testUndeletableSessionsAreLoggedIndividuallyAndRetriedOnTheNextRun(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Root bypasses the filesystem permission contract.');
        }
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $logger = new TestLogger();
        $task = new TemporarySessionCleanupTask($repository, $store, $logger);
        $first = $store->createSession('expired temporary', temporary: true);
        $second = $store->createSession('blocked temporary', temporary: true);
        Clock::get()->sleep(86401);
        // Same permission contract as HatfieldSessionStoreTest: only these isolated
        // session directories and their base are made non-writable, then restored.
        $base = $store->resolveSessionsBasePath();
        $baseMode = fileperms($base) & 0o777;
        foreach ([$first, $second] as $id) {
            file_put_contents($base.'/'.$id.'/blocked', 'fixture');
            chmod($base.'/'.$id, 0o500);
        }
        chmod($base, 0o500);
        try {
            $task();
        } finally {
            chmod($base, $baseMode);
            foreach ([$first, $second] as $id) {
                chmod($base.'/'.$id, 0o700);
            }
        }

        // Each failure carries its session and the original exception; one failure never stops the batch.
        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'temporary_session.retention_delete_failed' === $record['message'],
        ));
        $this->assertSame([$first, $second], array_map(static fn (array $record): string => $record['context']['session_id'], $warnings));
        $this->assertSame('warning', $warnings[0]['level']);
        $this->assertInstanceOf(IOException::class, $warnings[0]['context']['exception']);
        $completed = end($logger->records);
        $this->assertSame('temporary_session.retention_completed', $completed['message']);
        $this->assertSame(2, $completed['context']['candidate_count']);
        $this->assertSame(0, $completed['context']['removed_count']);
        $this->assertNotNull($store->findSession($first), 'A failed removal keeps the row, the record that the session is temporary');

        // The kept rows are the next run's candidates again, and succeed once removable.
        $task();

        $completed = end($logger->records);
        $this->assertSame(2, $completed['context']['candidate_count']);
        $this->assertSame(2, $completed['context']['removed_count']);
        $this->assertNull($store->findSession($first));
        $this->assertNull($store->findSession($second));
        $this->assertDirectoryDoesNotExist($base.'/'.$first);
        $this->assertDirectoryDoesNotExist($base.'/'.$second);
    }

    public function testACandidateRefreshedByAcceptedInputDuringAnEarlierDeletionIsKept(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $repository = self::getContainer()->get(HatfieldSessionRepository::class);
        $logger = new TestLogger();
        $first = $store->createSession('expired temporary', temporary: true);
        $second = $store->createSession('refreshed temporary', temporary: true);
        Clock::get()->sleep(86401);
        // Accepted input lands in the second candidate while the first one's
        // deletion is still publishing its extension notification.
        $refresh = static function () use ($repository, $second): void {
            $repository->recordActivity($second, Clock::get()->now());
        };
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(SessionDeletedEvent::class, $refresh);
        try {
            (new TemporarySessionCleanupTask($repository, $store, $logger))();
        } finally {
            $dispatcher->removeListener(SessionDeletedEvent::class, $refresh);
        }

        $this->assertNull($store->findSession($first));
        $this->assertNotNull($store->findSession($second), 'A session that received input is no longer expired');
        $completed = end($logger->records);
        $this->assertSame(2, $completed['context']['candidate_count']);
        $this->assertSame(1, $completed['context']['removed_count']);
        $this->assertSame(1, $completed['context']['skipped_count']);
    }

    public function testTaskRunsEveryThirtyMinutesOnTheDefaultSchedule(): void
    {
        $attribute = (new \ReflectionClass(TemporarySessionCleanupTask::class))->getAttributes(AsPeriodicTask::class)[0]->getArguments();

        $this->assertSame(1800, $attribute['frequency']);
        $this->assertSame('default', $attribute['schedule']);
        $this->assertInstanceOf(TemporarySessionCleanupTask::class, self::getContainer()->get(TemporarySessionCleanupTask::class));
    }
}
