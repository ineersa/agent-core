<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Listener\PromptHistory;
use Ineersa\Tui\Listener\PromptHistoryListener;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Tui;

#[CoversClass(PromptHistoryListener::class)]
final class PromptHistoryListenerTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;
    private PromptEditor $editor;
    private TuiSessionState $state;
    private ChatScreen $screen;

    private PromptHistory $history;

    protected function setUp(): void
    {
        $this->editor = new PromptEditor();
        $this->state = new TuiSessionState('test-session');

        $theme = new DefaultTheme(new ThemePalette('default'));
        $this->screen = new ChatScreen($theme, 'test-session', $this->editor);
        $this->history = new PromptHistory();
    }

    // ─── Up on empty editor recalls latest user prompt ────────

    #[Test]
    public function upOnEmptyEditorRecallsLatestUserPrompt(): void
    {
        $this->state->transcript = [
            self::userBlock('first prompt', 1),
            self::assistantBlock('reply to first', 2),
            self::userBlock('second prompt', 3),
        ];

        $this->registerListener();

        // Send Up arrow (cursor_up) when editor is empty
        $this->editor->getWidget()->handleInput("\x1b[A");

        $this->assertSame('second prompt', $this->editor->getWidget()->getText());
        $this->assertNotSame('', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function repeatedUpWalksBackwardThroughHistory(): void
    {
        $this->state->transcript = [
            self::userBlock('oldest prompt', 1),
            self::assistantBlock('reply', 2),
            self::userBlock('middle prompt', 3),
            self::userBlock('newest prompt', 4),
        ];

        $this->registerListener();

        // First Up — newest
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('newest prompt', $this->editor->getWidget()->getText());

        // Second Up — middle
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('middle prompt', $this->editor->getWidget()->getText());

        // Third Up — oldest
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('oldest prompt', $this->editor->getWidget()->getText());

        // Fourth Up — nothing older, stays at oldest
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('oldest prompt', $this->editor->getWidget()->getText());
    }

    // ─── Down walks forward / clears at end ───────────────────

    #[Test]
    public function downAfterUpWalksForward(): void
    {
        $this->state->transcript = [
            self::userBlock('prompt 1', 1),
            self::userBlock('prompt 2', 2),
        ];

        $this->registerListener();

        // Up twice to get to oldest
        $this->editor->getWidget()->handleInput("\x1b[A"); // prompt 2
        $this->editor->getWidget()->handleInput("\x1b[A"); // prompt 1

        // Down to go forward
        $this->editor->getWidget()->handleInput("\x1b[B"); // prompt 2

        $this->assertSame('prompt 2', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function downPastNewestClearsEditor(): void
    {
        $this->state->transcript = [
            self::userBlock('only prompt', 1),
        ];

        $this->registerListener();

        // Up to recall
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('only prompt', $this->editor->getWidget()->getText());

        // Down past newest — clears
        $this->editor->getWidget()->handleInput("\x1b[B");
        $this->assertSame('', $this->editor->getWidget()->getText());
        $this->assertSame('', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function typingAfterHistoryRecallLandsAtEnd(): void
    {
        $this->state->transcript = [
            self::userBlock('second prompt', 1),
        ];

        $this->registerListener();

        // Recall via Up
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('second prompt', $this->editor->getWidget()->getText());

        // The recalled text must leave the cursor at the END so subsequent
        // typing appends (raw EditorWidget::setText would leave the cursor
        // at (0,0) and insert at the start).
        $this->editor->getWidget()->handleInput('!');
        $this->assertSame('second prompt!', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function typingAfterMultilineHistoryRecallLandsAtEnd(): void
    {
        $this->state->transcript = [
            self::userBlock("multi\nline prompt", 1),
        ];

        $this->registerListener();

        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame("multi\nline prompt", $this->editor->getWidget()->getText());

        // Cursor must be on the last line at the end.
        $this->editor->getWidget()->handleInput('!');
        $this->assertSame("multi\nline prompt!", $this->editor->getWidget()->getText());
    }

    #[Test]
    public function downOnEmptyEditorWithoutHistoryDoesNothing(): void
    {
        $this->state->transcript = [];

        $this->registerListener();

        // Down on empty editor with no history — falls through to editor
        $this->editor->getWidget()->handleInput("\x1b[B");

        $this->assertSame('', $this->editor->getWidget()->getText());
        $this->assertSame('', $this->editor->getWidget()->getText());
    }

    // ─── Typing normal input exits history mode ───────────────

    #[Test]
    public function typingNormalInputExitsHistoryNavigation(): void
    {
        $this->state->transcript = [
            self::userBlock('previous prompt', 1),
        ];

        $this->registerListener();

        // Up to recall
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('previous prompt', $this->editor->getWidget()->getText());

        // Type a character while the recalled history text is still in the
        // editor.  The onInput callback sees a non-Up/Down key and exits
        // navigation.  Then the editor widget handles the key normally,
        // inserting it.  Editor now has "previous promptx".
        $this->editor->getWidget()->handleInput('x');
        $this->assertStringContainsString('previous prompt', $this->editor->getWidget()->getText());

        // Now press Up again while editor is NOT empty — should NOT
        // recall history (navigation was exited).
        $beforeUp = $this->editor->getWidget()->getText();
        $this->editor->getWidget()->handleInput("\x1b[A");
        // Text should be unchanged because Up was handled as cursor
        // movement within the editor, not as history navigation.
        // In a real TUI, the cursor would move up a line (within the editor).
        // In this test without a real render context, the text stays the same.
        $this->assertSame($beforeUp, $this->editor->getWidget()->getText());
    }

    // ─── Up does not intercept when editor has content ────────

    #[Test]
    public function upDoesNotInterceptWhenEditorIsNotEmpty(): void
    {
        $this->state->transcript = [
            self::userBlock('old prompt', 1),
        ];

        $this->registerListener();

        // Type some text in the editor
        $this->editor->getWidget()->setText('hello');

        // Press Up — should NOT recall history (editor has content)
        $this->editor->getWidget()->handleInput("\x1b[A");

        // Text should be unchanged — the up was handled by the editor's
        // cursor movement (which in a test without real TUI may not visibly
        // change text, but it shouldn't have been consumed by history)
        $this->assertSame('hello', $this->editor->getWidget()->getText());
    }

    // ─── No user blocks means no history ──────────────────────

    #[Test]
    public function upDoesNothingWhenNoUserBlocks(): void
    {
        $this->state->transcript = [
            self::systemBlock('Welcome', 1),
            self::assistantBlock('reply', 2),
        ];

        $this->registerListener();

        $this->editor->getWidget()->handleInput("\x1b[A");

        $this->assertSame('', $this->editor->getWidget()->getText());
    }

    // ─── Down variant escape sequence ─────────────────────────

    #[Test]
    public function downWithAlternateEscapeSequenceAlsoWorks(): void
    {
        $this->state->transcript = [
            self::userBlock('a prompt', 1),
        ];

        $this->registerListener();

        $this->editor->getWidget()->handleInput("\x1b[A"); // recall
        $this->assertSame('a prompt', $this->editor->getWidget()->getText());

        // Alternate down sequence \x1bOB
        $this->editor->getWidget()->handleInput("\x1bOB");
        $this->assertSame('', $this->editor->getWidget()->getText());
    }

    // ─── Up with alternate escape sequence ────────────────────

    #[Test]
    public function upWithAlternateEscapeSequenceAlsoWorks(): void
    {
        $this->state->transcript = [
            self::userBlock('my prompt', 1),
        ];

        $this->registerListener();

        // Alternate up sequence \x1bOA
        $this->editor->getWidget()->handleInput("\x1bOA");

        $this->assertSame('my prompt', $this->editor->getWidget()->getText());
    }

    // ─── Up at oldest multiline prompt is consumed as no-op ──

    #[Test]
    public function upAtOldestMultilinePromptIsConsumedAsNoOp(): void
    {
        $multiline = "line 1\nline 2\nline 3";
        $this->state->transcript = [
            self::userBlock($multiline, 1),
        ];

        $this->registerListener();

        // Recall the only (and oldest) prompt
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame($multiline, $this->editor->getWidget()->getText());

        // Press Up again — at oldest, should be consumed as no-op
        // (not let through to editor cursor movement within multiline text)
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame($multiline, $this->editor->getWidget()->getText());
    }

    // ─── Multiline prompts are preserved ──────────────────────

    #[Test]
    public function multilinePromptsAreRecalledCorrectly(): void
    {
        $multiline = "line 1\nline 2\nline 3";
        $this->state->transcript = [
            self::userBlock($multiline, 1),
        ];

        $this->registerListener();

        $this->editor->getWidget()->handleInput("\x1b[A");

        $this->assertSame($multiline, $this->editor->getWidget()->getText());
    }

    // ─── Resume: history seeded from transcript blocks ─────────

    #[Test]
    public function historySeededFromTranscriptBlocksOnResume(): void
    {
        $this->state->transcript = [
            self::systemBlock('Welcome back', 1),
            self::userBlock('prompt from before', 2),
            self::assistantBlock('old reply', 3),
            self::userBlock('another old prompt', 4),
        ];

        $this->registerListener();

        // First Up — newest user message
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('another old prompt', $this->editor->getWidget()->getText());

        // Second Up — older user message
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('prompt from before', $this->editor->getWidget()->getText());
    }

    // ─── History survival across transcript updates ───────────

    #[Test]
    public function historyNavigatorWorksWithUpdatedTranscript(): void
    {
        // Start with one user message
        $this->state->transcript = [
            self::userBlock('initial prompt', 1),
        ];

        $this->registerListener();

        // Recall it
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('initial prompt', $this->editor->getWidget()->getText());

        // Exit navigation
        $this->editor->getWidget()->setText('');
        $this->editor->getWidget()->handleInput('x');

        // Live submit appends to history (transcript poller is not the append path)
        $this->history->append('new prompt');

        // Up should now start from the newest (new prompt)
        // But first, the editor needs to be empty for Up to intercept.
        $this->editor->getWidget()->setText('');
        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('new prompt', $this->editor->getWidget()->getText());
    }

    // ─── Helpers ────────────────────────────────────────────────

    public function testLiveViewDoesNotRecallParentPromptHistory(): void
    {
        $this->state->transcript = [self::userBlock('parent prompt one')];
        $this->state->subagentLiveView->active = true;
        $this->registerListener();

        $this->editor->getWidget()->handleInput("\x1b[A");
        $this->assertSame('', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function registerSeedsHistoryFromTranscript(): void
    {
        $this->state->transcript = [
            self::userBlock('seeded one', 1),
            self::assistantBlock('reply', 2),
            self::userBlock('seeded two', 3),
        ];

        $this->registerListener();

        $this->assertSame(['seeded one', 'seeded two'], self::historyPrompts($this->history));
    }

    private function registerListener(): void
    {
        $tui = new Tui();

        $context = $this->buildTuiContext()
            ->withTui($tui)
            ->withState($this->state)
            ->withScreen($this->screen)
            ->withSessionServices($this->createSessionServices(
                state: $this->state,
                screen: $this->screen,
                promptHistory: $this->history,
            ))
            ->build();

        $listener = new PromptHistoryListener();
        $listener->register($context);
    }

    private static function userBlock(string $text, int $seq = 1): TranscriptBlock
    {
        return new TranscriptBlock(
            id: 'user-'.$seq,
            kind: TranscriptBlockKindEnum::UserMessage,
            runId: 'test-run',
            seq: $seq,
            text: $text,
        );
    }

    private static function assistantBlock(string $text, int $seq = 1): TranscriptBlock
    {
        return new TranscriptBlock(
            id: 'asst-'.$seq,
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: 'test-run',
            seq: $seq,
            text: $text,
        );
    }

    private static function systemBlock(string $text, int $seq = 1): TranscriptBlock
    {
        return new TranscriptBlock(
            id: 'sys-'.$seq,
            kind: TranscriptBlockKindEnum::System,
            runId: 'test-run',
            seq: $seq,
            text: $text,
        );
    }

    /** @return list<string> */
    private static function historyPrompts(PromptHistory $history): array
    {
        $ref = new \ReflectionProperty($history, 'prompts');

        return $ref->getValue($history);
    }
}
