<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerTopology;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\OwnedProcessTree;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\SqliteQueue\Client;
use Ineersa\SqliteQueue\Exception\TransportException;
use Ineersa\SqliteQueue\Messenger\BrokerConnection;
use Ineersa\SqliteQueue\Messenger\Transport;
use Ineersa\SqliteQueue\Protocol\Limits;
use Ineersa\SqliteQueue\ValueObject\QueueName;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor
 */
final class SessionSqliteQueueBrokerSupervisorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('sqlite-queue-broker');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    public function testStartWaitsForReadyAndShutdownStopsOwnedTree(): void
    {
        $logger = new TestLogger();
        $config = $this->runtimeConfig();
        $supervisor = new SessionSqliteQueueBrokerSupervisor($logger, $config, readyTimeoutSeconds: 15.0);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-1');

        try {
            $previousEnv = $_ENV;
            $_ENV = [];
            try {
                // Empty $_ENV must not strip the inherited HOME from the broker child.
                $this->assertNotFalse(getenv('HOME'));
                $supervisor->start($paths);
            } finally {
                $_ENV = $previousEnv;
            }
            $this->assertTrue($this->brokerProcess($supervisor)->isRunning());
            $this->assertTrue($supervisor->supervise());
            $this->assertFileExists($paths->databasePath);
            $this->assertDirectoryExists($paths->endpointDirectory());
            $this->assertFileExists($paths->endpointPath);

            $stat = stat($paths->endpointDirectory());
            $this->assertNotFalse($stat);
            $this->assertSame(0, $stat['mode'] & 0o077, 'endpoint parent must be private');
            $this->assertSame(posix_geteuid(), $stat['uid']);

            $process = $this->brokerProcess($supervisor);
            $pid = $process->getPid();
            $this->assertNotNull($pid);
            $pgid = posix_getpgid($pid);
            $this->assertNotFalse($pgid);
            $this->assertNotSame(posix_getpgid(getmypid()), $pgid, 'broker posix_setsid must isolate PGID from the controller');
            $this->assertFalse($this->processCommandLineContains($pid, 'setsid'), 'launch must not require an external setsid binary');
            $driverTree = OwnedProcessTree::descendants($pid);
            $driverPids = array_column($driverTree, 'pid');
            $this->assertActualAmpWorker($driverTree);
            $this->assertNotSame([], $driverPids, 'Amp SQLite driver child must exist after ready');
            $workerSeen = false;
            foreach ($driverPids as $driverPid) {
                if ($this->processCommandLineContains($driverPid, '--internal-sqlite-worker')) {
                    $workerSeen = true;
                    break;
                }
            }
            $this->assertTrue($workerSeen, 'Amp SQLite worker must relaunch through --internal-sqlite-worker');
        } finally {
            $supervisor->shutdownUntil(hrtime(true) + 5_000_000_000);
        }

        foreach ($driverTree as $driver) {
            $this->assertFalse(OwnedProcessTree::stillAlive($driver), 'Entire Amp worker tree must exit after normal shutdown');
        }
        $this->assertFalse($this->brokerProcessAlive($supervisor));
        clearstatcache(true, $paths->endpointPath);
        $this->assertFalse(file_exists($paths->endpointPath), 'normal shutdown must remove owned socket');
        $this->assertFileExists($paths->databasePath, 'queue database must survive ordinary shutdown');
    }

    public function testClientSendRenewAndAckWithoutSecondClaim(): void
    {
        $supervisor = new SessionSqliteQueueBrokerSupervisor(new TestLogger(), $this->runtimeConfig(), readyTimeoutSeconds: 15.0);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-claims');
        $owner = null;
        $other = null;

        try {
            $supervisor->start($paths);
            $owner = Client::connect($paths->endpointPath);
            $other = Client::connect($paths->endpointPath);

            $owner->send('jobs', 'body', '{}');
            $delivery = $owner->receive('jobs');
            $this->assertNotNull($delivery);
            $deadline = $owner->keepalive($delivery->receipt);
            $this->assertGreaterThan(0, $deadline);
            $this->assertNull($other->receive('jobs'), 'active reservation must block a second claim');
            $owner->acknowledge($delivery->receipt);
            $this->assertNull($other->receive('jobs'));
        } finally {
            $owner?->close();
            $other?->close();
            $supervisor->shutdownUntil(hrtime(true) + 5_000_000_000);
        }
    }

    public function testRefuseExistingEndpointDoesNotUnlinkForeignSocketOnShutdown(): void
    {
        $logger = new TestLogger();
        $config = $this->runtimeConfig();
        $supervisor = new SessionSqliteQueueBrokerSupervisor($logger, $config);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-2');
        mkdir($paths->endpointDirectory(), 0o700, true);
        touch($paths->endpointPath);

        try {
            try {
                $supervisor->start($paths);
                $this->fail('Expected refuse of existing endpoint.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('endpoint already exists', $exception->getMessage());
            }

            // Controller catch paths call shutdown after start failures.
            $supervisor->shutdownUntil(hrtime(true) + 5_000_000_000);
            $this->assertFileExists($paths->endpointPath, 'refused foreign/pre-existing endpoint must survive shutdown');
        } finally {
            @unlink($paths->endpointPath);
            @rmdir($paths->endpointDirectory());
        }
    }

    public function testControllerOwnerEofStopsBrokerHelperAndAllowsDurableDbRestart(): void
    {
        $logger = new TestLogger();
        $config = $this->runtimeConfig();
        $first = new SessionSqliteQueueBrokerSupervisor($logger, $config, readyTimeoutSeconds: 15.0);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-owner-eof');

        $restart = new SessionSqliteQueueBrokerSupervisor($logger, $config, readyTimeoutSeconds: 15.0);
        try {
            $first->start($paths);
            $process = $this->brokerProcess($first);
            $pid = $process->getPid();
            $this->assertNotNull($pid);
            $driverTree = OwnedProcessTree::descendants($pid);
            $driverPids = array_column($driverTree, 'pid');
            $this->assertActualAmpWorker($driverTree);
            $this->assertNotSame([], $driverPids, 'Amp SQLite driver child must exist after ready');

            $ownerInput = (new \ReflectionProperty(SessionSqliteQueueBrokerSupervisor::class, 'ownerInput'))->getValue($first);
            $this->assertInstanceOf(InputStream::class, $ownerInput);
            // Hard controller death closes the owner write end without graceful shutdown.
            $ownerInput->close();

            // Safety cap only, counted by Process from its start. It must stay well above the
            // broker's own 5-second shutdown budget, which a slow disk can use up legitimately.
            $process->setTimeout(microtime(true) - $process->getStartTime() + 15.0);
            $process->wait();
            foreach ($driverTree as $driver) {
                $this->assertFalse(OwnedProcessTree::stillAlive($driver), 'Actual owned Amp tree must exit before cleanup: '.json_encode($driver));
            }

            $restartPaths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-owner-eof');
            $this->assertSame($paths->databasePath, $restartPaths->databasePath);
            $restart->start($restartPaths);
            $this->assertTrue($this->brokerProcess($restart)->isRunning(), 'durable queue DB must restart after owner EOF released lifetime locks');
        } finally {
            $restart->shutdownUntil(hrtime(true) + 5_000_000_000);
            $first->shutdownUntil(hrtime(true) + 5_000_000_000);
        }
    }

    public function testShutdownUntilHonorsSharedDeadlineEscalation(): void
    {
        $logger = new TestLogger();
        $config = $this->runtimeConfig();
        $supervisor = new SessionSqliteQueueBrokerSupervisor($logger, $config, readyTimeoutSeconds: 15.0);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-shared-deadline');

        $supervisor->start($paths);
        $process = $this->brokerProcess($supervisor);
        $this->assertTrue($process->isRunning());

        $supervisor->shutdownUntil(hrtime(true));

        // TERM may already have ended the broker before the escalation check.
        $events = array_column(array_column($logger->records, 'context'), null, 'event_type');
        $this->assertContains($events['sqlite_queue.broker.shutdown_begin']['grace_seconds'], [0, 0.0]);

        $this->assertFalse($process->isRunning());
        $this->assertFalse($this->brokerProcessAlive($supervisor));
    }

    public function testConfiguredPayloadRoundTripsOversizedExecuteLlmStepThroughAmpWorker(): void
    {
        $logger = new TestLogger();
        $config = $this->runtimeConfig();
        $required = SessionSqliteQueueBrokerTopology::requiredConnections(4, 32);
        $maxPayload = $this->configuredMaxPayload();
        $supervisor = new SessionSqliteQueueBrokerSupervisor(
            $logger,
            $config,
            readyTimeoutSeconds: 15.0,
            maxPayload: $maxPayload,
        );
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-payload');
        $serializer = new PhpSerializer();
        // Exceed both the UI bootstrap transfer budget and the original 1 MiB broker default.
        $bodyText = str_repeat('x', 8_388_608 + Limits::MAX_PAYLOAD + 64);
        $envelope = new Envelope(new ExecuteLlmStep(
            'run-payload',
            1,
            'step-payload',
            1,
            'idem-payload',
            'tools-ref',
            [new AgentMessage('user', [['type' => 'text', 'text' => $bodyText]])],
        ));
        $encoded = $serializer->encode($envelope);
        $this->assertIsString($encoded['body']);
        $headers = \array_key_exists('headers', $encoded) && \is_array($encoded['headers'])
            ? json_encode($encoded['headers'], \JSON_THROW_ON_ERROR)
            : '{}';
        $encodedBytes = \strlen($encoded['body']) + \strlen($headers);
        $this->assertGreaterThan(8_388_608 + Limits::MAX_PAYLOAD, $encodedBytes);
        $this->assertLessThanOrEqual($maxPayload, $encodedBytes);

        $transport = null;
        /** @var list<Client> $clients */
        $clients = [];
        try {
            $supervisor->start($paths, $required);
            $this->assertSame($required, $supervisor->advertisedMaxConnections());
            $this->assertSame($maxPayload, $supervisor->advertisedMaxPayload());
            $connect = static fn (): Client => Client::connect($paths->endpointPath);
            $transport = new Transport(
                new BrokerConnection($connect),
                new QueueName('llm'),
                $serializer,
                new BrokerConnection($connect),
                $paths->endpointPath,
            );
            $transport->send($envelope);
            $received = iterator_to_array($transport->get());
            $this->assertCount(1, $received);
            $message = $received[0]->getMessage();
            $this->assertInstanceOf(ExecuteLlmStep::class, $message);
            $this->assertSame($bodyText, $message->messages[0]->content[0]['text'] ?? null);
            $transport->ack($received[0]);
            $transport->close();
            $transport = null;

            for ($i = 0; $i < $required; ++$i) {
                $clients[] = Client::connect($paths->endpointPath);
            }
            $this->assertCount($required, $clients);
            $this->expectException(TransportException::class);
            Client::connect($paths->endpointPath);
        } finally {
            $transport?->close();
            foreach ($clients as $client) {
                $client->close();
            }
            $supervisor->shutdownUntil(hrtime(true) + 5_000_000_000);
        }
    }

    #[RequiresPhpExtension('zstd')]
    public function testConfiguredLlmSerializerStoresZstdFramesAndDeliversTheExactEnvelope(): void
    {
        $serializer = $this->configuredLlmSerializer();
        $supervisor = new SessionSqliteQueueBrokerSupervisor(new TestLogger(), $this->runtimeConfig(), readyTimeoutSeconds: 15.0);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-zstd');
        $messages = [];
        for ($i = 0; $i < 64; ++$i) {
            $messages[] = new AgentMessage('tool', [['type' => 'text', 'text' => str_repeat("line $i: return \$value * $i;\n", 200)]], null, null, "call-$i", 'read', ['turn' => $i]);
        }
        $envelope = new Envelope(
            new ExecuteLlmStep('run-zstd', 2, 'step-zstd', 1, 'idem-zstd', 'tools-zstd', $messages),
            [new BusNameStamp('agent.execution.bus'), new RedeliveryStamp(1)],
        );
        $native = (new PhpSerializer())->encode($envelope)['body'];

        $transport = null;
        try {
            $supervisor->start($paths);
            $connect = static fn (): Client => Client::connect($paths->endpointPath);
            $transport = new Transport(new BrokerConnection($connect), new QueueName('llm'), $serializer, new BrokerConnection($connect), $paths->endpointPath);
            $transport->send($envelope);

            $stored = (new \PDO('sqlite:'.$paths->databasePath))->query('SELECT body, headers FROM queue_payloads')->fetchAll(\PDO::FETCH_ASSOC);
            $this->assertCount(1, $stored);
            $this->assertSame(zstd_compress($native, 3), $stored[0]['body']);
            $this->assertSame(['Content-Encoding' => 'zstd'], json_decode($stored[0]['headers'], true, flags: \JSON_THROW_ON_ERROR));
            $this->assertLessThan(\strlen($native) / 10, \strlen($stored[0]['body']));

            $received = iterator_to_array($transport->get());
            $this->assertCount(1, $received);
            $this->assertEquals($envelope->getMessage(), $received[0]->getMessage());
            $this->assertEquals($envelope->all(BusNameStamp::class), $received[0]->all(BusNameStamp::class));
            $this->assertEquals($envelope->all(RedeliveryStamp::class), $received[0]->all(RedeliveryStamp::class));
            $transport->ack($received[0]);
            $this->assertSame([], iterator_to_array($transport->get()));
        } finally {
            $transport?->close();
            $supervisor->shutdownUntil(hrtime(true) + 5_000_000_000);
        }
    }

    public function testReadyEventBelowTopologyRequirementFailsClosed(): void
    {
        $logger = new TestLogger();
        $config = $this->runtimeConfig();
        $maxPayload = $this->configuredMaxPayload();
        $supervisor = new SessionSqliteQueueBrokerSupervisor(
            $logger,
            $config,
            readyTimeoutSeconds: 15.0,
            maxPayload: $maxPayload,
        );
        // Validate the synthetic frame directly; starting a real broker cannot
        // produce the mismatched budget and only adds an unrelated handshake.
        $paths = new \ReflectionProperty(SessionSqliteQueueBrokerSupervisor::class, 'paths');
        $paths->setValue($supervisor, SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-mismatch'));
        $required = new \ReflectionProperty(SessionSqliteQueueBrokerSupervisor::class, 'requiredMaxConnectionsForReady');
        $required->setValue($supervisor, 65);
        $carry = new \ReflectionProperty(SessionSqliteQueueBrokerSupervisor::class, 'stdoutCarry');
        $carry->setValue($supervisor, json_encode([
            'event' => 'ready',
            'max_payload' => $maxPayload,
            'max_connections' => 64,
        ], \JSON_THROW_ON_ERROR)."\n");

        $consume = new \ReflectionMethod(SessionSqliteQueueBrokerSupervisor::class, 'consumeReadyEvents');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('advertised max_connections=64 below required 65');
        $consume->invoke($supervisor);
    }

    public function testBrokerExitBeforeIsolationReportsItsOutputAndExitCode(): void
    {
        $script = $this->tmpDir.'/dying-broker.php';
        file_put_contents($script, "<?php fwrite(STDERR, 'Could not create server'); exit(3);");
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('path')->willReturn($script);
        $locator->method('command')->willReturn([\PHP_BINARY, $script]);
        $supervisor = new SessionSqliteQueueBrokerSupervisor(
            new TestLogger(),
            new RuntimeProcessConfig($locator, $this->tmpDir),
            readyTimeoutSeconds: 15.0,
        );

        try {
            $supervisor->start(SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-dies'));
            $this->fail('A broker that exits at once must fail startup.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('exited before process-group isolation', $exception->getMessage());
            $this->assertStringContainsString('exit_code=3', $exception->getMessage());
            $this->assertStringContainsString('stderr=Could not create server', $exception->getMessage());
        }
    }

    public function testShutdownLogsFailedMaintenanceEvenWhenBrokerExitsSuccessfully(): void
    {
        $this->assertSame($this->tmpDir, realpath($this->tmpDir));
        $script = $this->tmpDir.'/maintenance-broker.php';
        $this->assertFileDoesNotExist($script);
        $this->assertFalse(is_link($script));
        file_put_contents($script, <<<'PHP'
            <?php
            if (posix_setsid() < 0) {
                exit(1);
            }
            pcntl_sigprocmask(SIG_BLOCK, [SIGTERM]);
            fwrite(STDOUT, '{"event":"ready","max_payload":1040000,"max_connections":64}'."\n");
            if (SIGTERM !== pcntl_sigwaitinfo([SIGTERM])) {
                exit(2);
            }
            fwrite(STDERR, "unstructured diagnostic\n");
            fwrite(STDERR, '{"event":"maintenance","outcome":"failed",');
            fwrite(STDERR, '"error":"no such collation sequence: legacy"}'."\n");
            exit(0);
            PHP);
        $logger = new TestLogger();
        $supervisor = new SessionSqliteQueueBrokerSupervisor($logger, $this->runtimeConfig());
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'broker-maintenance');

        // Attach an owned fixture after its readiness handshake to isolate the shutdown boundary.
        $process = new Process([\PHP_BINARY, $script], $this->tmpDir, ['HATFIELD_SESSION_ID' => false], new InputStream(), 5.0);
        $process->start();
        try {
            $this->assertTrue($process->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_ends_with($output, "\n")));
            $pid = $process->getPid();
            $this->assertNotNull($pid);
            $process->setTimeout(null);
            new \ReflectionProperty($supervisor, 'paths')->setValue($supervisor, $paths);
        } finally {
            new \ReflectionProperty($supervisor, 'process')->setValue($supervisor, $process);
            $supervisor->shutdownUntil(hrtime(true) + 5_000_000_000);
        }

        $this->assertSame(0, $process->getExitCode());
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record['level']));
        $this->assertCount(1, $warnings);
        $this->assertSame([
            'component' => 'SessionSqliteQueueBrokerSupervisor',
            'session_id' => $paths->sessionId,
            'run_id' => $paths->sessionId,
            'pid' => $pid,
            'event_type' => 'sqlite_queue.broker.maintenance',
            'outcome' => 'failed',
            'error' => 'no such collation sequence: legacy',
        ], $warnings[0]['context']);
        $notices = array_values(array_filter($logger->records, static fn (array $record): bool => 'sqlite_queue.broker.stderr_non_json' === ($record['context']['event_type'] ?? null)));
        $this->assertCount(1, $notices);
        $this->assertSame('Syntax error', $notices[0]['context']['error']);
        $this->assertStringNotContainsString('unstructured diagnostic', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    private function runtimeConfig(): RuntimeProcessConfig
    {
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('path')->willReturn(\dirname(__DIR__, 4).'/bin/console');
        $locator->method('command')->willReturn([\PHP_BINARY, \dirname(__DIR__, 4).'/bin/console']);

        return new RuntimeProcessConfig($locator, $this->tmpDir);
    }

    private function configuredMaxPayload(): int
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $value = $kernel->getContainer()->getParameter('hatfield.sqlite_queue.max_payload');
            $this->assertIsInt($value);
            $this->assertSame(1_000_000_000, $value);

            return $value;
        } finally {
            $kernel->shutdown();
        }
    }

    private function configuredLlmSerializer(): SerializerInterface
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $locator = $kernel->getContainer()->get('test.service_container')->get('messenger.transport.serializer_locator');
            $this->assertInstanceOf(ContainerInterface::class, $locator);
            $serializer = $locator->get('llm');
            $this->assertInstanceOf(SerializerInterface::class, $serializer);

            return $serializer;
        } finally {
            $kernel->shutdown();
        }
    }

    private function brokerProcessAlive(SessionSqliteQueueBrokerSupervisor $supervisor): bool
    {
        $property = new \ReflectionProperty(SessionSqliteQueueBrokerSupervisor::class, 'process');
        $process = $property->getValue($supervisor);

        return $process instanceof Process && $process->isRunning();
    }

    private function brokerProcess(SessionSqliteQueueBrokerSupervisor $supervisor): Process
    {
        $property = new \ReflectionProperty(SessionSqliteQueueBrokerSupervisor::class, 'process');
        $process = $property->getValue($supervisor);
        $this->assertInstanceOf(Process::class, $process);

        return $process;
    }

    private function processCommandLineContains(int $pid, string $needle): bool
    {
        $cmdline = @file_get_contents('/proc/'.$pid.'/cmdline');
        if (false === $cmdline) {
            return false;
        }

        return str_contains(str_replace("\0", ' ', $cmdline), $needle);
    }

    /** @param list<array{pid:int, start:string, cmdline:string, exe:string}> $tree */
    private function assertActualAmpWorker(array $tree): void
    {
        $workers = array_filter($tree, static fn (array $row): bool => 'amp-process' === trim($row['cmdline']));
        $this->assertNotSame([], $workers, 'Actual Amp runner with rewritten process title must exist, not only its shell wrapper');
        foreach ($workers as $worker) {
            $this->assertSame(realpath(\PHP_BINARY), $worker['exe'], 'Actual source worker must execute the selected PHP interpreter');
        }
    }
}
