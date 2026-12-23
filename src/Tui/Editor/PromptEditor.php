<?php

declare(strict_types=1);

namespace Ineersa\Tui\Editor;

use Symfony\Component\Tui\Widget\EditorWidget;

/**
 * Interactive prompt editor facade (DI service).
 *
 * Wraps a Symfony TUI {@see EditorWidget} as the interactive text input.
 * ChatScreen wires this via DI as the interactive editor widget.
 *
 * This class OWNS the EditorWidget (creates it internally) and exposes
 * Hatfield-specific lifecycle operations (extract, snapshot state).
 * Text mutation and key dispatch are delegated entirely to
 * EditorWidget / EditorDocument — we do not reimplement them.
 */
final class PromptEditor
{
    private readonly EditorWidget $widget;

    public function __construct()
    {
        $this->widget = new EditorWidget();
    }

    // ─── Text access ────────────────────────────────────────────

    /**
     * Set editor text with the cursor at the end — the state
     * assumed by completion providers (cursor-at-end).
     *
     * Uses {@see EditorWidget::setText()} to set the content, then navigates
     * to the end of the text using normal keyboard operations.  No clearing,
     * reinserting, or bracketed paste is involved.
     */
    public function typeText(string $text): void
    {
        $this->widget->setText($text);
        $this->moveCursorToEnd();
    }

    /**
     * Accept a completion by replacing the identified range
     * using only normal editor editing operations
     * ({@see EditorWidget::handleInput()}).
     *
     * Does NOT clear the editor, does NOT use {@see EditorWidget::setText()},
     * and does NOT use bracketed paste — this keeps the editor's
     * internal state (lines, cursor, undo/kill ring, viewport)
     * fully intact through the completion edit.
     *
     * @param int    $replacementStart  byte offset where replacement begins
     * @param int    $replacementLength number of bytes to replace
     * @param string $insertText        Text to insert at replacement start.
     *
     * How it works:
     * 1. Move the cursor to the end of the text: the user may have
     *    moved it, and Backspace deletes at the cursor.
     * 2. Identify the suffix from $replacementStart to end-of-text
     *    — this is the text we must delete before inserting.
     * 3. Delete that suffix one grapheme at a time by sending
     *    {@see EditorWidget::handleInput("\x7f")} (Backspace),
     *    matching the editor's grapheme-aware
     *    {@see EditorDocument::deleteCharBackward()} path.
     * 4. Insert $insertText via the normal character-input path.
     * 5. If the replacement range is not a suffix (carries trailing
     *    text), re-insert that trailing text after the suggestion.
     *
     * The replacement range SHOULD be a suffix of the text — this is
     * always true for all current completion providers (slash, @ file
     * mention, session ID), which treat the whole text as ending at
     * the cursor.  Other ranges only work when the trailing text is a
     * single line without pasted-text markers: character input drops
     * text with newlines, and a marker is deleted as one grapheme.
     *
     * Because we delete via the editor's normal Backspace path,
     * preceding multi-line content is preserved — fixing GitHub
     * issue #123 where "Hello\n\n@" → Tab cleared the editor.
     */
    public function acceptCompletion(
        int $replacementStart,
        int $replacementLength,
        string $insertText,
    ): void {
        $this->moveCursorToEnd();

        $current = $this->widget->getText();
        $currentLen = \strlen($current);

        // Extract the suffix we need to delete: everything from
        // replacementStart to the end of the current editor text.
        // replacementStart is a BYTE offset (completion providers use
        // byte arithmetic on the raw editor text), so a byte substring
        // is the correct extraction — grapheme/codepoint slicing would
        // misplace the range when non-ASCII text precedes it.
        $suffixToDelete = substr($current, $replacementStart);

        // Delete the suffix one grapheme at a time through the
        // editor's normal Backspace path.  Symfony TUI's
        // EditorDocument::deleteCharBackward() is grapheme-aware
        // (uses grapheme_str_split), so one Backspace = one
        // grapheme — matching our count exactly.
        $graphemes = grapheme_str_split($suffixToDelete);
        for ($i = 0, $n = \count($graphemes); $i < $n; ++$i) {
            $this->widget->handleInput("\x7f");
        }

        // Build the text to insert: the suggestion plus any trailing
        // content that was not part of the replaced range.
        $replacementEnd = $replacementStart + $replacementLength;
        $finalInsertText = $insertText;

        if ($replacementEnd < $currentLen) {
            $trailing = substr($current, $replacementEnd);
            $finalInsertText .= $trailing;
        }

        // Insert via the normal character-input path.  The cursor
        // advances past every typed character, so the cursor lands
        // after the inserted text — ready for further typing.
        if ('' !== $finalInsertText) {
            $this->widget->handleInput($finalInsertText);
        }
    }

    // ─── Lifecycle ───────────────────────────────────────────────

    /**
     * Extract the current text and clear the editor.
     *
     * Returns the text that was in the editor before clearing.
     */
    public function extract(): string
    {
        $text = $this->widget->getText();
        $this->widget->setText('');

        return $text;
    }

    // ─── Widget access ───────────────────────────────────────────

    /**
     * Expose the underlying Symfony TUI widget for wiring into the
     * TUI layout and listener registration.
     *
     * Plain text reads and writes go through this widget; use
     * {@see typeText()}, {@see acceptCompletion()} and {@see extract()}
     * when the cursor or undo history must follow the edit.
     */
    public function getWidget(): EditorWidget
    {
        return $this->widget;
    }

    /**
     * Move the cursor from any position to the end of the text.
     *
     * END and RIGHT work on logical lines, so wrapped lines need no extra
     * steps, and both do nothing at the end of the text.  DOWN would move by
     * wrapped rows and can trigger prompt history.
     */
    private function moveCursorToEnd(): void
    {
        $this->widget->handleInput("\x1b[F");
        for ($i = substr_count($this->widget->getText(), "\n"); $i > 0; --$i) {
            $this->widget->handleInput("\x1b[C");
            $this->widget->handleInput("\x1b[F");
        }
    }
}
