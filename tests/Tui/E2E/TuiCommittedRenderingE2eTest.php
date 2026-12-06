<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\E2E;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Real tmux scrollback/copy-mode proof; commands and acknowledgements are socket barriers. */
#[Group('tui-e2e-replay')]
final class TuiCommittedRenderingE2eTest extends TestCase
{
    public function testTicksCardsPopupsAndStopPreserveTerminalHistory(): void
    {
        if (!TmuxHarness::isAvailable()) {
            $this->markTestSkipped('tmux is required for physical scrollback proof.');
        }
        $directory = TestDirectoryIsolation::createProjectTempDir('committed-render');
        $tmux = new TmuxHarness();
        $tmux->setSnapshotDir($directory);
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($server, $error);
        $control = null;
        try {
            $pane = $tmux->startDetached(
                'exec env -u HATFIELD_SESSION_ID '.escapeshellarg(\PHP_BINARY).' '.escapeshellarg(__DIR__.'/../Support/CommittedRenderingProbe.php').' '.escapeshellarg(ProjectDir::get().'/vendor/autoload.php').' '.escapeshellarg('tcp://'.stream_socket_get_name($server, false)),
                prefix: 'committed-render', width: 100, height: 30, cwd: $directory,
            );
            $control = stream_socket_accept($server, 5);
            $this->assertIsResource($control, 'Rendering probe must connect its owned barrier socket.');
            stream_set_timeout($control, 5);
            $this->assertSame("ready\n", fgets($control));
            $tmux->waitForCaptureContains($pane, 'FRAME_0', timeout: 5);
            $historySize = static fn (): int => (int) trim(new Process(['tmux', 'display-message', '-p', '-t', $pane->paneId, '#{history_size}'], timeout: 5)->mustRun()->getOutput());
            $baseline = $historySize();
            $send = static function (string $command, string $response = "rendered\n") use ($control): void {
                fwrite($control, $command."\n");
                fflush($control);
                self::assertSame($response, fgets($control), 'Probe must acknowledge the completed frame.');
            };
            new Process(['tmux', 'copy-mode', '-t', $pane->paneId, '-u'], timeout: 5)->mustRun();
            $copyPosition = trim(new Process(['tmux', 'display-message', '-p', '-t', $pane->paneId, '#{pane_in_mode}:#{scroll_position}'], timeout: 5)->mustRun()->getOutput());
            $this->assertStringStartsWith('1:', $copyPosition);
            for ($i = 1; $i <= 20; ++$i) {
                $send('step');
            }
            $tmux->waitForCaptureContains($pane, 'FRAME_20', timeout: 5);
            $this->assertSame($baseline, $historySize(), 'A clipped ticking tool header and parallel live cards must not grow history.');
            $this->assertSame($copyPosition, trim(new Process(['tmux', 'display-message', '-p', '-t', $pane->paneId, '#{pane_in_mode}:#{scroll_position}'], timeout: 5)->mustRun()->getOutput()));
            new Process(['tmux', 'send-keys', '-t', $pane->paneId, '-X', 'cancel'], timeout: 5)->mustRun();
            $beforePopup = $tmux->capturePlain($pane);
            $send('open');
            $tmux->waitForCaptureContains($pane, 'POPUP_SENTINEL_1', timeout: 5);
            $this->assertSame($baseline, $historySize());
            $send('close');
            $tmux->waitForCallback($pane, static fn (string $capture): bool => $capture === $beforePopup, timeout: 5, message: 'Closing the popup must restore the exact screen without blank rows.', history: 0);
            $this->assertSame($baseline, $historySize());
            $tmux->saveAnsiSnapshot($pane, 'committed-live-cards');
            $history = $tmux->capturePlainWithHistory($pane);
            for ($i = 1; $i <= 80; ++$i) {
                $this->assertSame(1, substr_count($history, \sprintf('HISTORY_%03d', $i)));
            }
            $send('open');
            $tmux->waitForCaptureContains($pane, 'POPUP_SENTINEL_1', timeout: 5);
            $send('stop', "stopped\n");
            $tmux->waitForCallback($pane, static fn (string $capture): bool => !str_contains($capture, 'POPUP_SENTINEL'), timeout: 5, message: 'Stopping must remove transient rows.', history: 0);
            $this->assertStringNotContainsString('POPUP_SENTINEL', $tmux->capturePlainWithHistory($pane));
            fwrite($control, "release\n");
            fflush($control);
            $tmux->waitUntilPaneExits($pane, timeout: 5);
        } finally {
            if (\is_resource($control)) {
                fclose($control);
            }
            fclose($server);
            $tmux->killAll();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }
}
