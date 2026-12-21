<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Runtime\Contract\TuiSessionSwitchServiceInterface;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;

/**
 * Handles the /reload slash command.
 *
 * Triggers a full-process settings reload: the TUI stops, the session
 * client/controller tree is shut down synchronously, and bin/console's
 * outer bootstrap loop rebuilds the kernel/container from scratch and
 * resumes the same promoted session under the freshly-read settings,
 * or starts a fresh draft.
 *
 * Rejects the reload while any run is active or any transient input
 * state (queued/paste/editor/question) would be lost by the rebuild.
 *
 * @internal Registered by BuiltInSlashCommandBinder
 */
final class ReloadCommandHandler implements SlashCommandHandler
{
    public function __construct(
        private readonly TuiSessionSwitchServiceInterface $switch,
        private readonly TuiSessionState $state,
        private readonly ChatScreen $screen,
        private readonly QuestionCoordinator $questionCoordinator,
    ) {
    }

    public function handle(SlashCommand $command): CommandResult
    {
        // Reload relaunches the process from its original argv, which cannot
        // carry a /temporary session: a started one would be refused as
        // --resume, an unsubmitted one would come back as a persisted session.
        if ($this->state->temporary) {
            return new TranscriptMessage(
                'Temporary sessions cannot be reloaded: the relaunch cannot carry the temporary status. Use /new to reload into a normal session.',
                'system',
                'error',
            );
        }

        // Unattached runtime metadata cannot strand the screen in restoration.
        // Local drafts and paste/question input below still receive protection.
        if ($this->state->sessionReady && $this->state->activity->isActive()) {
            return new TranscriptMessage(
                'Cannot reload while a run is active — wait for it to finish or cancel it first.',
                'system',
                'error',
            );
        }

        if ($this->state->sessionReady && $this->state->isCompacting) {
            return new TranscriptMessage(
                'Cannot reload during compaction — wait for it to finish.',
                'system',
                'error',
            );
        }

        if ([] !== $this->state->queuedFollowUps || null !== $this->state->pendingEditorRestoreText) {
            return new TranscriptMessage(
                'Cannot reload while a follow-up is queued.',
                'system',
                'error',
            );
        }

        if ($this->state->sessionReady && [] !== $this->state->queuedUserMessages) {
            return new TranscriptMessage(
                'Cannot reload while messages are queued for submission.',
                'system',
                'error',
            );
        }

        if ([] !== $this->state->pastedImagePendingByIndex) {
            return new TranscriptMessage(
                'Cannot reload while pasted images are pending.',
                'system',
                'error',
            );
        }

        if (null !== $this->state->pastedImagePasteInProgressIndex) {
            return new TranscriptMessage(
                'Cannot reload while a paste is in progress.',
                'system',
                'error',
            );
        }

        if (null !== $this->state->pendingEditorPromptText) {
            return new TranscriptMessage(
                'Cannot reload while editor prompt text is pending.',
                'system',
                'error',
            );
        }

        if ('' !== $this->screen->editorText()) {
            return new TranscriptMessage(
                'Cannot reload while the editor contains text — submit or clear it first.',
                'system',
                'error',
            );
        }

        if ($this->questionCoordinator->actionRequired()) {
            return new TranscriptMessage(
                'Cannot reload while a question is awaiting your answer.',
                'system',
                'error',
            );
        }

        $this->switch->requestReload($this->state->draft ? '' : $this->state->sessionId);

        return new NoOp();
    }
}
