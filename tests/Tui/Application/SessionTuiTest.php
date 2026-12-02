<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Application;

use Ineersa\Tui\Application\SessionTui;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Widget\TextWidget;

final class SessionTuiTest extends TestCase
{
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
        $tui->setSensitiveOverlayCleanup(static function () use (&$calls, $text, $tui, $flush): bool {
            ++$calls;
            $text->setText('cleaned');
            $tui->requestRender();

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
