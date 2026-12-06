<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Config\BashToolConfig;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessCompletionPoller;
use Ineersa\CodingAgent\Runtime\Controller\BackgroundProcessControllerSessionLifecycleListener;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\BackgroundProcessFixture;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\TestProcessRuntime;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Arguments\BashArgumentsDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\OutputCap;
use Ineersa\CodingAgent\Tool\ToolRuntime;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/** Native execution/replay proofs. Socket barriers hold commands without scheduling races. */
final class BackgroundProcessManagerTest extends IsolatedKernelTestCase
{
    private string $directory;
    private string $runId;
    private ProcessStore $store;
    private BackgroundProcessManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = TestDirectoryIsolation::createProjectTempDir('bash-native-replay');
        $this->assertSame($this->directory, realpath($this->directory));
        $this->runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('native replay');
        $this->store = self::getContainer()->get(ProcessStore::class);
        $this->manager = $this->newManager();
    }

    protected function tearDown(): void
    {
        // A manager that launched nothing holds no launch handle, so it observes each row's current
        // record even when a case replaced that row under one status path.
        $observer = $this->newManager();
        foreach ($this->store->sessionSnapshots($this->runId) as $record) {
            $this->manager->stopByRecordId($record->id, $this->runId);
            // A zero-grace stop can return before an accepted row is finished: its terminal native
            // observation finishes it, and a synthetic stop marker is none.
            $this->awaitObservedExit($observer, $record->statusPath, $this->runId, $record->pid);
            $this->assertTrue($this->manager->cleanupFinishedRecord($record->id, $this->runId));
        }
        $this->manager->cleanupSessionSidecars([$this->runId]);
        // The class shares one kernel while the database rolls back, so the next case reuses
        // this run ID. Discard the end observations this cleanup published to the shared sink.
        iterator_to_array(self::getContainer()->get(InMemoryRuntimeEventSink::class)->drain($this->runId));
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNativeBackgroundAcceptanceEmitsOnceAndNotAtLaunch(bool $initiallyBackgrounded): void
    {
        [$server, $command] = $this->blockedCommand();
        $peer = null;
        $old = getenv('HATFIELD_CONSUMER_STDOUT_EVENTS');
        putenv('HATFIELD_CONSUMER_STDOUT_EVENTS=0');
        try {
            $sink = self::getContainer()->get(InMemoryRuntimeEventSink::class);
            $launch = $this->manager->start($command, $this->runId, 'job', backgroundRequested: $initiallyBackgrounded, invocationKey: 'job');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $this->assertSame([], iterator_to_array($sink->drain($this->runId)));
            if (!$initiallyBackgrounded) {
                $this->assertTrue($this->manager->requestBackground($this->runId, $this->store->sessionSnapshots($this->runId)[0]->id, 'job'));
                $this->assertSame([], iterator_to_array($sink->drain($this->runId)));
            }
            $candidate = $this->manager->resolveBackgroundAcceptance($launch->statusPath, $this->runId);
            $this->assertNotNull($candidate);
            $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
            $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
            $events = iterator_to_array($sink->drain($this->runId));
            $this->assertCount(1, $events);
            $this->assertSame('background_job.started', $events[0]->type);
            $this->assertSame(0, $events[0]->seq);
            $this->assertSame(['job_id' => 'bash:'.$this->store->sessionSnapshots($this->runId)[0]->id, 'owner_run_id' => $this->runId], $events[0]->payload);
        } finally {
            putenv(false === $old ? 'HATFIELD_CONSUMER_STDOUT_EVENTS' : 'HATFIELD_CONSUMER_STDOUT_EVENTS='.$old);
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNativePollingRetainsIdentityButRefreshesAcceptance(bool $persisted): void
    {
        [$server, $command] = $this->blockedCommand();
        $peer = null;
        $launch = null;
        try {
            $launch = $this->manager->start($command, $this->runId, $persisted ? 'poll' : null, invocationKey: $persisted ? 'poll' : null);
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $sql = self::getContainer()->get('test.sql_logger');
            $sql->records = [];
            for ($i = 0; $i < 8; ++$i) {
                $this->assertFalse($this->manager->observeNativeByStatusPath($launch->statusPath, $this->runId)?->accepted);
            }
            $queries = array_column(array_column($sql->records, 'context'), 'sql');
            $this->assertCount($persisted ? 8 : 0, $queries);
            foreach ($queries as $query) {
                $this->assertStringContainsString('WHERE id =', $query);
                $this->assertStringNotContainsString('status_path =', $query);
            }
            if ($persisted) {
                $record = $this->store->sessionSnapshots($this->runId)[0];
                $sql->records = [];
                $this->manager->refreshRecords([$record]);
                $selects = array_filter($sql->records, static fn (array $entry): bool => str_starts_with($entry['context']['sql'] ?? '', 'SELECT'));
                $this->assertCount(2, $selects, 'Observe and supervision read current state without a discarded final snapshot.');
                $this->assertTrue($this->store->acceptLocal($record->id, $this->runId));
                $this->assertTrue($this->manager->observeNativeByStatusPath($launch->statusPath, $this->runId)?->accepted);
            }
        } finally {
            if (null !== $launch) {
                $this->manager->releaseNativeInvocation($launch->statusPath);
            }
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testOrdinaryOutputAndCompletedIntentReplay(): void
    {
        $marker = $this->directory.'/execution-count';
        $command = 'printf x >> '.escapeshellarg($marker).'; printf ordinary-output';
        $this->assertSame('ordinary-output', $this->invoke($this->manager, $command)->structuredContent['output']);
        $listener = $this->sessionListener();
        $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId));
        $listener->onSessionStarting(new ControllerSessionStartingEvent($this->runId));
        $this->assertSame('ordinary-output', $this->invoke($this->newManager(), $command)->structuredContent['output']);
        $this->assertSame('x', file_get_contents($marker));
        $records = $this->store->sessionSnapshots($this->runId);
        $this->assertCount(1, $records);
        $this->assertSame(0, $records[0]->exitCode);
        $this->assertFileExists($records[0]->logPath);
        $this->assertFileExists($records[0]->statusPath);
        // A crash before the SQL insert must retain the same native evidence too.
        $this->assertTrue(BackgroundProcessFixture::delete(self::getContainer(), $records[0]->id));
        $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId));
        $listener->onSessionStarting(new ControllerSessionStartingEvent($this->runId));
        $this->assertSame('ordinary-output', $this->invoke($this->newManager(), $command)->structuredContent['output']);
        $this->assertSame('x', file_get_contents($marker));

        $listener->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId, permanentDeletion: true));
        $this->assertSame([], $this->store->sessionSnapshots($this->runId));
        $this->assertFileDoesNotExist($records[0]->logPath);
        $this->assertFileDoesNotExist($records[0]->statusPath);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRunningIntentReattachesWithoutSecondLaunch(bool $aliasedDirectory): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        try {
            $deadline = hrtime(true) + 30_000_000_000;
            $first = $this->manager->start($command, $this->runId, 'call', $deadline, invocationKey: 'same-intent');
            $this->assertSame($deadline, $first->deadlineNanoseconds, 'Fresh launch retains the exact supplied deadline.');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer, 'The child connects after recording its launch.');
            $other = $this->newManager(storageDir: $aliasedDirectory ? $this->directory.'/./bg' : null);
            $second = $other->start($command, $this->runId, 'call', hrtime(true) + 60_000_000_000, invocationKey: 'same-intent');
            $this->assertSame($first->pid, $second->pid);
            $this->assertSame(ProcessLifecycle::canonicalSidecarPath($first->statusPath), ProcessLifecycle::canonicalSidecarPath($second->statusPath));
            $this->assertSame($first->deadlineNanoseconds, $second->deadlineNanoseconds);
            $this->assertSame('x', file_get_contents($marker));
            $this->assertCount(1, $this->store->sessionSnapshots($this->runId));
            $this->assertSame(1, $other->shutdownCleanup());
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testBackgroundAcknowledgmentIsDurableWithoutOwnerReceipt(): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        try {
            $acknowledgment = $this->invoke($this->manager, $command, true);
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $this->assertSame('backgrounded', $acknowledgment->structuredContent['state']);
            $records = $this->store->backgroundSnapshots($this->runId);
            $this->assertCount(1, $records, 'No owner bus or receipt is involved.');
            $this->assertNotNull($records[0]->backgroundedAt);
            $this->assertSame(0, $this->manager->shutdownCleanup());
            $other = $this->newManager();
            $this->assertSame($acknowledgment->structuredContent, $this->invoke($other, $command, true)->structuredContent);
            $this->assertSame(0, $other->shutdownCleanup(), 'Replayed acceptance never takes foreground ownership.');
            $this->assertSame('x', file_get_contents($marker));
            $this->sessionListener()->onSessionShutdown(new ControllerSessionShutdownEvent($this->runId));
            $stopped = $this->store->sessionSnapshots($this->runId);
            $this->assertCount(1, $stopped);
            $this->assertNotNull($stopped[0]->finishedAt);
            $this->assertFileExists($stopped[0]->logPath);
            $this->assertFileExists($stopped[0]->statusPath);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testLaunchWithoutSqlRowIsRecoveredFromItsNativeClaim(): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        try {
            $first = $this->manager->start($command, $this->runId, 'call', hrtime(true) + 30_000_000_000, invocationKey: 'same-intent');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $id = $this->store->recordIdForStatusPath($first->statusPath, $this->runId);
            $this->assertNotNull($id);
            $this->assertTrue(BackgroundProcessFixture::delete(self::getContainer(), $id));
            $other = $this->newManager();
            $recovered = $other->start($command, $this->runId, 'call', hrtime(true) + 30_000_000_000, invocationKey: 'same-intent');
            $this->assertSame($first->pid, $recovered->pid);
            $this->assertSame('x', file_get_contents($marker));
            $records = $this->store->sessionSnapshots($this->runId);
            $this->assertCount(1, $records);
            $this->assertSame(filemtime(substr($first->statusPath, 0, -7).'.pid'), $records[0]->startedAt?->getTimestamp());
            $other->shutdownCleanup();
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    #[TestWith(['cancel'])]
    #[TestWith(['timeout'])]
    #[TestWith(['release'])]
    #[TestWith(['reap'])]
    #[TestWith(['observe'])]
    public function testOverlappingDeliveryPreservesOtherDeliveryAcceptance(string $mode): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        $other = $this->newManager();
        $key = json_encode([1, 'step', 'call'], \JSON_THROW_ON_ERROR);
        try {
            $first = $this->manager->start($command, $this->runId, 'call', hrtime(true) - 1, invocationKey: $key);
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $second = $other->start($command, $this->runId, 'call', invocationKey: $key);
            $this->assertSame($first->pid, $second->pid);
            $accept = function () use ($first): void {
                $candidate = $this->manager->resolveBackgroundAcceptance($first->statusPath, $this->runId);
                $this->assertNotNull($candidate);
                $this->assertTrue($this->manager->acceptResolvedBackground($candidate));
            };
            if (\in_array($mode, ['cancel', 'timeout'], true)) {
                $token = $this->createStub(CancellationTokenInterface::class);
                // Acceptance happens after the second delivery's observation but
                // before its foreground cancellation/timeout decision.
                $checks = 0;
                $token->method('isCancellationRequested')->willReturnCallback(static function () use ($accept, $mode, &$checks): bool {
                    if (1 === ++$checks) {
                        return false; // ToolRuntime's pre-start checkpoint.
                    }
                    $accept();

                    return 'cancel' === $mode;
                });
                $accessor = new StackToolExecutionContextAccessor();
                $tool = new BashTool($other, $accessor, new ToolRuntime($accessor), new NullLogger(), self::getContainer()->get(ToolPayloadStoreInterface::class), self::getContainer()->get(OutputCap::class), new BashToolConfig());
                $ack = $accessor->with(new ToolContext($this->runId, 1, 'call', 'bash', $token, 30, stepId: 'step'), static fn () => $tool(new BashArgumentsDTO(command: $command)));
                $this->assertSame(['state' => 'backgrounded', 'pid' => $first->pid], $ack->structuredContent);
            } else {
                $accept();
                if ('release' === $mode) {
                    $other->releaseNativeInvocation($second->statusPath);
                } elseif ('reap' === $mode) {
                    $this->assertSame(0, $other->shutdownCleanup());
                } else {
                    $this->assertTrue($other->observeNativeByStatusPath($second->statusPath, $this->runId)?->accepted);
                }
            }
            $this->assertSame(0, $other->shutdownCleanup());
            $this->assertSame('x', file_get_contents($marker));
            $record = $this->manager->findByStatusPath($first->statusPath, $this->runId);
            $this->assertNotNull($record);
            $this->assertNotNull($record->backgroundedAt);
            $this->assertNull($record->finishedAt);
            $this->manager->stopByRecordId($record->id, $this->runId);
            $this->assertNotNull($this->manager->findByRecordId($record->id, $this->runId)?->finishedAt);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
            $other->shutdownCleanup();
            $this->manager->shutdownCleanup();
        }
    }

    public function testForegroundStopPreventsStaleCandidateAcceptance(): void
    {
        [$server, $command] = $this->blockedCommand();
        $peer = null;
        $other = $this->newManager();
        try {
            $first = $this->manager->start($command, $this->runId, 'call', invocationKey: 'stop-first');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $other->start($command, $this->runId, 'call', invocationKey: 'stop-first');
            $candidate = $this->manager->resolveBackgroundAcceptance($first->statusPath, $this->runId);
            $this->assertNotNull($candidate);
            $cancel = $this->createStub(CancellationTokenInterface::class);
            $cancel->method('isCancellationRequested')->willReturn(true);
            $this->assertFalse($this->manager->acceptResolvedBackground($candidate, $cancel));
            $this->assertTrue($other->stopForegroundByStatusPath($first->statusPath, $this->runId));
            $this->assertFalse($this->manager->acceptResolvedBackground($candidate));
            $this->assertNull($this->manager->findByStatusPath($first->statusPath, $this->runId)?->backgroundedAt);
        } finally {
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
            $other->shutdownCleanup();
            $this->manager->shutdownCleanup();
        }
    }

    public function testSessionSweepFindsNestedLaunchWithoutOriginalManager(): void
    {
        [$server, $command] = $this->blockedCommand();
        $peers = [];
        $foreign = 'other-session';
        $child = 'owned-child';
        try {
            $local = $this->manager->start($command, $this->runId);
            $peers[] = stream_socket_accept($server, 2);
            $this->assertIsResource($peers[0]);
            $other = $this->manager->start($command, $foreign);
            $peers[] = stream_socket_accept($server, 2);
            $this->assertIsResource($peers[1]);
            $nested = $this->manager->start($command, $child);
            $peers[] = stream_socket_accept($server, 2);
            $this->assertIsResource($peers[2]);
            $this->assertSame([], $this->store->sessionSnapshots($this->runId));
            $this->assertSame([], $this->store->sessionSnapshots($foreign));
            $sweeper = $this->newManager();
            $this->assertSame(0, $sweeper->cleanupSessionSidecars([$this->runId, $child]));
            foreach ([[$local, $this->runId], [$nested, $child]] as [$owned, $sessionId]) {
                $this->awaitObservedExit($this->manager, $owned->statusPath, $sessionId, $owned->pid);
            }
            $foreignObservation = $this->manager->observeNativeByStatusPath($other->statusPath, $foreign);
            $this->assertNotNull($foreignObservation);
            $this->assertNull($foreignObservation->finishedAt);
            $this->manager->releaseNativeInvocation($local->statusPath);
            $this->assertFileDoesNotExist($local->statusPath);
        } finally {
            foreach ($peers as $peer) {
                if (\is_resource($peer)) {
                    fclose($peer);
                }
            }
            fclose($server);
            $this->manager->shutdownCleanup();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBatchedSidecarSweepIsScopedAndContinuesAfterUnsafeEvidence(bool $permanentDeletion): void
    {
        $this->assertSame(0, $this->manager->cleanupSessionSidecars([]));
        $storage = $this->directory.'/bg';
        mkdir($storage);
        $prefixes = [];
        foreach ([$this->runId, 'owned-child', 'foreign-run'] as $runId) {
            $prefix = $storage.'/'.hash('sha256', $runId).'-'.hash('sha256', 'invocation');
            $prefixes[$runId] = $prefix;
            file_put_contents($prefix.'.log', 'completed output');
            file_put_contents($prefix.'.status', '0');
            file_put_contents($prefix.'.pid', $runId === $this->runId ? 'invalid' : '2147483647');
        }
        // This unrelated lookalike is not a native invocation name.
        $lookalike = $storage.'/'.hash('sha256', 'owned-child').'-invalid.pid';
        file_put_contents($lookalike, 'invalid');

        $this->assertSame(1, $this->manager->cleanupSessionSidecars([$this->runId, 'owned-child'], $permanentDeletion));

        $this->assertFileExists($prefixes[$this->runId].'.pid');
        $this->assertFileExists($prefixes['foreign-run'].'.pid');
        $this->assertFileExists($lookalike);
        foreach (['.pid', '.status', '.log'] as $suffix) {
            if ($permanentDeletion) {
                $this->assertFileDoesNotExist($prefixes['owned-child'].$suffix);
            } else {
                $this->assertFileExists($prefixes['owned-child'].$suffix);
            }
        }
    }

    public function testInsertFailureStopsOwnedLaunchAndRetainsReplayEvidence(): void
    {
        $fifo = $this->directory.'/insert-release';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        $command = 'read -r release < '.escapeshellarg($fifo);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("CREATE TEMP TRIGGER reject_bash_insert BEFORE INSERT ON background_process BEGIN SELECT RAISE(FAIL, 'injected launch insert failure'); END");
        try {
            try {
                $this->manager->start($command, $this->runId, 'call', invocationKey: 'failed-insert');
                $this->fail('The database trigger must reject insertion.');
            } catch (DbalException $error) {
                $this->assertStringContainsString('injected launch insert failure', $error->getMessage());
            }
        } finally {
            $connection->executeStatement('DROP TRIGGER reject_bash_insert');
        }
        $pidFiles = glob($this->directory.'/bg/*.pid');
        $this->assertIsArray($pidFiles);
        $this->assertCount(1, $pidFiles);
        $pid = (int) file_get_contents($pidFiles[0]);
        $status = substr($pidFiles[0], 0, -4).'.status';
        $lifecycle = new ProcessLifecycle(new BackgroundProcessConfig(storageDir: $this->directory.'/bg'), new NullLogger(), new LockFactory(new FlockStore()), TestProcessRuntime::source());
        $this->assertFalse($lifecycle->isAlive($pid), 'Failed storage must not leave an owned foreground process running.');
        $this->assertFileExists(substr($pidFiles[0], 0, -4).'.log');
        $this->assertSame([], $this->store->sessionSnapshots($this->runId));
        $replay = $this->newManager()->start($command, $this->runId, 'call', invocationKey: 'failed-insert');
        $this->assertSame($pid, $replay->pid, 'Retry must recover the stopped execution, never launch again.');
        $this->assertSame($status, $replay->statusPath);
        $this->assertCount(1, $this->store->sessionSnapshots($this->runId));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAcceptedLaunchSurvivesThrowingLogger(bool $recordCandidate): void
    {
        [$server, $command, $marker] = $this->blockedCommand();
        $peer = null;
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message): void {
            if ('background_process.marked_backgrounded' === $message) {
                throw new \RuntimeException('injected acceptance logging failure');
            }
        });
        $manager = $this->newManager($logger);
        try {
            $launch = $manager->start($command, $this->runId, 'call', invocationKey: 'accepted-logger');
            $peer = stream_socket_accept($server, 2);
            $this->assertIsResource($peer);
            $candidate = $manager->resolveBackgroundAcceptance($launch->statusPath, $this->runId);
            $this->assertNotNull($candidate);
            if ($recordCandidate) {
                $candidate['kind'] = 'record';
                $candidate['recordId'] = $this->store->recordIdForStatusPath($launch->statusPath, $this->runId);
                $this->assertNotNull($candidate['recordId']);
            }
            try {
                $manager->acceptResolvedBackground($candidate);
                $this->fail('Acceptance logging must throw.');
            } catch (\RuntimeException $error) {
                $this->assertSame('injected acceptance logging failure', $error->getMessage());
            }
            $manager->releaseNativeInvocation($launch->statusPath);
            $this->assertSame(0, $manager->shutdownCleanup());
            $other = $this->newManager();
            $replay = $other->start($command, $this->runId, 'call', invocationKey: 'accepted-logger');
            $this->assertTrue($replay->accepted);
            $this->assertSame($launch->pid, $replay->pid);
            $this->assertSame(0, $other->shutdownCleanup());
            $this->assertSame('x', file_get_contents($marker));
            $this->assertNull($this->store->sessionSnapshots($this->runId)[0]->finishedAt);
        } finally {
            foreach ($this->store->sessionSnapshots($this->runId) as $record) {
                $manager->stopByRecordId($record->id, $this->runId);
            }
            $manager->shutdownCleanup();
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    private function sessionListener(): BackgroundProcessControllerSessionLifecycleListener
    {
        return new BackgroundProcessControllerSessionLifecycleListener(self::getContainer()->get(BackgroundProcessCompletionPoller::class), $this->store, $this->manager, new NullLogger());
    }

    /**
     * Zero grace can return after signaling but before the wrapper exits.
     * A synthetic stop marker is not a terminal native observation, so keep observing
     * until the wrapper's exit is proven before asserting anything about its row.
     * The deadline is only a safety cap: the observation synchronizes, never time.
     * $manager must know the launch: the launching manager is the only one that knows
     * a launch without a durable row, while one that launched nothing resolves the
     * row's current record instead of through a handle that may name a replaced record.
     */
    private function awaitObservedExit(BackgroundProcessManager $manager, string $statusPath, string $sessionId, ?int $pid): void
    {
        $observation = null;
        $deadline = hrtime(true) + 2_000_000_000;
        while (true) {
            $observation = $manager->observeNativeByStatusPath($statusPath, $sessionId);
            $this->assertNotNull($observation);
            if (null !== $observation->finishedAt) {
                return;
            }
            // Decide on a fresh observation: a yield made first could outlive the deadline after an exit.
            if (hrtime(true) >= $deadline) {
                break;
            }
            \Amp\delay(0.01);
        }
        $this->assertNotNull($observation->finishedAt, 'Owned wrapper did not exit: '.$pid);
    }

    private function newManager(?LoggerInterface $logger = null, ?string $storageDir = null): BackgroundProcessManager
    {
        $config = new BackgroundProcessConfig(storageDir: $storageDir ?? $this->directory.'/bg', stopGraceSeconds: 0);
        $lifecycle = new ProcessLifecycle($config, new NullLogger(), new LockFactory(new FlockStore()), TestProcessRuntime::source());

        return new BackgroundProcessManager($this->store, $lifecycle, $config, $logger ?? new NullLogger());
    }

    private function invoke(BackgroundProcessManager $manager, string $command, bool $backgrounded = false): ToolResult
    {
        $accessor = new StackToolExecutionContextAccessor();
        $tool = new BashTool($manager, $accessor, new ToolRuntime($accessor), new NullLogger(), self::getContainer()->get(ToolPayloadStoreInterface::class), self::getContainer()->get(OutputCap::class), new BashToolConfig(pollIntervalMicros: 1_000));

        return $accessor->with(
            new ToolContext($this->runId, 1, 'call', 'bash', new NullCancellationToken(), 30, stepId: 'step'),
            static fn () => $tool(new BashArgumentsDTO(command: $command, backgrounded: $backgrounded)),
        );
    }

    /** @return array{resource, string, string} */
    private function blockedCommand(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $address = stream_socket_get_name($server, false);
        $this->assertIsString($address);
        $port = substr($address, strrpos($address, ':') + 1);
        $marker = $this->directory.'/execution-count';
        $command = 'printf x >> '.escapeshellarg($marker).'; exec 3<>/dev/tcp/127.0.0.1/'.$port.'; IFS= read -r release <&3; printf released';

        return [$server, $command, $marker];
    }
}
