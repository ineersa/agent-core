<?php

declare(strict_types=1);

namespace Ineersa\Tui\Screen;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourcesSummaryDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\Tui\CompactHeader\CompactHeaderWidget;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Footer\FooterBarWidget;
use Ineersa\Tui\Footer\FooterDataProvider;
use Ineersa\Tui\Footer\FooterSegment;
use Ineersa\Tui\Footer\FooterSegmentProvider;
use Ineersa\Tui\Startup\LoadedResourcesWidget;
use Ineersa\Tui\Status\StatusPanelWidget;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\TuiTheme;
use Ineersa\Tui\Transcript\ThemeStyleSheetFactory;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptGlyphs;
use Ineersa\Tui\Transcript\TranscriptMountedWidget;
use Ineersa\Tui\Widget\BackgroundWorkWidget;
use Ineersa\Tui\Widget\LiveTextWidget;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\EditorWidget;
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Production screen bridge between the TUI layout/widget system and Symfony TUI.
 *
 * ChatScreen owns:
 *  - Status entries + working message/visibility state (sole owner/writer; syncs
 *    StatusPanelWidget and the Symfony LoaderWidget directly)
 *  - Directly mounted widgets for the chrome regions: project widgets built on
 *    Symfony's AbstractWidget/ContainerWidget (header, loaded resources,
 *    transcript, pending, status panel, compact header, background-work rows,
 *    footer) plus Symfony's own LoaderWidget (working loader) and EditorWidget
 *    (prompt editor).
 *  - A PromptEditor facade (DI service) wrapping a real Symfony EditorWidget
 *  - LiveTextWidget ONLY for the blank top margin and the three responsive
 *    separator rows: Symfony TextWidget drops whitespace-only text and no
 *    native scrollback/separator primitive is exact for those (bounded KEEP).
 *  - A first-class mounted Symfony transcript subtree ({@see TranscriptMountedWidget})
 *
 * ChatScreen receives a PromptEditor (DI service wrapping EditorWidget)
 * and provides a clean listener-friendly API so listeners never
 * touch concrete Symfony widget refs directly.
 *
 * ## Resize responsiveness
 *
 * The chrome widgets render through the Symfony widget tree with the
 * live RenderContext, so terminal resize reflows them automatically.
 * Working status is a single mounted native {@see LoaderWidget} (circle spinner)
 * driven through start/stop + finished-indicator states. The transcript is a
 * mounted Symfony container whose children re-render through the live widget
 * tree (including MarkdownWidget sub-element styles from the active stylesheet).
 */
final class ChatScreen
{
    /** Number of blank lines rendered before the header logo. */
    private const int TOP_MARGIN_LINES = 4;

    private const string HATFIELD_LOGO = <<<'ASCII'
██╗ ██╗      ██╗  ██╗ █████╗ ████████╗███████╗██╗███████╗██╗     ██████╗     ██╗██╗██╗
╚██╗╚██╗     ██║  ██║██╔══██╗╚══██╔══╝██╔════╝██║██╔════╝██║     ██╔══██╗    ██║██║██║
 ╚██╗╚██╗    ███████║███████║   ██║   █████╗  ██║█████╗  ██║     ██║  ██║    ██║██║██║
 ██╔╝██╔╝    ██╔══██║██╔══██║   ██║   ██╔══╝  ██║██╔══╝  ██║     ██║  ██║    ╚═╝╚═╝╚═╝
██╔╝██╔╝     ██║  ██║██║  ██║   ██║   ██║     ██║███████╗███████╗██████╔╝    ██╗██╗██╗
╚═╝ ╚═╝      ╚═╝  ╚═╝╚═╝  ╚═╝   ╚═╝   ╚═╝     ╚═╝╚══════╝╚══════╝╚═════╝     ╚═╝╚═╝╚═╝
ASCII;

    /* ── Chrome widgets (directly mounted in the Symfony widget tree) ── */
    private readonly LiveTextWidget $topMarginWidget;
    private readonly TextWidget $headerWidget;
    private readonly LiveTextWidget $headerSepWidget;
    private readonly LoadedResourcesWidget $loadedResourcesWidget;
    private readonly TranscriptMountedWidget $transcriptWidget;
    private readonly TextWidget $pendingWidget;
    /** @var list<string> Queued messages the pending widget shows, kept to skip unchanged syncs. */
    private array $pendingMessages = [];
    private readonly LoaderWidget $workingWidget;
    private readonly StatusPanelWidget $statusPanelWidget;
    private readonly CompactHeaderWidget $compactHeaderWidget;
    private readonly LiveTextWidget $editorSepWidget;
    private readonly FooterBarWidget $footerWidget;
    private readonly LiveTextWidget $footerSepWidget;
    private readonly FooterDataProvider $footerDataProvider;
    private readonly BackgroundWorkWidget $backgroundRowsWidget;

    /* ── Status/working state (sole owner/writer; synced to native widgets) ── */
    /** @var array<string, string> */
    private array $statusEntries = [];
    /** @var array<string, true> Keys posted via {@see setTransientStatus()} until the next nonempty submit. */
    private array $transientStatusKeys = [];
    private string $workingMessage = '';
    private bool $workingVisible = true;

    /* ── Overlay management ── */
    private ?Tui $tui = null;

    /* ── Mount flag ── */
    private bool $mounted = false;

    /** @var array<int, AbstractWidget> */
    private array $inputOverlays = [];

    public function __construct(
        private readonly TuiTheme $theme,
        private string $sessionId,
        private readonly PromptEditor $promptEditor,
        TuiTranscriptConfig $displayConfig = new TuiTranscriptConfig(),
        TranscriptDisplayState $displayState = new TranscriptDisplayState(),
        private readonly bool $temporary = false,
    ) {
        // ── Instantiate directly mounted native chrome widgets ──
        // Native TextWidget wraps the logo to the live columns, so narrow terminals reflow it.
        $this->headerWidget = new TextWidget(implode("\n", array_map(
            static fn (string $line): string => $theme->color(ThemeColorEnum::Header, '  '.rtrim($line)),
            explode("\n", self::HATFIELD_LOGO),
        )));
        $this->transcriptWidget = new TranscriptMountedWidget(
            theme: $theme,
            displayConfig: $displayConfig,
            displayState: $displayState,
        );
        $this->pendingWidget = new TextWidget('');
        $this->statusPanelWidget = new StatusPanelWidget($theme);
        $this->footerDataProvider = new FooterDataProvider();
        $this->footerDataProvider->setProvider('_default', $this->createDefaultFooterProvider());
        $this->footerWidget = new FooterBarWidget($theme, $this->footerDataProvider);
        $this->loadedResourcesWidget = new LoadedResourcesWidget($theme);
        $this->compactHeaderWidget = new CompactHeaderWidget($theme);
        $this->backgroundRowsWidget = new BackgroundWorkWidget($theme, $this->promptEditor->getWidget(), $this->footerWidget);

        // ── Top margin ──
        // Produces TOP_MARGIN_LINES blank lines.  Unlike TextWidget,
        // LiveTextWidget preserves empty lines so the margin renders.
        $this->topMarginWidget = new LiveTextWidget(
            static fn (RenderContext $ctx) => str_repeat("\n", self::TOP_MARGIN_LINES - 1),
        );

        // ═══════════════════════════════════════════════════
        //  Responsive separators (bounded LiveTextWidget KEEP)
        //
        //  Only the blank top margin and the three separator rows still use
        //  LiveTextWidget: Symfony TextWidget drops whitespace-only text and
        //  there is no native scrollback/separator primitive that is exact.
        // ═══════════════════════════════════════════════════

        $this->headerSepWidget = $this->separatorWidget();

        // Transcript is mounted as a first-class Symfony widget subtree
        // (constructed above). Markdown children receive live WidgetContext.

        // ── Working status ──
        // One native LoaderWidget for active/idle/hidden: start() while working,
        // stop()+finished indicator for idle/hidden so the two-line footprint stays stable.
        $this->workingWidget = (new LoaderWidget(''))->setSpinner('circle');
        $this->syncWorkingSlot();

        $this->editorSepWidget = $this->separatorWidget();

        // ── Interactive editor (via PromptEditor facade over Symfony EditorWidget) ──
        $this->promptEditor->setMinVisibleLines(1)->setMaxVisibleLines(10);

        $this->footerSepWidget = $this->separatorWidget();
    }

    /* ────────── Mounting ────────── */
    /** @param list<array{kind: string, label: string, status: string, needs_input?: bool, suffix?: string}> $rows */
    public function setBackgroundRows(array $rows): void
    {
        // Native tick revision tracking schedules only a diff frame.
        $this->backgroundRowsWidget->setRows($rows);
    }

    /**
     * Add all widgets to the Tui and perform initial render.
     *
     * Must be called exactly once before listeners interact with the screen.
     */
    public function mount(Tui $tui): void
    {
        if ($this->mounted) {
            return;
        }
        $this->mounted = true;
        $this->tui = $tui;

        // Install themed widget stylesheets before mounting transcript children so
        // attached widgets resolve Hatfield theme tokens.
        $tui->addStyleSheet((new ThemeStyleSheetFactory())->createMarkdown($this->theme->getPalette()));
        $tui->addStyleSheet((new ThemeStyleSheetFactory())->createHotkeyTable($this->theme->getPalette()));
        $tui->addStyleSheet((new ThemeStyleSheetFactory())->createSubagentProgressCard($this->theme->getPalette()));
        $tui->addStyleSheet((new ThemeStyleSheetFactory())->createQuestionChoiceList($this->theme->getPalette()));

        // Theme the native working loader with the existing Working palette token.
        $workingColor = $this->theme->getPalette()->get(ThemeColorEnum::Working);
        if (null !== $workingColor) {
            $workingStyle = new Style(color: $workingColor);
            $tui->addStyleSheet(new StyleSheet([
                LoaderWidget::class.'::spinner' => $workingStyle,
                LoaderWidget::class.'::message' => $workingStyle,
            ]));
        }
        // Indent spinner+message two columns to match the historical "  ◐ msg" layout.
        $this->workingWidget->setStyle(new Style(padding: Padding::from([0, 0, 0, 2])));

        // Add widgets in display order (top → bottom).
        $tui->add($this->topMarginWidget);
        $tui->add($this->headerWidget);
        $tui->add($this->headerSepWidget);
        $tui->add($this->loadedResourcesWidget);
        $tui->add($this->transcriptWidget);
        $tui->add($this->pendingWidget);
        $tui->add($this->workingWidget);
        $tui->add($this->statusPanelWidget);
        $tui->add($this->compactHeaderWidget);
        $tui->add($this->editorSepWidget);
        $tui->add($this->promptEditor->getWidget());
        $tui->add($this->backgroundRowsWidget);

        // App shortcuts live on the mounted editor so InputEvent listeners
        // match through the context-shared KeyParser (legacy + Kitty).
        $this->promptEditor->setKeybindings(new Keybindings([
            // Preserve EditorWidget default Shift+Enter and add portable Ctrl+J.
            'new_line' => ['ctrl+j', 'shift+enter'],
            'toggle_preview_expansion' => ['ctrl+o'],
            'toggle_compact_transcript' => ['ctrl+g'],
            'toggle_loaded_resources' => ['ctrl+r'],
            'toggle_subagent_live' => [Key::ctrl('\\')],
            'cycle_favorite_model' => ['ctrl+p'],
            'cycle_reasoning' => ['shift+tab'],
            'trigger_completion' => ['tab'],
            'paste_image' => ['ctrl+v'],
        ]));

        // The PromptEditor wraps an EditorWidget that is a DI singleton
        // reused across TUI iterations during session switches.  After
        // the old TUI stopped, the widget's render cache still holds
        // lines computed for the old TUI's dimensions and stylesheet.
        // Invalidate it here so the first render in the new TUI
        // re-computes the frame/border and editor content correctly.
        $this->promptEditor->getWidget()->invalidate();

        $tui->add($this->footerSepWidget);
        $tui->add($this->footerWidget);
    }

    /* ────────── Public API (listener-friendly) ────────── */

    /**
     * Expose the active theme for listeners/controllers that need theme-aware
     * rendering (e.g. picker controllers colouring labels or headers).
     */
    public function theme(): TuiTheme
    {
        return $this->theme;
    }

    public function editorWidget(): EditorWidget
    {
        return $this->promptEditor->getWidget();
    }

    public function promptEditor(): PromptEditor
    {
        return $this->promptEditor;
    }

    public function clearEditor(): void
    {
        $this->promptEditor->clear();
    }

    public function editorText(): string
    {
        return $this->promptEditor->getText();
    }

    /**
     * Extract the current editor text and clear the editor.
     *
     * Convenience method that delegates to {@see PromptEditor::extract()}.
     * Use this in SubmitListener instead of getValue() + clearEditor().
     */
    public function extract(): string
    {
        return $this->promptEditor->extract();
    }

    public function setLoadedResourcesSummary(?LoadedResourcesSummaryDTO $summary): void
    {
        $before = $this->committedResourceRows();
        $this->loadedResourcesWidget->setSummary($summary);
        if (null !== $before && $before !== $this->committedResourceRows()) {
            $this->requestRender(force: true);
        }
    }

    public function setExtensionWarning(string $name, ?string $message): void
    {
        $before = $this->committedResourceRows();
        $this->loadedResourcesWidget->setExtensionWarning($name, $message);
        if (null !== $before && $before !== $this->committedResourceRows()) {
            $this->requestRender(force: true);
        }
    }

    public function hasLoadedResourcesBlock(): bool
    {
        return $this->loadedResourcesWidget->hasContent();
    }

    public function toggleLoadedResourcesExpanded(): void
    {
        $this->loadedResourcesWidget->toggleExpanded();
    }

    /**
     * Full transcript replacement (bootstrap, resume, history position, preview invalidation).
     *
     * @param list<TranscriptBlock> $blocks
     */
    public function setTranscriptBlocks(array $blocks): void
    {
        if ($this->transcriptWidget->setBlocks($blocks)) {
            $this->requestRender(force: true);
        }
    }

    /**
     * Ordinary live projector delta: tail append/update/remove.
     * Presentation model applies a dependency-bounded visual patch (no full-history
     * walk on pure tail stream); explicit full reproject remains for structural cases.
     */
    public function applyTranscriptChangeSet(TranscriptChangeSet $changes): void
    {
        if ($this->transcriptWidget->applyChangeSet($changes)) {
            $this->requestRender(force: true);
        }
    }

    /**
     * Sync the pending-queue widget (layout slot 4, above the editor) with the
     * current queued steer/follow-up messages from TuiSessionState.
     *
     * Called every render tick by TickPollListener. Entries render as muted
     * "⏳ <text>" lines until the canonical user message is applied to the run,
     * at which point the entry is popped and the ❯ user message is appended to
     * the transcript.
     *
     * @param array<string, string> $queuedMessages idempotency_key => text
     */
    public function syncQueuedUserMessages(array $queuedMessages): void
    {
        $next = array_values($queuedMessages);
        if ($next === $this->pendingMessages) {
            return;
        }

        $this->pendingMessages = $next;
        $this->pendingWidget->setText(implode("\n", array_map(
            fn (string $message): string => $this->theme->muted(TranscriptGlyphs::GLYPH_PROGRESS.' '.$message),
            $next,
        )));
    }

    public function setWorkingMessage(?string $message): void
    {
        $normalized = $message ?? '';
        if ($normalized === $this->workingMessage) {
            return;
        }

        $this->workingMessage = $normalized;
        $this->syncWorkingSlot();
    }

    public function setWorkingVisible(bool $visible): void
    {
        if ($visible === $this->workingVisible) {
            return;
        }

        $this->workingVisible = $visible;
        $this->syncWorkingSlot();
    }

    public function setStatus(string $key, ?string $text): void
    {
        // A persistent write takes ownership even when the displayed text is unchanged.
        unset($this->transientStatusKeys[$key]);
        $current = $this->statusEntries[$key] ?? null;
        if ($text === $current) {
            return;
        }

        // Panel-only: keyed statuses never fan out into the footer bar.
        // Footer content comes from explicit FooterSegmentProvider APIs.
        // Push the full entry map so StatusPanelWidget repaints.
        if (null === $text) {
            unset($this->statusEntries[$key]);
        } else {
            $this->statusEntries[$key] = $text;
        }
        $this->statusPanelWidget->setEntries($this->statusEntries);
    }

    public function status(string $key): ?string
    {
        return $this->statusEntries[$key] ?? null;
    }

    /**
     * Post a one-shot status-panel notice that clears on the next nonempty submit.
     *
     * Does not change {@see setStatus()} lifetime: persistent rows stay until
     * overwritten or cleared.
     */
    public function setTransientStatus(string $key, string $text): void
    {
        $this->setStatus($key, $text);
        $this->transientStatusKeys[$key] = true;
    }

    /**
     * Clear every status-panel row posted through {@see setTransientStatus()}.
     *
     * Persistent {@see setStatus()} rows are left alone.
     */
    public function clearTransientStatuses(): void
    {
        if ([] === $this->transientStatusKeys) {
            return;
        }

        foreach (array_keys($this->transientStatusKeys) as $key) {
            unset($this->statusEntries[$key]);
        }
        $this->transientStatusKeys = [];
        $this->statusPanelWidget->setEntries($this->statusEntries);
    }

    /**
     * Remove the Shift+Tab reasoning level line from the status panel.
     *
     * Does not change {@see TuiSessionState::footerReasoning}, editor border
     * colour, or footer diamond/model styling — only the panel-only notice.
     */
    public function clearTransientReasoningNotice(): void
    {
        $this->setStatus('reasoning', null);
    }

    /**
     * Apply the editor border colour matching the current reasoning level.
     *
     * Maps reasoning levels (off, minimal, low, medium, high, xhigh, max) to the
     * corresponding theme thinking-colour tokens and updates the Symfony TUI
     * stylesheet so the EditorWidget frame is rendered in that colour.
     *
     * Uses {@see ThemeColorEnum::forReasoning()}, the same mapping the
     * footer diamond/model colours use, so both stay consistent.
     */
    public function applyEditorBorderColor(string $reasoning): void
    {
        if (null === $this->tui) {
            return;
        }

        // A missing thinking token yields null, which resets the frame to the
        // default terminal foreground instead of keeping the previous level's colour.
        $this->tui->addStyleSheet(new StyleSheet([
            EditorWidget::class.'::frame' => new Style(color: $this->theme->getPalette()->get(ThemeColorEnum::forReasoning($reasoning))),
        ]));

        // Invalidate the editor widget so its cached render (which
        // used the old stylesheet) is discarded and the frame is
        // repainted with the new colour.
        $this->promptEditor->getWidget()->invalidate();
        $this->tui->requestRender();
    }

    /**
     * Register an additional footer segment provider.
     *
     * Providers are invoked on every footer render. Use this to add
     * live data segments such as model, token usage, or elapsed time.
     */
    public function addFooterProvider(FooterSegmentProvider $provider): void
    {
        $this->footerDataProvider->addProvider($provider);
        $this->footerWidget->invalidate();
    }

    /**
     * Invalidate only the footer widget (elapsed time and footer segments).
     */
    public function refreshFooter(): void
    {
        $this->footerWidget->invalidate();
    }

    /**
     * Invalidate all mutable widgets so they re-render on the next tick.
     *
     * Status entries, pending messages, and snapshots change via ChatScreen
     * mutators and already invalidate their targeted widgets. This method
     * is a safety net for external state changes.
     */
    public function refresh(): void
    {
        // Transcript is a mounted Symfony subtree; children invalidate themselves.
        $this->pendingWidget->invalidate();
        $this->workingWidget->invalidate();
        $this->compactHeaderWidget->invalidate();
        $this->footerWidget->invalidate();
        // Invalidate the editor widget so broad screen refreshes (startup,
        // model change) also re-render the editor frame with current styles.
        $this->promptEditor->getWidget()->invalidate();
    }

    /* ────────── Overlay management ────────── */

    /**
     * Insert an interactive overlay widget above the editor.
     *
     * The Symfony TUI root container renders children in append order.
     * This method removes the editor and all widgets below it, adds the
     * overlay, then re-adds everything in original order so the overlay
     * renders directly above the editor area:
     *
     *   … → status → overlay → compactHeader → editorSep → editor →
     *   backgroundRows → footerSep → footer
     *
     * @throws \LogicException when the screen has not been mounted yet
     */
    public function insertOverlayBeforeEditor(AbstractWidget $widget): void
    {
        if (null === $this->tui) {
            throw new \LogicException('insertOverlayBeforeEditor() requires ChatScreen to be mounted first. Call mount() before inserting overlays.');
        }

        // Remove compact header + editor area and everything below it (reverse mount order)
        // so the question overlay sits above prompts/skills/agents/MCP.
        $this->tui->remove($this->footerWidget);
        $this->tui->remove($this->footerSepWidget);
        $this->tui->remove($this->backgroundRowsWidget);
        $this->tui->remove($this->promptEditor->getWidget());
        $this->tui->remove($this->editorSepWidget);
        $this->tui->remove($this->compactHeaderWidget);

        // Add the overlay (appended after status / above the compact header).
        $widget->transient();
        $this->tui->add($widget);
        $this->inputOverlays[spl_object_id($widget)] = $widget;
        $this->backgroundRowsWidget->reserveModalOverlay($widget);

        // Restore compact header + editor area widgets in original mount order.
        $this->tui->add($this->compactHeaderWidget);
        $this->tui->add($this->editorSepWidget);
        $this->tui->add($this->promptEditor->getWidget());
        $this->tui->add($this->backgroundRowsWidget);
        $this->tui->add($this->footerSepWidget);
        $this->tui->add($this->footerWidget);
    }

    /**
     * Insert an interactive overlay widget below the editor.
     *
     * Removes the footer, adds the overlay, then
     * restores everything in original order so the overlay renders
     * directly below the editor:
     *
     *   … → editor → overlay → backgroundRows → footerSep → footer
     *
     * Used by completion menus, which leave focus on the editor, and by
     * picker overlays (including extension pickers), which take focus
     * themselves. Question overlays use {@see insertOverlayBeforeEditor()}
     * and render above the editor.
     *
     * @throws \LogicException when the screen has not been mounted yet
     */
    public function insertOverlayAfterEditor(AbstractWidget $widget): void
    {
        if (null === $this->tui) {
            throw new \LogicException('insertOverlayAfterEditor() requires ChatScreen to be mounted first. Call mount() before inserting overlays.');
        }

        // Remove everything below the editor (reverse mount order).
        $this->tui->remove($this->footerWidget);
        $this->tui->remove($this->footerSepWidget);
        $this->tui->remove($this->backgroundRowsWidget);

        // Add the overlay (appended after the editor).
        $widget->transient();
        $this->tui->add($widget);
        $this->inputOverlays[spl_object_id($widget)] = $widget;

        // Reserve overlay height before restoring the below-editor tail.
        $this->backgroundRowsWidget->reserveOverlay($widget);
        $this->tui->add($this->backgroundRowsWidget);
        $this->tui->add($this->footerSepWidget);
        $this->tui->add($this->footerWidget);
    }

    /**
     * Remove an overlay widget from the TUI root.
     *
     * Companion to {@see insertOverlayBeforeEditor()} and
     * {@see insertOverlayAfterEditor()}. Safe to call before
     * mount — it is a no-op when the screen has not been mounted yet.
     */
    public function removeOverlay(AbstractWidget $widget): void
    {
        $this->tui?->remove($widget);
        $this->backgroundRowsWidget->releaseOverlay($widget);
        unset($this->inputOverlays[spl_object_id($widget)]);
    }

    /** Remove transient rows before the terminal is restored on stop. */
    public function removeAllOverlays(): bool
    {
        $removed = [] !== $this->inputOverlays;
        foreach ($this->inputOverlays as $widget) {
            $this->removeOverlay($widget);
        }

        return $removed;
    }

    public function hasInputOverlay(): bool
    {
        return [] !== $this->inputOverlays;
    }

    /**
     * Set keyboard focus on a TUI widget.
     */
    public function setFocus(AbstractWidget $widget): void
    {
        $this->tui?->setFocus($widget);
    }

    /**
     * Request a render on the next tick.
     *
     * @param bool $force When true, bypasses the dirty-tracking render cache
     */
    public function requestRender(bool $force = false): void
    {
        $this->tui?->requestRender($force);
    }

    /* ────────── Slot access ────────── */

    /**
     * Current working message ('' when idle).
     */
    public function workingMessage(): string
    {
        return $this->workingMessage;
    }

    /**
     * The screen-owned compact-header widget (above the editor).
     *
     * Narrow internal getter for {@see CompactHeaderRegistrar} so the
     * registrar drives the directly mounted widget instead of a registry
     * slot. ChatScreen already exposes other widget owners/theme.
     */
    public function compactHeaderWidget(): CompactHeaderWidget
    {
        return $this->compactHeaderWidget;
    }

    /**
     * Current session ID shown in the footer.
     */
    public function sessionId(): string
    {
        return $this->sessionId;
    }

    /** One full-width separator row (header, editor and footer each mount their own). */
    private function separatorWidget(): LiveTextWidget
    {
        return new LiveTextWidget(
            fn (RenderContext $context): string => $this->theme->color(ThemeColorEnum::Separator, str_repeat('─', $context->getColumns())),
        );
    }

    /** @return list<string>|null */
    private function committedResourceRows(): ?array
    {
        $context = $this->loadedResourcesWidget->getContext();
        if (!$this->transcriptWidget->hasCommittedNodes() || null === $context) {
            return null;
        }

        return $this->loadedResourcesWidget->render(new RenderContext($context->getTerminalColumns(), $context->getTerminalRows()));
    }

    /**
     * Drive the single working-slot LoaderWidget from screen state.
     *
     * Visible + non-empty message → circle spinner + message (started).
     * Visible + empty message → finished indicator "●" + "idle".
     * Hidden → finished indicator space + empty message (native two-line reserve).
     *
     * stop() marks finished even when already stopped, so idle/hidden always go
     * through the same finished-state path.
     */
    private function syncWorkingSlot(): void
    {
        $visible = $this->workingVisible;
        $message = $this->workingMessage;

        if (!$visible) {
            $this->workingWidget->setFinishedIndicator(' ');
            $this->workingWidget->setMessage('');
            $this->workingWidget->stop();

            return;
        }

        if ('' === $message) {
            $this->workingWidget->setFinishedIndicator('●');
            $this->workingWidget->setMessage('idle');
            $this->workingWidget->stop();

            return;
        }

        $this->workingWidget->setMessage($message);
        if (!$this->workingWidget->isRunning()) {
            $this->workingWidget->start();
        }
    }

    /* ────────── Helpers ────────── */

    private function createDefaultFooterProvider(): FooterSegmentProvider
    {
        $sessionId = $this->sessionId;
        $temporary = $this->temporary;

        // A temporary session shows no ID: it can never be resumed by it.
        return new readonly class($sessionId, $temporary) implements FooterSegmentProvider {
            public function __construct(
                private string $sessionId,
                private bool $temporary,
            ) {
            }

            /** @return list<FooterSegment> */
            public function getSegments(): array
            {
                if ('' === $this->sessionId) {
                    return [];
                }

                if ($this->temporary) {
                    return [
                        new FooterSegment(
                            text: 'temporary',
                            priority: 110,
                        ),
                    ];
                }

                return [
                    new FooterSegment(
                        text: 'session '.$this->sessionId,
                        priority: 110,
                    ),
                ];
            }
        };
    }
}
