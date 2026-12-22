<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\API\SQLite\ExceptionConverter;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\CLI\Session\SessionListCommand;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SessionsConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Migrations\ApplicationMigrationExecutor;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\AgentTestExecutable;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SessionListCommandTest extends IsolatedKernelTestCase
{
    private string $root;
    private string $project;

    protected function setUp(): void
    {
        // Only the catalog tests need the configured database; they call parent::setUp().
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->root)) {
                TestDirectoryIsolation::removeDirectory($this->root);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testPageContract(): void
    {
        parent::setUp();
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->insertCatalogRows($db, <<<'SQL'
            (2, '/old/place', '2026-11-20 10:00:00', '2026-11-25 04:00:00', 'RÉNAME 100%_', 'private prompt'),
            (10, '/old/./place/', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', 'Fallback 100%_'),
            (3, '/old/place/child', '2026-11-20 10:00:00', '2026-11-25 04:00:00', 'Other 100xy', NULL),
            (4, '/old/place', '2026-11-20 10:00:00', '2026-11-25 05:00:00', '', NULL)
            SQL);
        $before = $db->fetchOne('SELECT total_changes()');
        $report = $this->catalog(['limit' => '2']);
        $this->assertSame($this->isolatedCwd(), $report['scope']['cwd']);
        $this->assertSame(['4', '10'], array_column($report['sessions'], 'sessionId'));
        $this->assertSame(['Session 4', 'Fallback 100%_'], array_column($report['sessions'], 'displayTitle'));
        $this->assertSame(2, $report['nextOffset']);
        $second = $this->catalog(['limit' => '2', 'offset' => '2']);
        $this->assertSame(['3', '2'], array_column($second['sessions'], 'sessionId'));
        $this->assertNull($second['nextOffset']);
        $filtered = $this->catalog([
            'since' => '2026-11-24T23:00:00-05:00', 'until' => '2026-11-25T04:00:00.0000001Z',
            'query' => 'réname 100%_', 'limit' => '1',
        ]);
        $this->assertSame([[
            'sessionId' => '2', 'displayTitle' => 'RÉNAME 100%_', 'cwd' => '/old/place',
            'createdAt' => '2026-11-20T10:00:00Z', 'updatedAt' => '2026-11-25T04:00:00Z',
        ]], $filtered['sessions']);
        $this->assertNull($filtered['nextOffset']);
        $literal = $this->catalog(['query' => '%_']);
        $this->assertSame(['10', '2'], array_column($literal['sessions'], 'sessionId'));
        foreach (['offset' => '100', 'query' => 'private prompt', 'until' => '2026-11-25T04:00:00Z'] as $name => $value) {
            $empty = $this->catalog([$name => $value]);
            $this->assertSame([], $empty['sessions']);
            $this->assertNull($empty['nextOffset']);
        }
        $this->assertSame($before, $db->fetchOne('SELECT total_changes()'));
        $this->assertSame([], iterator_to_array(new \FilesystemIterator($this->isolatedCwd().'/.hatfield/sessions')));
        $this->assertDirectoryDoesNotExist($this->isolatedCwd().'/.hatfield/extensions');
    }

    public function testStorageMeasuresVisibleTreesBeforePaging(): void
    {
        parent::setUp();
        $db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->insertCatalogRows($db, <<<'SQL'
            (1, '/secret', '2026-11-20 10:00:00', '2026-11-25 04:00:00', 'secret title', 'secret prompt'),
            (2, '/secret', '2026-11-20 10:00:00', '2026-11-25 05:00:00', '', 'secret prompt'),
            (10, '/secret', '2026-11-20 10:00:00', '2026-11-25 05:00:00', '', NULL),
            (11, '/secret', '2026-11-20 10:00:00', '2026-11-25 05:00:00', '', NULL),
            (12, '/secret', '2026-11-20 10:00:00', '2026-11-25 05:00:00', '', NULL)
            SQL);
        $db->executeStatement('UPDATE hatfield_session SET draft = 1 WHERE id = 11');
        $db->executeStatement('UPDATE hatfield_session SET is_temporary = 1 WHERE id = 12');
        $before = $db->fetchOne('SELECT total_changes()');
        $root = $this->isolatedCwd().'/.hatfield/sessions';
        $this->assertSame($root, realpath($root));
        $files = [
            '1/events.jsonl' => 'secret', '1/artifacts/agents/a/events.jsonl' => 'abc',
            '1/messenger-queue.sqlite' => 'fake', '1/messenger-queue.sqlite-wal' => 'ab',
            '1/messenger-queue.sqlite-shm' => 'abc', '1/messenger-queue.sqlite-journal' => 'd',
            '1/runtime/tool-attachments/x/secret.txt' => 'secret',
            '1/artifacts/agents/a/runtime/tool-attachments/y/secret.txt' => 'secret',
            '1/history-index.sqlite' => '1234', '1/artifacts/agents/a/handoff.json' => 'a',
            '2/events.jsonl' => 'x', '10/events.jsonl' => 'y',
        ];
        foreach ($files as $path => $contents) {
            $dir = \dirname($root.'/'.$path);
            if (!is_dir($dir)) {
                $this->assertTrue(mkdir($dir, 0700, true));
            }
            file_put_contents($root.'/'.$path, $contents);
        }
        $first = $this->storage(['limit' => '1']);
        $this->assertStringContainsString('logical bytes', $first);
        $this->assertStringContainsString('| 1 | 36 | 6 | 3 | 10 | 12 | 5 | complete |', $first);
        $this->assertStringContainsString('Next page: --offset 1', $first);
        $last = $this->storage(['offset' => '1', 'limit' => '2']);
        $this->assertMatchesRegularExpression('/\| 10 \| 1 \| 1 \| 0 \| 0 \| 0 \| 0 \| complete \| .*?2 \| 1 \| 1 \|/', $last);
        $this->assertStringNotContainsString('Next page', $last);
        $bounded = $this->storage(['since' => '2026-11-25T04:00:00Z', 'until' => '2026-11-25T05:00:00Z']);
        $this->assertSame(1, substr_count($bounded, 'complete'));
        $this->assertSame($before, $db->fetchOne('SELECT total_changes()'));
        foreach ($files as $path => $contents) {
            $this->assertSame($contents, file_get_contents($root.'/'.$path));
        }
    }

    public function testStorageFlagsMissingTreesAndSkipsLinks(): void
    {
        parent::setUp();
        $this->insertCatalogRows(self::getContainer()->get('doctrine.dbal.default_connection'), <<<'SQL'
            (1, '/secret', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', NULL),
            (2, '/secret', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', NULL),
            (4, '/secret', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', NULL),
            (3, '/secret', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', NULL)
            SQL);
        $root = $this->isolatedCwd().'/.hatfield/sessions';
        $this->assertSame($root, realpath($root));
        $this->assertTrue(mkdir($root.'/1'));
        $this->assertTrue(mkdir($root.'/4'));
        file_put_contents($root.'/4/history-index.sqlite', 'abc');
        $this->assertTrue(mkdir($root.'/secret'));
        file_put_contents($root.'/secret/events.jsonl', 'secret');
        file_put_contents($root.'/1/events.jsonl', 'ab');
        $this->assertTrue(symlink('../secret', $root.'/1/secret'));
        $this->assertTrue(symlink('../secret/events.jsonl', $root.'/1/file'));
        $this->assertTrue(symlink('secret', $root.'/2'));
        $report = $this->storage([]);
        $this->assertStringContainsString('| 1 | 2 | 2 | 0 | 0 | 0 | 0 | incomplete |', $report);
        foreach ([2, 3] as $id) {
            $this->assertStringContainsString("| $id | 0 | 0 | 0 | 0 | 0 | 0 | incomplete |", $report);
        }
        $this->assertStringContainsString('| 4 | 3 | 0 | 0 | 0 | 0 | 3 | incomplete |', $report);
        $this->assertDirectoryDoesNotExist($root.'/3');
    }

    public function testStorageSkipsLinkedAncestorOfConfiguredRoot(): void
    {
        parent::setUp();
        $container = self::getContainer();
        $this->insertCatalogRows($container->get('doctrine.dbal.default_connection'), "(1, '/secret', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '', NULL)");
        $root = $this->isolatedCwd().'/.hatfield/sessions';
        $this->assertSame($root, realpath($root));
        $this->assertTrue(mkdir($root.'/target/sessions/1', 0700, true));
        file_put_contents($root.'/target/sessions/1/events.jsonl', 'secret');
        $this->assertTrue(symlink('target', $root.'/linked'));
        $config = new AppConfig(new TuiConfig(theme: 'test'), new LoggingConfig(), new SessionsConfig($root.'/linked/sessions'));
        $store = new HatfieldSessionStore($config, $container->get(EntityManagerInterface::class), new EventDispatcher(), new LockFactory(new InMemoryStore()));
        $rows = $store->listSessionStorage(null, null, 1, 0);
        $this->assertSame('incomplete', $rows[0]['status']);
        $this->assertSame(0, $rows[0]['total']);
    }

    public function testSparseTitleSearchPagesAcrossCandidateBatches(): void
    {
        parent::setUp();
        $tuples = [];
        for ($id = 1; $id <= 410; ++$id) {
            $title = 408 === $id ? 'RÉNAME %_' : 'Unrelated';
            $prompt = \in_array($id, [4, 204], true) ? "'Fallback Réname %_'" : 'NULL';
            if ('NULL' !== $prompt) {
                $title = '';
            }
            $tuples[] = "({$id}, '/past', '2026-11-20 10:00:00', '2026-11-25 04:00:00', '{$title}', {$prompt})";
        }
        $this->insertCatalogRows(self::getContainer()->get('doctrine.dbal.default_connection'), implode(', ', $tuples));

        $page = $this->catalog(['query' => 'réname %_', 'limit' => '1', 'offset' => '1']);
        $this->assertSame(['204'], array_column($page['sessions'], 'sessionId'));
        $this->assertSame(2, $page['nextOffset']);

        $last = $this->catalog(['query' => 'réname %_', 'limit' => '1', 'offset' => '2']);
        $this->assertSame(['4'], array_column($last['sessions'], 'sessionId'));
        $this->assertNull($last['nextOffset']);
    }

    public function testSeparateScopeAndDoctrinePathOverride(): void
    {
        $this->root = TestDirectoryIsolation::createProjectTempDir('session-list');
        $this->project = $this->root.'/project';
        $this->assertTrue(mkdir($this->project));
        $other = $this->root.'/worktree';
        foreach ([['init', '--quiet'], ['commit', '--allow-empty', '-m', 'fixture'], ['worktree', 'add', '--detach', $other]] as $args) {
            (new Process([
                'git', '-c', 'user.email=fixture@example.invalid', '-c', 'user.name=Fixture', '-c', 'core.hooksPath=/dev/null', ...$args,
            ], cwd: $this->project, env: ['HOME' => $this->root.'/home', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'], timeout: 3))->mustRun();
        }
        $db = $this->seedStore($other, "(2, '/past/worktree', '2026-11-25 04:00:00', '2026-11-25 04:00:00', 'External store', NULL)");
        $projectDb = $this->seedStore($this->project, "(2, '/past/worktree', '2026-11-25 04:00:00', '2026-11-25 04:00:00', 'Project store', NULL)");
        $before = hash_file('sha256', $db);
        $projectBefore = hash_file('sha256', $projectDb);
        $this->assertDirectoryDoesNotExist($this->project.'/.hatfield/sessions');
        $settings = $other.'/.hatfield/settings.yaml';
        $this->assertSame($this->root.'/worktree/.hatfield', realpath(\dirname($settings)));
        $this->assertFileDoesNotExist($settings);
        $this->assertFalse(is_link($settings));
        $config = "sessions:\n  path: elsewhere/sessions\n";
        file_put_contents($settings, $config);
        $project = $this->report($this->runConsole(['session:list', '--json', '--query=2']));
        $external = $this->report($this->runConsole(['session:list', '--json', '--cwd', '../worktree'], $this->project));
        $this->assertSame($this->project, $project['scope']['cwd']);
        $this->assertSame($other, $external['scope']['cwd']);
        $this->assertSame(['Project store'], array_column($project['sessions'], 'displayTitle'));
        $this->assertSame(['External store'], array_column($external['sessions'], 'displayTitle'));
        $this->assertSame(['2'], array_column($project['sessions'], 'sessionId'));
        $this->assertSame(['2'], array_column($external['sessions'], 'sessionId'));
        $this->assertSame($projectBefore, hash_file('sha256', $projectDb));
        $this->assertSame($before, hash_file('sha256', $db));
        $this->assertDirectoryDoesNotExist($this->project.'/.hatfield/sessions');
        $this->assertDirectoryDoesNotExist($this->project.'/.hatfield/extensions');

        $this->assertDirectoryDoesNotExist($other.'/elsewhere');
        $this->assertTrue(mkdir($other.'/elsewhere/sessions/2', 0700, true));
        file_put_contents($other.'/elsewhere/sessions/2/events.jsonl', 'secret');
        $storage = $this->runConsole(['session:list', '--storage', '--cwd='.$other]);
        $this->assertSame(0, $storage->getExitCode(), $storage->getErrorOutput());
        $this->assertMatchesRegularExpression('/\| +2 +\| +6 +\| +6 +\|/', $storage->getOutput());
        $this->assertStringNotContainsString('External store', $storage->getOutput());
        $this->assertDirectoryDoesNotExist($other.'/.hatfield/sessions');

        $override = $this->root.'/catalog with spaces.sqlite';
        $this->assertTrue(rename($db, $override));
        $external = $this->report($this->runConsole(['session:list', '--json', '--cwd='.$other], $this->project, [
            'APP_ENV' => 'test', 'HATFIELD_CONTROLLER_TEST_DATABASE_PATH' => $override,
        ]));
        $this->assertSame($other, $external['scope']['cwd']);
        $this->assertSame(['/past/worktree'], array_column($external['sessions'], 'cwd'));
        $this->assertSame(['External store'], array_column($external['sessions'], 'displayTitle'));
        $this->assertFileDoesNotExist($db);
        $this->assertSame($before, hash_file('sha256', $override));
        $this->assertSame($config, file_get_contents($settings));
    }

    #[TestWith([['storage' => true]])]
    #[TestWith([['storage' => true, 'json' => false, 'query' => 'secret']])]
    #[TestWith([['cwd' => 'does-not-exist']])]
    #[TestWith([['cwd' => '']])]
    #[TestWith([['since' => '2026-11-25T04:00:00']])]
    #[TestWith([['since' => '2026-02-31T04:00:00Z']])]
    #[TestWith([['since' => '']])]
    #[TestWith([['since' => '2026-11-25T04:00:00Z', 'until' => '2026-11-24T23:00:00-05:00']])]
    #[TestWith([['since' => '2026-11-26T04:00:00Z', 'until' => '2026-11-25T04:00:00Z']])]
    #[TestWith([['limit' => '0']])]
    #[TestWith([['limit' => '201']])]
    #[TestWith([['limit' => '2.0']])]
    #[TestWith([['offset' => '-1']])]
    #[TestWith([['offset' => '999999999999999999999999']])]
    #[TestWith([['offset' => '']])]
    public function testInvalidInputHasNoJson(array $options): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('getRepository');
        $store = new HatfieldSessionStore(new AppConfig(new TuiConfig(theme: 'test'), new LoggingConfig()), $em, new EventDispatcher(), new LockFactory(new InMemoryStore()));
        [$serializer, $validator] = AttributeSerializerValidatorTestFactory::create();
        $command = new SessionListCommand($store, $validator, $serializer, new ApplicationMigrationExecutor($this->createStub(Connection::class), new NullLogger()), new NullLogger());
        $errors = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($errors);
        $output->expects($this->never())->method('writeln');
        $output->expects($this->never())->method('write');
        $this->assertSame(Command::INVALID, $command($output, ...($options + ['json' => true])));
        $this->assertNotSame('', $errors->fetch());
    }

    #[TestWith([['--json']])]
    #[TestWith([[]])]
    #[TestWith([['--storage']])]
    public function testUnreadableOlderStoreNeedsMigrationAndStaysUnchanged(array $options): void
    {
        // The last version before hatfield_session.draft, as in the reported stores.
        $db = $this->olderStore('Version20261128023418');
        $before = hash_file('sha256', $db);

        $process = $this->runConsole(['session:list', ...$options]);

        $this->assertNeedsMigration($process, 'no such column: draft');
        $this->assertSame($before, hash_file('sha256', $db));
    }

    public function testStoreWithoutTablesNeedsMigrationAndGetsNoTable(): void
    {
        $db = $this->olderStore(null);

        $this->assertNeedsMigration($this->runConsole(['session:list', '--json']), 'no such table: hatfield_session');

        clearstatcache();
        $this->assertSame(0, filesize($db));
    }

    public function testReadableOlderStoreIsListed(): void
    {
        // Version20261222002817 is pending but does not affect the catalog columns.
        $db = $this->olderStore('Version20261220204427');
        $this->mustRunConsole(['dbal:run-sql', "INSERT INTO hatfield_session (id, cwd, created_at, updated_at, name) VALUES (7, '/past', '2026-11-25 04:00:00', '2026-11-25 04:00:00', 'Older store')"]);
        $before = hash_file('sha256', $db);

        $report = $this->report($this->runConsole(['session:list', '--json']));

        $this->assertSame(['Older store'], array_column($report['sessions'], 'displayTitle'));
        $this->assertSame($before, hash_file('sha256', $db));
    }

    public function testDatabaseErrorOnMigratedStoreIsNotReportedAsMigration(): void
    {
        $this->olderStore('latest');
        $this->mustRunConsole(['dbal:run-sql', 'ALTER TABLE hatfield_session RENAME TO elsewhere']);

        $this->assertPlainFailure(1, 'no such table: hatfield_session');
    }

    public function testUnreadableFileKeepsItsOwnError(): void
    {
        file_put_contents($this->olderStore(null), str_repeat('not a database ', 100));

        // The console exits with the driver's error code.
        $this->assertPlainFailure(26, 'file is not a database');
    }

    public function testLockTimeoutWithPendingMigrationsKeepsItsOwnError(): void
    {
        $locked = (new ExceptionConverter())->convert(PdoDriverException::new(new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked')), null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willThrowException($locked);
        $store = new HatfieldSessionStore(new AppConfig(new TuiConfig(theme: 'test'), new LoggingConfig()), $em, new EventDispatcher(), new LockFactory(new InMemoryStore()));
        // The stubbed connection has no versions table, so migrations are pending.
        $migrations = new ApplicationMigrationExecutor($this->createStub(Connection::class), new NullLogger());
        $this->assertTrue($migrations->hasPendingMigrations());
        [$serializer, $validator] = AttributeSerializerValidatorTestFactory::create();
        $command = new SessionListCommand($store, $validator, $serializer, $migrations, new NullLogger());

        $this->expectExceptionObject($locked);
        $this->expectException(LockWaitTimeoutException::class);
        $command(new BufferedOutput(), json: true);
    }

    private function assertNeedsMigration(Process $process, string $databaseError): void
    {
        $this->assertSame(3, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString('The project database needs migration. Start hatfield once in '.$this->project.' to migrate it.', $process->getErrorOutput());
        $this->assertStringContainsString($databaseError, $process->getErrorOutput());
    }

    private function assertPlainFailure(int $exitCode, string $databaseError): void
    {
        $process = $this->runConsole(['session:list', '--json']);
        $this->assertSame($exitCode, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString($databaseError, $process->getErrorOutput());
        $this->assertStringNotContainsString('needs migration', $process->getErrorOutput());
    }

    /** Creates the project store migrated up to $version, or an empty one, and returns its path. */
    private function olderStore(?string $version): string
    {
        $this->root = TestDirectoryIsolation::createProjectTempDir('session-list');
        $this->project = $this->root.'/project';
        $db = $this->project.'/.hatfield/state.sqlite';
        $this->assertTrue(mkdir(\dirname($db), 0700, true));
        if (null === $version) {
            $this->assertTrue(touch($db));
        } else {
            $this->mustRunConsole(['doctrine:migrations:migrate', '--no-interaction', 'latest' === $version ? $version : 'DoctrineMigrations\\'.$version]);
        }

        return $db;
    }

    /** @param list<string> $options */
    private function mustRunConsole(array $options): void
    {
        $process = $this->runConsole($options);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
    }

    private function storage(array $options): string
    {
        $container = self::getContainer();
        $command = new SessionListCommand($container->get(HatfieldSessionStore::class), $container->get(ValidatorInterface::class), $container->get(SerializerInterface::class), $container->get(ApplicationMigrationExecutor::class), new NullLogger());
        $output = new BufferedOutput();
        $this->assertSame(Command::SUCCESS, $command($output, ...(['storage' => true] + $options)));
        $report = $output->fetch();
        $this->assertStringNotContainsString('secret', $report);
        $this->assertStringNotContainsString($this->isolatedCwd(), $report);

        return preg_replace('/\s+/', ' ', $report);
    }

    private function insertCatalogRows(Connection $db, string $tuples): void
    {
        $db->executeStatement('INSERT INTO hatfield_session (id, cwd, created_at, updated_at, name, prompt) VALUES '.$tuples);
    }

    private function catalog(array $options): array
    {
        $container = self::getContainer();
        $command = new SessionListCommand($container->get(HatfieldSessionStore::class), $container->get(ValidatorInterface::class), $container->get(SerializerInterface::class), $container->get(ApplicationMigrationExecutor::class), new NullLogger());
        $output = new BufferedOutput();
        $this->assertSame(Command::SUCCESS, $command($output, ...(['json' => true] + $options)));

        return json_decode($output->fetch(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function seedStore(string $project, string $tuples): string
    {
        $dir = $project.'/.hatfield';
        $this->assertTrue(mkdir($dir));
        $migrate = $this->runConsole(['doctrine:migrations:migrate', '--no-interaction'], $project);
        $this->assertSame(0, $migrate->getExitCode(), $migrate->getErrorOutput().$migrate->getOutput());
        $seed = $this->runConsole(['dbal:run-sql', 'INSERT INTO hatfield_session (id, cwd, created_at, updated_at, name, prompt) VALUES '.$tuples], $project);
        $this->assertSame(0, $seed->getExitCode(), $seed->getErrorOutput().$seed->getOutput());

        return $dir.'/state.sqlite';
    }

    /**
     * @param list<string>          $options
     * @param array<string, string> $env
     */
    private function runConsole(array $options, ?string $cwd = null, array $env = []): Process
    {
        $process = new Process([
            ...AgentTestExecutable::sourceConsoleCommand(), ...$options,
        ], cwd: $cwd ?? $this->project, env: $env + [
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'HOME' => $this->root.'/home',
            'HATFIELD_CACHE_DIR' => $this->root.'/fixture-cache',
            'XDG_CACHE_HOME' => $this->root.'/cache',
        ], timeout: 6);
        $process->run();

        return $process;
    }

    /** @return array{version: int, scope: array{cwd: string}, sessions: list<array<string, string>>, nextOffset: ?int} */
    private function report(Process $process): array
    {
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame('', $process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
