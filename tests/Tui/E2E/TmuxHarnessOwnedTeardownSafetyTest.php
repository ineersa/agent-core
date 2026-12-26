<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\E2E;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * TmuxHarness teardown must obey root AGENTS.md: never signal root-owned or
 * HATFIELD_SESSION_ID processes, never force-kill leftovers, and never destroy
 * a tmux session while protected descendants remain (kill-session would SIGHUP
 * them). Unreadable/empty environ is fail-closed as protected.
 *
 * Children exit by closing stdin. Only an untagged non-root child may be
 * signalled if it outlives EOF.
 */
final class TmuxHarnessOwnedTeardownSafetyTest extends TestCase
{
    /** @var list<array{process: resource, stdin: resource, tagged: bool}> */
    private array $children = [];

    private ?string $tempDir = null;

    protected function tearDown(): void
    {
        $allEnded = true;
        foreach ($this->children as $child) {
            if (\is_resource($child['stdin'])) {
                fclose($child['stdin']);
            }
            // The end of its input ends the child. Safety cap only: the alarm interrupts the wait for one that stays.
            pcntl_signal(\SIGALRM, static fn (): null => null, false);
            pcntl_alarm(1);
            $status = proc_get_status($child['process']);
            $ended = !$status['running'] || pcntl_waitid(\P_PID, $status['pid'], $info, \WEXITED | \WNOWAIT);
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
            if (!$ended) {
                $allEnded = false;
                // Never signal a protected child or block on proc_close() while it is stuck.
                if ($child['tagged'] || 0 === posix_geteuid()) {
                    continue;
                }
                proc_terminate($child['process']);
            }
            proc_close($child['process']);
        }
        $this->children = [];

        if (null !== $this->tempDir) {
            TestDirectoryIsolation::removeDirectory($this->tempDir);
            $this->tempDir = null;
        }
        $this->assertTrue($allEnded, 'A child outlived the end of its input');
    }

    #[Test]
    public function sessionTaggedSameUidChildIsProtected(): void
    {
        if (0 === posix_getuid()) {
            $this->markTestSkipped('Root AGENTS.md forbids signaling from UID 0; predicate proof runs as non-root.');
        }

        $pid = $this->spawnChildWithEnv(['HATFIELD_SESSION_ID' => 'tmux-harness-safety-tagged']);
        $harness = new TmuxHarness();

        $this->assertTrue($this->invokePrivate($harness, 'isSameUidProcess', [$pid]));
        $this->assertTrue($this->invokePrivate($harness, 'isProtectedProcess', [$pid]));
        $this->assertFalse($this->invokePrivate($harness, 'isUntaggedOwnedProcess', [$pid]));
        $this->assertSame('HATFIELD_SESSION_ID', $this->invokePrivate($harness, 'protectedProcessReason', [$pid]));
    }

    #[Test]
    public function untaggedSameUidChildIsNotProtected(): void
    {
        if (0 === posix_getuid()) {
            $this->markTestSkipped('Root AGENTS.md forbids signaling from UID 0; predicate proof runs as non-root.');
        }

        $pid = $this->spawnChildWithEnv([]);
        $harness = new TmuxHarness();

        $this->assertTrue($this->invokePrivate($harness, 'isSameUidProcess', [$pid]));
        $this->assertFalse($this->invokePrivate($harness, 'isProtectedProcess', [$pid]));
        $this->assertTrue($this->invokePrivate($harness, 'isUntaggedOwnedProcess', [$pid]));
    }

    #[Test]
    public function emptyEnvironIsProtectedFailClosed(): void
    {
        if (0 === posix_getuid()) {
            $this->markTestSkipped('Root AGENTS.md forbids signaling from UID 0; predicate proof runs as non-root.');
        }

        // proc_open with an empty env yields an empty /proc/<pid>/environ on Linux.
        $pid = $this->spawnChildWithEnv([], clearInheritedEnv: true);
        $harness = new TmuxHarness();

        $this->assertTrue($this->invokePrivate($harness, 'isSameUidProcess', [$pid]));
        $this->assertTrue($this->invokePrivate($harness, 'isProtectedProcess', [$pid]));
        $this->assertFalse($this->invokePrivate($harness, 'isUntaggedOwnedProcess', [$pid]));
        $this->assertSame('environ-empty', $this->invokePrivate($harness, 'protectedProcessReason', [$pid]));
    }

    #[Test]
    #[Group('tui-e2e-replay')]
    public function scopedTemporaryDirectoryReachesPaneOnPreExistingServer(): void
    {
        require_once ProjectDir::get().'/.castor/helpers.php';
        $this->tempDir = TestDirectoryIsolation::createOsTempDir('tmux-old-server');
        $socket = $this->tempDir.'/socket';
        $tmux = 'tmux -S '.escapeshellarg($socket);
        $scope = \CastorTasks\qa_os_temporary_directory((string) getenv('HATFIELD_QA_RUN_ID'), \CastorTasks\project_root_dir());
        $this->assertNotNull($scope, 'The pane must use the recorded QA allocation.');
        $environment = ['TMPDIR' => $this->tempDir, 'HATFIELD_SESSION_ID' => false];
        $server = new Process(['tmux', '-S', $socket, '-f', '/dev/null', 'new-session', '-d', '-s', 'keeper',
            'php', '-r', 'fwrite(STDOUT, "ready\\n"); fread(STDIN, 1);'], env: $environment);
        $originalTmux = getenv('TMUX');
        $originalTemporary = getenv('TMPDIR');
        $harness = new TmuxHarness();
        $pane = null;
        try {
            $server->mustRun();
            $before = $this->invokePrivate($harness, 'runTmux', [$tmux.' show-environment -g TMPDIR']);
            putenv('TMUX='.$socket.',1,0');
            putenv('TMPDIR='.$scope);
            $pane = $harness->startDetached('exec env -u HATFIELD_SESSION_ID php -r '.escapeshellarg(
                'fwrite(STDOUT, "root=".sys_get_temp_dir()."\\nready\\n"); fread(STDIN, 1);'
            ));
            $harness->waitForCaptureContains($pane, 'ready', 2.0);
            $this->assertStringContainsString('root='.$scope."\n", $harness->capturePlain($pane));
            $after = $this->invokePrivate($harness, 'runTmux', [$tmux.' show-environment -g TMPDIR']);
            $this->assertSame('TMPDIR='.$this->tempDir, $before);
            $this->assertSame($before, $after, 'Never change the shared server environment.');
        } finally {
            try {
                if (null !== $pane && $harness->paneExists($pane)) {
                    $harness->sendKey($pane, 'C-d');
                    $harness->waitUntilPaneExits($pane, 2.0);
                }
                $harness->killAll();
            } finally {
                $this->invokePrivate($harness, 'runTmux', [$tmux.' kill-server']);
                false === $originalTmux ? putenv('TMUX') : putenv('TMUX='.$originalTmux);
                false === $originalTemporary ? putenv('TMPDIR') : putenv('TMPDIR='.$originalTemporary);
            }
        }
    }

    #[Test]
    #[Group('tui-e2e-replay')]
    public function paneIdReusedByAnotherSessionIsNotTheHarnessPane(): void
    {
        $this->tempDir = TestDirectoryIsolation::createOsTempDir('tmux-pane-reuse');
        $socket = $this->tempDir.'/socket';
        // A fresh server hands out %0 again, as when the shared server exited with the harness's last session.
        new Process(['tmux', '-S', $socket, '-f', '/dev/null', 'new-session', '-d', '-s', 'other-run',
            'php', '-r', 'fread(STDIN, 1);'], env: ['HATFIELD_SESSION_ID' => false])->mustRun();
        $originalTmux = getenv('TMUX');
        $harness = new TmuxHarness();
        try {
            putenv('TMUX='.$socket.',1,0');
            $this->assertTrue($harness->paneExists(new TmuxPane('other-run', '%0')));
            $this->assertFalse($harness->paneExists(new TmuxPane('tmux-harness-exited', '%0')));
        } finally {
            false === $originalTmux ? putenv('TMUX') : putenv('TMUX='.$originalTmux);
            $this->invokePrivate($harness, 'runTmux', ['tmux -S '.escapeshellarg($socket).' kill-server']);
        }
    }

    #[Test]
    #[Group('tui-e2e-replay')]
    public function killAllRefusesLiveNonzeroWindowAndCleansAfterProductShutdown(): void
    {
        if (!TmuxHarness::isAvailable()) {
            $this->markTestSkipped('tmux is required for owned teardown proof');
        }

        $harness = new TmuxHarness();
        $pane = $harness->startDetached(
            'exec env -u HATFIELD_SESSION_ID php -r '.escapeshellarg('fwrite(STDOUT, "ready\\n"); fflush(STDOUT); fread(STDIN, 1);'),
            'tmux-harness-graceful',
            80,
            24,
        );
        try {
            $harness->waitForCaptureContains($pane, 'ready', 2.0);
            $panePid = $harness->panePid($pane);
            $this->assertGreaterThan(1, $panePid);
            // Only this owned session changes. Never depend on the server's base-index.
            $this->invokePrivate($harness, 'runTmux', [\sprintf(
                'tmux move-window -s %s -t %s',
                escapeshellarg($pane->session),
                escapeshellarg($pane->session.':7'),
            )]);
            $this->assertTrue($harness->paneExists($pane));
            $stateCommand = \sprintf('tmux display-message -p -t %s "#{pane_dead}"', escapeshellarg($pane->paneId));
            $this->assertSame('0', $this->invokePrivate($harness, 'runTmux', [$stateCommand]));
            $refusal = null;
            try {
                $harness->killAll();
            } catch (\RuntimeException $e) {
                $refusal = $e;
            }
            $this->assertNotNull($refusal, 'A missing window 0 must not authorize killing a live session');
            $this->assertStringContainsString('still has live panes or pane processes', $refusal->getMessage());
            $this->assertTrue($harness->paneExists($pane));
            $this->assertSame('0', $this->invokePrivate($harness, 'runTmux', [$stateCommand]));
        } finally {
            if ($harness->paneExists($pane)) {
                $harness->sendKey($pane, 'C-d');
                $harness->waitUntilPaneExits($pane, 2.0);
            }
            $harness->killAll();
        }
        $this->assertFalse($harness->paneExists($pane));
    }

    #[Test]
    public function finalizeOwnedSessionShutdownRefusesProtectedAliveTreeWithoutDestroy(): void
    {
        if (0 === posix_getuid()) {
            $this->markTestSkipped('Root AGENTS.md forbids signaling from UID 0; predicate proof runs as non-root.');
        }

        $pid = $this->spawnChildWithEnv(['HATFIELD_SESSION_ID' => 'tmux-harness-protected-leak']);
        $harness = new TmuxHarness();
        $this->assertTrue($this->invokePrivate($harness, 'isProtectedProcess', [$pid]));

        try {
            $this->invokePrivate($harness, 'finalizeOwnedSessionShutdown', ['tmux-harness-protected-sim', $pid]);
            $this->fail('finalizeOwnedSessionShutdown must refuse destroy while a protected process remains');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to destroy tmux session', $e->getMessage());
            $this->assertStringContainsString('HATFIELD_SESSION_ID', $e->getMessage());
            $this->assertTrue(@posix_kill($pid, 0), 'protected process must remain untouched');
        }
    }

    /**
     * @param array<string, string> $extraEnv
     */
    private function spawnChildWithEnv(array $extraEnv, bool $clearInheritedEnv = false): int
    {
        $env = [];
        if (!$clearInheritedEnv) {
            foreach ($_ENV as $key => $value) {
                if (\is_string($key) && \is_string($value)) {
                    $env[$key] = $value;
                }
            }
            // Ensure the session tag is either present exactly as requested or absent.
            unset($env['HATFIELD_SESSION_ID']);
            // Guarantee a readable non-empty environ even when PHP $_ENV is empty.
            $env['TMUX_HARNESS_SAFETY'] = 'untagged';
            $env['PATH'] = getenv('PATH') ?: '/usr/bin:/bin';
        }
        foreach ($extraEnv as $key => $value) {
            $env[$key] = $value;
        }

        $pipes = [];
        $process = proc_open(
            ['php', '-r', 'echo getmypid(), "\n"; fread(STDIN, 1);'],
            [
                0 => ['pipe', 'r'],
                1 => ['socket'], // A pipe has no read timeout.
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($process);
        $this->assertIsResource($pipes[0]);
        $this->children[] = ['process' => $process, 'stdin' => $pipes[0], 'tagged' => isset($env['HATFIELD_SESSION_ID'])];
        // Written once PHP runs, so the environment read below is the child's own.
        stream_set_timeout($pipes[1], 2);
        $reported = trim((string) fgets($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertTrue(ctype_digit($reported), 'child did not report its pid');
        $pid = (int) $reported;
        $this->assertGreaterThan(1, $pid);
        $this->assertTrue(@posix_kill($pid, 0), 'child pid must still be alive for predicate inspection');

        return $pid;
    }

    /**
     * @param list<mixed> $args
     */
    private function invokePrivate(object $object, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod($object, $method);

        return $ref->invokeArgs($object, $args);
    }
}
