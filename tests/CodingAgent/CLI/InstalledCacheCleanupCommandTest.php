<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\CLI\InstalledCacheCleanupCommand;
use Ineersa\CodingAgent\Tests\Support\AgentTestExecutable;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

final class InstalledCacheCleanupCommandTest extends TestCase
{
    public function testRealCommandOptionsDryRunAndVersionReclamation(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Production deliberately skips artifact reclamation for root.');
        }
        $f = new InstalledArtifactFixture();
        $previous = getenv('HATFIELD_CACHE_DIR');
        try {
            $f->directory('cache');
            putenv('HATFIELD_CACHE_DIR='.$f->path('cache'));
            $service = new InstalledArtifactCache();
            $old = $service->publish($f->executable('old', 'old'), $f->path('install'));
            $service->publish($f->executable('middle', 'middle'), $f->path('install'));
            $current = $service->publish($f->executable('current', 'current'), $f->path('install'));
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            $f->directory('cache/prod/'.$identity);
            $app = new Application();
            $app->addCommand(new InstalledCacheCleanupCommand($service));
            $tester = new CommandTester($app->find('cache:installed:cleanup'));
            $this->assertSame(0, $tester->execute(['--install-dir' => $f->path('install'), '--dry-run' => true]));
            $this->assertStringContainsString('would_remove '.$old, $tester->getDisplay());
            $this->assertFileExists($old);
            $this->assertDirectoryExists($f->path('cache/prod/'.$identity));
            $this->assertSame(0, $tester->execute(['--install-dir' => $f->path('install')]));
            $this->assertFileDoesNotExist($old);
            $this->assertFileExists($current);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
        } finally {
            putenv(false === $previous ? 'HATFIELD_CACHE_DIR' : 'HATFIELD_CACHE_DIR='.$previous);
            $f->close();
        }
    }

    public function testPackagedCleanupRefusesMissingOrRelativeRootsBeforeKernelBoot(): void
    {
        $f = new InstalledArtifactFixture();
        try {
            $this->assertTrue(Path::isBasePath(ProjectDir::get(), AgentTestExecutable::path()));
            $install = $f->directory('install');
            $sentinel = $f->write('install/sentinel', 'keep');
            $home = $f->directory('home');
            $env = ['HOME' => $home, 'XDG_CACHE_HOME' => $f->directory('xdg'), 'HATFIELD_CWD' => $f->root,
                'HATFIELD_LOG_DIR' => $f->directory('logs'), 'HATFIELD_SESSION_ID' => false, 'APP_ENV' => 'prod', 'APP_DEBUG' => '0'];
            foreach ([
                [$f->path('missing-cache'), ['cache:installed:cleanup']],
                ['relative-cache', ['cache:installed:cleanup']],
                [$f->path('missing-cache'), ['--env', 'prod', 'cache:i:cl']],
            ] as [$root, $arguments]) {
                $process = new Process([...AgentTestExecutable::command(), ...$arguments, '--install-dir='.$install], $f->root, $env + ['HATFIELD_CACHE_DIR' => $root]);
                $process->run();
                $this->assertFalse($process->isSuccessful());
                $this->assertStringContainsString(str_starts_with($root, '/') ? 'unresolved installed-artifact root' : 'requires an absolute HATFIELD_CACHE_DIR', $process->getOutput().$process->getErrorOutput());
                $this->assertDirectoryDoesNotExist($f->path('missing-cache'));
                $this->assertDirectoryDoesNotExist($f->path('relative-cache'));
                $this->assertFileExists($sentinel);
            }
        } finally {
            $f->close();
        }
    }

    public function testSourceCleanupPreflightLogsStructuredRefusal(): void
    {
        $f = new InstalledArtifactFixture();
        try {
            $f->write('.hatfield/settings.yaml', "logging:\n  path: logs\n  level: critical\n");
            $process = new Process([...AgentTestExecutable::sourceConsoleCommand(), 'cache:installed:cleanup'], $f->root, [
                'HOME' => $f->directory('home'),
                'HATFIELD_CWD' => $f->root,
                'HATFIELD_CACHE_DIR' => 'relative-cache',
                'HATFIELD_SESSION_ID' => false,
            ]);
            $process->run();
            $this->assertFalse($process->isSuccessful());
            $this->assertStringContainsString('requires an absolute HATFIELD_CACHE_DIR: relative-cache', $process->getErrorOutput());
            $logs = glob($f->path('logs').'/agent-*.log');
            $this->assertCount(1, $logs);
            $records = file($logs[0], \FILE_IGNORE_NEW_LINES);
            $this->assertCount(1, $records);
            $record = json_decode($records[0], true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame('installed_artifact.skip', $record['message']);
            $this->assertSame('INFO', $record['level_name']);
            $this->assertSame('relative_cleanup_root', $record['context']['reason']);
            $this->assertDirectoryDoesNotExist($f->path('relative-cache'));
        } finally {
            $f->close();
        }
    }
}
