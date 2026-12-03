<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\E2E;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Tui\Tests\E2E\Support\TuiE2eSessionCatalogSeeder;
use Ineersa\Tui\Tests\Screen\TuiResumeSessionVirtualTest;
use Ineersa\Tui\Tests\Support\ResumeCanonicalEventsFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Minimal tmux lifecycle proof for /resume direct repaint.
 *
 * Seeds a real hatfield_session row + canonical events without an LLM turn.
 * Canonical block reconstruction remains virtual-owned
 * ({@see TuiResumeSessionVirtualTest}).
 *
 * @group tui-e2e-replay
 */
#[Group('tui-e2e-replay')]
final class TuiResumeSessionSwitchE2eTest extends TestCase
{
    private TmuxHarness $tmux;
    private string $testProjectDir;

    /** @var array{app: string, appEnv: string}|null */
    private ?array $dbPaths = null;

    protected function setUp(): void
    {
        if (!TmuxHarness::isAvailable()) {
            $this->markTestSkipped('tmux is not installed. Skipping TUI e2e tests.');
        }

        $this->tmux = new TmuxHarness();
        $this->testProjectDir = $this->createIsolatedProjectDir();
        $this->tmux->setSnapshotDir($this->testProjectDir);
    }

    protected function tearDown(): void
    {
        if (isset($this->tmux)) {
            $this->tmux->killAll();
        }
        // Controller/session children can briefly hold files under the isolated
        // tree after pane exit; remove only after tmux sessions are gone.
        if (isset($this->testProjectDir)) {
            TestDirectoryIsolation::removeDirectory($this->testProjectDir);
        }
    }

    public function testResumeRepaintsSelectedSessionInVisiblePane(): void
    {
        $paths = $this->dbPaths ?? $this->fail('DB paths must be allocated before seeding');
        $sessionId = TuiE2eSessionCatalogSeeder::createSession(
            $this->testProjectDir,
            $paths['appEnv'],
            'Tell me about testing.',
        );
        ResumeCanonicalEventsFixture::write($this->testProjectDir, $sessionId);

        $pane = $this->startPane('tui-resume-repaint');

        try {
            $this->tmux->waitForTuiReady($pane);

            $this->tmux->sendKey($pane, 'C-u');
            $this->tmux->sendLiteral($pane, "/resume {$sessionId}");
            $this->tmux->sendKey($pane, 'Enter');

            $visiblePane = $this->tmux->waitForCallback(
                $pane,
                static function (string $cap) use ($sessionId): bool {
                    if (!str_contains($cap, $sessionId)) {
                        return false;
                    }
                    if (!str_contains($cap, 'Here is the answer you requested.')) {
                        return false;
                    }
                    if (!str_contains($cap, '█') || !str_contains($cap, '◆')) {
                        return false;
                    }

                    return str_contains($cap, '● idle') || str_contains($cap, '◐ Work');
                },
                timeout: TmuxHarness::TUI_STARTUP_LOGO_TIMEOUT_PARALLEL,
                message: 'Resumed pane must show target session id, canonical fixture text, chrome, and active status',
                history: 2500,
            );

            $this->assertStringContainsString($sessionId, $visiblePane);
            $this->assertStringContainsString('Here is the answer you requested.', $visiblePane);
            $this->assertStringContainsString('█', $visiblePane);
            $this->assertStringContainsString('◆', $visiblePane);
            $this->assertTrue(
                str_contains($visiblePane, '● idle') || str_contains($visiblePane, '◐ Work'),
                'Resumed session must show active TUI status',
            );

            $this->tmux->saveAnsiSnapshot($pane, 'resume-repaint');
            $this->tmux->sendKey($pane, 'C-d');
        } catch (\Throwable $e) {
            $this->tmux->saveAnsiSnapshot($pane, 'resume-repaint-FAILURE');
            try {
                $this->tmux->sendKey($pane, 'C-d');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * Real tty descriptor sharing, libuv and SIGWINCH cannot be proved by a
     * virtual screen. Transport backpressure is separately barrier-tested;
     * this case proves the host wiring and terminal resume/resize integration.
     */
    public function testStartupResumeRepaintsAfterOpeningAnInitiallySmallTerminal(): void
    {
        if (!\extension_loaded('uv')) {
            $this->markTestSkipped('The shared-tty nonblocking regression requires libuv.');
        }
        $paths = $this->dbPaths ?? $this->fail('Missing isolated DB paths.');
        $sessionId = TuiE2eSessionCatalogSeeder::createSession($this->testProjectDir, $paths['appEnv'], 'Long transcript');
        ResumeCanonicalEventsFixture::write($this->testProjectDir, $sessionId);
        $eventPath = $this->testProjectDir.'/.hatfield/sessions/'.$sessionId.'/events.jsonl';
        $this->assertStringStartsWith(realpath($this->testProjectDir).'/', realpath($eventPath));
        $this->assertSame(realpath($this->testProjectDir).'/.hatfield', realpath($this->testProjectDir.'/.hatfield'));
        $events = file_get_contents($eventPath);
        $longText = implode("\n\n", array_map(static fn (int $i): string => 'TRANSCRIPT ROW '.$i.' of the resumed long answer.', range(1, 100)));
        file_put_contents($eventPath, str_replace('Here is the answer you requested.', substr(json_encode($longText, \JSON_THROW_ON_ERROR), 1, -1), $events));
        file_put_contents($this->testProjectDir.'/.hatfield/mcp.json', json_encode(['mcpServers' => ['fixture' => ['command' => \PHP_BINARY, 'args' => [ProjectDir::get().'/tests/CodingAgent/Mcp/Fixtures/stdio-echo-server.php']]]], \JSON_THROW_ON_ERROR));

        $pane = $this->tmux->startDetached(
            command: 'REVOLT_DRIVER='.escapeshellarg('Revolt\\EventLoop\\Driver\\UvDriver').' '.$this->agentCommand().' --resume='.escapeshellarg($sessionId),
            prefix: 'resume-resize', width: 80, height: 24, cwd: $this->testProjectDir,
        );
        try {
            $capture = $this->tmux->waitForCallback($pane, static fn (string $cap): bool => str_contains($cap, 'fixture (2)') && str_contains($cap, 'session '.$sessionId), timeout: 10, message: 'Long resumed frame and MCP must be visible', history: 0);
            $this->tmux->saveAnsiSnapshot($pane, 'resume-startup-80x24');
            $this->assertResumedTranscriptFrame($capture);
            foreach ([[102, 60], [80, 24]] as [$columns, $rows]) {
                new Process(['tmux', 'resize-window', '-t', $pane->session, '-x', (string) $columns, '-y', (string) $rows])->mustRun();
                $capture = $this->tmux->waitForCallback($pane, static fn (string $cap): bool => str_contains($cap, str_repeat('─', $columns)) && str_contains($cap, 'fixture (2)') && str_contains($cap, 'session '.$sessionId), timeout: 10, message: 'Resized frame must include its current chrome and footer', history: 0);
                $this->assertSame(1, substr_count($capture, '◆ test'));
                $this->assertSame(1, substr_count($capture, 'session '.$sessionId));
                $this->assertSame(1, substr_count($capture, 'Working...'));
                $this->assertResumedTranscriptFrame($capture);
                $this->tmux->saveAnsiSnapshot($pane, 'resume-resize-'.$columns.'x'.$rows);
            }
            $this->tmux->sendLiteral($pane, 'resized editor input');
            $this->tmux->waitForCallback($pane, static fn (string $cap): bool => str_contains($cap, 'resized editor input'), timeout: 5, message: 'Editor must remain usable after resize', history: 0);
            $this->tmux->sendKey($pane, 'C-u');
        } finally {
            $this->tmux->sendKey($pane, 'C-d');
        }
    }

    /** Real stty restoration requires a tty; virtual terminal state cannot prove it. */
    public function testHardOutputFailureRestoresTheOwnedTerminal(): void
    {
        $pane = $this->tmux->startDetached(
            command: 'HOME='.escapeshellarg($this->testProjectDir.'/home').' '.escapeshellarg(\PHP_BINARY).' '.escapeshellarg(__DIR__.'/../Support/TerminalFailureLifecycleProbe.php').' '.escapeshellarg(ProjectDir::get().'/vendor/autoload.php'),
            prefix: 'terminal-failure-restore', width: 100, height: 24, cwd: $this->testProjectDir,
        );
        try {
            $capture = $this->tmux->waitForCallback($pane, static fn (string $cap): bool => str_contains($cap, 'LIFECYCLE_RESULT'), timeout: 5, message: 'Owned terminal must report restoration after output failure', history: 0);
            $this->assertStringContainsString('LIFECYCLE_RESULT raw=yes restored=yes primary=yes', $capture);
        } finally {
            $this->tmux->sendKey($pane, 'C-d');
        }
    }

    private function assertResumedTranscriptFrame(string $capture): void
    {
        preg_match_all('/TRANSCRIPT ROW ([0-9]+) of the resumed long answer\./', $capture, $matches);
        $rows = array_map(intval(...), $matches[1]);
        $this->assertNotEmpty($rows, 'Visible transcript must contain more than chrome.');
        $this->assertSame(range(101 - \count($rows), 100), $rows, 'Visible transcript must be the ordered, contiguous tail of this session.');
        $this->assertSame(1, substr_count($capture, 'TRANSCRIPT ROW 100 of the resumed long answer.'));
        $this->assertNotFalse(strpos($capture, 'Working...'));
        $this->assertNotFalse(strpos($capture, '◆ test'));
        $this->assertLessThan(strpos($capture, 'Working...'), strpos($capture, 'TRANSCRIPT ROW 100'));
        $this->assertLessThan(strpos($capture, '◆ test'), strpos($capture, 'Working...'));
    }

    private function startPane(string $prefix): TmuxPane
    {
        return $this->tmux->startDetached(
            command: $this->agentCommand(),
            prefix: $prefix,
            width: 120,
            height: 60,
            cwd: $this->testProjectDir,
        );
    }

    private function agentCommand(): string
    {
        $paths = $this->dbPaths ?? $this->fail('DB paths must be allocated before building agent command');

        // Draft boot only — no LLM fixture/env; resume loads seeded canonical events.
        return \sprintf(
            'APP_ENV=test %sHOME=%s %s %s agent --model=llama_cpp_test/test --tools-excluded=bash 2>&1',
            TuiE2eDatabaseEnv::shellPrefixWithSourceMessenger(
                $paths['appEnv'],
                $this->testProjectDir,
            ),
            escapeshellarg($this->testProjectDir.'/home'),
            escapeshellarg(\PHP_BINARY),
            escapeshellarg(ProjectDir::get().'/bin/console'),
        );
    }

    private function createIsolatedProjectDir(): string
    {
        $dir = TestDirectoryIsolation::createProjectTempDir('tui-e2e');
        @mkdir($dir.'/.hatfield', 0o777, true);

        $allocated = TuiE2eDatabaseEnv::allocateIsolatedPaths(
            ProjectDir::get(),
            $dir,
            'tui-resume-',
        );
        $this->dbPaths = [
            'app' => $allocated['app'],
            'appEnv' => $allocated['appEnv'],
        ];

        $settings = TuiE2eDatabaseEnv::replayBaseSettings();
        TuiE2eDatabaseEnv::writeReplaySettings($dir, $settings);

        return $dir;
    }
}
