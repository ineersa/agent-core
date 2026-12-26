<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class ParaTestWorkerIsolationTest extends TestCase
{
    #[DataProvider('laneCollisionCases')]
    public function testDistinctLanesWithSameTokenDoNotShareDatabaseFiles(
        string $qaRunId,
        string $token,
        string $leftLane,
        string $rightLane,
    ): void {
        $left = ParaTestWorkerIsolation::appDatabaseFilename($qaRunId, $leftLane, $token);
        $right = ParaTestWorkerIsolation::appDatabaseFilename($qaRunId, $rightLane, $token);

        $this->assertNotSame($left, $right);
        $this->assertNotSame(
            ParaTestWorkerIsolation::cacheDirectory($qaRunId, $leftLane, $token),
            ParaTestWorkerIsolation::cacheDirectory($qaRunId, $rightLane, $token),
        );
        $this->assertStringContainsString($leftLane, $left);
        $this->assertStringContainsString($rightLane, $right);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function laneCollisionCases(): iterable
    {
        yield 'check unit vs tui' => ['qa-20260830-192019-151232-9db6c7a1', '1', 'unit', 'tui'];
    }

    public function testMissingLaneKeepsTokenOnlyFallbackForStandalonePools(): void
    {
        $this->assertSame('app_test-T1.sqlite', ParaTestWorkerIsolation::appDatabaseFilename('', '', '1'));
        $this->assertSame('.hatfield/cache-paraT1', ParaTestWorkerIsolation::cacheDirectory('', '', '1'));
    }

    public function testQaRunWithoutLaneStillScopesByRunAndToken(): void
    {
        $this->assertSame(
            'app_test-qa-run-1-T3.sqlite',
            ParaTestWorkerIsolation::appDatabaseFilename('qa-run-1', '', '3'),
        );
    }

    public function testWorkerHomesPreserveSettingsWithoutSharingMutableSkills(): void
    {
        $template = TestDirectoryIsolation::createProjectTempDir('home-template');
        $homes = [];
        try {
            TestDirectoryIsolation::createHatfieldTree($template);
            $homes[] = ParaTestWorkerIsolation::createHome($template);
            $homes[] = ParaTestWorkerIsolation::createHome($template);
            $this->assertNotSame($homes[0], $homes[1]);
            foreach ($homes as $home) {
                $this->assertSame(file_get_contents($template.'/.hatfield/settings.yaml'), file_get_contents($home.'/.hatfield/settings.yaml'));
                TestDirectoryIsolation::ensureDirectory($home.'/.hatfield/skills/code-review');
                file_put_contents($home.'/.hatfield/skills/code-review/SKILL.md', 'owned by this worker');
            }
            // Replacing one worker's built-ins cannot invalidate another worker's iterator/copy.
            $this->assertTrue(unlink($homes[0].'/.hatfield/skills/code-review/SKILL.md'));
            $this->assertTrue(rmdir($homes[0].'/.hatfield/skills/code-review'));
            $this->assertSame('owned by this worker', file_get_contents($homes[1].'/.hatfield/skills/code-review/SKILL.md'));
            $this->assertFileExists($template.'/.hatfield/settings.yaml');
        } finally {
            foreach ($homes as $home) {
                TestDirectoryIsolation::removeDirectory($home);
            }
            TestDirectoryIsolation::removeDirectory($template);
        }
    }

    /** @param array<string, string|false> $environment */
    #[DataProvider('bootstrapOwners')]
    public function testBootstrapRemovesItsHomeOnlyOutsideQaRun(array $environment, string $code, int $exitCode, int $remainingHomes): void
    {
        $temporary = TestDirectoryIsolation::createOsTempDir('raw');
        try {
            $process = new Process(
                [\PHP_BINARY, '-r', 'require $argv[1];'.$code, \dirname(__DIR__, 2).'/paratest-bootstrap.php'],
                $temporary,
                ['TMPDIR' => $temporary, 'HATFIELD_QA_LANE' => false, ...$environment],
            );
            $process->run();

            $this->assertSame($exitCode, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringNotContainsString('cleanup failed', $process->getErrorOutput());
            $this->assertCount($remainingHomes, glob($temporary.'/qa-worker-home-*') ?: []);
        } finally {
            TestDirectoryIsolation::removeDirectory($temporary);
        }
    }

    /** @return iterable<string, array{array<string, string|false>, string, int, int}> */
    public static function bootstrapOwners(): iterable
    {
        // The forked child inherits the cleanup, and the late handler writes to HOME during shutdown.
        $code = <<<'PHP'
            $home = getenv('HOME');
            register_shutdown_function(static function () use ($home): void { mkdir($home.'/late/nested', recursive: true); });
            $child = pcntl_fork();
            if (0 === $child) {
                exit(0);
            }
            pcntl_waitpid($child, $status);
            exit(is_file($home.'/.hatfield/settings.yaml') ? 7 : 8);
            PHP;
        yield 'raw process' => [['HATFIELD_QA_RUN_ID' => false], $code, 7, 0];
        yield 'process of a QA run' => [['HATFIELD_QA_RUN_ID' => 'qa-owned-elsewhere'], $code, 7, 1];
    }

    public function testCleanupFailureInInheritedProcessStaysOffStderr(): void
    {
        $temporary = TestDirectoryIsolation::createOsTempDir('inherited');
        try {
            // A moved HOME can no longer be removed by its owner.
            $process = new Process(
                [\PHP_BINARY, '-r', 'require $argv[1]; rename(getenv("HOME"), getenv("TMPDIR")."/moved");', \dirname(__DIR__, 2).'/paratest-bootstrap.php'],
                $temporary,
                ['TMPDIR' => $temporary, 'HATFIELD_QA_RUN_ID' => false, 'HATFIELD_QA_LANE' => false, 'HATFIELD_QA_TEST_HOME' => $temporary],
            );
            $process->mustRun();

            $this->assertSame('', $process->getErrorOutput());
            $this->assertDirectoryExists($temporary.'/moved');
        } finally {
            TestDirectoryIsolation::removeDirectory($temporary);
        }
    }

    public function testReclaimsOnlyHomesOfProvablyDeadOwners(): void
    {
        $namespace = ParaTestWorkerIsolation::pidNamespace();
        $this->assertNotNull($namespace);
        $dead = new Process([\PHP_BINARY, '-r', '']);
        $dead->start();
        $deadPid = $dead->getPid();
        $dead->wait();

        $temporary = TestDirectoryIsolation::createOsTempDir('reclaim');
        $name = static fn (string $ns, int $pid, string $digit): string => $temporary.'/qa-worker-home-'.$ns.'-'.$pid.'-'.str_repeat($digit, 16);
        $abandoned = $name($namespace, $deadPid, '1');
        $kept = [
            'owner alive' => $name($namespace, getmypid(), '2'),
            'surviving descendant' => $name($namespace, $deadPid, '3'),
            'other namespace' => $name($namespace.'0', $deadPid, '4'),
            'locked by another process' => $name($namespace, $deadPid, '5'),
            'old-style name' => $temporary.'/qa-worker-home-'.str_repeat('6', 16),
            'longer name' => $abandoned.'-copy',
            'symlink target' => $temporary.'/target',
        ];
        $input = new InputStream();
        $survivor = new Process(['cat'], env: ['HATFIELD_CACHE_DIR' => $kept['surviving descendant'].'/.hatfield/cache'], input: $input);
        try {
            foreach ([$abandoned, ...$kept] as $directory) {
                TestDirectoryIsolation::ensureDirectory($directory.'/.hatfield');
                file_put_contents($directory.'/.hatfield/settings.yaml', '');
            }
            $link = $name($namespace, $deadPid, '7');
            symlink($kept['symlink target'], $link);
            $lock = fopen($kept['locked by another process'], 'rb');
            $this->assertIsResource($lock);
            $this->assertTrue(flock($lock, \LOCK_EX));
            // One echoed byte proves that cat runs with its own environment.
            $input->write('x');
            $survivor->start();
            $survivor->waitUntil(static fn (string $type, string $output): bool => 'x' === $output);

            // TMPDIR can traverse a symlink while the descendant inherited a canonical cache path.
            $this->assertTrue(symlink($temporary, $temporary.'/tmp-link'));
            ParaTestWorkerIsolation::reclaimAbandonedHomes($temporary.'/tmp-link', $namespace);

            $this->assertDirectoryDoesNotExist($abandoned);
            foreach ($kept as $case => $directory) {
                $this->assertFileExists($directory.'/.hatfield/settings.yaml', $case);
            }
            $this->assertTrue(is_link($link));

            fclose($lock);
            $input->close();
            $survivor->wait();
            ParaTestWorkerIsolation::reclaimAbandonedHomes($temporary, $namespace);
            $this->assertDirectoryDoesNotExist($kept['surviving descendant']);
            $this->assertDirectoryDoesNotExist($kept['locked by another process']);
        } finally {
            $input->close();
            $survivor->stop(0);
            TestDirectoryIsolation::removeDirectory($temporary);
        }
    }
}
