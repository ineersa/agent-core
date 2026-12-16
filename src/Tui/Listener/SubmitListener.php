<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Command\ClearTranscript;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\DispatchRuntime;
use Ineersa\Tui\Command\DispatchShellCommand;
use Ineersa\Tui\Command\ExitApplication;
use Ineersa\Tui\Command\Hotkey\HotkeyTableData;
use Ineersa\Tui\Command\StatusUpdate;
use Ineersa\Tui\Command\SubagentLiveInputPolicy;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\ImagePaste\PastedImagePlaceholderFormatter;
use Ineersa\Tui\ImagePaste\PastedImageSubmissionService;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\SubagentLiveAttention;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionLifecycleDispatcher;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Uid\Uuid;

/**
 * Handles user message submission (Enter key in the editor).
 *
 * Routes submitted text through {@see SubmissionRouter}:
 *  - Normal prompts → runtime (AgentSessionClient)
 *  - Slash commands → local command registry
 *  - Shell commands → friendly "not yet supported" message
 *
 * Implements TuiListenerRegistrar for DI-driven registration.
 * All per-run state comes from TuiRuntimeContext; the service itself is stateless.
 */
final class SubmitListener implements TuiListenerRegistrar
{
    /**
     * Canonical commands that may run while the session is still restoring.
     * Matched after alias resolution so every alias is accepted too.
     *
     * @var list<string>
     */
    private const RESTORE_ALLOWED_COMMANDS = ['reload', 'new', 'temporary', 'exit', 'resume', 'repair'];

    public function __construct(
        private readonly ExtensionSessionEventPublisher $extensionEvents,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly TranscriptBlockFactory $blockFactory,
        private readonly SubagentLiveInputPolicy $subagentLiveInputPolicy,
        private readonly LoggerInterface $logger,
        private readonly PastedImageSubmissionService $pastedImageSubmissionService,
    ) {
    }

    public function register(TuiRuntimeContext $context): void
    {
        $services = $context->sessionServices;
        $sessionStore = $this->sessionStore;
        $router = $services->submissionRouter;
        $blockFactory = $this->blockFactory;
        $client = $context->client;
        $state = $context->state;
        $screen = $context->screen;
        $tui = $context->tui;

        $questionCoordinator = $services->questionCoordinator;
        $questionController = $services->questionController;

        $logger = $this->logger;
        $subagentLiveInputPolicy = $this->subagentLiveInputPolicy;
        $lifecycle = $context->lifecycle;
        $history = $services->promptHistory;
        $extensionEvents = $this->extensionEvents;
        $pastedImageSubmissionService = $this->pastedImageSubmissionService;

        $initialSessionId = $state->sessionId;
        $context->ticks->add(static function () use ($state, $initialSessionId, $screen, $sessionStore, $blockFactory, $client, $logger, $tui, $lifecycle, $pastedImageSubmissionService, $history, $extensionEvents): ?bool {
            if ($state->sessionReady && null !== $state->handle && $state->sessionId === $initialSessionId
                && null !== $state->pendingInitialPrompt) {
                $text = $state->pendingInitialPrompt;
                // Consume before the ordinary submission path: subsequent ticks
                // and controller recovery cannot replay this startup intent.
                $state->pendingInitialPrompt = null;
                $history->append($text);
                self::dispatchToRuntime($text, $state, $screen, $sessionStore, $blockFactory, $client, $logger, $tui, $lifecycle, $pastedImageSubmissionService, null === $state->request?->localPromptText ? null : $extensionEvents);
            }

            return null;
        });

        $context->tui->addListener(static function (SubmitEvent $event) use (
            $client, $sessionStore, $state, $screen, $tui, $router, $blockFactory,
            $questionCoordinator, $questionController, $subagentLiveInputPolicy, $logger, $lifecycle, $history, $pastedImageSubmissionService, $extensionEvents,
        ) {
            $text = $screen->extract();
            if ('' === $text) {
                return;
            }
            if (!$state->sessionReady && !\in_array($router->resolveSlashCommandName($text), self::RESTORE_ALLOWED_COMMANDS, true)) {
                $screen->promptEditor()->replaceText($text);
                $screen->setWorkingMessage($state->bootstrapError ?? 'Restoring session. Input is not ready yet.');

                return;
            }

            // One-shot notices clear before routing so the current command can
            // post a fresh status without racing the previous notice.
            $screen->clearTransientStatuses();

            // ── Question interception: route editor text to active question ──
            if ($questionCoordinator->actionRequired()) {
                if ($state->subagentLiveView->active && $subagentLiveInputPolicy->isAllowedLiveViewNavigationSlash($text)) {
                    $commandResult = $router->route($text);
                    if (null !== $commandResult && !($commandResult instanceof DispatchRuntime) && !($commandResult instanceof DispatchShellCommand)) {
                        self::applyCommandResult($commandResult, $state, $screen, $sessionStore, $tui, $blockFactory);

                        return;
                    }
                }

                $active = $questionCoordinator->activeRequest();
                $visibleOwnerRunId = $state->visibleQuestionOwnerRunId();
                // Stale child questions must not be answered from main (or another child view).
                if (null !== $active && null !== $active->runId && '' !== $active->runId && $active->runId !== $visibleOwnerRunId) {
                    return;
                }

                $answerRunId = null !== $active ? $active->runId : null;
                $questionCoordinator->answer($text);
                $questionController->close();
                if (null !== $answerRunId && '' !== $answerRunId) {
                    SubagentLiveAttention::clearWaitingHumanForRun($state, $screen, $answerRunId);
                }

                return;
            }

            // ── Subagent live view: block parent/session commands; route plain text to child run ──
            if ($state->subagentLiveView->active) {
                if ($subagentLiveInputPolicy->shouldBlockInLiveView($text)) {
                    self::showLiveViewBlockedInput($state, $screen, $blockFactory, $subagentLiveInputPolicy);

                    return;
                }

                if ($subagentLiveInputPolicy->isNormalPrompt($text)) {
                    self::dispatchToChildLiveView(
                        $text,
                        $state,
                        $screen,
                        $client,
                        $blockFactory,
                        $subagentLiveInputPolicy,
                        $logger,
                    );

                    return;
                }
            }

            // ── Route through command parser/registry ──
            // Extension subprocesses can yield to another submit. Reserve a live
            // row before invoking the handler, not when its notification arrives.
            $pending = null;
            $commandResult = null;
            try {
                $commandResult = $router->route($text, static function (string $name) use (&$pending, $state, $screen, $tui, $logger): void {
                    $pending = new TranscriptBlock(
                        id: 'tui_command_'.Uuid::v7(),
                        kind: TranscriptBlockKindEnum::System,
                        runId: $state->sessionId,
                        seq: \count($state->transcript) + 1,
                        text: 'Running /'.$name,
                        meta: ['command' => $name, 'style' => 'muted'],
                        streaming: true,
                    );
                    $state->appendTranscriptBlock($pending);
                    $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$pending]));
                    self::renderNow($tui, $state, $logger, 'extension_command_started');
                });
            } finally {
                if (null !== $pending) {
                    self::finishExtensionCommand($pending, $commandResult, $state, $screen, $tui, $logger);
                }
            }
            if (null !== $pending) {
                return;
            }

            if (null !== $commandResult) {
                // ── Shell command — dispatch to runtime for execution ──
                if ($commandResult instanceof DispatchShellCommand) {
                    $history->append($commandResult->rawInput);
                    self::handleShellCommand(
                        $commandResult, $state, $screen, $sessionStore,
                        $blockFactory, $client, $logger, $lifecycle,
                    );

                    return;
                }

                // ── DispatchRuntime — forward payload to runtime ──
                if ($commandResult instanceof DispatchRuntime) {
                    $history->append($text);
                    self::dispatchToRuntime(
                        $commandResult->payload, $state, $screen,
                        $sessionStore, $blockFactory, $client, $logger, $tui, $lifecycle, $pastedImageSubmissionService,
                    );

                    return;
                }

                // ── Local command — apply typed effect ──
                self::applyCommandResult($commandResult, $state, $screen, $sessionStore, $tui, $blockFactory);

                return;
            }

            // ── Normal prompt — route to runtime ──
            // No local echo or persistence: canonical runtime events project
            // user blocks (avoiding duplicate block IDs), and events.jsonl is
            // the single source of truth for transcript replay on resume.
            $history->append($text);
            self::dispatchToRuntime($text, $state, $screen, $sessionStore, $blockFactory, $client, $logger, $tui, $lifecycle, $pastedImageSubmissionService, $extensionEvents);
        });
    }

    private static function finishExtensionCommand(
        TranscriptBlock $pending,
        ?CommandResult $result,
        TuiSessionState $state,
        ChatScreen $screen,
        Tui $tui,
        LoggerInterface $logger,
    ): void {
        // A clear or history replacement may already have discarded this command.
        if (!\in_array($pending, $state->transcript, true)) {
            return;
        }
        if ($result instanceof TranscriptMessage) {
            $changes = TranscriptChangeSet::incremental([new TranscriptBlock(
                id: $pending->id,
                kind: 'error' === $result->role ? TranscriptBlockKindEnum::Error : TranscriptBlockKindEnum::System,
                runId: $pending->runId,
                seq: $pending->seq,
                text: '/'.$pending->meta['command']."\n\n".$result->text,
                meta: ['style' => $result->style],
            )]);
        } else {
            $changes = TranscriptChangeSet::incremental([], [$pending->id]);
        }
        $state->applyTranscriptChangeSet($changes);
        if ($tui->isRunning() && !$state->subagentLiveView->active) {
            $screen->applyTranscriptChangeSet($changes);
            self::renderNow($tui, $state, $logger, 'extension_command_finished');
        }
    }

    /**
     * Apply a command result's side effects to the TUI state/screen.
     */
    private static function applyCommandResult(
        CommandResult $result,
        TuiSessionState $state,
        ChatScreen $screen,
        HatfieldSessionStore $sessionStore,
        Tui $tui,
        TranscriptBlockFactory $blockFactory,
    ): void {
        if ($result instanceof TranscriptMessage) {
            // ── Append message to transcript (in-memory only) ──
            $block = self::blockForTranscriptMessage($result, $state, $blockFactory);
            $state->appendTranscriptBlock($block);

            $screen->setTranscriptBlocks($state->transcript);

            return;
        }

        if ($result instanceof ClearTranscript) {
            // ── Clear all transcript entries ──
            $state->replaceTranscript([]);
            $screen->setTranscriptBlocks([]);

            return;
        }

        if ($result instanceof ExitApplication) {
            // ── Stop the TUI event loop ──
            $tui->stop();

            return;
        }

        if ($result instanceof StatusUpdate) {
            // ── Set a keyed status entry ──
            $screen->setStatus($result->key, $result->value);

            return;
        }

        if ($result instanceof HotkeyTableData) {
            // Structured hotkey metadata only — HotkeyTableWidget renders at display time.
            // This local transcript block is not a canonical event.
            $seq = \count($state->transcript) + 1;
            $block = $blockFactory->system(
                runId: $state->sessionId,
                text: '',
                seq: $seq,
                style: 'hotkey-table',
            );
            $state->appendTranscriptBlock($block->with(meta: array_merge($block->meta, [
                'hotkey_groups' => $result->groups,
                'empty_message' => $result->emptyMessage,
            ])));
            $screen->setTranscriptBlocks($state->transcript);

            return;
        }

        // NoOp and unknown future variants are silently ignored.
        // DispatchRuntime is handled before applyCommandResult (see above).
    }

    /**
     * Dispatch a normal prompt or DispatchRuntime payload to the runtime.
     *
     * No local echo or persistence: canonical runtime events project
     * user blocks (avoiding duplicate block IDs), and events.jsonl is
     * the single source of truth for transcript replay on resume.
     */
    private static function dispatchToRuntime(
        string $text,
        TuiSessionState $state,
        ChatScreen $screen,
        HatfieldSessionStore $sessionStore,
        TranscriptBlockFactory $blockFactory,
        AgentSessionClient $client,
        LoggerInterface $logger,
        Tui $tui,
        TuiSessionLifecycleDispatcher $lifecycle,
        PastedImageSubmissionService $pastedImageSubmissionService,
        ?ExtensionSessionEventPublisher $extensionEvents = null,
    ): void {
        $submittedText = $text;
        try {
            // Promotion can precede image validation; an already promoted row
            // without a start request still needs its first runtime turn.
            $shouldStartFirstRun = null === $state->handle
                && '' === ($state->request->prompt ?? '');

            $text = self::promotePastedImagesInPrompt(
                $text,
                $state,
                $screen,
                $blockFactory,
                $sessionStore,
                $pastedImageSubmissionService,
                $logger,
                $lifecycle,
            );
            if (null === $text) {
                return;
            }

            // Drop the transient reasoning-level notice from the status panel once
            // pre-dispatch validation succeeded and we are about to attempt a turn
            // (runtime dispatch may still fail afterward).
            // Selected reasoning and editor/footer styling are unchanged (panel-only entry).
            $screen->clearTransientReasoningNotice();

            // Show immediate visual feedback (◐ Working...) before heavy
            // synchronous work (session creation, system prompt discovery,
            // skills context building, runner start).  Force a terminal
            // repaint so the user sees the indicator instantly instead of
            // staring at a blank editor until the work completes.
            $screen->setWorkingMessage('Working...');
            self::renderNow($tui, $state, $logger, 'working_indicator');

            // Start a run if this is the first message
            if ($shouldStartFirstRun) {
                self::promoteDraft(
                    $text,
                    $state,
                    $sessionStore,
                    $lifecycle,
                    $logger,
                    'draft_promoted',
                );

                self::startRun($text, $state, $client, $sessionStore, null === $extensionEvents ? null : $submittedText);
            } elseif (null !== $state->handle && $state->isShellRun && $state->activity->isTerminal()) {
                // The previous run was a standalone shell command (first-input
                // !) that completed without ever calling runner->start().
                // Sending a follow_up on it would fail because the runner
                // does not know about this run ID.  Start a fresh LLM run
                // for this normal prompt.
                $state->isShellRun = false;
                $state->handle = null;
                self::startRun($text, $state, $client, $sessionStore, null === $extensionEvents ? null : $submittedText);
            } elseif (null !== $state->handle) {
                $extensionEvents?->promptSubmitted($state->handle->runId, $submittedText);
                // Route subsequent chat messages as follow_up or steer
                // based on authoritative run activity state:
                //   - follow_up: normal next user message when idle/completed
                //   - steer:     steering/injected message while active
                //
                // Special case — Cancelling:
                //   The run is in a grace window (tools/LLM aborting).
                //   Sending steer would be rejected by AgentCore; sending
                //   follow_up would race with the AdvanceRun dispatched by
                //   the cancellation abort flow.  Queue the message locally
                //   and dispatch it as follow_up only after the real
                //   Cancelled transition is observed by the poller.
                if (RunActivityStateEnum::Cancelling === $state->activity) {
                    $state->queuedFollowUps[] = $text;
                    $screen->setWorkingMessage('Message queued — waiting for cancellation to complete...');
                } elseif ($state->isCompacting || RunActivityStateEnum::Compacting === $state->activity) {
                    // Manual compaction may still await backend acceptance.
                    // Sending follow_up would race with the compaction
                    // (session 9 pattern).  Queue the message and dispatch
                    // it after completion, failure, or request rejection.
                    // The poller auto-dispatches queued follow-ups
                    // on the same path as cancellation completion.
                    $state->queuedFollowUps[] = $text;
                    $queuedMessages = [...$state->queuedUserMessages, ...$state->queuedFollowUps];
                    $screen->syncQueuedUserMessages($queuedMessages);
                    $screen->setWorkingMessage('Message queued — waiting for compaction to complete...');
                    self::renderNow($tui, $state, $logger, 'queued_message');
                } elseif ($state->activity->isActive()) {
                    $client->send(
                        $state->handle->runId,
                        new UserCommand(type: UserCommandTypeEnum::Steer, text: $text),
                    );
                } else {
                    $client->send(
                        $state->handle->runId,
                        new UserCommand(type: UserCommandTypeEnum::FollowUp, text: $text),
                    );
                    // Transition to Starting so that subsequent submits
                    // while the agent picks up the follow_up use steer.
                    $state->activity = RunActivityStateEnum::Starting;
                }
            }
        } catch (\Throwable $e) {
            $state->activity = RunActivityStateEnum::Failed;
            $state->appendTranscriptBlock($blockFactory->error(
                runId: $state->sessionId,
                text: 'Runtime error: '.$e->getMessage(),
                seq: \count($state->transcript) + 1,
            ));
            $screen->setWorkingMessage('');
            $screen->setTranscriptBlocks($state->transcript);

            $logger->error('SubmitListener: message dispatch failed', [
                'component' => 'SubmitListener',
                'event_type' => 'submit_dispatch_failed',
                'session_id' => $state->sessionId,
                'exception' => $e,
            ]);

            return;
        }

        // Update transcript display.
        // The working indicator was already shown before the
        // synchronous work above; the poller will transition it
        // to idle when runtime events arrive.
        $screen->setTranscriptBlocks($state->transcript);
    }

    /**
     * Handle shell command dispatch by sending it to the runtime for
     * execution. Creates a session when this is the first submitted
     * input. Shell commands do not invoke the LLM — output is projected
     * through tool_execution events in the transcript.
     *
     * The raw input is appended to editor history; the transcript line is
     * projected from the canonical runtime command event.
     */

    /**
     * Promote the existing draft row without changing the session identity.
     */
    private static function promoteDraft(
        string $seedPrompt,
        TuiSessionState $state,
        HatfieldSessionStore $sessionStore,
        TuiSessionLifecycleDispatcher $lifecycle,
        LoggerInterface $logger,
        string $eventType,
    ): void {
        if (!$state->draft) {
            return;
        }

        $sessionStore->promoteDraft($state->sessionId, $seedPrompt);
        $state->draft = false;
        $lifecycle->dispatch(TuiSessionLifecycleEventTypeEnum::SessionStarted);
        $logger->info('Draft session promoted to real session', [
            'component' => 'SubmitListener',
            'event_type' => $eventType,
            'session_id' => $state->sessionId,
        ]);
    }

    /**
     * Promote the draft before validating staged images so attachments belong to the session.
     */
    private static function promotePastedImagesInPrompt(
        string $text,
        TuiSessionState $state,
        ChatScreen $screen,
        TranscriptBlockFactory $blockFactory,
        HatfieldSessionStore $sessionStore,
        PastedImageSubmissionService $pastedImageSubmissionService,
        LoggerInterface $logger,
        TuiSessionLifecycleDispatcher $lifecycle,
    ): ?string {
        if (null !== $state->pastedImagePasteInProgressIndex) {
            $inFlightPlaceholder = PastedImagePlaceholderFormatter::placeholder($state->pastedImagePasteInProgressIndex);
            if (str_contains($text, $inFlightPlaceholder)) {
                $state->appendTranscriptBlock($blockFactory->system(
                    runId: '' !== $state->sessionId ? $state->sessionId : 'draft',
                    text: 'Image paste is still being read from the clipboard. Wait a moment, then submit again.',
                    seq: \count($state->transcript) + 1,
                    style: 'info',
                ));
                $screen->setTranscriptBlocks($state->transcript);
                $screen->requestRender();

                return null;
            }
        }

        if ([] === $state->pastedImagePendingByIndex) {
            return $text;
        }

        self::promoteDraft(
            $text,
            $state,
            $sessionStore,
            $lifecycle,
            $logger,
            'draft_promoted_paste',
        );

        return $pastedImageSubmissionService->resolveSubmittedText($text, $state, $screen);
    }

    /**
     * Start a fresh LLM run for the submitted prompt.
     *
     * Carries the pending request's cwd, options, model and reasoning forward.
     * Draft model and reasoning selection already live on the session row.
     */
    private static function startRun(
        string $text,
        TuiSessionState $state,
        AgentSessionClient $client,
        HatfieldSessionStore $sessionStore,
        ?string $localPromptText,
    ): void {
        $current = $state->request;
        $state->request = new StartRunRequest(
            prompt: $text,
            runId: $state->sessionId,
            cwd: $current->cwd ?? '',
            options: $current->options ?? [],
            model: $current?->model,
            reasoning: $current?->reasoning,
            localPromptText: $localPromptText,
        );
        $state->handle = $client->start($state->request);
        $state->activity = RunActivityStateEnum::Starting;
        $sessionStore->updateMetadata(
            $state->sessionId,
            [
                'run_id' => $state->sessionId,
                'prompt' => $text,
            ],
        );
        $state->lastSeq = 0;
    }

    /**
     * Force an immediate repaint so submit feedback shows before synchronous work.
     *
     * Non-fatal: render may fail while the terminal is in a transient state;
     * the next tick renders normally.
     */
    private static function renderNow(Tui $tui, TuiSessionState $state, LoggerInterface $logger, string $reason): void
    {
        try {
            $tui->requestRender();
            $tui->processRender();
        } catch (\Throwable $e) {
            $logger->warning('submit_listener.render_failed', [
                'run_id' => $state->handle?->runId,
                'session_id' => $state->sessionId,
                'component' => 'SubmitListener',
                'event_type' => 'submit_listener.render_failed',
                'render_reason' => $reason,
                'exception' => $e,
            ]);
        }
    }

    private static function handleShellCommand(
        DispatchShellCommand $shellCommand,
        TuiSessionState $state,
        ChatScreen $screen,
        HatfieldSessionStore $sessionStore,
        TranscriptBlockFactory $blockFactory,
        AgentSessionClient $client,
        LoggerInterface $logger,
        TuiSessionLifecycleDispatcher $lifecycle,
    ): void {
        try {
            // Shell commands do not promote [Image #N] placeholders — image paste is chat-submit only.
            self::promoteDraft($shellCommand->rawInput, $state, $sessionStore, $lifecycle, $logger, 'draft_promoted_shell');

            // No local transcript echo: canonical agent_command_applied
            // projects the raw bang input through the runtime event stream.

            if (null === $state->handle) {
                // First input — execute shell without starting an LLM run.
                // In-process transport is synchronous: ApplyShellCommand commits,
                // tool_execution_start under the owner lock, then
                // ExecuteShellToolCallWorker posts ToolCallResult (+ AgentEnd
                // for standalone via run_control) before shellExecute() returns. Transition to
                // Completed immediately so the working indicator clears without
                // waiting for the next tick. The poller still projects tool_exec
                // events on the next cycle.
                $state->handle = $client->shellExecute(
                    $shellCommand->rawInput,
                    $state->sessionId,
                    $state->request->cwd ?? '',
                );
                $state->activity = RunActivityStateEnum::Completed;
                $state->isShellRun = true; // track for normal-submit-after-shell restart
                $sessionStore->updateMetadata(
                    $state->sessionId,
                    [
                        'run_id' => $state->sessionId,
                        'prompt' => $shellCommand->rawInput,
                    ],
                );
                $state->lastSeq = 0;
            } else {
                // Subsequent input — send the raw bang input to the existing run.
                // Pipeline derives ownership/standalone from RunState; boundary
                // payload must not carry standalone or dual text fields.
                $client->send(
                    $state->handle->runId,
                    new UserCommand(type: UserCommandTypeEnum::ShellCommand, text: $shellCommand->rawInput),
                );

                // The controller must NEVER write AgentEnd for shell commands.
                // ApplyShellCommandHandler owns tool_execution_start; run_control
                // owns completion/AgentEnd so tool_exec ordering stays valid (issue #183).
                //
                // Activity transitions (Running → Completed) are handled by
                // TickPollListener from the authoritative event drain — we do
                // not set activity here because that would cause the next normal
                // submit to route as steer (active) instead of follow_up (terminal).
            }

            // For first-input shellExecute(): the command completed synchronously
            // (InProcess transport writes events directly) and activity is already
            // Completed — no working indicator needed.
            //
            // For subsequent shell commands (send()): activities are driven by
            // TickPollListener from the event drain.  tool_exec_start transitions
            // to Running, AgentEnd transitions back to Completed.  The window
            // between send() and the first event is brief for simple commands.
            $screen->setWorkingMessage(
                $state->activity->isTerminal() ? null : 'Running...',
            );
            $screen->setTranscriptBlocks($state->transcript);
        } catch (\Throwable $e) {
            $state->activity = RunActivityStateEnum::Failed;
            $state->appendTranscriptBlock($blockFactory->error(
                runId: $state->sessionId,
                text: 'Shell command error: '.$e->getMessage(),
                seq: \count($state->transcript) + 1,
            ));
            $screen->setWorkingMessage('');
            $screen->setTranscriptBlocks($state->transcript);

            $logger->error('SubmitListener: shell command dispatch failed', [
                'component' => 'SubmitListener',
                'event_type' => 'shell_dispatch_failed',
                'session_id' => $state->sessionId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Route plain editor text to the selected child subagent run (steer or follow_up).
     *
     * Does not echo into the parent transcript; child canonical events project the message.
     */
    private static function dispatchToChildLiveView(
        string $text,
        TuiSessionState $state,
        ChatScreen $screen,
        AgentSessionClient $client,
        TranscriptBlockFactory $blockFactory,
        SubagentLiveInputPolicy $policy,
        LoggerInterface $logger,
    ): void {
        $child = $state->subagentLiveView->selected;
        if (null === $child) {
            $screen->setWorkingMessage('No subagent selected for live view.');

            return;
        }

        if ($child->isTerminal()) {
            self::showLiveViewTerminalChildInput($state, $screen, $blockFactory, $policy);

            return;
        }

        $commandType = $policy->childUserCommandType($state->subagentLiveView->childActivity->isActive());
        $screen->setWorkingMessage('Sending to subagent...');

        try {
            $client->send(
                $child->agentRunId,
                new UserCommand(type: $commandType, text: $text),
            );

            if (!$state->subagentLiveView->childActivity->isActive()) {
                $state->subagentLiveView->childActivity = RunActivityStateEnum::Starting;
            }

            // Let TickPollListener re-apply the computed parent|child working line on the next tick.
            $state->subagentLiveView->lastLiveWorkingMessage = null;

            $screen->setWorkingMessage($policy->dispatchConfirmationMessage($commandType, $child->agentName));
        } catch (\Throwable $e) {
            $screen->setWorkingMessage('Failed to send to subagent: '.$e->getMessage());
            $logger->error('SubmitListener: child live steer/follow_up failed', [
                'component' => 'SubmitListener',
                'event_type' => 'child_live_dispatch_failed',
                'session_id' => $state->sessionId,
                'child_run_id' => $child->agentRunId,
                'artifact_id' => $child->artifactId,
                'exception' => $e,
            ]);
        }
    }

    private static function showLiveViewBlockedInput(
        TuiSessionState $state,
        ChatScreen $screen,
        TranscriptBlockFactory $blockFactory,
        SubagentLiveInputPolicy $policy,
    ): void {
        $message = $policy->blockedLeaveLiveViewMessage();
        $state->subagentLiveView->appendChildTranscriptBlock($blockFactory->error(
            $state->sessionId,
            $message,
            \count($state->subagentLiveView->childTranscript()) + 1,
        ));
        $screen->setTranscriptBlocks($state->subagentLiveView->childTranscript());
        $screen->setWorkingMessage($message);
    }

    private static function showLiveViewTerminalChildInput(
        TuiSessionState $state,
        ChatScreen $screen,
        TranscriptBlockFactory $blockFactory,
        SubagentLiveInputPolicy $policy,
    ): void {
        $message = $policy->terminalChildInputBlockedMessage();
        $state->subagentLiveView->appendChildTranscriptBlock($blockFactory->error(
            $state->sessionId,
            $message,
            \count($state->subagentLiveView->childTranscript()) + 1,
        ));
        $screen->setTranscriptBlocks($state->subagentLiveView->childTranscript());
        $screen->setWorkingMessage($message);
    }

    private static function blockForTranscriptMessage(
        TranscriptMessage $result,
        TuiSessionState $state,
        TranscriptBlockFactory $blockFactory,
    ): TranscriptBlock {
        $seq = \count($state->transcript) + 1;

        return match ($result->role) {
            'user' => $blockFactory->user($state->sessionId, $result->text, $seq),
            'error' => $blockFactory->error($state->sessionId, $result->text, $seq),
            default => $blockFactory->system($state->sessionId, $result->text, $seq, $result->style),
        };
    }
}
