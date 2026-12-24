<?php

declare(strict_types=1);

namespace Ineersa\Tui\Question;

/**
 * Type of question/input expected from the user.
 *
 * Mirrors common interaction patterns: free-text input, binary
 * confirmation, and structured choice. The kind determines which
 * TUI widget and input mode are used for rendering.
 *
 * Taken from the ui_kind of the question; a missing or unknown one is Text.
 *
 * The TUI contains ZERO extension-specific knowledge. Adding a new
 * approval-granting extension requires only implementing the
 * ExtensionApi contracts — an approval is a Choice whose options come
 * from the schema's enum.
 */
enum QuestionKind: string
{
    case Text = 'text';
    case Confirm = 'confirm';
    case Choice = 'choice';
}
