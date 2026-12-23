<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Editor;

use Ineersa\Tui\Editor\PromptEditor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\EditorWidget;

#[CoversClass(PromptEditor::class)]
final class PromptEditorTest extends TestCase
{
    private PromptEditor $editor;

    protected function setUp(): void
    {
        $this->editor = new PromptEditor();
    }

    // ─── Construction ────────────────────────────────────────────

    #[Test]
    public function getWidgetReturnsEditorWidget(): void
    {
        $widget = $this->editor->getWidget();

        $this->assertInstanceOf(EditorWidget::class, $widget);
        $this->assertSame('', $widget->getText());
    }

    // ─── extract ────────────────────────────────────────────────

    #[Test]
    public function extractMultiline(): void
    {
        $this->editor->getWidget()->setText("line1\nline2");
        $text = $this->editor->extract();

        $this->assertSame("line1\nline2", $text);
        $this->assertSame('', $this->editor->getWidget()->getText());
    }

    // ─── getState ────────────────────────────────────────────────

    #[Test]
    public function getWidgetReturnsConsistentInstance(): void
    {
        $w1 = $this->editor->getWidget();
        $w2 = $this->editor->getWidget();

        $this->assertSame($w1, $w2);
    }

    // ─── typeText ────────────────────────────────────────────────

    #[Test]
    public function typeTextSingleLine(): void
    {
        $this->editor->typeText('/help');

        $this->assertSame('/help', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function typeTextMultiline(): void
    {
        $this->editor->typeText("Hello\n\n@");

        $this->assertSame("Hello\n\n@", $this->editor->getWidget()->getText());
    }

    // ─── acceptCompletion ────────────────────────────────────────

    #[Test]
    public function acceptCompletionReplacesSuffix(): void
    {
        $this->editor->typeText('/he');

        $this->editor->acceptCompletion(
            replacementStart: 0,
            replacementLength: 3,
            insertText: '/help ',
        );

        $this->assertSame('/help ', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function typingAfterSlashAcceptanceGoesAfterCommand(): void
    {
        // Accept a slash completion, then type additional arguments.
        // The cursor must land after the inserted command so that
        // further typing appends naturally.
        $this->editor->typeText('/he');

        $this->editor->acceptCompletion(
            replacementStart: 0,
            replacementLength: 3,
            insertText: '/help ',
        );

        // Simulate the user typing more text after acceptance.
        $this->editor->getWidget()->handleInput('f');
        $this->editor->getWidget()->handleInput('o');
        $this->editor->getWidget()->handleInput('o');

        $this->assertSame('/help foo', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function acceptCompletionPreservesMultilinePrefix(): void
    {
        // Reproduces GitHub issue #123: multiline @ completion clears editor.
        $this->editor->typeText("Hello\n\n@");

        $this->editor->acceptCompletion(
            replacementStart: 7,
            replacementLength: 1,
            insertText: '@src/file.php ',
        );

        $this->assertSame("Hello\n\n@src/file.php ", $this->editor->getWidget()->getText());
        $this->assertStringContainsString('Hello', $this->editor->getWidget()->getText());
        $this->assertStringContainsString('@src/file.php', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function acceptCompletionHandlesEmptySuffix(): void
    {
        // replacementLength=0 means nothing to delete, only insert.
        $this->editor->typeText('/rename ');

        $this->editor->acceptCompletion(
            replacementStart: 8,
            replacementLength: 0,
            insertText: '42 ',
        );

        $this->assertSame('/rename 42 ', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function acceptCompletionMultiByteSuffix(): void
    {
        // Suffix containing a multi-byte emoji.
        // The grapheme-aware Backspace deletes the emoji (4 bytes, 1 grapheme).
        $this->editor->typeText('/he😀');

        $this->editor->acceptCompletion(
            replacementStart: 0,
            replacementLength: 7,
            insertText: '/help ',
        );

        $this->assertSame('/help ', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function acceptCompletionCarriesTrailingTextForNonSuffix(): void
    {
        // Non-suffix replacement: carry over text after replaced range.
        $this->editor->typeText('abc_def');

        $this->editor->acceptCompletion(
            replacementStart: 3,
            replacementLength: 1,
            insertText: 'X',
        );

        // "abc" + "X" + "def"
        $this->assertSame('abcXdef', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function acceptCompletionUsesByteOffsetsWithNonAsciiPrefix(): void
    {
        // Replacement offsets are BYTE offsets into the raw editor text.
        // "grüße " is 8 bytes but only 6 code points — slicing by
        // grapheme/codepoint index would cut into the middle of the
        // multibyte run and leave a corrupted suffix.
        $this->editor->typeText('grüße /he');

        $this->editor->acceptCompletion(
            replacementStart: 8, // byte offset of "/he" after "grüße "
            replacementLength: 3,
            insertText: '/help',
        );

        $this->assertSame('grüße /help', $this->editor->getWidget()->getText());
    }

    #[Test]
    public function typeTextKeepsNewlinesAndLeavesCursorAtEnd(): void
    {
        // EditorWidget::handleInput() rejects control characters, so a
        // character-input insertion would silently drop the newline.
        $this->editor->typeText("line1\nline2");

        $this->assertSame("line1\nline2", $this->editor->getWidget()->getText());

        // Cursor must be at the end: further typing appends after line2.
        $this->editor->getWidget()->handleInput('!');
        $this->assertSame("line1\nline2!", $this->editor->getWidget()->getText());
    }

    /** @return iterable<string, array{string, string, int, string, string}> */
    public static function provideCompletionsWithCursorInsideText(): iterable
    {
        yield 'slash command' => ['/model', "\x1b[D\x1b[D", 0, '/model ', '/model '];
        yield 'file mention' => ['hello @src', "\x1b[D\x1b[D", 6, '@src/Tui/ ', 'hello @src/Tui/ '];
        yield 'cursor on an earlier line' => ["one\n\ntwo @src", "\x1b[A\x1b[A\x1b[H", 9, '@src/Tui/ ', "one\n\ntwo @src/Tui/ "];
        yield 'cursor in the middle of a middle line' => ["one\ntwo\n@src", "\x1b[A\x1b[D\x1b[D", 8, '@src/Tui/ ', "one\ntwo\n@src/Tui/ "];
        yield 'cursor at the end' => ["one\n\n@src", "\x1b[F", 5, '@src/Tui/ ', "one\n\n@src/Tui/ "];
        yield 'wrapped lines' => [
            str_repeat('wrapped words ', 10)."\n".str_repeat('more words ', 10).'@src', "\x1b[H\x1b[A\x1b[A\x1b[A", 251, '@src/Tui/ ',
            str_repeat('wrapped words ', 10)."\n".str_repeat('more words ', 10).'@src/Tui/ ',
        ];
        yield 'non-ASCII prefix' => ['grüße 😀 @src', "\x1b[D\x1b[D\x1b[D\x1b[D\x1b[D\x1b[D", 13, '@src/Tui/ ', 'grüße 😀 @src/Tui/ '];
    }

    #[Test]
    #[DataProvider('provideCompletionsWithCursorInsideText')]
    public function acceptCompletionReplacesTheTokenWhereverTheCursorIs(string $text, string $keys, int $start, string $insert, string $expected): void
    {
        $widget = $this->editor->getWidget();
        $this->editor->typeText($text);
        // Rendering sets the width that Up and Down wrap to.
        $widget->render(new RenderContext(20, 24));
        foreach (explode("\x1b", substr($keys, 1)) as $key) {
            $widget->handleInput("\x1b".$key);
        }

        $this->editor->acceptCompletion($start, \strlen($text) - $start, $insert);
        $this->assertSame($expected, $widget->getText());

        $widget->handleInput('!');
        $this->assertSame($expected.'!', $widget->getText(), 'The cursor must follow the inserted text.');
    }

    #[Test]
    public function acceptCompletionKeepsPastedTextMarker(): void
    {
        $widget = $this->editor->getWidget();
        $pasted = implode("\n", range(1, 12));
        $widget->handleInput("\x1b[200~".$pasted."\x1b[201~");
        $widget->handleInput(' @src');
        $widget->handleInput("\x1b[H");

        $this->editor->acceptCompletion(\strlen($pasted) + 1, 4, '@src/Tui/ ');

        $this->assertSame($pasted.' @src/Tui/ ', $widget->getText());
        $this->assertStringContainsString('[paste #1', implode('', $widget->render(new RenderContext(100, 24))));
    }

    #[Test]
    public function typeTextLeavesCursorAtEndOfWrappedLines(): void
    {
        $text = str_repeat('wrapped words ', 10)."\n".str_repeat('more words ', 10)."\nend";
        $this->editor->getWidget()->render(new RenderContext(20, 24));

        $this->editor->typeText($text);
        $this->editor->getWidget()->handleInput('!');

        $this->assertSame($text.'!', $this->editor->getWidget()->getText());
    }
}
