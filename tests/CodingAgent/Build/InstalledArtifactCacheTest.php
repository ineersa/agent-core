<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Build;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class InstalledArtifactCacheTest extends TestCase
{
    private InstalledArtifactFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new InstalledArtifactFixture();
        $this->fixture->directory('cache');
    }

    protected function tearDown(): void
    {
        $this->fixture->close();
    }

    public function testAllowlistSentinelsDryRunAndPerEnvironmentLiveness(): void
    {
        $f = $this->fixture;
        $logger = new TestLogger();
        $service = new InstalledArtifactCache($logger);
        $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
        $other = str_repeat('c', 64).'-'.str_repeat('d', 64);
        $linked = str_repeat('e', 64).'-'.str_repeat('f', 64);
        $nested = str_repeat('1', 64).'-'.str_repeat('2', 64);
        $held = $service->acquireCache($f->path('cache'), 'prod', $identity);
        $f->directory('cache/dev/'.$identity);
        $f->directory('cache/prod/'.$other);
        $sentinels = [
            $f->write('parent-sentinel', 'parent'),
            $f->write('cache/root-sentinel', 'root'),
            $f->write('cache/prod/unknown-name/keep', 'unknown'),
            $f->write('cache/prod/'.str_repeat('3', 64).'-'.str_repeat('4', 64), 'identity-shaped file'),
            $f->write('outside/sentinel', 'outside'),
        ];
        $f->symlink('outside', 'cache/prod/'.$linked);
        $f->symlink('outside/sentinel', 'cache/prod/'.$nested.'/linked');
        $dry = $f->collect($service, dryRun: true);
        $selected = array_column(array_values(array_filter($dry, static fn (array $event): bool => 'would_remove' === $event['action'])), 'path');
        $this->assertEqualsCanonicalizing([$f->path('cache/dev/'.$identity), $f->path('cache/prod/'.$other)], $selected);
        foreach ($selected as $path) {
            $this->assertDirectoryExists($path);
        }
        $actual = $f->collect($service);
        $removed = array_column(array_values(array_filter($actual, static fn (array $event): bool => 'remove' === $event['action'])), 'path');
        $this->assertEqualsCanonicalizing($selected, $removed);
        foreach ($sentinels as $path) {
            $this->assertFileExists($path);
        }
        $this->assertTrue(is_link($f->path('cache/prod/'.$linked)));
        $this->assertTrue(is_link($f->path('cache/prod/'.$nested.'/linked')));
        $this->assertDirectoryExists($f->path('cache/prod/'.$identity));
        $this->assertContains('unsafe_entry_or_nested_symlink', array_column($actual, 'reason'));
        $this->assertContains('live_cache_holder', array_column($actual, 'reason'));
        $this->assertCount(\count($dry) + \count($actual), $logger->records);
        foreach ($logger->records as $record) {
            $this->assertArrayHasKey('identity', $record['context']);
            $this->assertArrayHasKey('reason', $record['context']);
            $this->assertArrayHasKey('event_type', $record['context']);
        }
        $held->release();
        $f->collect($service);
        $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
    }

    public function testStartingProcessRecreatesCacheAfterCollectorBarrier(): void
    {
        $f = $this->fixture;
        $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
        $f->directory('cache/prod/'.$identity);
        $process = null;
        $pipes = [];
        try {
            $script = <<<'CHILD'
require $argv[1].'/vendor/autoload.php';
$cache = new Ineersa\CodingAgent\Build\InstalledArtifactCache();
echo "READY\n";
fgets(STDIN);
$lock = $cache->acquireCache($argv[2], 'prod', $argv[3]);
echo is_dir($argv[2].'/prod/'.$argv[3]) ? "HELD\n" : "MISSING\n";
fgets(STDIN);
CHILD;
            $env = getenv();
            unset($env['HATFIELD_SESSION_ID']);
            $env['HOME'] = $f->directory('home');
            $env['HATFIELD_CACHE_DIR'] = $f->path('cache');
            $process = proc_open([\PHP_BINARY, '-r', $script, ProjectDir::get(), $f->path('cache'), $identity], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $f->root, $env);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 10);
            $this->assertSame("READY\n", fgets($pipes[1]));
            $service = new InstalledArtifactCache();
            $f->collect($service);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
            fwrite($pipes[0], "acquire\n");
            $this->assertSame("HELD\n", fgets($pipes[1]));
            $f->collect($service);
            $this->assertDirectoryExists($f->path('cache/prod/'.$identity));
            fclose($pipes[0]);
            unset($pipes[0]);
            $this->assertSame('', stream_get_contents($pipes[2]));
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $pipes = [];
            $this->assertSame(0, proc_close($process));
            $process = null;
            $f->collect($service);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (\is_resource($process)) {
                proc_close($process);
            }
        }
    }

    public function testPublisherAndCollectorShareMutexAtLinkSwitchBarrier(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $old = $service->publish($f->write('old', 'old', true), $f->path('install'));
        $filesystem = $this->createPartialMock(Filesystem::class, ['rename']);
        $barrier = false;
        $filesystem->expects($this->atLeastOnce())->method('rename')->willReturnCallback(function (string $from, string $to, bool $overwrite) use ($f, $service, $old, &$barrier): void {
            if (str_ends_with($to, '/hatfield')) {
                $barrier = true;
                $events = $f->collect($service, install: 'install');
                $this->assertContains('publication_in_progress', array_column($events, 'reason'));
                $this->assertNotContains('remove', array_column($events, 'action'));
                $this->assertSame($old, realpath($f->path('install/hatfield')));
            }
            (new Filesystem())->rename($from, $to, $overwrite);
        });
        $new = (new InstalledArtifactCache(filesystem: $filesystem))->publish($f->write('new', 'new', true), $f->path('install'));
        $this->assertTrue($barrier);
        clearstatcache(true);
        $this->assertSame($new, realpath($f->path('install/hatfield')));
        $this->assertFileExists($old);
    }

    public function testCurrentPreviousHeldAndInterruptedStagingRetention(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $paths = [];
        foreach (['ancient', 'held', 'previous', 'current'] as $name) {
            $paths[$name] = $service->publish($f->write($name, $name, true), $f->path('install'));
        }
        $lock = $service->acquireArtifact($paths['held']);
        $part = $f->write('install/.hatfield-versions/part-'.str_repeat('a', 32).'ABC123', 'partial');
        $unknown = $f->write('install/.hatfield-versions/unknown', 'keep');
        $outside = $f->write('outside', 'external');
        $f->symlink('outside', 'install/.hatfield-versions/'.hash('sha256', 'external'));
        $f->collect($service, install: 'install');
        foreach (['held', 'previous', 'current'] as $name) {
            $this->assertFileExists($paths[$name]);
        }
        $this->assertFileDoesNotExist($paths['ancient']);
        $this->assertFileDoesNotExist($part);
        $this->assertFileExists($unknown);
        $this->assertFileExists($outside);
        $lock?->release();
        $f->collect($service, install: 'install');
        $this->assertFileDoesNotExist($paths['held']);
    }

    public function testInterruptedRecordStatesAndUnknownCurrentFailClosed(): void
    {
        $f = $this->fixture;
        foreach (['before_record', 'before_switch', 'after_switch'] as $phase) {
            $dir = 'install-'.$phase;
            $service = new InstalledArtifactCache();
            $a = $service->publish($f->write($phase.'-a', 'a', true), $f->path($dir));
            $b = $service->publish($f->write($phase.'-b', 'b', true), $f->path($dir));
            $filesystem = $this->createPartialMock(Filesystem::class, ['rename']);
            $filesystem->expects($this->atLeastOnce())->method('rename')->willReturnCallback(static function (string $from, string $to, bool $overwrite) use ($phase): void {
                if (('before_record' === $phase && str_ends_with($to, '/publication.json')) || ('before_switch' === $phase && str_ends_with($to, '/hatfield'))) {
                    throw new \RuntimeException('fixture interruption');
                }
                (new Filesystem())->rename($from, $to, $overwrite);
                if ('after_switch' === $phase && str_ends_with($to, '/hatfield')) {
                    throw new \RuntimeException('fixture interruption');
                }
            });
            try {
                (new InstalledArtifactCache(filesystem: $filesystem))->publish($f->write($phase.'-c', 'c', true), $f->path($dir));
                $this->fail('Expected interruption');
            } catch (\RuntimeException $exception) {
                $this->assertSame('fixture interruption', $exception->getMessage());
            }
            $f->collect($service, install: $dir);
            $this->assertFileExists($b);
            if ('after_switch' === $phase) {
                $this->assertFileDoesNotExist($a);
            } else {
                $this->assertFileExists($a);
            }
            $this->assertFileExists($f->path($dir.'/hatfield'));
        }
        $service = new InstalledArtifactCache();
        $version = $service->publish($f->write('mismatch-source', 'mismatch', true), $f->path('mismatch'));
        $f->write('mismatch/.hatfield-versions/publication.json', json_encode(['from' => str_repeat('a', 64), 'previous' => null, 'to' => str_repeat('b', 64)], \JSON_THROW_ON_ERROR));
        $part = $f->write('mismatch/.hatfield-versions/part-'.str_repeat('b', 32).'ABC123', 'keep partial');
        $events = $f->collect($service, install: 'mismatch');
        $this->assertFileExists($version);
        $this->assertFileExists($part);
        $this->assertStringContainsString('publication_state_refused', implode(' ', array_column($events, 'reason')));
    }

    public function testMissingAndInvalidPublicationRecordsKeepEveryVersionAndPart(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        foreach (['missing', 'invalid', 'wrong_name', 'unreadable'] as $case) {
            $f->directory($case.'/.hatfield-versions');
            $version = $f->write($case.'/.hatfield-versions/'.hash('sha256', 'bytes'), 'bytes', true);
            $part = $f->write($case.'/.hatfield-versions/part-'.str_repeat('b', 32).'ABC123', 'partial');
            if ('missing' !== $case) {
                $f->write($case.'/.hatfield-versions/publication.json', 'invalid' === $case ? '{broken' : '{"from":null,"previous":null,"to":"../../outside"}');
            }
            if ('unreadable' === $case) {
                chmod($f->path($case.'/.hatfield-versions/publication.json'), 0000);
            }
            $events = $f->collect($service, install: $case);
            $this->assertFileExists($version);
            $this->assertFileExists($part);
            $this->assertStringContainsString('publication_state_refused', implode(' ', array_column($events, 'reason')));
        }
    }

    public function testSharedInstallLockDegradesAndOwnershipSkipsArtifactCleanup(): void
    {
        $f = $this->fixture;
        $logger = new TestLogger();
        $service = new InstalledArtifactCache($logger);
        $old = $service->publish($f->write('source', 'source', true), $f->path('install'));
        $locks = $f->path('install/.hatfield-versions/.locks');
        chmod($locks, 0555);
        try {
            $this->assertNull($service->acquireArtifact($old));
            $this->assertSame('installed_artifact.lock_unavailable', end($logger->records)['message']);
            $this->assertStringContainsString('not writable', end($logger->records)['context']['reason']);
        } finally {
            chmod($locks, 0755);
        }
        $metadata = new class($f->path('install')) extends \SplFileInfo {
            public function getOwner(): int|false
            {
                return posix_geteuid() + 1;
            }
        };
        $events = $service->cleanup($f->path('cache'), $metadata);
        $this->assertContains('shared_or_root_owned_install', array_column($events, 'reason'));
        $this->assertFileExists($old);
    }

    public function testStartupAcceptsCacheAliasAndRootPrecedenceUsesDisposableValues(): void
    {
        $f = $this->fixture;
        $f->symlink('cache', 'cache-alias');
        $service = new InstalledArtifactCache();
        $lock = $service->acquireCache($f->path('cache-alias'), 'prod', str_repeat('a', 64).'-'.str_repeat('b', 64));
        $this->assertTrue($lock->isAcquired());
        $lock->release();
        $names = ['HATFIELD_CACHE_DIR', 'HATFIELD_CWD', 'XDG_CACHE_HOME', 'HOME'];
        $before = array_combine($names, array_map(getenv(...), $names));
        try {
            putenv('HOME='.$f->directory('home'));
            putenv('XDG_CACHE_HOME='.$f->directory('xdg'));
            putenv('HATFIELD_CWD='.$f->root);
            putenv('HATFIELD_CACHE_DIR=relative');
            $this->assertSame($f->path('relative'), $service->root());
            putenv('HATFIELD_CACHE_DIR');
            $this->assertSame($f->path('xdg/hatfield'), $service->root());
            putenv('XDG_CACHE_HOME');
            $this->assertSame($f->path('home/.cache/hatfield'), $service->root());
            putenv('HOME');
            $this->expectException(\RuntimeException::class);
            $service->root();
        } finally {
            foreach ($before as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }
    }

    public function testPublisherRejectsUnexpectedDestinationsAndNonExecutableReuse(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $source = $f->write('source', 'source', true);
        $sentinel = $f->write('bad/hatfield/sentinel', 'keep');
        try {
            $service->publish($source, $f->path('bad'));
            $this->fail('Directory destination must be refused');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Install destination', $exception->getMessage());
        }
        $this->assertFileExists($sentinel);
        $first = $service->publish($source, $f->path('install'));
        $next = $f->write('next-source', 'next', true);
        $existing = $f->write('install/.hatfield-versions/'.hash('sha256', 'next'), 'next');
        chmod($existing, 0644);
        try {
            $service->publish($next, $f->path('install'));
            $this->fail('Non-executable reuse must be refused');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('expected executable', $exception->getMessage());
        }
        $this->assertSame($first, realpath($f->path('install/hatfield')));
    }

    public function testSymlinkedRootsAndFakeHomeRefusedWithoutTouchingSentinels(): void
    {
        $f = $this->fixture;
        $f->write('outside/sentinel', 'keep');
        $f->symlink('outside', 'linked-cache');
        $f->symlink('outside', 'linked-install');
        $f->symlink('outside', 'install/.hatfield-versions');
        foreach ([['linked-cache', null], ['cache', 'linked-install'], ['cache', 'install']] as [$cache, $install]) {
            try {
                $f->collect(new InstalledArtifactCache(), $cache, $install);
                $this->fail('Expected unsafe-root refusal');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Refusing unsafe', $exception->getMessage());
            }
            $this->assertSame('keep', file_get_contents($f->path('outside/sentinel')));
        }
        $home = getenv('HOME');
        try {
            putenv('HOME='.$f->directory('fake-home'));
            $this->expectException(\RuntimeException::class);
            $f->collect(new InstalledArtifactCache(), 'fake-home');
        } finally {
            putenv(false === $home ? 'HOME' : 'HOME='.$home);
        }
    }
}
