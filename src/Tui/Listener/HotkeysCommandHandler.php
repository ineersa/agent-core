<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Editor\PromptEditor;

/**
 * Handler for the /hotkeys slash command: keyboard shortcuts as Markdown tables, one per context.
 *
 * App shortcuts are fixed. Editor rows read the live editor keymap when the command runs, so a
 * remapped key shows as bound, and an action with no key is left out.
 */
final readonly class HotkeysCommandHandler implements SlashCommandHandler
{
    /**
     * Shortcut rows in display order: context => list of [keys, action, description]. A string key list is
     * fixed; an `editor:` entry names the EditorWidget action whose live bindings fill the keys.
     *
     * @var array<string, list<array{0: list<string>|string, 1: string, 2: string}>>
     */
    private const array ROWS = [
        'Global' => [
            [['ctrl+c'], 'Clear editor / cancel', 'Single press clears the editor; double press within 1.5s exits the TUI'],
            [['ctrl+d'], 'Exit TUI', 'Exit the application cleanly'],
            [['ctrl+b'], 'Background tool', 'Background one running Bash or subagent tool in the visible session'],
            [['ctrl+r'], 'Expand loaded resources', 'Expand or collapse source paths in the startup loaded-resources block'],
            [['ctrl+g'], 'Toggle compact transcript', 'Group tool activity and thinking or show the ordinary transcript for this session'],
            [['ctrl+o'], 'Toggle transcript previews', 'Expand or collapse previewable tool result and diff previews for this session only (not saved to settings)'],
            [['ctrl+\\'], 'Toggle subagent live view', 'Open /agents-live from main; return to main from live view'],
        ],
        'History' => [
            [['up'], 'Previous prompt', 'Recall the previously submitted prompt when editor is empty'],
            [['down'], 'Next prompt', 'Move forward through prompt history when editor is empty'],
        ],
        'Editor' => [
            ['editor:submit', 'Submit prompt', 'Send the current editor text to the agent'],
            [['ctrl+v'], 'Paste image from clipboard', 'Read OS clipboard image (wl-paste/xclip/pngpaste), insert [Image #N] placeholder; bracketed text paste unchanged'],
            ['editor:new_line', 'Insert newline', 'Start a new line in the multiline editor'],
            ['editor:select_cancel', 'Cancel / clear editor', 'Dismiss completion, clear input, or cancel current mode'],
            ['editor:cursor_up', 'Move cursor up', 'Navigate to the previous line'],
            ['editor:cursor_down', 'Move cursor down', 'Navigate to the next line'],
            ['editor:cursor_left', 'Move cursor left', 'Move one character backward'],
            ['editor:cursor_right', 'Move cursor right', 'Move one character forward'],
            ['editor:cursor_word_left', 'Previous word', 'Jump to the start of the previous word'],
            ['editor:cursor_word_right', 'Next word', 'Jump to the start of the next word'],
            ['editor:cursor_line_start', 'Go to line start', 'Move cursor to the beginning of the current line'],
            ['editor:cursor_line_end', 'Go to line end', 'Move cursor to the end of the current line'],
            ['editor:page_up', 'Page up', 'Scroll editor viewport up one page'],
            ['editor:page_down', 'Page down', 'Scroll editor viewport down one page'],
            ['editor:delete_char_backward', 'Delete char backward', 'Remove the character before the cursor'],
            ['editor:delete_char_forward', 'Delete char forward', 'Remove the character after the cursor'],
            ['editor:delete_word_backward', 'Delete word backward', 'Remove the word before the cursor'],
            ['editor:delete_word_forward', 'Delete word forward', 'Remove the word after the cursor'],
            ['editor:delete_to_line_start', 'Delete to line start', 'Remove text from cursor to beginning of line'],
            ['editor:delete_to_line_end', 'Delete to line end', 'Remove text from cursor to end of line'],
            ['editor:delete_line', 'Delete line', 'Remove the entire current line'],
        ],
        'Completion' => [
            [['tab'], 'Trigger / accept completion', 'Open completion suggestions or accept the highlighted item'],
            [['escape'], 'Close completion', 'Dismiss the completion menu or cancel current editor mode'],
            [['enter'], 'Accept and submit', 'Accept the highlighted completion and submit the command'],
            [['up', 'down'], 'Navigate suggestions', 'Move the selection highlight up or down in the completion menu'],
        ],
        'Model' => [
            [['ctrl+p'], 'Cycle favourite model', 'Switch to the next favourite model; does nothing without favourites'],
            [['shift+tab'], 'Cycle reasoning level', 'Switch to the next reasoning / thinking level'],
        ],
    ];

    public function __construct(
        private PromptEditor $promptEditor,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        $keybindings = $this->promptEditor->getWidget()->getKeybindings();
        $sections = ['**Keyboard shortcuts**'];
        foreach (self::ROWS as $context => $rows) {
            $table = ['| Keys | Action | Description |', '| --- | --- | --- |'];
            foreach ($rows as [$keys, $action, $description]) {
                if (\is_string($keys)) {
                    $keys = $keybindings->getBindings(substr($keys, \strlen('editor:')));
                    if ([] === $keys) {
                        continue;
                    }
                }
                $display = implode(', ', array_map(self::formatKeyDisplay(...), $keys));
                $table[] = \sprintf('| %s | %s | %s |', self::escape($display), self::escape($action), self::escape($description));
            }
            $sections[] = '**'.$context."**\n\n".implode("\n", $table);
        }
        $sections[] = "App shortcuts (Ctrl+C, Ctrl+D) are global and cannot be remapped.\nEditor bindings reflect the current keymap and may differ from defaults.";

        return new TranscriptMessage(implode("\n\n", $sections), 'system', 'markdown');
    }

    /**
     * Format a key identifier for display, e.g. 'ctrl+c' → 'Ctrl+C', 'up' → '↑'.
     */
    private static function formatKeyDisplay(string $keyId): string
    {
        $parts = explode('+', strtolower(trim($keyId)));
        $baseKey = array_pop($parts);
        $modifiers = array_map(static fn (string $modifier): string => match ($modifier) {
            'ctrl' => 'Ctrl',
            'shift' => 'Shift',
            'alt' => 'Alt',
            default => ucfirst($modifier),
        }, $parts);
        $key = match ($baseKey) {
            'up' => '↑',
            'down' => '↓',
            'left' => '←',
            'right' => '→',
            'enter' => 'Enter',
            'escape' => 'Esc',
            'tab' => 'Tab',
            'space' => 'Space',
            'backspace' => 'Bksp',
            'delete' => 'Del',
            'page_up' => 'PgUp',
            'page_down' => 'PgDn',
            'home' => 'Home',
            'end' => 'End',
            default => ucfirst($baseKey),
        };

        return implode('+', [...$modifiers, $key]);
    }

    /**
     * Escape a table cell: a key such as `Ctrl+\` or `|` must show literally, not end the cell or start code.
     */
    private static function escape(string $cell): string
    {
        return addcslashes($cell, '\\|`*_[]<>~');
    }
}
