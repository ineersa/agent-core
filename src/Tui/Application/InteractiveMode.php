<?php

declare(strict_types=1);

namespace Ineersa\Tui\Application;

use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Logging\ProcessMemorySnapshotLogger;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\HistoryProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\ProcessReloadIntentDTO;
use Ineersa\CodingAgent\Runtime\Contract\ProcessReloadState;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Tui\Application\DTO\TuiRunResultDTO;
use Ineersa\Tui\Command\SlashCommandCatalog;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Extension\TuiSessionContextDecorator;
use Ineersa\Tui\Listener\SlashCommandCatalogRegistrar;
use Ineersa\Tui\Listener\TuiListenerRegistrar;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Runtime\TuiSessionLifecycleDispatcher;
use Ineersa\Tui\Runtime\TuiSessionLifecycleEventTypeEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Runtime\TuiTickDispatcher;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Terminal\CompleteWriteTerminal;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeRegistry;
use Ineersa\Tui\Transcript\TranscriptBlockFactory;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Terminal\Terminal;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Tui;

/**
 * Application-level TUI entry point.
 *
 * Receives an AgentSessionClient from the CLI command and runs the interactive
 * terminal UI using Symfony TUI's event loop (Revolt-powered).
 *
 * Supports session persistence via HatfieldSessionStore:
 *  - New sessions create .hatfield/sessions/<session-id>/
 *  - Resume reloads transcript and events from disk
 *  - All user submissions and runtime events are appended in real time
 *
 * Listener wiring is done via DI-tagged TuiListenerRegistrar services;
 * the registrars are stateless and receive a per-run TuiRuntimeContext
 * carrying the per-session service scope ({@see TuiSessionServices}).
 *
 * ## Session switch lifecycle
 *
 * When a TUI slash command (/new, /resume) calls
 * {@see TuiSessionSwitchService} to request a session switch, the
 * service cancels the current run and calls {@see Tui::stop()}.  Each
 * loop iteration then composes a fresh per-session service scope via
 * {@see TuiSessionCompositionFactory} (controllers, history, command
 * registry, switch service, parent/child transcript projectors) and
 * rebuilds Tui/TuiSessionState/ChatScreen objects for the target
 * session — all within the same CLI process.
 *
 * Must not import Ineersa\AgentCore\Application, Infrastructure, or Messenger directly.
 * Must not receive raw RunEvent, command buses, stores, or agent-core services.
 */
final readonly class InteractiveMode
{
    /**
     * @param iterable<TuiListenerRegistrar>         $listenerRegistrars
     * @param iterable<SlashCommandCatalogRegistrar> $catalogRegistrars  code-review, prompt-template, then skill registrars
     */
    public function __construct(
        private HatfieldSessionStore $sessionStore,
        private ThemeRegistry $themeRegistry,
        private SessionInitializer $sessionInit,
        private iterable $listenerRegistrars,
        private PromptEditor $promptEditor,
        private TranscriptBlockFactory $blockFactory,
        private LoggerInterface $logger,
        private AppConfig $appConfig,
        private HistoryProviderInterface $historyProvider,
        private SlashCommandCatalog $commandCatalog,
        private iterable $catalogRegistrars,
        private TuiSessionCompositionFactory $compositionFactory,
        private ProcessMemorySnapshotLogger $memorySnapshotLogger,
        private TuiSessionContextDecorator $extensionSessionContext,
    ) {
    }

    /**
     * Run the interactive TUI for a given session client.
     *
     * @param AgentSessionClient   $client    The runtime session client
     * @param StartRunRequest|null $request   Optional pre-configured start request (from AgentCommand)
     * @param string               $sessionId Existing session ID to resume; empty = new session
     * @param bool                 $temporary Start the first session as temporary (from --temporary)
     *
     * @return TuiRunResultDTO Console exit code, and the temporary session a final quit ends with
     */
    public function run(
        AgentSessionClient $client,
        ?StartRunRequest $request = null,
        string $sessionId = '',
        bool $temporary = false,
    ): TuiRunResultDTO {
        $shutdownSignal = null;
        // Only record intent here: a signal can interrupt a Doctrine flush or
        // storage lock acquisition, before the interactive state owns the row.
        if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $requestShutdown = static function (int $signal) use (&$shutdownSignal): void {
                $shutdownSignal ??= $signal;
            };
            pcntl_signal(\SIGTERM, $requestShutdown);
            pcntl_signal(\SIGINT, $requestShutdown);
        }

        $readShutdownSignal = static function () use (&$shutdownSignal): ?int {
            return $shutdownSignal;
        };

        $theme = new DefaultTheme($this->themeRegistry->getOrThrow($this->appConfig->tui->theme));

        // ── Session switch loop ──
        // Each iteration builds fresh TUI/session objects for the
        // current target.  A session switch (via TuiSessionSwitchService)
        // stops the event loop; we consume the pending target and loop.
        //
        // $tui->run() blocks via Revolt fiber suspension (not a CPU
        // spin): it suspends the current fiber and resumes only when
        // $tui->stop() is called or the user quits.  The while(true)
        // therefore iterates once per session, not infinitely.
        $targetSessionId = $sessionId;
        $targetRequest = $request;
        $isDraft = '' === $sessionId && '' === ($request->prompt ?? '');
        $isTemporary = $temporary;

        // Set true once per session switch and intentionally never reset
        // to false — every later switch iteration also needs a fresh
        // screen before the new TUI paints.  Normal quit exits the loop
        // without consuming a switch target, so the flag never fires on
        // shutdown.
        $needsTerminalClear = false;

        // The started temporary session a final quit (or a shutdown signal)
        // ends with. Read from the session state, because stopping the client
        // clears the extension publisher's selection. A temporary draft is
        // discarded by this loop instead, and a session switched away from is
        // deleted at the switch.
        $endedTemporarySessionId = null;

        // Share the immutable settings across sessions; each session gets
        // fresh mutable display state below.
        $displayConfig = $this->appConfig->tui->transcript;

        // ── Add dynamic commands to the catalog once ──
        // Built-in commands were seeded when the catalog was constructed and
        // extensions registered theirs on ConsoleEvents::COMMAND, so the
        // code-review, prompt-template and skill registrars run last (after
        // CLI skill options are applied) and skip any name already taken.
        // Each session iteration then binds only its own handlers via the
        // fresh per-session SlashCommandRegistry.
        foreach ($this->catalogRegistrars as $registrar) {
            $registrar->registerCatalog($this->commandCatalog);
        }

        while (null === $readShutdownSignal()) {
            // ── Initialize session state ──
            if ($isDraft) {
                $state = $this->sessionInit->initializeDraft($targetRequest, temporary: $isTemporary);
            } elseif ('' !== $targetSessionId) {
                $state = $this->sessionInit->initialize($targetSessionId, $targetRequest);
            } else {
                // Fresh session — pass through any initial request so
                // `bin/console agent --prompt ...` starts a run immediately.
                $state = $this->sessionInit->initialize('', $targetRequest, temporary: $isTemporary);
            }

            if (null !== $readShutdownSignal()) {
                $endedTemporarySessionId = $this->endedTemporarySessionId($state, $this->deleteDraft($state));
                break;
            }

            // ── Initialize per-session transcript display state ──
            // Each session
            // (draft/resume/fresh) gets its own mutable display state
            // initialized from the configured display defaults.
            $state->transcriptDisplayState = new TranscriptDisplayState(
                previewableBlocksExpanded: $displayConfig->previews->expandedByDefault,
                compactGroups: $displayConfig->compactGroups,
            );

            // ── Build screen and mount widget tree ──
            $tui = new SessionTui(terminal: new CompleteWriteTerminal(new Terminal(), \STDOUT, $this->logger, $state->sessionId), committedRegions: true);
            $screen = new ChatScreen(
                $theme,
                $state->sessionId,
                $this->promptEditor,
                $displayConfig,
                $state->transcriptDisplayState,
                temporary: $state->temporary,
            );
            $screen->mount($tui);

            // ── Compose the per-session service scope ──
            // Fresh controllers, question/history state, command registry,
            // switch service, and parent/child transcript projectors — nothing
            // is reused from the previous iteration.
            $services = $this->compositionFactory->create($tui, $screen, $state, $client);
            $this->extensionSessionContext->bindState($state);
            try {
                $tui->setSensitiveOverlayCleanup(static function () use ($services, $screen): bool {
                    $sensitive = $services->mcpPicker->hideAuthorizationUrl();
                    $overlays = $screen->removeAllOverlays();

                    return $sensitive || $overlays;
                });

                // Resume mounts only a restoring notice. The owner's sealed transfer
                // replaces it atomically through the tick poller after validation.
                $state->replaceTranscript(
                    $this->sessionInit->buildInitialTranscript($state),
                );

                // Seed session-scoped prompt history from the rebuilt transcript
                // (UserMessage blocks); grown by SubmitListener on each submit.
                $services->promptHistory->seedFrom($state->transcript);

                // Set initial transcript
                $screen->setTranscriptBlocks($state->transcript);
                $this->memorySnapshotLogger->checkpoint(
                    eventType: 'tui.resume.mounted',
                    component: 'tui',
                    fields: [
                        'session_id' => $state->sessionId,
                        'run_id' => $state->sessionId,
                        'resuming' => $state->resuming,
                        'last_seq' => $state->lastSeq,
                        'activity' => $state->activity->value,
                    ] + ProcessMemorySnapshotLogger::parentTranscriptScope(
                        $state->visibleQuestionOwnerRunId(),
                        $state->subagentLiveView->active,
                    ) + ProcessMemorySnapshotLogger::transcriptScalars($state->transcript),
                );

                // ── Force a full-screen clear on session switches ──
                //
                // requestRender(true) resets ScreenWriter's previous-dirty
                // tracking so the first render clears the screen atomically
                // inside TUI synchronized output.  The old TUI has already
                // restored the terminal to its initial state via stop() so
                // no separate stty manipulation or out-of-band escape writes
                // are needed.
                if ($needsTerminalClear) {
                    $tui->requestRender(true);
                }

                // ── Start or resume the run ──
                $this->startOrResumeRun($client, $state, $screen);

                // Passive resume does not poll runtime events immediately; clear any
                // optimistic Working... left from a prior in-session submit so terminal
                // cancelled/completed/failed sessions do not show ◐ Working... until tick.
                if ($state->resuming) {
                    $screen->setWorkingMessage($state->bootstrapError ?? 'Restoring session...');
                }

                // ── Register listeners (DI-driven, stateless registrars) ──
                $ticks = new TuiTickDispatcher();
                $lifecycle = new TuiSessionLifecycleDispatcher();

                $context = new TuiRuntimeContext(
                    tui: $tui,
                    client: $client,
                    state: $state,
                    screen: $screen,
                    sessionStore: $this->sessionStore,
                    ticks: $ticks,
                    switch: $services->switch,
                    lifecycle: $lifecycle,
                    historyProvider: $this->historyProvider,
                    sessionServices: $services,
                );

                foreach ($this->listenerRegistrars as $registrar) {
                    $registrar->register($context);
                }

                // Install single Symfony tick callback that multiplexes to all registered handlers
                $tui->onTick(static function (TickEvent $event) use ($tui, $ticks, $readShutdownSignal): ?bool {
                    if (null !== $readShutdownSignal()) {
                        $tui->stop();

                        return null;
                    }

                    return $ticks->dispatch($event);
                });

                // ── Dispatch session lifecycle start event ──
                // Must happen AFTER listener registrars have run so that
                // subscribers to $context->lifecycle are already wired.
                $this->dispatchSessionLifecycleStart($lifecycle, $isDraft, $targetSessionId);

                $tui->setFocus($screen->editorWidget());
                $tui->run();
                $services->parentEventApplier->releaseBootstrap();

                // ── Consume exit intent and dispatch session ended ──
                $reloadIntent = $services->switch->consumePendingReload();
                $switchTarget = $services->switch->consumePendingSwitch();
                $this->finalizeSessionExit($lifecycle, $state, $reloadIntent, $switchTarget);
                $endedAsDraft = $this->deleteDraft($state);
                $state->draft = false;
                if (null !== $readShutdownSignal()) {
                    $endedTemporarySessionId = $this->endedTemporarySessionId($state, $endedAsDraft);
                    break;
                }

                // ── Full-process settings reload (/reload) ──
                //
                // Not a same-process session switch: hand the typed intent to the
                // process-global relay (it must survive container recreation),
                // shut the session client down synchronously (controller +
                // consumers stopped before a fresh controller is spawned), and
                // return the dedicated exit code so bin/console's outer bootstrap
                // loop rebuilds kernel + container and relaunches this session.
                // The terminal was already restored by Tui::run()'s finally.
                // Clear the visible screen + scrollback here (same as /resume)
                // so the user sees a blank terminal before the fresh boot redraws.
                if (null !== $reloadIntent) {
                    $this->clearScreenForNextSession($tui->getTerminal());
                    ProcessReloadState::set($reloadIntent);
                    $client->shutdown();

                    return new TuiRunResultDTO(ProcessReloadState::EXIT_CODE);
                }

                // ── After event loop exits: check for pending switch ──
                if (null !== $switchTarget) {
                    // Clear before the next same-process session iteration so the
                    // user sees a blank screen while the next TUI boots. See
                    // clearScreenForNextSession() for the escape-sequence rationale.
                    //
                    // This does NOT affect picker-open rendering (triggered via
                    // PickerOverlay::mount()) — that code path never reaches this
                    // write because $switchTarget is consumed AFTER the picker
                    // callback runs.  The picker-open flicker fix (b50cb2540) is
                    // preserved unchanged.
                    $this->clearScreenForNextSession($tui->getTerminal());

                    // Hard session boundary: stop the previous controller/consumers
                    // and clear client-local buffers/child observation before the
                    // next draft or resume attaches. /new must not keep the old
                    // runtime alive under the next draft; /resume then
                    // attach() starts a fresh session-scoped controller.
                    $client->shutdown();

                    // A temporary session ends here. Its controller wrote into the
                    // session directory, so it is deleted only after that controller
                    // stopped. A temporary draft was already discarded above, and
                    // retention may already have removed a session left idle for a day.
                    if ($state->temporary && !$endedAsDraft) {
                        $this->sessionStore->deleteSession($state->sessionId, allowMissing: true);
                    }

                    $needsTerminalClear = true;
                    if ($switchTarget->isDraft) {
                        $isDraft = true;
                        $targetSessionId = '';
                        $targetRequest = $switchTarget->request;
                        $isTemporary = $switchTarget->temporary;
                    } else {
                        $isDraft = false;
                        $targetSessionId = $switchTarget->sessionId;
                        $targetRequest = null;
                        $isTemporary = false;
                    }
                } else {
                    // ── Normal exit (Ctrl+D) — cursor cleanup ──
                    //
                    // Terminal::stop() leaves the cursor wherever the old TUI
                    // last positioned it (typically the editor area at the
                    // bottom).  Write a carriage-return + newline so the shell
                    // prompt appears at the beginning of the next line below
                    // the TUI content, rather than at the previous cursor
                    // position.  This eliminates the "cursor jumps to bottom"
                    // symptom the user reported.
                    $tui->getTerminal()->write("\r\n");
                    $endedTemporarySessionId = $this->endedTemporarySessionId($state, $endedAsDraft);
                    break; // Normal exit — no pending switch
                }
            } finally {
                $this->extensionSessionContext->bindState(null);
            }
        }

        if (null !== ($signal = $readShutdownSignal())) {
            $this->logger->info('TUI received shutdown signal', [
                'component' => 'InteractiveMode',
                'event_type' => 'signal_exit',
                'signal' => \SIGTERM === $signal ? 'SIGTERM' : 'SIGINT',
            ]);
            $client->shutdown();
        }

        return new TuiRunResultDTO(Command::SUCCESS, $endedTemporarySessionId);
    }

    /**
     * The started temporary session the loop ends with; a draft returns null
     * because discarding it already removed it.
     */
    private function endedTemporarySessionId(TuiSessionState $state, bool $endedAsDraft): ?string
    {
        return $state->temporary && !$endedAsDraft ? $state->sessionId : null;
    }

    private function deleteDraft(?TuiSessionState $state): bool
    {
        if (null === $state || !$state->draft) {
            return false;
        }

        $this->sessionStore->deleteDraft($state->sessionId);

        return true;
    }

    /**
     * Blank the visible screen + scrollback before the next TUI starts.
     *
     * Used by both /resume (same-process switch) and /reload (outer-loop
     * rebuild) after Tui::run()'s finally has restored cooked mode. Instant
     * visual feedback: screen blanks and the cursor homes, instead of sitting
     * wherever the old TUI left it (typically the editor near the bottom).
     *
     *   clearScreen() — \x1b[2J + \x1b[H (visible clear + home)
     *   write("\x1b[3J") — scrollback-only clear (no native API)
     *
     * These sequences are processed by the terminal emulator regardless of
     * terminal mode; they are NOT wrapped in DECSET 2026 synchronised-output
     * markers because tmux does not universally support them and would render
     * them as visible characters.
     *
     * For /resume the next TUI's first render also performs
     * fullRender(clear=true) via ScreenWriter, but that happens inside the
     * new event loop and provides no perceptible gap. The direct write here
     * provides the gap the user perceived as "screen blanked for ~0.5s".
     */
    private function clearScreenForNextSession(TerminalInterface $terminal): void
    {
        $terminal->clearScreen();
        $terminal->write("\x1b[3J");
    }

    /**
     * Dispatch the session lifecycle startup event after listeners are registered
     * and before the TUI event loop starts.
     */
    private function dispatchSessionLifecycleStart(
        TuiSessionLifecycleDispatcher $lifecycle,
        bool $isDraft,
        string $targetSessionId,
    ): void {
        $eventType = $isDraft
            ? TuiSessionLifecycleEventTypeEnum::SessionDraftStarted
            : ('' !== $targetSessionId
                ? TuiSessionLifecycleEventTypeEnum::SessionResumed
                : TuiSessionLifecycleEventTypeEnum::SessionStarted);

        $lifecycle->dispatch($eventType);
    }

    /**
     * Persist the shutdown memory checkpoint before SessionEnded teardown.
     *
     * SessionEnded subscribers may cancel in-flight work or exit the process.
     * Logging first keeps a durable quit record on the graceful Ctrl+D path.
     */
    private function finalizeSessionExit(
        TuiSessionLifecycleDispatcher $lifecycle,
        TuiSessionState $state,
        ?ProcessReloadIntentDTO $reloadIntent,
        ?TuiSessionSwitchTargetDTO $switchTarget,
    ): void {
        // Checkpoint is best-effort inside ProcessMemorySnapshotLogger; do not
        // wrap teardown in try/finally around telemetry. Reload/switch branches
        // after this method must still run when logging degrades.
        $this->memorySnapshotLogger->checkpoint(
            eventType: 'tui.session.shutdown',
            component: 'tui',
            fields: [
                'session_id' => $state->sessionId,
                'run_id' => $state->sessionId,
                'last_seq' => $state->lastSeq,
                'activity' => $state->activity->value,
                'exit_reason' => null !== $reloadIntent
                    ? 'reload'
                    : (null !== $switchTarget ? 'session_switch' : 'quit'),
            ] + ProcessMemorySnapshotLogger::parentTranscriptScope(
                $state->visibleQuestionOwnerRunId(),
                $state->subagentLiveView->active,
            ) + ProcessMemorySnapshotLogger::transcriptScalars($state->transcript),
        );
        $lifecycle->dispatch(TuiSessionLifecycleEventTypeEnum::SessionEnded);
    }

    /**
     * Start an initial run or reconnect to an existing one.
     */
    private function startOrResumeRun(
        AgentSessionClient $client,
        TuiSessionState $state,
        ChatScreen $screen,
    ): void {
        // Draft sessions never start a run here —
        // the first message submitted later promotes them to a real session.
        if ($state->draft) {
            return;
        }

        if (!$state->resuming && null !== $state->request && '' !== $state->request->prompt) {
            try {
                $state->handle = $client->start($state->request);
                $this->sessionStore->updateMetadata($state->sessionId, [
                    'run_id' => $state->handle->runId,
                    'prompt' => $state->request->prompt,
                ]);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to start initial run', [
                    'exception' => $e,
                    'session_id' => $state->sessionId,
                ]);
                $state->appendTranscriptBlock($this->blockFactory->error(
                    runId: $state->sessionId,
                    text: 'Runtime error: '.$e->getMessage(),
                    seq: \count($state->transcript) + 1,
                ));
            }
            $screen->setTranscriptBlocks($state->transcript);
        } elseif ($state->resuming) {
            $session = $this->sessionStore->findSession($state->sessionId);
            if (null !== $session && $session->id > 0) {
                $existingRunId = (string) $session->id;
                try {
                    $state->handle = $client->attach($existingRunId);
                    $state->beginBootstrapAttach();
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to resume run', [
                        'exception' => $e,
                        'run_id' => $existingRunId,
                    ]);
                    $state->bootstrapError = 'Not attached. Reload to restore this session.';
                    $state->sessionReady = false;
                    $state->appendTranscriptBlock($this->blockFactory->system(
                        runId: $state->sessionId,
                        text: $state->bootstrapError,
                        seq: \count($state->transcript) + 1,
                        style: 'warning',
                    ));
                }
                $screen->setTranscriptBlocks($state->transcript);
            }
        }
    }
}
