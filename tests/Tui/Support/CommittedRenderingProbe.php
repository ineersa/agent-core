<?php

declare(strict_types=1);

require $argv[1];

use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\Tui\Application\SessionTui;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Terminal\CompleteWriteTerminal;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Tui\Terminal\Terminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\TextWidget;

// A real tty, with a barrier socket to drive frames even while tmux's reader is
// in copy mode. No provider or wall-clock delay is part of this rendering proof.
$control = stream_socket_client($argv[2]);
if (false === $control) {
    throw new RuntimeException('Could not connect rendering barrier.');
}
stream_set_timeout($control, 10);
$clock = new MockClock('2026-12-01T00:00:00+00:00');
Clock::set($clock);
$tui = new SessionTui(terminal: new CompleteWriteTerminal(new Terminal(), \STDOUT), committedRegions: true);
$screen = new ChatScreen(new DefaultTheme(new ThemePalette('test', [])), 'committed-probe', new PromptEditor());
$screen->mount($tui);
$screen->setWorkingVisible(false);
$tui->setSensitiveOverlayCleanup($screen->removeAllOverlays(...));
$history = new TranscriptBlock('history', TranscriptBlockKindEnum::System, 'probe', 1, implode("\n", array_map(static fn (int $i): string => sprintf('HISTORY_%03d', $i), range(1, 80))));
$running = new TranscriptBlock('timer', TranscriptBlockKindEnum::ToolResult, 'probe', 2, 'Running', ['tool_name' => 'bash', 'started_at' => $clock->now()->format(\DATE_ATOM)], streaming: true);
$cards = static function (int $step): array {
    $blocks = [];
    foreach (range(1, 3) as $i) {
        $progress = new SubagentProgressSnapshotDTO('running', 'scout', 'agent_'.$i, 'child_'.$i, 'Parallel task '.$i, 'test/model', 'medium', toolCount: $step, activeTool: 'read: '.$step);
        $blocks[] = new TranscriptBlock('card_'.$i, TranscriptBlockKindEnum::ToolResult, 'probe', 2 + $i, '', ['tool_name' => 'subagent', 'subagent_progress' => $progress], streaming: true);
    }

    return $blocks;
};
$screen->setTranscriptBlocks([$history, $running, ...$cards(0)]);
$screen->setStatus('barrier', 'FRAME_0');
$tui->start();
$tui->processRender();
fwrite($control, "ready\n");
$overlay = new TextWidget("POPUP_SENTINEL_1\nPOPUP_SENTINEL_2\nPOPUP_SENTINEL_3");
$step = 0;
$base = microtime(true);
try {
    while (false !== ($line = fgets($control))) {
        $command = trim($line);
        if ('stop' === $command) {
            $tui->stop();
            fwrite($control, "stopped\n");
            // Keep the pane available for inspecting the final tty screen; the
            // test releases this application-level barrier before harness cleanup.
            fgets($control);
            break;
        }
        if ('open' === $command) {
            $screen->insertOverlayAfterEditor($overlay);
        } elseif ('close' === $command) {
            $screen->removeOverlay($overlay);
        } elseif ('step' === $command) {
            ++$step;
            $clock->modify('+1 second');
            // Use the native scheduler's explicit clock argument. Reflection only
            // obtains the test instance; it does not bypass construction or mutate it.
            $scheduler = new ReflectionProperty(Tui::class, 'tickScheduler')->getValue($tui);
            $scheduler->runDue($base + $step + 1);
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental($cards($step)));
            $screen->setStatus('barrier', 'FRAME_'.$step);
        } else {
            throw new RuntimeException('Unknown rendering barrier command: '.$command);
        }
        $tui->requestRender();
        $tui->processRender();
        fwrite($control, "rendered\n");
    }
} finally {
    $tui->stop();
    fclose($control);
}
