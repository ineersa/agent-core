<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Application;

use Ineersa\Tui\Application\SessionTui;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Completion\SlashCommandCompletionProvider;
use Ineersa\Tui\Listener\CompletionListener;
use Ineersa\Tui\Listener\CtrlCInputInterceptor;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Widget\TextWidget;

final class SessionTuiTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    #[TestWith(["\x04"])]
    #[TestWith(["\r"])]
    public function testStopFlushesCompletionRemovalAlreadyRequestedByInput(string $exitKey): void
    {
        $harness = new VirtualTuiHarness(columns: 100, rows: 30);
        $tui = $harness->tui();
        $screen = $harness->screen();
        $context = $this->buildTuiContext()->withTui($tui)->withScreen($screen)->withState(new TuiSessionState('completion-stop'))->build();
        (new CompletionListener(new SlashCommandCompletionProvider(new SlashCommandCatalog())))->register($context);
        (new CtrlCInputInterceptor())->register($context);
        $screen->editorWidget()->onSubmit(static fn () => $tui->stop());
        $this->assertInstanceOf(SessionTui::class, $tui);
        $tui->setSensitiveOverlayCleanup($screen->removeAllOverlays(...));
        $harness->startInputLoop();
        $screen->promptEditor()->typeText('/exi');
        $harness->sendInput("\t");
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $buffer->write($harness->terminal()->consumeOutput());
        $this->assertStringContainsString('Completions', $buffer->getScreen());

        // Do not use harness sendInput here: its extra processRender after the
        // input dispatch would hide a missing flush inside stop itself.
        $tui->handleInput($exitKey);
        $this->assertFalse($tui->isRunning());
        $buffer->write($harness->terminal()->consumeOutput());
        $this->assertStringNotContainsString('Completions', $buffer->getScreen());
        $tui->stop();
        $this->assertSame('', $harness->terminal()->consumeOutput());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testStopOnlyFlushesRequestedCleanupBeforeRestore(bool $flush): void
    {
        $terminal = new VirtualTerminal(columns: 80, rows: 24);
        $tui = new SessionTui(terminal: $terminal);
        $text = new TextWidget('pending');
        $tui->add($text);
        $tui->start();
        $tui->processRender();
        $calls = 0;
        $tui->setSensitiveOverlayCleanup(static function () use (&$calls, $text, $flush): bool {
            ++$calls;
            $text->setText('cleaned');

            return $flush;
        });
        $beforeStop = \strlen($terminal->getOutput());
        $tui->stop();
        $afterStop = substr($terminal->getOutput(), $beforeStop);
        if ($flush) {
            $this->assertStringContainsString('cleaned', $afterStop);
            $this->assertLessThan(strpos($afterStop, "\x1b[0 q"), strpos($afterStop, 'cleaned'));
        } else {
            $this->assertStringNotContainsString('cleaned', $afterStop);
        }
        $tui->stop();
        $this->assertSame(1, $calls);
    }

    public function testStopRestoresTerminalWhenCleanupThrows(): void
    {
        $terminal = new VirtualTerminal(columns: 80, rows: 24);
        $tui = new SessionTui(terminal: $terminal);
        $tui->start();
        $tui->setSensitiveOverlayCleanup(static function (): never {
            throw new \RuntimeException('fixture cleanup failure');
        });
        $this->expectExceptionMessage('fixture cleanup failure');
        try {
            $tui->stop();
        } finally {
            $this->assertStringContainsString("\x1b[0 q", $terminal->getOutput());
            $this->assertFalse($tui->isRunning());
        }
    }
}
