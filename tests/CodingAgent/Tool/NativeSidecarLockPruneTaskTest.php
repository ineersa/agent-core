<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Amp\ByteStream\BufferedReader;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\NativeSidecarLockPruneTask;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class NativeSidecarLockPruneTaskTest extends IsolatedKernelTestCase
{
    public function testConfiguredExclusiveFactoryKeepsCanonicalKeyAndRemovesOnRelease(): void
    {
        $directory = self::getContainer()->getParameter('app.cwd');
        $this->assertSame(getcwd(), $directory);
        $status = $directory.'/example.status';
        $locks = $directory.'/.hatfield/locks/bash-sidecars';
        $lifecycle = self::getContainer()->get(ProcessLifecycle::class);
        $key = 'bash.sidecars.'.hash('sha256', $status);
        $lifecycle->withSidecarLock($directory.'/./example.status', function () use ($locks, $key, &$path): void {
            $path = $this->lockPath($locks, $key);
            $this->assertFileExists($path);
            $this->assertFalse((new LockFactory(new FlockStore($locks)))->createLock($key)->acquire());
        });
        $this->assertFileDoesNotExist($path);
    }

    public function testPrunesOnlyOldIdleEmptyRegularSidecarLocks(): void
    {
        $dir = TestDirectoryIsolation::createProjectTempDir('sidecar-locks');
        $clock = Clock::get();
        Clock::set(new MockClock('2026-12-04 12:00:00 UTC'));
        try {
            $cutoff = Clock::get()->now()->getTimestamp() - 86400;
            $paths = [];
            foreach (['boundary', 'busy', 'young', 'data', 'symlink', 'directory', 'fifo'] as $name) {
                $paths[$name] = $this->fixture($dir, $name, 'young' === $name ? $cutoff + 1 : $cutoff);
            }
            file_put_contents($paths['data'], 'keep');
            touch($paths['data'], $cutoff);
            $other = $dir.'/sf.other-domain.ABCdef+.lock';
            file_put_contents($other, '');
            touch($other, $cutoff);
            unlink($paths['symlink']);
            symlink($paths['boundary'], $paths['symlink']);
            unlink($paths['directory']);
            mkdir($paths['directory']);
            unlink($paths['fifo']);
            posix_mkfifo($paths['fifo'], 0600);
            $busy = (new LockFactory(new FlockStore($dir)))->createLock($this->key('busy'));
            $this->assertTrue($busy->acquire());
            try {
                $task = new NativeSidecarLockPruneTask($dir, new NullLogger());
                $task();
                $this->assertFileDoesNotExist($paths['boundary']);
                $this->assertFileExists($paths['busy']);
                $this->assertFileExists($paths['young']);
                $this->assertSame('keep', file_get_contents($paths['data']));
                $this->assertTrue(is_link($paths['symlink']));
                $this->assertDirectoryExists($paths['directory']);
                $this->assertSame('fifo', filetype($paths['fifo']));
                $this->assertFileExists($other);
            } finally {
                $busy->release();
            }
            $task();
            $this->assertFileDoesNotExist($paths['busy']);
        } finally {
            Clock::set($clock);
            TestDirectoryIsolation::removeDirectory($dir);
        }
    }

    public function testBoundedDirectScanMakesProgressAndRefusesAliasedRoot(): void
    {
        $root = TestDirectoryIsolation::createProjectTempDir('sidecar-locks-page');
        try {
            mkdir($root.'/locks');
            mkdir($root.'/locks/nested');
            symlink($root.'/locks', $root.'/alias');
            $old = Clock::get()->now()->getTimestamp() - 172800;
            $nested = $this->fixture($root.'/locks/nested', 'nested', $old);
            $paths = [];
            for ($i = 0; $i < 505; ++$i) {
                $paths[] = $this->fixture($root.'/locks', 'page-'.$i, $old);
            }
            (new NativeSidecarLockPruneTask($root.'/alias', new NullLogger()))();
            $this->assertCount(505, array_filter($paths, is_file(...)));
            $task = new NativeSidecarLockPruneTask($root.'/locks', new NullLogger());
            $task();
            $remaining = array_filter($paths, is_file(...));
            $this->assertGreaterThanOrEqual(5, \count($remaining));
            $this->assertLessThan(505, \count($remaining));
            $task();
            $this->assertSame([], array_filter($paths, is_file(...)));
            $this->assertFileExists($nested);
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }

    #[TestWith([false, 'HELD'])]
    #[TestWith([true, 'REFUSED'])]
    public function testWaiterWithOpenedOldInodeNeedsNewProtocol(bool $validate, string $expected): void
    {
        // Pause the real Symfony waiter after open and before flock. Old clients
        // can hold the unlinked inode alongside a new holder; overlap is unsupported.
        $this->exerciseInodeRace($validate ? 'new' : 'old', $expected);
    }

    public function testPrunerRefusesReplacedInode(): void
    {
        $this->exerciseInodeRace('prune', 'KEPT');
    }

    #[TestWith(['silent', null])]
    #[TestWith(['warning', 'injected acquire warning'])]
    #[TestWith(['fallback', null])]
    public function testAcquireFailureLogsOnlyItsOwnWarningAndClosesHandle(string $mode, ?string $error): void
    {
        $dir = TestDirectoryIsolation::createProjectTempDir('sidecar-locks-error');
        try {
            $path = $this->fixture($dir, 'failed-acquire', Clock::get()->now()->getTimestamp() - 172800);
            // Isolate PHP's namespaced filesystem hooks to this subprocess.
            $script = <<<'PHP'
namespace Ineersa\CodingAgent\Tool {
    function fopen(string $path, string $mode) {
        $GLOBALS['openModes'][] = $mode;
        if ('fallback' === $GLOBALS['argv'][3] && 'r+b' === $mode) {
            trigger_error('injected writable open refusal', E_USER_WARNING);
            return false;
        }
        $handle = \fopen($path, $mode);
        trigger_error('unrelated earlier warning', E_USER_WARNING);
        return $handle;
    }
    function flock($handle, int $operation, &$blocked = null): bool {
        $GLOBALS['observedHandle'] = $handle;
        $blocked = 0;
        if ('warning' === $GLOBALS['argv'][3]) {
            trigger_error('injected acquire warning', E_USER_WARNING);
        }
        return false;
    }
}
namespace {
    require $argv[1].'/vendor/autoload.php';
    $logger = new \Ineersa\AgentCore\Tests\Support\TestLogger();
    (new \Ineersa\CodingAgent\Tool\NativeSidecarLockPruneTask($argv[2], $logger))();
    echo json_encode([$logger->records, is_resource($GLOBALS['observedHandle']), $GLOBALS['openModes']], JSON_THROW_ON_ERROR), "\n";
}
PHP;
            $env = getenv();
            unset($env['HATFIELD_SESSION_ID']);
            $child = Process::start([\PHP_BINARY, '-r', $script, ProjectDir::get(), $dir, $mode], $dir, $env);
            try {
                $line = (new BufferedReader($child->getStdout()))->readUntil("\n", new TimeoutCancellation(2));
                $this->assertSame([[['level' => 'warning', 'message' => 'background_process.sidecar_lock_prune_failed', 'context' => [
                    'component' => 'tool.background_process', 'event_type' => 'background_process.sidecar_lock_prune_failed',
                    'run_id' => null, 'session_id' => null, 'operation' => 'acquire', 'error' => $error,
                ]]], false, 'fallback' === $mode ? ['r+b', 'rb'] : ['r+b']], json_decode($line, true, flags: \JSON_THROW_ON_ERROR));
                $this->assertFileExists($path);
            } finally {
                $child->getStdin()->close();
                $this->assertSame(0, $child->join(new TimeoutCancellation(2)));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($dir);
        }
    }

    private function exerciseInodeRace(string $mode, string $expected): void
    {
        // Independent PHP isolates the namespaced open/flock barrier and proves
        // real cross-process inode ownership, which mocked stores cannot show.
        // Pipe tokens synchronize each step; timeouts are failure caps only.
        $dir = TestDirectoryIsolation::createProjectTempDir('sidecar-locks-race');
        $key = $this->key('race');
        $factory = new LockFactory(new FlockStore($dir, removeOnRelease: true));
        $initial = $factory->createLock($key);
        $next = $factory->createLock($key);
        $this->assertTrue($initial->acquire());
        $path = $this->lockPath($dir, $key);
        touch($path, Clock::get()->now()->getTimestamp() - 172800);
        $script = <<<'PHP'
namespace Ineersa\CodingAgent\Tool {
    function flock($handle, int $operation, &$blocked = null): bool {
        if (LOCK_UN !== ($operation & ~LOCK_NB)) {
            echo "OPEN\n";
            if ("replace\n" !== fgets(STDIN)) { exit(73); }
        }
        return \flock($handle, $operation, $blocked);
    }
}
namespace Symfony\Component\Lock\Store {
    function flock($handle, int $operation): bool {
        return \Ineersa\CodingAgent\Tool\flock($handle, $operation);
    }
}
namespace {
    require $argv[1].'/vendor/autoload.php';
    if ('prune' === $argv[4]) {
        (new \Ineersa\CodingAgent\Tool\NativeSidecarLockPruneTask($argv[2], new \Psr\Log\NullLogger()))();
        echo is_file($argv[5]) ? "KEPT\n" : "LOST\n";
        exit;
    }
    $factory = new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\FlockStore($argv[2], removeOnRelease: 'new' === $argv[4]));
    $lock = $factory->createLock($argv[3]);
    echo $lock->acquire() ? "HELD\n" : "REFUSED\n";
    if ("done\n" !== fgets(STDIN)) { exit(74); }
    $lock->release();
}
PHP;
        $env = getenv();
        unset($env['HATFIELD_SESSION_ID']);
        $child = Process::start([\PHP_BINARY, '-r', $script, ProjectDir::get(), $dir, $key, $mode, $path], $dir, $env);
        try {
            $reader = new BufferedReader($child->getStdout());
            $this->assertSame('OPEN', $reader->readUntil("\n", new TimeoutCancellation(2)));
            $initial->release();
            $this->assertTrue($next->acquire());
            touch($path, Clock::get()->now()->getTimestamp() - 172800);
            $child->getStdin()->write("replace\n");
            $this->assertSame($expected, $reader->readUntil("\n", new TimeoutCancellation(2)));
            $this->assertFileExists($path);
            if ('prune' !== $mode) {
                $child->getStdin()->write("done\n");
            }
        } finally {
            $child->getStdin()->close();
            try {
                $this->assertSame(0, $child->join(new TimeoutCancellation(2)));
            } finally {
                $initial->release();
                $next->release();
                TestDirectoryIsolation::removeDirectory($dir);
            }
        }
    }

    private function fixture(string $dir, string $name, int $mtime): string
    {
        $key = $this->key($name);
        $lock = (new LockFactory(new FlockStore($dir)))->createLock($key);
        $this->assertTrue($lock->acquire());
        $lock->release();
        $path = $this->lockPath($dir, $key);
        touch($path, $mtime);

        return $path;
    }

    private function key(string $name): string
    {
        return 'bash.sidecars.'.hash('sha256', $name);
    }

    private function lockPath(string $dir, string $key): string
    {
        $stem = substr($key, 0, 50).'.'.strtr(substr(base64_encode(hash('sha256', $key, true)), 0, 7), '/', '_');

        return $dir.'/sf.'.$stem.'.lock';
    }
}
