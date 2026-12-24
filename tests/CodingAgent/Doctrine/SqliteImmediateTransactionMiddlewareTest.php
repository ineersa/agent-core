<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Doctrine;

use Doctrine\DBAL\Connection;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\DependencyInjection\Container;

/**
 * Regression: explicit transactions use BEGIN IMMEDIATE on state.sqlite
 * (middleware registration + nested savepoint / rollback probes). Timing-lottery
 * competing-writer wait coverage was removed — restore only with a deterministic
 * barrier, never elapsed-time.
 *
 * Subprocess helpers boot APP_ENV=test and resolve each DBAL connection from the
 * container. StaticDriver::setKeepStaticConnections(false) in those subprocesses
 * avoids DAMA's static outer transaction so production outer BEGIN IMMEDIATE semantics
 * can be exercised (in-process kernel connections stay under DAMA in the parent test).
 *
 * @requires extension pdo_sqlite
 *
 * @coversNothing
 */
final class SqliteImmediateTransactionMiddlewareTest extends IsolatedKernelTestCase
{
    private string $workerScript;

    private string $workerDatabaseDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workerScript = ProjectDir::get().'/tests/CodingAgent/Doctrine/Support/SqliteImmediateTransactionKernelWorker.php';
        $this->workerDatabaseDir = TestDirectoryIsolation::createProjectTempDir('sqlite-immediate-db');
    }

    protected function tearDown(): void
    {
        try {
            TestDirectoryIsolation::removeDirectory($this->workerDatabaseDir);
        } finally {
            parent::tearDown();
        }
    }

    public function testMiddlewareIsRegisteredForDefaultSqliteConnection(): void
    {
        /** @var Container $container */
        $container = static::getContainer();

        // DoctrineBundle creates one scoped middleware child service for the tagged connection.
        $this->assertTrue(
            $container->has('Ineersa\\CodingAgent\\Infrastructure\\Doctrine\\SqliteImmediateTransactionMiddleware.default'),
            'BEGIN IMMEDIATE middleware must be wired for state.sqlite',
        );
    }

    public function testDefaultConnectionExplicitTransactionRunsInsideDamaTransaction(): void
    {
        /** @var Connection $connection */
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');

        $connection->beginTransaction();
        $connection->commit();

        $this->assertFalse($connection->isTransactionActive());
    }

    public function testConnectionsSupportNestedTransactionsViaSavepoints(): void
    {
        $this->runKernelWorker(['nested-savepoint-probe', 'default']);
    }

    public function testConnectionsRollBackOuterTransaction(): void
    {
        $this->runKernelWorker(['rollback-probe', 'default']);
    }

    /**
     * @param list<string> $args
     */
    private function runKernelWorker(array $args): void
    {
        $result = $this->runKernelWorkerProcess($args);
        $this->assertSame(0, $result['exit'], 'kernel worker stderr: '.$result['stderr']);
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, stderr: string}
     */
    private function runKernelWorkerProcess(array $args): array
    {
        // A file, so that no amount of output can block the worker.
        $errors = tmpfile();
        $this->assertIsResource($errors);
        $proc = proc_open(
            [\PHP_BINARY, $this->workerScript, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => $errors],
            $pipes,
            ProjectDir::get(),
            $this->kernelWorkerEnv(),
        );
        $this->assertIsResource($proc, 'kernel worker must start');
        // Safety cap only: the alarm interrupts the wait for a worker that does not end.
        pcntl_signal(\SIGALRM, static fn (): null => null, false);
        pcntl_alarm(10);
        $status = proc_get_status($proc);
        $ended = !$status['running'] || pcntl_waitid(\P_PID, $status['pid'], $info, \WEXITED | \WNOWAIT);
        pcntl_alarm(0);
        pcntl_signal(\SIGALRM, \SIG_DFL);
        if (!$ended) {
            proc_terminate($proc, \SIGKILL);
        }
        $exit = proc_close($proc);
        rewind($errors);

        return ['exit' => $exit, 'stderr' => ($ended ? '' : 'Killed after 10 seconds. ').stream_get_contents($errors)];
    }

    /**
     * @return array<string, string>
     */
    private function kernelWorkerEnv(): array
    {
        return array_merge($_ENV, [
            'APP_ENV' => 'test',
            'HATFIELD_CWD' => $this->isolatedCwd(),
            'HATFIELD_TEST_DATABASE_PATH' => $this->workerDatabaseDir.'/state.sqlite',
        ]);
    }
}
