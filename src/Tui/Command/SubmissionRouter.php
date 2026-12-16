<?php

declare(strict_types=1);

namespace Ineersa\Tui\Command;

/**
 * Routes submitted editor text to either the runtime (normal prompts)
 * or the local slash command registry.
 *
 * Stateless, pure domain logic — no TUI/listener/screen dependencies.
 * The caller is responsible for applying {@see CommandResult} effects.
 *
 * Return semantics:
 *  - {@see CommandResult} — a local command was executed; the caller
 *    should apply the typed effect (TranscriptMessage, ClearTranscript,
 *    ExitApplication, NoOp, StatusUpdate, DispatchRuntime).
 *  - `null` — a normal prompt; the caller should send the text to the
 *    runtime as before.
 */
final readonly class SubmissionRouter
{
    public function __construct(
        private CommandParser $parser,
        private SlashCommandRegistry $registry,
    ) {
    }

    /**
     * Parse and route submitted editor text.
     *
     * @param (callable(string): void)|null $onExtensionStart
     *
     * @return CommandResult|null a command result, or null for a normal prompt
     */
    public function route(string $submittedText, ?callable $onExtensionStart = null): ?CommandResult
    {
        $parseResult = $this->parser->parse($submittedText);

        // Slash command → execute via registry
        if ($parseResult instanceof SlashCommand) {
            return $this->registry->execute($parseResult, $onExtensionStart);
        }

        // Shell command → dispatch to runtime (EDITOR-11)
        if ($parseResult instanceof ShellCommand) {
            // Reject empty commands
            if ('' === $parseResult->command) {
                return new TranscriptMessage(
                    'Shell command is empty. Usage: !<command>',
                    'system',
                    'muted',
                );
            }

            // Detect and reject unsupported !! prefix
            if (str_starts_with($parseResult->originalText, '!!')) {
                return new TranscriptMessage(
                    '!! is not supported. Use ! to execute shell commands.',
                    'system',
                    'muted',
                );
            }

            return new DispatchShellCommand($parseResult->originalText);
        }

        // Normal prompt (including empty) → send to runtime
        return null;
    }

    /**
     * Canonical name of the registered slash command in submitted text.
     *
     * @return string|null the canonical name, or null when the text is not a
     *                     slash command or names no registered command or alias
     */
    public function resolveSlashCommandName(string $submittedText): ?string
    {
        $parseResult = $this->parser->parse($submittedText);

        return $parseResult instanceof SlashCommand ? $this->registry->resolveName($parseResult->name) : null;
    }
}
