<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessCompletionPoller;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessControllerSessionLifecycleListener;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Controller lifecycle stops scoped jobs; only permanent deletion removes evidence.
 */
#[CoversClass(BackgroundProcessControllerSessionLifecycleListener::class)]
#[CoversClass(ControllerSessionStartingEvent::class)]
#[CoversClass(ControllerSessionShutdownEvent::class)]
final class BackgroundProcessControllerSessionLifecycleListenerTest extends IsolatedKernelTestCase
{
    private string $tmpDir;
    private ProcessStore $store;
    private ProcessLifecycle $lifecycle;
    private BackgroundProcessManager $manager;
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('bg-controller-lifecycle');
        $config = new BackgroundProcessConfig(storageDir: $this->tmpDir, stopGraceSeconds: 0);
        $logger = new TestLogger();
        $this->store = static::getContainer()->get(ProcessStore::class);
        $this->lifecycle = new ProcessLifecycle($config, $logger, new LockFactory(new FlockStore()), TestProcessRuntime::source());
        $this->manager = new BackgroundProcessManager($this->store, $this->lifecycle, $config, $logger);
        $this->registerListener($logger);
    }

    protected function tearDown(): void
    {
        $this->manager->shutdownCleanup();
        TestDirectoryIsolation::removeDirectory($this->tmpDir);

        parent::tearDown();
    }

    #[Test]
    public function startingEventStopsParentAndChildAndRetainsEvidence(): void
    {
        ChildRunFixture::create(static::getContainer(), 'parent-run', 'child-artifact', 'child-run', 'scout');

        $parent = $this->startAccepted('parent-run', 'parent');
        $child = $this->startAccepted('child-run', 'child');
        $foreign = $this->startAccepted('foreign-run', 'foreign');
        $unsafe = $this->createUnsafeAccepted('parent-run');

        $this->dispatcher->dispatch(new ControllerSessionStartingEvent('parent-run'));
        $this->dispatcher->dispatch(new ControllerSessionStartingEvent('parent-run'));

        $this->assertTrue(null !== $this->store->snapshot($parent['id']));
        $this->assertTrue(null !== $this->store->snapshot($child['id']));
        $this->assertFileExists($parent['log']);
        $this->assertFileExists($child['status']);
        $this->assertFalse($this->lifecycle->isAlive($parent['pid']));
        $this->assertFalse($this->lifecycle->isAlive($child['pid']));

        $this->assertTrue(null !== $this->store->snapshot($foreign['id']));
        $this->assertFileExists($foreign['log']);
        $this->assertTrue($this->lifecycle->isAlive($foreign['pid']));
        $this->assertTrue(null !== $this->store->snapshot($unsafe['id']));
        $this->assertFileExists($unsafe['log']);

        // Retention covers durable row/sidecars only. Stop the intentionally
        // retained foreign OS process so the QA leak guard stays clean.
        $this->manager->stopByRecordId($foreign['id'], 'foreign-run');
    }

    #[Test]
    public function permanentDeletionRemovesOnlyScopedEvidence(): void
    {
        $accepted = $this->startAccepted('shutdown-run', 'shutdown');
        $foreign = $this->startAccepted('foreign-run', 'foreign');

        $this->dispatcher->dispatch(new ControllerSessionShutdownEvent('shutdown-run', permanentDeletion: true));
        $this->dispatcher->dispatch(new ControllerSessionShutdownEvent('shutdown-run', permanentDeletion: true));

        $this->assertFalse(null !== $this->store->snapshot($accepted['id']));
        $this->assertFileDoesNotExist($accepted['log']);
        $this->assertFileDoesNotExist($accepted['status']);
        $this->assertFileDoesNotExist($accepted['pid_file']);
        $this->assertTrue(null !== $this->store->snapshot($foreign['id']));
        $this->assertFileExists($foreign['log']);
        $this->manager->stopByRecordId($foreign['id'], 'foreign-run');
        // OS liveness after stop is covered by ProcessLifecycleTest and
        // BackgroundProcessManagerTest; this case owns session-scoped row/sidecar cleanup.
    }

    /**
     * Each job exits by itself only after both received TERM. Stopping one job
     * to the end before signalling the next leaves the first to be killed.
     */
    #[Test]
    #[TestWith(['starting'])]
    #[TestWith(['shutdown'])]
    #[TestWith(['deletion'])]
    public function everyJobIsSignalledBeforeAnyIsWaitedFor(string $phase): void
    {
        $this->useStopGrace(5);
        $first = $this->startTrapped('first', 'touch "$DIR/first"; until [ -e "$DIR/second" ]; do sleep 0.02; done; touch "$DIR/first-done"; exit 7');
        $second = $this->startTrapped('second', 'touch "$DIR/second"; until [ -e "$DIR/first" ]; do sleep 0.02; done; touch "$DIR/second-done"; exit 7');

        $this->dispatcher->dispatch(match ($phase) {
            'starting' => new ControllerSessionStartingEvent('trapped-run'),
            'shutdown' => new ControllerSessionShutdownEvent('trapped-run'),
            'deletion' => new ControllerSessionShutdownEvent('trapped-run', permanentDeletion: true),
        });

        $this->assertFalse($this->lifecycle->isAlive($first['pid']));
        $this->assertFalse($this->lifecycle->isAlive($second['pid']));
        $this->assertFileExists($this->tmpDir.'/first-done', 'The first job was killed before the second was signalled.');
        $this->assertFileExists($this->tmpDir.'/second-done');
    }

    #[Test]
    public function shutdownKillsJobsThatIgnoreTermAtItsDeadline(): void
    {
        $this->useStopGrace(5);
        $first = $this->startTrapped('first', '');
        $second = $this->startTrapped('second', '');

        $startedAt = hrtime(true);
        $this->dispatcher->dispatch(new ControllerSessionShutdownEvent('trapped-run', deadlineNanoseconds: hrtime(true)));
        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        $this->assertFalse($this->lifecycle->isAlive($first['pid']));
        $this->assertFalse($this->lifecycle->isAlive($second['pid']));
        $this->assertLessThan(5.0, $elapsedSeconds, 'An expired shutdown deadline must not wait for the stop grace.');
    }

    private function useStopGrace(int $seconds): void
    {
        $config = new BackgroundProcessConfig(storageDir: $this->tmpDir, stopGraceSeconds: $seconds);
        $logger = new TestLogger();
        $this->lifecycle = new ProcessLifecycle($config, $logger, new LockFactory(new FlockStore()), TestProcessRuntime::source());
        $this->manager = new BackgroundProcessManager($this->store, $this->lifecycle, $config, $logger);
        $this->registerListener($logger);
    }

    private function registerListener(TestLogger $logger): void
    {
        $listener = new BackgroundProcessControllerSessionLifecycleListener(
            static::getContainer()->get(BackgroundProcessCompletionPoller::class),
            $this->store,
            $this->manager,
            $logger,
        );
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addListener(ControllerSessionStartingEvent::class, $listener->onSessionStarting(...));
        $this->dispatcher->addListener(ControllerSessionShutdownEvent::class, $listener->onSessionShutdown(...));
    }

    /**
     * Start an accepted job and return once its TERM trap is installed.
     *
     * @return array{id: int, pid: int, log: string, status: string, pid_file: string}
     */
    private function startTrapped(string $name, string $onTerm): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $address = (string) stream_socket_get_name($server, false);
        $command = \sprintf(
            'DIR=%s; trap %s TERM; exec 3<>/dev/tcp/127.0.0.1/%s; exec 3>&-; while :; do sleep 0.05; done',
            escapeshellarg($this->tmpDir),
            escapeshellarg($onTerm),
            substr($address, strrpos($address, ':') + 1),
        );
        try {
            $job = $this->startAccepted('trapped-run', $name, $command);
            $this->assertIsResource(stream_socket_accept($server, 5), 'The job connects after it installed its trap.');

            return $job;
        } finally {
            fclose($server);
        }
    }

    /**
     * @return array{id: int, pid: int, log: string, status: string, pid_file: string}
     */
    private function startAccepted(string $sessionId, string $prefix, string $command = 'exec sleep 30'): array
    {
        $toolCallId = $prefix.'-tool';
        $result = $this->manager->start($command, $sessionId, $toolCallId, backgroundRequested: true);
        $id = $this->store->recordIdForStatusPath($result->statusPath, $sessionId);
        $this->assertNotNull($id);
        $candidate = $this->manager->resolveBackgroundAcceptance($result->statusPath, $sessionId);
        $this->assertNotNull($candidate);
        $this->manager->acceptResolvedBackground($candidate);

        return [
            'id' => $id,
            'pid' => $result->pid,
            'log' => $result->logPath,
            'status' => $result->statusPath,
            'pid_file' => preg_replace('/\.status$/', '.pid', $result->statusPath) ?? ($result->statusPath.'.pid'),
        ];
    }

    /**
     * @return array{id: int, log: string}
     */
    private function createUnsafeAccepted(string $sessionId): array
    {
        $unsafeDir = $this->tmpDir.'/nested';
        mkdir($unsafeDir);
        $logPath = $unsafeDir.'/unsafe.log';
        $statusPath = $unsafeDir.'/unsafe.status';
        file_put_contents($logPath, 'output');
        file_put_contents($statusPath, '0');
        file_put_contents($unsafeDir.'/unsafe.pid', '999999');
        $id = $this->store->insertRecord([
            'pid' => 999999,
            'pgid' => null,
            'session_id' => $sessionId,
            'command' => 'fixture',
            'log_path' => $logPath,
            'status_path' => $statusPath,
            'started_at' => new \DateTimeImmutable(),
        ]);
        $entity = BackgroundProcessFixture::record(self::getContainer(), $id);
        $this->assertNotNull($entity);
        BackgroundProcessFixture::finish($entity, 0, new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        // Finished fixtures cannot use native acceptance; stamp accepted_at directly.
        $this->assertTrue($this->store->acceptLocal($id, $sessionId));

        return ['id' => $id, 'log' => $logPath];
    }
}
