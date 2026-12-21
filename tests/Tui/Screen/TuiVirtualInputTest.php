<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\Tui\Command\CommandParser;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\DispatchShellCommand;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Command\SlashCommandRegistry;
use Ineersa\Tui\Command\SubmissionRouter;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Listener\HotkeysCommandHandler;
use Ineersa\Tui\Listener\SubmitListener;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Keybindings;

/**
 * Deterministic keyboard input and local command-route proofs without tmux.
 *
 * Test thesis: virtual terminal input routes through Symfony TUI focus + EditorWidget
 * into PromptEditor text state; unsupported {@code !!} shell prefixes and {@code /hotkeys}
 * local slash commands are handled by production routing/render paths on the virtual screen.
 */
final class TuiVirtualInputTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private const string SESSION_ID = 'virtual-input-session';
    private const int HOTKEYS_VIEWPORT_ROWS = 90;

    private const string DOUBLE_BANG_UNSUPPORTED = '!! is not supported. Use ! to execute shell commands.';

    #[Test]
    public function testVirtualInputRoutesTypedTextToPromptEditor(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);

        try {
            $harness->startInputLoop();
            $harness->sendInput('hello virtual');

            $this->assertSame('hello virtual', $harness->screen()->editorText());

            $screen = $harness->plainScreenText();
            $this->assertStringContainsString('hello virtual', $screen, 'Typed text should appear on rendered screen');
        } finally {
            $harness->stopInputLoop();
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideCtrlJSequences(): iterable
    {
        yield 'legacy' => ["\n"];
        yield 'kitty' => ["\x1b[106;5u"];
    }

    #[Test]
    #[DataProvider('provideCtrlJSequences')]
    public function ctrlJInsertsANewline(string $sequence): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);

        try {
            $harness->startInputLoop();
            $harness->sendInput('first');
            $harness->sendInput($sequence);
            $harness->sendInput('second');

            $this->assertSame("first\nsecond", $harness->screen()->editorText());
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function testDoubleBangRejectionRoutesLocallyAndRendersOnVirtualScreen(): void
    {
        $submitted = '!!echo should-not-run';
        $router = new SubmissionRouter(new CommandParser(), new SlashCommandRegistry(new SlashCommandCatalog()));

        $result = $router->route($submitted);

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertNotInstanceOf(DispatchShellCommand::class, $result);
        $this->assertSame(self::DOUBLE_BANG_UNSUPPORTED, $result->text);
        $this->assertSame('muted', $result->style);

        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $factory = new TranscriptBlockFactory();
        $block = $factory->system(
            runId: self::SESSION_ID,
            text: $result->text,
            seq: 1,
            style: $result->style,
        );

        $harness->screen()->setTranscriptBlocks([$block]);

        $screen = $harness->plainScreenText();
        $this->assertStringContainsString(self::DOUBLE_BANG_UNSUPPORTED, $screen);
        $this->assertStringContainsString('not supported', $screen);
    }

    #[Test]
    public function testHotkeysSlashCommandRoutesLocallyAndRendersKeyboardShortcutsTable(): void
    {
        // Tall virtual screen so the full hotkeys catalog and reserved status row stay in the viewport.
        $harness = new VirtualTuiHarness(columns: 160, rows: self::HOTKEYS_VIEWPORT_ROWS, sessionId: self::SESSION_ID);
        $state = new TuiSessionState(self::SESSION_ID);

        $result = $this->routeHotkeys($harness);

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertSame('markdown', $result->style);
        $this->applyHotkeysToScreen($result, $state, $harness);

        $screen = $harness->plainScreenText();
        $this->assertStringContainsString('Keyboard shortcuts', $screen);
        foreach (['Ctrl+B', 'Background tool', 'Ctrl+C', 'Ctrl+D', 'Ctrl+G', 'Toggle compact transcript', 'Ctrl+O', 'Ctrl+\\', 'Shift+Enter', 'Insert newline', 'Submit prompt', 'Enter', 'Tab', '[Image #N]'] as $entry) {
            $this->assertStringContainsString(
                $entry,
                $screen,
                \sprintf('/hotkeys output should contain "%s"', $entry),
            );
        }
        // Mounted ChatScreen stylesheet applies theme tokens (ANSI) on the live path.
        $this->assertMatchesRegularExpression('/\e\[[0-9;]*m/', $harness->ansiOutput());
    }

    #[Test]
    public function testHotkeysListsEditorKeysFromTheLiveKeymap(): void
    {
        $harness = new VirtualTuiHarness(columns: 160, rows: self::HOTKEYS_VIEWPORT_ROWS, sessionId: self::SESSION_ID);
        $editor = $harness->screen()->promptEditor()->getWidget();
        $bindings = $editor->getKeybindings()->all();
        $bindings['new_line'] = ['alt+n'];
        $bindings['delete_line'] = [];
        $editor->setKeybindings(new Keybindings($bindings));

        $result = $this->routeHotkeys($harness);

        $this->assertInstanceOf(TranscriptMessage::class, $result);
        $this->assertStringContainsString('| Alt+N | Insert newline |', $result->text);
        $this->assertStringNotContainsString('Delete line', $result->text);
    }

    #[Test]
    public function testHotkeysTableReflowsAfterVirtualResize(): void
    {
        $harness = new VirtualTuiHarness(columns: 160, rows: self::HOTKEYS_VIEWPORT_ROWS, sessionId: self::SESSION_ID);
        $state = new TuiSessionState(self::SESSION_ID);
        $result = $this->routeHotkeys($harness);
        $this->assertInstanceOf(TranscriptMessage::class, $result);

        $this->applyHotkeysToScreen($result, $state, $harness);
        $wide = $harness->plainScreenText();
        $this->assertStringContainsString('Keyboard shortcuts', $wide);

        $harness->startInputLoop();
        try {
            // Only the width reflows; the height keeps the reserved status row in view.
            $harness->terminal()->simulateResize(40, self::HOTKEYS_VIEWPORT_ROWS);
            $harness->render();
            $narrow = $harness->plainScreenText();
        } finally {
            $harness->stopInputLoop();
        }

        $this->assertNotSame($wide, $narrow, 'Resize must reflow the mounted hotkey table');
        foreach (explode("\n", $narrow) as $i => $line) {
            $this->assertLessThanOrEqual(
                40,
                AnsiUtils::visibleWidth($line),
                "mounted row {$i} exceeds narrow width after resize",
            );
        }
    }

    private function routeHotkeys(VirtualTuiHarness $harness): CommandResult
    {
        $registry = new SlashCommandRegistry(new SlashCommandCatalog());
        $registry->bind('hotkeys', new HotkeysCommandHandler($harness->screen()->promptEditor()));

        return (new SubmissionRouter(new CommandParser(), $registry))->route('/hotkeys');
    }

    /**
     * Append the result as {@see SubmitListener} appends a system transcript message.
     */
    private function applyHotkeysToScreen(TranscriptMessage $result, TuiSessionState $state, VirtualTuiHarness $harness): void
    {
        $state->transcript[] = (new TranscriptBlockFactory())->system($state->sessionId, $result->text, \count($state->transcript) + 1, $result->style);
        $harness->screen()->setTranscriptBlocks($state->transcript);
    }
}
