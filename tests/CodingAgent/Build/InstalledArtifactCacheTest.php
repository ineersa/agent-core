<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Build;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Build\InstalledArtifactCache;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Tests\Support\InstalledArtifactFixture;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Exception\ProcessFailedException;

final class InstalledArtifactCacheTest extends TestCase
{
    private InstalledArtifactFixture $fixture;
    private string|false $originalHome;

    protected function setUp(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Artifact reclamation fixtures require a non-root owner; production deliberately skips root artifact GC.');
        }
        $this->fixture = new InstalledArtifactFixture();
        $this->fixture->directory('cache');
        $this->originalHome = getenv('HOME');
        putenv('HOME='.$this->fixture->directory('lifetime-home'));
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            putenv(false === $this->originalHome ? 'HOME' : 'HOME='.$this->originalHome);
            $this->fixture->close();
        }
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
        $heldFiles = glob($f->path('cache/.locks').'/*.lock');
        $this->assertCount(1, $heldFiles);
        $this->assertSame(0, filesize($heldFiles[0]));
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
        $this->assertSame($heldFiles, glob($f->path('cache/.locks').'/*.lock'), 'Removed backlog identities must leave no lock files.');
        $this->assertCount(\count($dry) + \count($actual), $logger->records);
        foreach ($logger->records as $record) {
            $this->assertArrayHasKey('identity', $record['context']);
            $this->assertArrayHasKey('reason', $record['context']);
            $this->assertArrayHasKey('event_type', $record['context']);
        }
        $held->release();
        $this->assertFileExists($heldFiles[0], 'Shared release retains the inode until exclusive collection.');
        $f->collect($service);
        $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
        $this->assertSame([], glob($f->path('cache/.locks').'/*.lock'));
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
namespace Symfony\Component\Lock\Store {
    function flock($handle, int $operation): bool {
        static $first = true;
        if ($first && LOCK_UN !== ($operation & ~LOCK_NB)) {
            $first = false;
            // Pause after opening the collector's inode, before flock. No sleeps.
            echo "OPEN\n";
            fgets(STDIN);
        }
        return \flock($handle, $operation);
    }
}
namespace {
require $argv[1].'/vendor/autoload.php';
$cache = new Ineersa\CodingAgent\Build\InstalledArtifactCache();
echo "READY\n";
fgets(STDIN);
$lock = $cache->acquireCache($argv[2], 'prod', $argv[3]);
echo is_dir($argv[2].'/prod/'.$argv[3]) ? "HELD\n" : "MISSING\n";
fgets(STDIN);
}
CHILD;
            $env = getenv();
            unset($env['HATFIELD_SESSION_ID']);
            $env['HOME'] = $f->directory('home');
            $env['HATFIELD_CACHE_DIR'] = $f->path('cache');
            $process = proc_open([\PHP_BINARY, '-r', $script, ProjectDir::get(), $f->path('cache'), $identity], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $f->root, $env);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 10);
            $this->assertSame("READY\n", fgets($pipes[1]));
            $filesystem = $this->createPartialMock(Filesystem::class, ['remove']);
            $first = true;
            $filesystem->expects($this->atLeastOnce())->method('remove')->willReturnCallback(function (string $path) use (&$first, &$pipes, $f): void {
                (new Filesystem())->remove($path);
                if ($first) {
                    $first = false;
                    fwrite($pipes[0], "acquire\n");
                    $this->assertSame("OPEN\n", fgets($pipes[1]));
                    $this->assertCount(1, glob($f->path('cache/.locks').'/*.lock'));
                }
            });
            $service = new InstalledArtifactCache(filesystem: $filesystem);
            $f->collect($service);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
            $this->assertSame([], glob($f->path('cache/.locks').'/*.lock'));
            fwrite($pipes[0], "collector-released\n");
            $this->assertSame("HELD\n", fgets($pipes[1]));
            $this->assertCount(1, glob($f->path('cache/.locks').'/*.lock'));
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
            $this->assertSame([], glob($f->path('cache/.locks').'/*.lock'));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (\is_resource($process)) {
                proc_close($process);
            }
        }
    }

    public function testExclusiveWaiterCannotOwnUnlinkedInodeAlongsideNewHolder(): void
    {
        $f = $this->fixture;
        $directory = $f->directory('exclusive-locks');
        $factory = new LockFactory(new FlockStore($directory, removeOnRelease: true));
        $first = $factory->createLock('identity');
        $this->assertTrue($first->acquire());
        $next = null;
        $process = null;
        $pipes = [];
        try {
            $script = <<<'CHILD'
namespace Symfony\Component\Lock\Store {
    function flock($handle, int $operation): bool {
        static $first = true;
        if ($first && LOCK_UN !== ($operation & ~LOCK_NB)) {
            $first = false;
            echo "OPEN\n";
            fgets(STDIN);
        }
        return \flock($handle, $operation);
    }
}
namespace {
require $argv[1].'/vendor/autoload.php';
$factory = new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore($argv[2], removeOnRelease: true));
$lock = $factory->createLock('identity');
echo $lock->acquire() ? "WRONG-HOLDER\n" : "BLOCKED\n";
fgets(STDIN);
echo $lock->acquire() ? "HELD\n" : "MISSING\n";
fgets(STDIN);
$lock->release();
}
CHILD;
            $env = getenv();
            unset($env['HATFIELD_SESSION_ID']);
            $env['HOME'] = $f->directory('home');
            $process = proc_open([\PHP_BINARY, '-r', $script, ProjectDir::get(), $directory], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $f->root, $env);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 10);
            $this->assertSame("OPEN\n", fgets($pipes[1]));
            $first->release();
            $this->assertSame([], glob($directory.'/*.lock'));
            $next = $factory->createLock('identity');
            $this->assertTrue($next->acquire());
            fwrite($pipes[0], "old-inode-unlinked-new-holder-ready\n");
            $this->assertSame("BLOCKED\n", fgets($pipes[1]));
            $next->release();
            fwrite($pipes[0], "new-holder-released\n");
            $this->assertSame("HELD\n", fgets($pipes[1]));
            $this->assertFalse($factory->createLock('identity')->acquire());
            fclose($pipes[0]);
            unset($pipes[0]);
            $this->assertSame('', stream_get_contents($pipes[2]));
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $pipes = [];
            $this->assertSame(0, proc_close($process));
            $process = null;
            $this->assertSame([], glob($directory.'/*.lock'));
        } finally {
            $first->release();
            $next?->release();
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
        $old = $service->publish($f->executable('old', 'old'), $f->path('install'));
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
        $new = (new InstalledArtifactCache(filesystem: $filesystem))->publish($f->executable('new', 'new'), $f->path('install'));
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
            $paths[$name] = $service->publish($f->executable($name, $name), $f->path('install'));
        }
        $installLocks = $f->path('install/.hatfield-versions/.locks');
        chmod($installLocks, 0555);
        chmod($f->path('install/.hatfield-versions'), 0500);
        chmod($f->path('install'), 0555);
        try {
            $lock = $service->acquireArtifact($paths['held']);
            $this->assertNotNull($lock);
            $homeLocks = $f->path('lifetime-home/.hatfield/installed-version-locks');
            $this->assertSame(0700, fileperms($homeLocks) & 0777);
            $this->assertCount(1, glob($homeLocks.'/*.lock'));
            $this->assertSame([], glob($installLocks.'/*.lock'));
        } finally {
            chmod($f->path('install'), 0755);
            chmod($f->path('install/.hatfield-versions'), 0700);
            chmod($installLocks, 0755);
        }
        $part = $f->write('install/.hatfield-versions/part-'.str_repeat('a', 40).'.tmp', 'partial');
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
            $a = $service->publish($f->executable($phase.'-a', 'a'), $f->path($dir));
            $b = $service->publish($f->executable($phase.'-b', 'b'), $f->path($dir));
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
                (new InstalledArtifactCache(filesystem: $filesystem))->publish($f->executable($phase.'-c', 'c'), $f->path($dir));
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
        $version = $service->publish($f->executable('mismatch-source', 'mismatch'), $f->path('mismatch'));
        $f->write('mismatch/.hatfield-versions/publication.json', json_encode(['from' => str_repeat('a', 64), 'previous' => null, 'to' => str_repeat('b', 64)], \JSON_THROW_ON_ERROR));
        $part = $f->write('mismatch/.hatfield-versions/part-'.str_repeat('b', 40).'.tmp', 'keep partial');
        $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
        $f->directory('cache/prod/'.$identity);
        $events = $f->collect($service, install: 'mismatch');
        $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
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
            $version = $f->executable($case.'/.hatfield-versions/'.hash('sha256', 'bytes'), 'bytes');
            chmod($f->path($case.'/.hatfield-versions'), 0700);
            $f->symlink($case.'/.hatfield-versions/'.basename($version), $case.'/hatfield');
            $part = $f->write($case.'/.hatfield-versions/part-'.str_repeat('b', 40).'.tmp', 'partial');
            if ('missing' !== $case) {
                $f->write($case.'/.hatfield-versions/publication.json', 'invalid' === $case ? '{broken' : '{"from":null,"previous":null,"to":"../../outside"}');
            }
            if ('unreadable' === $case) {
                chmod($f->path($case.'/.hatfield-versions/publication.json'), 0000);
            }
            $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
            $f->directory('cache/prod/'.$identity);
            $events = $f->collect($service, install: $case);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
            $this->assertFileExists($version);
            $this->assertFileExists($part);
            $this->assertStringContainsString('publication_state_refused', implode(' ', array_column($events, 'reason')));
        }
    }

    public function testMalformedRecordsAreRefusedWithoutLoggingContents(): void
    {
        $f = $this->fixture;
        $logger = new TestLogger();
        $service = new InstalledArtifactCache($logger);
        $previous = $service->publish($f->executable('previous-source', 'previous'), $f->path('install'));
        $current = $service->publish($f->executable('current-source', 'current'), $f->path('install'));
        foreach ([
            ['from' => '', 'previous' => null, 'to' => basename($current)],
            ['from' => basename($current), 'previous' => '', 'to' => null],
            null,
            'PRIVATE-PUBLICATION-CONTENTS',
        ] as $record) {
            $f->write('install/.hatfield-versions/publication.json', json_encode($record, \JSON_THROW_ON_ERROR));
            $part = $f->write('install/.hatfield-versions/part-'.str_repeat('c', 40).'.tmp', 'partial');
            $identity = str_repeat('1', 64).'-'.str_repeat('2', 64);
            $f->directory('cache/prod/'.$identity);
            $events = $f->collect($service, install: 'install');
            $this->assertFileExists($previous);
            $this->assertFileExists($current);
            $this->assertFileExists($part);
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
            $this->assertStringNotContainsString('PRIVATE-PUBLICATION-CONTENTS', json_encode([$events, $logger->records], \JSON_THROW_ON_ERROR));
        }
    }

    public function testSharedPermissionsDisableArtifactCollectionWithoutChangingPermissions(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $old = $service->publish($f->executable('old', 'old'), $f->path('install'));
        $service->publish($f->executable('previous', 'previous'), $f->path('install'));
        $source = $f->executable('current', 'current');
        $service->publish($source, $f->path('install'));
        $versions = $f->path('install/.hatfield-versions');
        $this->assertSame(0700, fileperms($versions) & 0777);
        chmod($versions, 0755); // Inject shared metadata on our disposable fixture, never a real account/install.
        $service->publish($source, $f->path('install'));
        $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
        $f->directory('cache/prod/'.$identity);
        $events = $f->collect($service, install: 'install');
        $this->assertFileExists($old);
        $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
        $this->assertStringContainsString('versions_not_owner_private', json_encode($events, \JSON_THROW_ON_ERROR));
        $this->assertSame(0755, fileperms($versions) & 0777);
        chmod($versions, 0700);
        $f->collect($service, install: 'install');
        $this->assertFileDoesNotExist($old);
    }

    public function testUnknownStableLinksRefuseVersionAndPartRemoval(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $f->write('outside', 'outside sentinel');
        foreach (['missing', 'outside'] as $target) {
            $dir = 'install-'.$target;
            $version = $service->publish($f->executable('source-'.$target, $target), $f->path($dir));
            $part = $f->write($dir.'/.hatfield-versions/part-'.str_repeat('c', 40).'.tmp', 'partial');
            unlink($f->path($dir.'/hatfield'));
            $f->symlink($target, $dir.'/hatfield');
            $identity = str_repeat('c', 64).'-'.str_repeat('d', 64);
            $f->directory('cache/prod/'.$identity);
            $events = $f->collect($service, install: $dir);
            $this->assertFileExists($version);
            $this->assertFileExists($part);
            $this->assertFileExists($f->path('outside'));
            $this->assertDirectoryDoesNotExist($f->path('cache/prod/'.$identity));
            $this->assertStringContainsString('publication_state_refused', json_encode($events, \JSON_THROW_ON_ERROR));
        }
    }

    public function testSymlinkedLockStoreIsRefusedBeforeAnyIdentityRemoval(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $identity = str_repeat('c', 64).'-'.str_repeat('d', 64);
        $sentinel = $f->write('cache/prod/'.$identity.'/locks/sentinel', 'keep');
        $f->symlink('cache/prod/'.$identity.'/locks', 'cache/.locks');
        try {
            $f->collect($service);
            $this->fail('A symlinked lock store must be refused.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('symlinked lifetime lock directory', $exception->getMessage());
        }
        $this->assertFileExists($sentinel);
    }

    public function testDestinationSmokeFailurePreservesStableCommandAndReclaimsOrphan(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $old = $service->publish($f->executable('old', 'old'), $f->path('install'));
        $source = $f->write('bad', "#!/bin/sh\necho \"destination execution failed: \$0\" >&2\nexit 7\n", true);
        $orphan = $f->path('install/.hatfield-versions/'.hash_file('sha256', $source));
        try {
            $service->publish($source, $f->path('install'));
            $this->fail('The destination smoke must fail before switching.');
        } catch (ProcessFailedException $exception) {
            $this->assertStringContainsString('destination execution failed: '.$orphan, $exception->getMessage());
        }
        $this->assertSame($old, realpath($f->path('install/hatfield')));
        $this->assertFileExists($orphan);
        $f->collect($service, install: 'install');
        $this->assertFileDoesNotExist($orphan);
        $this->assertFileExists($old);
    }

    public function testStagingUsesExclusiveSuffixAndRejectsEscapedAllocationBeforeCopy(): void
    {
        $f = $this->fixture;
        $old = (new InstalledArtifactCache())->publish($f->executable('old', 'old'), $f->path('install'));
        $sentinel = $f->write('outside-stage', 'unchanged');
        $filesystem = $this->createPartialMock(Filesystem::class, ['tempnam']);
        $filesystem->expects($this->once())->method('tempnam')
            ->with($f->path('install/.hatfield-versions'), $this->isString(), '.tmp')->willReturn($sentinel);
        try {
            (new InstalledArtifactCache(filesystem: $filesystem))->publish($f->executable('new', 'new'), $f->path('install'));
            $this->fail('An escaped stage allocation must be refused before copying.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Staging allocation escaped', $exception->getMessage());
        }
        $this->assertSame('unchanged', file_get_contents($sentinel));
        $this->assertSame($old, realpath($f->path('install/hatfield')));
    }

    public function testStaleNextPointerIsReplacedAndUnknownPointerIsRefused(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $old = $service->publish($f->executable('old', 'old'), $f->path('install'));
        $next = $f->path('install/.hatfield-versions/next');
        symlink('.hatfield-versions/'.basename($old), $next);
        $current = $service->publish($f->executable('current', 'current'), $f->path('install'));
        $this->assertSame($current, realpath($f->path('install/hatfield')));
        $this->assertFalse(is_link($next));
        $f->write('install/.hatfield-versions/next', 'unknown sentinel');
        try {
            $service->publish($f->executable('new', 'new'), $f->path('install'));
            $this->fail('Unknown publication pointer must be retained.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Refusing unknown publication pointer', $exception->getMessage());
        }
        $this->assertSame('unknown sentinel', file_get_contents($next));
        $this->assertSame($current, realpath($f->path('install/hatfield')));
    }

    public function testUnwritableHomeLockDegradesAndOwnershipSkipsArtifactCleanup(): void
    {
        $f = $this->fixture;
        $logger = new TestLogger();
        $service = new InstalledArtifactCache($logger);
        $old = $service->publish($f->executable('source', 'source'), $f->path('install'));
        $locks = $f->directory('lifetime-home/.hatfield/installed-version-locks');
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

    public function testAncestorAliasesResolveOnceForPublicationAndCleanup(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $f->directory('physical/cache');
        $f->symlink('physical', 'alias');
        $sentinel = $f->write('physical/sentinel', 'keep');
        $old = $service->publish($f->executable('old', 'old'), $f->path('alias/new/install'));
        $this->assertStringStartsWith($f->path('physical/new/install'), $old);
        $service->publish($f->executable('previous', 'previous'), $f->path('alias/new/install'));
        $current = $service->publish($f->executable('current', 'current'), $f->path('alias/new/install'));
        $identity = str_repeat('a', 64).'-'.str_repeat('b', 64);
        $f->directory('physical/cache/prod/'.$identity);
        $f->collect($service, cache: 'alias/cache', install: 'alias/new/install');
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($current);
        $this->assertFileExists($sentinel);
        $this->assertDirectoryDoesNotExist($f->path('physical/cache/prod/'.$identity));
    }

    public function testPublicationAllowsInstallDirectoryAsWorkingDirectory(): void
    {
        $f = $this->fixture;
        $cwd = getcwd();
        try {
            chdir($f->directory('install'));
            $version = (new InstalledArtifactCache())->publish($f->executable('source', 'source'), $f->path('install'));
            $this->assertSame($version, realpath($f->path('install/hatfield')));
        } finally {
            chdir($cwd);
        }
    }

    public function testPublisherRepairsBadRecordsButCollectorStillRefusesThem(): void
    {
        $f = $this->fixture;
        foreach (['missing', 'invalid', 'unreadable', 'mismatch', 'same-version'] as $case) {
            $logger = new TestLogger();
            $service = new InstalledArtifactCache($logger);
            $source = $f->executable($case.'-old', 'old');
            $old = $service->publish($source, $f->path($case));
            $record = $f->path($case.'/.hatfield-versions/publication.json');
            if ('missing' === $case) {
                unlink($record);
            } else {
                $f->write($case.'/.hatfield-versions/publication.json', 'mismatch' === $case
                    ? json_encode(['from' => null, 'previous' => null, 'to' => str_repeat('a', 64)], \JSON_THROW_ON_ERROR) : '{broken');
                if ('unreadable' === $case) {
                    chmod($record, 0000);
                }
            }
            $events = $f->collect($service, install: $case);
            $this->assertStringContainsString('publication_state_refused', json_encode($events, \JSON_THROW_ON_ERROR));
            $this->assertFileExists($old);
            $new = $service->publish('same-version' === $case ? $source : $f->executable($case.'-new', 'new'), $f->path($case));
            $state = json_decode(file_get_contents($record), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame(['from' => basename($old), 'previous' => null, 'to' => basename($new)], $state);
            $this->assertStringContainsString('publication_state_reinitialized', json_encode($logger->records, \JSON_THROW_ON_ERROR));
            $f->collect($service, install: $case);
            $this->assertFileExists($old);
            $this->assertFileExists($new);
        }
    }

    public function testWritableLockFailureDegradesStartupButCollectorRemovesNoArtifacts(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $versions = [];
        foreach (['old', 'previous', 'current'] as $name) {
            $versions[] = $service->publish($f->executable($name, $name), $f->path('install'));
        }
        $logger = new TestLogger();
        $filesystem = $this->createPartialMock(Filesystem::class, ['mkdir']);
        $filesystem->expects($this->exactly(2))->method('mkdir')->with($f->path('lifetime-home/.hatfield/installed-version-locks'), 0700)
            ->willThrowException(new \RuntimeException('fixture lock store unavailable', previous: new \RuntimeException('fixture storage permission denied')));
        $failing = new InstalledArtifactCache($logger, $filesystem);
        $part = $f->write('install/.hatfield-versions/part-'.str_repeat('a', 40).'.tmp', 'partial');
        $this->assertNull($failing->acquireArtifact($versions[0]));
        $this->assertSame('fixture lock store unavailable: fixture storage permission denied', $logger->records[0]['context']['reason']);
        try {
            $f->collect($failing, install: 'install');
            $this->fail('Collector lock failure must propagate before removal.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('fixture lock store unavailable', $exception->getMessage());
        }
        foreach ($versions as $version) {
            $this->assertFileExists($version);
        }
        $this->assertFileExists($part);
    }

    #[DataProvider('invalidLifetimeHomes')]
    public function testInvalidLifetimeLockRootsLeaveVersionsAndStagingUntouched(string $case, string $reason): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $versions = [];
        foreach (['old', 'previous', 'current'] as $name) {
            $versions[] = $service->publish($f->executable($name, $name), $f->path('install'));
        }
        $part = $f->write('install/.hatfield-versions/part-'.str_repeat('a', 40).'.tmp', 'partial');
        $cacheEntry = $f->directory('cache/prod/'.str_repeat('a', 64).'-'.str_repeat('b', 64));
        $home = match ($case) {
            'exact tmp' => '/tmp',
            'unresolved' => $f->path('missing-home'),
            default => $f->directory('explicit-home'),
        };
        // The exact /tmp refusal must remain safe even if the production guard regresses.
        $filesystem = $this->createPartialMock(Filesystem::class, ['mkdir']);
        $filesystem->expects($this->exactly('unreadable' === $case ? 3 : 1))->method('mkdir')->willReturnCallback(function (string $path, int $mode) use ($f): void {
            $this->assertStringStartsWith($f->root.'/', $path, 'Never create lock directories outside the fixture');
            $this->assertSame($path, $f->path(substr($path, \strlen($f->root) + 1)));
            (new Filesystem())->mkdir($path, $mode);
        });
        $lockedDir = null;
        if ('symlink' === $case) {
            $f->directory('target');
            $f->symlink('target', 'explicit-home/.hatfield/installed-version-locks');
        } elseif ('unreadable' === $case) {
            $lockedDir = $f->directory('explicit-home/.hatfield/installed-version-locks');
            chmod($lockedDir, 0300);
        }
        $logger = new TestLogger();
        $service = new InstalledArtifactCache($logger, $filesystem, new SettingsPathResolver($f->root, $home));
        try {
            $this->assertNull($service->acquireArtifact($versions[0]));
            $this->assertStringContainsString($reason, end($logger->records)['context']['reason']);
            try {
                $f->collect($service, install: 'install');
                $this->fail('Collector lock root failure must propagate before artifact removal.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
            $this->assertDirectoryDoesNotExist($cacheEntry);
            foreach ($versions as $version) {
                $this->assertFileExists($version);
            }
            $this->assertFileExists($part);
            if (null !== $lockedDir) {
                $this->assertSame(0300, fileperms($lockedDir) & 0777);
            }
        } finally {
            if (null !== $lockedDir) {
                chmod($lockedDir, 0755);
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidLifetimeHomes(): iterable
    {
        yield 'exact tmp' => ['exact tmp', 'Refusing unsafe, unreadable, or unresolved home'];
        yield 'unresolved' => ['unresolved', 'Refusing unsafe, unreadable, or unresolved home'];
        yield 'symlink' => ['symlink', 'Refusing symlinked lifetime lock directory'];
        yield 'unreadable' => ['unreadable', 'not readable or searchable'];
    }

    #[DataProvider('lockStoreReplacementTypes')]
    public function testCollectorRefusesReplacedLifetimeStore(bool $symlink): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        foreach (['old', 'previous', 'current'] as $name) {
            $versions[$name] = $service->publish($f->executable($name, $name), $f->path('install'));
        }
        $part = $f->write('install/.hatfield-versions/part-'.str_repeat('a', 40).'.tmp', 'partial');
        $old = $versions['old'];
        $lock = $service->acquireArtifact($old);
        $this->assertNotNull($lock);
        $relative = 'lifetime-home/.hatfield/installed-version-locks';
        $store = $f->path($relative);
        $f->directory('substitute');
        $filesystem = $this->createPartialMock(Filesystem::class, ['mkdir']);
        $filesystem->expects($this->exactly(2))->method('mkdir')->willReturnCallback(function (string $path) use ($f, $store, $relative, $symlink): void {
            if ($path === $f->path('install/.hatfield-versions/.locks')) {
                $this->assertTrue(rename($store, $f->path('moved-store')));
                if ($symlink) {
                    $f->symlink('substitute', $relative);
                } else {
                    $f->directory($relative);
                }
            } else {
                $this->assertSame($store, $path);
            }
        });
        try {
            $f->collect(new InstalledArtifactCache(filesystem: $filesystem), install: 'install');
            $this->fail('Collector must refuse a replaced lock store.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($symlink ? 'no longer canonical' : 'was replaced', $exception->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertFileExists($old);
        $this->assertFileExists($part);
    }

    /** @return iterable<string, array{bool}> */
    public static function lockStoreReplacementTypes(): iterable
    {
        yield 'symlink' => [true];
        yield 'directory' => [false];
    }

    public function testRelativeOverridePreservesRuntimeFilesystemTraversal(): void
    {
        $f = $this->fixture;
        $f->directory('base/cache');
        $f->directory('other/child');
        $f->directory('other/cache');
        $f->symlink('other/child', 'base/alias');
        $cwd = getenv('HATFIELD_CWD');
        $override = getenv('HATFIELD_CACHE_DIR');
        try {
            putenv('HATFIELD_CWD='.$f->path('base/alias').'/..');
            putenv('HATFIELD_CACHE_DIR=cache');
            $this->assertSame($f->path('other/cache'), realpath((new InstalledArtifactCache())->root()));
            putenv('HATFIELD_CWD');
            $this->assertSame(getcwd().'/cache', (new InstalledArtifactCache())->root());
        } finally {
            putenv(false === $cwd ? 'HATFIELD_CWD' : 'HATFIELD_CWD='.$cwd);
            putenv(false === $override ? 'HATFIELD_CACHE_DIR' : 'HATFIELD_CACHE_DIR='.$override);
        }
    }

    public function testPublisherRejectsUnexpectedDestinationsAndNonExecutableReuse(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $source = $f->executable('source', 'source');
        $sentinel = $f->write('bad/hatfield/sentinel', 'keep');
        try {
            $service->publish($source, $f->path('bad'));
            $this->fail('Directory destination must be refused');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Install destination', $exception->getMessage());
        }
        $this->assertFileExists($sentinel);
        $first = $service->publish($source, $f->path('install'));
        $next = $f->executable('next-source', 'next');
        $existing = $f->write('install/.hatfield-versions/'.hash_file('sha256', $next), file_get_contents($next));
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

    public function testPharArchivesUsePharSuffixAndKeepLegacyVersionsSafe(): void
    {
        $f = $this->fixture;
        $service = new InstalledArtifactCache();
        $legacySource = $f->executable('legacy-source', 'legacy');
        $legacy = $service->publish($legacySource, $f->path('install'));
        $this->assertSame(hash_file('sha256', $legacySource), basename($legacy));
        $this->assertSame('.hatfield-versions/'.basename($legacy), readlink($f->path('install/hatfield')));

        // Existing extensionless versions stay runnable while new PHP archives
        // get the physical .phar suffix Amp inspects at broker readiness.
        $samePharSource = $f->write('same.phar', (string) file_get_contents($legacySource), true);
        $phar = $service->publish($samePharSource, $f->path('install'));
        $this->assertSame(basename($legacy).'.phar', basename($phar));
        $this->assertSame('.hatfield-versions/'.basename($phar), readlink($f->path('install/hatfield')));
        $this->assertSame([
            'from' => basename($legacy),
            'previous' => null,
            'to' => basename($phar),
        ], json_decode((string) file_get_contents($f->path('install/.hatfield-versions/publication.json')), true, flags: \JSON_THROW_ON_ERROR));
        $this->assertFileExists($legacy);

        $second = $service->publish($f->executable('second.phar', 'second'), $f->path('install'));
        $third = $service->publish($f->executable('third.phar', 'third'), $f->path('install'));
        $next = $f->path('install/.hatfield-versions/next');
        symlink('.hatfield-versions/'.basename($third), $next);
        $fourth = $service->publish($f->executable('fourth.phar', 'fourth'), $f->path('install'));
        $this->assertFalse(is_link($next), 'Stale .phar next pointer must be recognized and replaced.');
        $this->assertSame([
            'from' => basename($third),
            'previous' => basename($second),
            'to' => basename($fourth),
        ], json_decode((string) file_get_contents($f->path('install/.hatfield-versions/publication.json')), true, flags: \JSON_THROW_ON_ERROR));
        foreach ([$phar, $second, $third, $fourth] as $version) {
            $this->assertStringEndsWith('.phar', $version);
            $this->assertSame(substr(basename($version), 0, 64), hash_file('sha256', $version));
        }

        $legacyLock = $service->acquireArtifact($legacy);
        $pharLock = $service->acquireArtifact($phar);
        $this->assertNotNull($legacyLock);
        $this->assertNotNull($pharLock);
        $f->collect($service, install: 'install');
        $this->assertFileDoesNotExist($second);
        $this->assertFileExists($legacy);
        $this->assertFileExists($phar);
        $this->assertFileExists($third);
        $this->assertFileExists($fourth);

        $legacyLock->release();
        $f->collect($service, install: 'install');
        $this->assertFileDoesNotExist($legacy);
        $this->assertFileExists($phar);
        $pharLock->release();
        $f->collect($service, install: 'install');
        $this->assertFileDoesNotExist($phar);
        $this->assertFileExists($third);
        $this->assertFileExists($fourth);

        $mismatch = $f->write('install/.hatfield-versions/'.str_repeat('f', 64).'.phar', 'content-hash-mismatch', true);
        $events = $f->collect($service, install: 'install');
        $this->assertFileExists($mismatch);
        $this->assertContains('content_hash_mismatch', array_column($events, 'reason'));
    }
}
