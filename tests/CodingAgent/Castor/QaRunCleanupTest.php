<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Thesis: finalizing or starting a QA run deletes only the temporary scopes
 * that finished runs of this checkout recorded. Unrecorded, foreign, active and
 * uncertain runs keep theirs, and caller paths are never touched.
 */
final class QaRunCleanupTest extends TestCase
{
    private const string ID = 'qa-20260101-000000-%d-%08x';

    private string $work;
    private string $base;
    private Filesystem $fs;

    protected function setUp(): void
    {
        require_once ProjectDir::get().'/.castor/shared.php';
        $this->fs = new Filesystem();
        $this->work = TestDirectoryIsolation::createProjectTempDir('qa-checkout');
        $this->base = TestDirectoryIsolation::createOsTempDir('qa-base');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->work);
        TestDirectoryIsolation::removeDirectory($this->base);
    }

    public function testCompletedRunsReleaseTheirScopeAndTenReportsStay(): void
    {
        $scopes = [];
        foreach (range(1, 12) as $number) {
            $id = \sprintf(self::ID, $number, $number);
            $scopes[] = $this->allocate($id);
            $this->complete($id, $number);
        }
        $active = \sprintf(self::ID, getmypid(), 98);
        $activeScope = $this->allocate($active, $this->namespace());
        $invalid = \sprintf(self::ID, 99, 99);
        $invalidScope = $this->allocate($invalid);
        $this->fs->dumpFile($this->report($invalid).'/.completed', 'invalid');
        // What a caller or an older run left in the checkout is not disposable.
        $kept = [$this->work.'/var/test/app_test-'.$active.'.sqlite', $this->work.'/.hatfield/cache-'.$active.'/marker', $this->base.'/unrelated'];
        foreach ($kept as $file) {
            $this->fs->dumpFile($file, 'kept');
        }

        \CastorTasks\prune_completed_qa_reports($this->work);
        \CastorTasks\prune_completed_qa_reports($this->work);

        foreach ($scopes as $scope) {
            $this->assertDirectoryDoesNotExist($scope);
            $this->assertFileDoesNotExist(substr($scope, 0, -2));
        }
        $this->assertDirectoryDoesNotExist($this->report(\sprintf(self::ID, 1, 1)));
        $this->assertDirectoryDoesNotExist($this->report(\sprintf(self::ID, 2, 2)));
        $this->assertDirectoryExists($this->report(\sprintf(self::ID, 3, 3)));
        foreach ([$activeScope, $invalidScope, $this->report($active), $this->report($invalid)] as $directory) {
            $this->assertDirectoryExists($directory);
        }
        foreach ($kept as $file) {
            $this->assertFileExists($file);
        }
    }

    /** Records that do not prove ownership: another checkout, another run, a link, the base itself. */
    #[TestWith(['checkout'])]
    #[TestWith(['run'])]
    #[TestWith(['symlink'])]
    #[TestWith(['base'])]
    public function testUnprovenRecordIsNotDeletionAuthority(string $case): void
    {
        $id = \sprintf(self::ID, 1, 1);
        $scope = $this->allocate($id);
        $record = $this->report($id).'/.os-temp';
        $anchor = substr($scope, 0, -2);
        match ($case) {
            'checkout' => $this->fs->dumpFile($record, json_encode([$this->work.'-other', $anchor], \JSON_THROW_ON_ERROR)),
            'run' => $this->fs->rename($this->report($id), $this->report($id = \sprintf(self::ID, 1, 2))),
            'symlink' => [$this->fs->rename($scope, $scope.'.moved'), $this->fs->symlink($scope.'.moved', $scope)],
            'base' => $this->fs->dumpFile($record, json_encode([$this->work, $this->base], \JSON_THROW_ON_ERROR)),
        };
        $this->complete($id, 1);

        \CastorTasks\prune_completed_qa_reports($this->work);

        $this->assertFileExists($scope.'/data');
        $this->assertFileExists($anchor);
        $this->assertDirectoryExists($this->report($id));
    }

    public function testInterruptedRunIsReclaimedOnlyWhenItsOwnerIsProvablyGone(): void
    {
        $gone = $this->deadPid();
        $namespace = $this->namespace();
        $interrupted = \sprintf(self::ID, $gone, 1);
        $scope = $this->allocate($interrupted, $namespace);
        $kept = [
            'existing, possibly reused pid' => $this->allocate(\sprintf(self::ID, getmypid(), 2), $namespace),
            'sandboxed run' => $this->allocate(\sprintf(self::ID, $gone, 3), 'pid:[1]'),
            'record without a namespace' => $this->allocate(\sprintf(self::ID, $gone, 4)),
        ];
        $surviving = \sprintf(self::ID, $gone, 5);
        $kept['surviving worker'] = $this->allocate($surviving, $namespace);
        $input = new InputStream();
        $worker = new Process([\PHP_BINARY, '-r', 'echo "ready"; fgets(STDIN);'], null, ['HATFIELD_QA_RUN_ID' => $surviving], $input, 5);
        try {
            $worker->start();
            $this->assertTrue($worker->waitUntil(static fn ($type, $output) => str_contains($output, 'ready')));

            \CastorTasks\prune_completed_qa_reports($this->work);

            $this->assertDirectoryDoesNotExist($scope);
            $this->assertDirectoryExists($this->report($interrupted), 'The report of a killed run is evidence.');
            foreach ($kept as $why => $directory) {
                $this->assertDirectoryExists($directory, $why);
            }
        } finally {
            $input->close();
            $worker->wait();
        }
        \CastorTasks\prune_completed_qa_reports($this->work);
        $this->assertDirectoryDoesNotExist($kept['surviving worker'], 'Reclaimed once its worker stopped.');
    }

    public function testRunIsKeptWhenItsOnlySurvivorIsThePruningProcess(): void
    {
        $id = \sprintf(self::ID, $this->deadPid(), 1);
        $scope = $this->allocate($id, $this->namespace());
        $prune = 'require $argv[1]."/vendor/autoload.php"; require $argv[1]."/.castor/shared.php"; CastorTasks\prune_completed_qa_reports($argv[2]);';

        (new Process([\PHP_BINARY, '-r', $prune, ProjectDir::get(), $this->work], null, ['HATFIELD_QA_RUN_ID' => $id]))->mustRun();
        $this->assertFileExists($scope.'/data');

        (new Process([\PHP_BINARY, '-r', $prune, ProjectDir::get(), $this->work]))->mustRun();
        $this->assertDirectoryDoesNotExist($scope);
    }

    public function testInterruptedRemovalIsFinishedByALaterRun(): void
    {
        $id = \sprintf(self::ID, $this->deadPid(), 1);
        $scope = $this->allocate($id, $this->namespace());
        $this->fs->remove($scope);

        \CastorTasks\prune_completed_qa_reports($this->work);

        $this->assertFileDoesNotExist(substr($scope, 0, -2));
    }

    public function testAnyRunThatReclaimsKeepsTheCopyTheOwnerAskedFor(): void
    {
        $asked = \sprintf(self::ID, 1, 1);
        $other = \sprintf(self::ID, 2, 2);
        $askedScope = $this->allocate($asked, keep: true);
        $otherScope = $this->allocate($other);
        $this->complete($asked, 1);
        $this->complete($other, 2);

        \CastorTasks\prune_completed_qa_reports($this->work, $other);

        $this->assertFileExists($this->report($asked).'/diagnostics/'.basename($askedScope).'/data');
        $this->assertDirectoryDoesNotExist($askedScope);
        $this->assertDirectoryDoesNotExist($this->report($other).'/diagnostics');
        $this->assertDirectoryDoesNotExist($otherScope);
    }

    public function testAnotherRunThatCannotBeReclaimedDoesNotFailThisOne(): void
    {
        if (0 === posix_getuid()) {
            $this->markTestSkipped('Root ignores directory permissions.');
        }
        $stuck = \sprintf(self::ID, 1, 1);
        $current = \sprintf(self::ID, 2, 2);
        $stuckScope = $this->allocate($stuck);
        $currentScope = $this->allocate($current);
        $this->complete($stuck, 1);
        $this->complete($current, 2);
        chmod($stuckScope, 0o500);
        try {
            \CastorTasks\prune_completed_qa_reports($this->work, $current);
            $this->assertDirectoryDoesNotExist($currentScope);
            $this->assertFileExists($stuckScope.'/data');

            $this->expectException(IOException::class);
            \CastorTasks\prune_completed_qa_reports($this->work, $stuck);
        } finally {
            chmod($stuckScope, 0o700);
        }
    }

    public function testTestProcessUsesOnlyTheRunScope(): void
    {
        $scope = \CastorTasks\qa_os_temporary_directory((string) getenv('HATFIELD_QA_RUN_ID'), ProjectDir::get());
        $this->assertNotNull($scope);
        $this->assertSame($scope, sys_get_temp_dir());
        foreach (['HOME', 'HATFIELD_CACHE_DIR', 'HATFIELD_TEST_DATABASE_PATH'] as $name) {
            $this->assertStringStartsWith($scope.'/', (string) getenv($name), $name);
        }
        $this->assertStringStartsWith($scope.'/', $this->work);
        $this->assertFileExists((string) getenv('HATFIELD_TEST_DATABASE_PATH'));
    }

    public function testMissingSpaceOrTemporaryRootIsReportedWithoutFallback(): void
    {
        $helpers = ProjectDir::get().'/.castor/helpers.php';
        try {
            \CastorTasks\assert_qa_temporary_space($this->base, \PHP_INT_MAX >> 21);
            $this->fail('No file system is this large.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($this->base, $e->getMessage());
            $this->assertStringContainsString('TMPDIR', $e->getMessage());
        }
        foreach ([$this->base.'/missing' => 'is missing or not writable', ProjectDir::get() => 'must be outside the checkout'] as $temporary => $message) {
            $process = new Process([\PHP_BINARY, '-r', 'require $argv[1]."/vendor/autoload.php"; require $argv[2]; CastorTasks\qa_system_temporary_base($argv[1]);', ProjectDir::get(), $helpers], null, ['TMPDIR' => $temporary]);
            $this->assertNotSame(0, $process->run());
            $this->assertStringContainsString($message, $process->getOutput().$process->getErrorOutput());
        }
    }

    public function testPharStagingUsesTheRunScopeOrTheGivenParent(): void
    {
        $this->fs->dumpFile($this->base.'/source-other/kept', 'kept');
        $scope = \CastorTasks\qa_os_temporary_directory((string) getenv('HATFIELD_QA_RUN_ID'), ProjectDir::get());
        foreach ([[null, $scope], ['', $scope], [$this->base, $this->base]] as [$override, $parent]) {
            $staging = \CastorTasks\allocate_phar_staging($override);
            $this->assertSame($parent, \dirname($staging->path));
            $this->fs->dumpFile($staging->path.'/data', 'data');
            $staging->remove();
            $this->assertDirectoryDoesNotExist($staging->path);
        }
        $this->assertStringEqualsFile($this->base.'/source-other/kept', 'kept');
    }

    /** The system temporary directory is behind a symlink here, as on macOS. */
    public function testFailedPharBuildOutsideARunLeavesNeitherStagingNorArtifact(): void
    {
        $temporary = $this->base.'/temporary';
        $this->fs->dumpFile($temporary.'/unrelated', 'kept');
        $this->fs->symlink($temporary, $this->base.'/link');
        $artifact = $this->base.'/hatfield.phar';
        $this->fs->dumpFile($artifact, 'previous build');
        $this->fs->dumpFile(\CastorTasks\phar_freshness_marker_path($artifact), 'previous marker');
        $composer = $this->base.'/composer';
        $this->fs->dumpFile($composer, "#!/bin/sh\npwd -P > ".escapeshellarg($this->base.'/staging')."\necho 'controlled composer failure'\nexit 1\n");
        $this->fs->chmod($composer, 0o700);

        $process = new Process([\PHP_BINARY, '-r', 'require $argv[1]."/vendor/autoload.php"; require $argv[1]."/.castor/helpers.php"; CastorTasks\phar_compile($argv[1]);', ProjectDir::get()], null, [
            'TMPDIR' => $this->base.'/link', 'HATFIELD_QA_RUN_ID' => false, 'HATFIELD_PHAR_STAGING_DIR' => false,
            'HATFIELD_PHAR_PATH' => $artifact, 'HATFIELD_PHAR_BOX_BIN' => $composer, 'COMPOSER_BIN' => $composer,
        ]);

        $this->assertNotSame(0, $process->run());
        $this->assertStringContainsString('controlled composer failure', $process->getOutput().$process->getErrorOutput());
        $this->assertMatchesRegularExpression('#^'.preg_quote($temporary, '#').'/qa-pid-\d+-[a-f0-9]{16}/source-[a-f0-9]{16}\n$#D', (string) file_get_contents($this->base.'/staging'));
        $this->assertSame(['.', '..', 'unrelated'], scandir($temporary));
        $this->assertFileDoesNotExist($artifact);
        $this->assertFileDoesNotExist(\CastorTasks\phar_freshness_marker_path($artifact));
    }

    #[TestWith(['standalone'])]
    #[TestWith(['exit'])]
    #[TestWith(['exception'])]
    public function testPreflightFailureFinalizesOwnedScopesWithoutDiscardingFailure(string $mode): void
    {
        require_once ProjectDir::get().'/.castor/shared.php';
        require_once ProjectDir::get().'/.castor/qa_tmux.php';
        $root = ProjectDir::get();
        $filesystem = new Filesystem();
        $input = new InputStream();
        $process = new Process([
            \CastorTasks\castor_cli_executable(), '--castor-file='.$root.'/tests/CodingAgent/Fixtures/CastorPreflightFailure.php',
            'preflight-failure', '--mode='.$mode,
        ], $root, ['HATFIELD_KEEP_TMP' => '1', 'HATFIELD_SESSION_ID' => false, 'HATFIELD_CACHE_DIR' => $this->base.'/caller-cache', 'HATFIELD_TEST_DATABASE_PATH' => $this->base.'/override.sqlite']);
        $process->setTimeout(5);
        $process->setInput($input);
        $id = null;
        try {
            $process->start();
            $this->assertTrue($process->waitUntil(static fn ($type, $output) => str_contains($output, 'ALLOCATED')));
            $this->assertTrue($process->isRunning());
            $this->assertSame(1, preg_match('/^ALLOCATED (.+)$/m', $process->getOutput(), $match));
            [$id, $os, $database, $cache] = json_decode($match[1], true, flags: \JSON_THROW_ON_ERROR);
            $report = $root.'/var/reports/'.$id;
            $standalone = 'standalone' === $mode;
            // Standalone tasks keep caller paths; a full check never uses them.
            $this->assertSame($standalone ? $this->base.'/override.sqlite' : $os.'/db/app_test.sqlite', $database);
            $this->assertSame($standalone ? $this->base.'/caller-cache' : $os.'/cache', $cache);
            $this->assertDirectoryExists($cache);
            $this->assertSame(0o700, fileperms($os) & 0o777, 'Other users share the temporary base.');
            $this->fs->dumpFile($this->base.'/override.sqlite', 'caller');
            $marker = $report.'/.os-temp';
            $allocation = (string) file_get_contents($marker);
            \CastorTasks\prune_completed_qa_reports($root);
            $this->assertDirectoryExists($os, 'An allocation without consumer completion is not deletion authority.');
            try {
                $filesystem->remove($marker);
                $filesystem->symlink($os.'/proof.txt', $marker);
                $this->assertNull(\CastorTasks\qa_os_temporary_directory($id, $root));
                $filesystem->remove($marker);
                $filesystem->dumpFile($marker, json_encode([$root, \dirname($os)], \JSON_THROW_ON_ERROR));
                $this->assertNull(\CastorTasks\qa_os_temporary_directory($id, $root), 'The external base is not the allocated scope.');
                $filesystem->dumpFile($marker, $allocation);
                $filesystem->rename($os, $os.'.saved');
                $filesystem->symlink($os.'.saved', $os);
                $this->assertNull(\CastorTasks\qa_os_temporary_directory($id, $root), 'Symlinked scopes are not deletion authority.');
            } finally {
                $filesystem->remove($marker);
                $filesystem->dumpFile($marker, $allocation);
                if (is_dir($os.'.saved')) {
                    $filesystem->remove($os);
                    $filesystem->rename($os.'.saved', $os);
                }
            }
            $input->close();
            $process->wait();
            $this->assertSame(1, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('controlled preflight failure', $process->getOutput().$process->getErrorOutput());
            $this->assertFileExists($report.'/.completed');
            $this->assertFileExists($report.'/preflight.log');
            $this->assertFileExists($report.'/diagnostics/'.basename($os).'/proof.txt');
            $this->assertDirectoryDoesNotExist($os);
            $this->assertFileDoesNotExist(substr($os, 0, -2));
            $this->assertDirectoryExists(\dirname($os), 'The external base is never owned.');
            $this->assertStringEqualsFile($this->base.'/override.sqlite', 'caller');
            if ($standalone) {
                $this->assertDirectoryExists($cache, 'A caller-provided cache is never removed.');
            }
            \CastorTasks\prune_completed_qa_reports($root);
            $this->assertFileExists($report.'/.completed', 'Failed runs participate in completed-report retention.');
        } finally {
            $input->close();
            $process->wait();
            if (null !== $id) {
                \CastorTasks\complete_qa_run($id, $root);
                // The subprocess owns this report; completed-report retention reclaims it.
            }
        }
    }

    private function report(string $id): string
    {
        return $this->work.'/var/reports/'.$id;
    }

    private function allocate(string $id, ?string $namespace = null, bool $keep = false): string
    {
        $anchor = $this->base.'/qa-'.substr($id, -8).'-random';
        $this->fs->dumpFile($anchor, '');
        $this->fs->dumpFile($anchor.'.d/data', 'fixture');
        $this->fs->dumpFile($this->report($id).'/.os-temp', json_encode([$this->work, $anchor, $namespace, $keep], \JSON_THROW_ON_ERROR));

        return $anchor.'.d';
    }

    private function complete(string $id, int $at): void
    {
        $this->fs->dumpFile($this->report($id).'/.completed', json_encode([$id, $at], \JSON_THROW_ON_ERROR));
    }

    private function namespace(): string
    {
        return \CastorTasks\qa_pid_namespace() ?? $this->markTestSkipped('Interrupted runs are only reclaimed where pid namespaces can be read.');
    }

    private function deadPid(): int
    {
        $process = new Process(['true']);
        $process->start();
        $pid = $process->getPid();
        $process->wait();

        return (int) $pid;
    }
}
