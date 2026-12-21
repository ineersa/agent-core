<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Listener\HotkeysCommandHandler;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(HotkeysCommandHandler::class)]
final class HotkeysCommandHandlerTest extends TestCase
{
    #[Test]
    public function listsContextsAndGlobalShortcutsInTheirDisplayOrder(): void
    {
        $text = $this->hotkeys();

        $offsets = array_map(static fn (string $heading): int|false => strpos($text, '**'.$heading.'**'), ['Global', 'History', 'Editor', 'Completion', 'Model']);
        $this->assertNotContains(false, $offsets);
        $sorted = $offsets;
        sort($sorted);
        $this->assertSame($sorted, $offsets);

        preg_match_all('/^\| (Ctrl\+[^|]+) \|/m', substr($text, 0, (int) strpos($text, '**History**')), $global);
        $this->assertSame(['Ctrl+C', 'Ctrl+D', 'Ctrl+B', 'Ctrl+R', 'Ctrl+G', 'Ctrl+O', 'Ctrl+\\\\'], array_map('trim', $global[1]));
    }

    #[Test]
    public function escapesMarkdownInCells(): void
    {
        $text = $this->hotkeys();

        // The backslash key and bracketed placeholder must reach the screen literally.
        $this->assertStringContainsString('| Ctrl+\\\\ | Toggle subagent live view |', $text);
        $this->assertStringContainsString('insert \\[Image #N\\] placeholder', $text);
    }

    private function hotkeys(): string
    {
        $harness = new VirtualTuiHarness();
        $result = (new HotkeysCommandHandler($harness->screen()->promptEditor()))->handle(new SlashCommand('hotkeys', '', '/hotkeys'));
        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertSame('markdown', $result->style);

        return $result->text;
    }
}
