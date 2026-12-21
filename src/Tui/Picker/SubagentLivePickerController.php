<?php

declare(strict_types=1);

namespace Ineersa\Tui\Picker;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\ChildAgentEventsPathResolverInterface;
use Ineersa\CodingAgent\Runtime\Contract\ChildRunTranscriptSnapshotProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundChildStatusDTO;
use Ineersa\CodingAgent\Runtime\Projection\ActivityTimeFormatter;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\Tui\Export\SessionEventsExportService;
use Ineersa\Tui\Export\SessionExportOutcomeEnum;
use Ineersa\Tui\Footer\ContextUsageFormatter;
use Ineersa\Tui\Listener\FooterStateInitializer;
use Ineersa\Tui\Question\QuestionController;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveChildViewPoller;
use Ineersa\Tui\Runtime\SubagentLiveMainReturn;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

use function Symfony\Component\String\u;

/**
 * Picker for /agents-live subagent live view — select a child subagent run for interactive steering.
 */
final class SubagentLivePickerController
{
    private ?PickerOverlay $overlay = null;
    private ?TextWidget $headerWidget = null;

    /** @var list<array{value: string, label: string}> */
    private array $openItems = [];

    /** @var ?\Closure(RuntimeEvent): void */
    private readonly ?\Closure $onHumanInputRequested;

    public function __construct(
        private readonly Tui $tui,
        private readonly ChatScreen $screen,
        private readonly TuiSessionState $state,
        private readonly AgentSessionClient $client,
        private readonly SubagentLiveChildViewPoller $childPoller,
        private readonly ChildRunTranscriptSnapshotProviderInterface $childSnapshotProvider,
        private readonly ChildAgentEventsPathResolverInterface $childEventsPathResolver,
        private readonly SessionEventsExportService $exportService,
        private readonly QuestionCoordinator $questionCoordinator,
        private readonly QuestionController $questionController,
        ?\Closure $onHumanInputRequested = null,
    ) {
        $this->onHumanInputRequested = $onHumanInputRequested;
    }

    public function open(): void
    {
        if ($this->isOpen()) {
            return;
        }

        $rootRunId = $this->state->handle->runId ?? $this->state->sessionId;
        $snapshot = $this->client->backgroundWork($rootRunId, includeChildHistory: true);
        $this->state->subagentLiveCatalog->synchronizeOperationalStatus($snapshot->children);
        $children = $this->state->subagentLiveCatalog->all();
        if ([] === $children) {
            $screen = $this->screen;
            $screen->setWorkingMessage(null);
            $screen->setStatus('agents-live', null);
            $screen->requestRender();

            return;
        }

        $this->openWithChildren($children, array_column($snapshot->children, null, 'artifactId'));
    }

    public function isOpen(): bool
    {
        return $this->overlay?->isOpen() ?? false;
    }

    public function refreshPickerFeedbackIfOpen(): void
    {
        if (!$this->isOpen()) {
            return;
        }

        $state = $this->state;
        $feedback = $state->subagentLiveView->pickerFeedbackMessage;
        if (null === $feedback || '' === trim($feedback)) {
            return;
        }

        if ($feedback === $state->subagentLiveView->lastPickerFeedbackWorkingMessage) {
            return;
        }

        $this->applyPickerFeedbackToUi($feedback, requestRender: true);
    }

    public function closePicker(bool $requestRender = true): void
    {
        $this->state->subagentLiveView->pickerFeedbackMessage = null;
        $this->state->subagentLiveView->lastPickerFeedbackWorkingMessage = null;
        $this->overlay?->close($requestRender);
        $this->overlay = null;
        $this->headerWidget = null;
        $this->openItems = [];
    }

    /**
     * Plain labels only — {@see SelectListWidget} owns selected-row marker/style.
     *
     * @param list<SubagentLiveChildDTO>              $children
     * @param array<string, BackgroundChildStatusDTO> $statuses
     *
     * @return list<array{value: string, label: string}>
     */
    public static function buildItems(array $children, array $statuses = []): array
    {
        $items = [];
        foreach ($children as $child) {
            $task = PickerListLabelFormatter::sanitizeTitle($child->taskSummary);
            $task = u($task)->truncate(48, '...')->toString();
            $statusLabel = $child->needsAttention() ? '⚠ needs input' : $child->statusLabel();
            if ($child->backgrounded) {
                $statusLabel .= ', backgrounded';
            }
            $status = $statuses[$child->artifactId] ?? null;
            if (null !== $status?->startedAt) {
                $start = $status->startedAt->getTimestamp();
                $statusLabel .= ' · '.ActivityTimeFormatter::local($start);
                if (!$child->isTerminal() || null !== $status->finishedAt) {
                    $statusLabel .= ' · '.ActivityTimeFormatter::elapsed($start, $status->finishedAt?->getTimestamp());
                }
            }
            // Keep the selectable identity ahead of free text when a narrow row truncates.
            $label = \sprintf('%s [%s] — %s', ltrim(($child->agentId ?? '').' '.$child->agentName), $statusLabel, $task);
            $ctxFormatted = ContextUsageFormatter::format($child->model, $child->latestInputTokens, $child->contextWindow);
            $suffix = FooterStateInitializer::shortModelName($child->model);
            if (null !== $ctxFormatted) {
                $suffix = $ctxFormatted->text.' '.$suffix;
            }
            $label .= ' · '.$suffix;
            $items[] = [
                'value' => $child->artifactId,
                'label' => $label,
            ];
        }

        return $items;
    }

    /**
     * @param list<SubagentLiveChildDTO>              $children
     * @param array<string, BackgroundChildStatusDTO> $statuses
     */
    private function openWithChildren(array $children, array $statuses): void
    {
        if ($this->isOpen()) {
            return;
        }

        $this->closePicker(requestRender: false);

        $tui = $this->tui;
        $screen = $this->screen;
        $state = $this->state;

        $theme = $screen->theme();
        $header = new TextWidget(
            text: $this->buildPickerHeaderText($theme),
            // Full export paths must stay inspectable in the picker header (may wrap on narrow terminals).
            truncate: false,
        );
        $this->headerWidget = $header;

        $kb = SelectListKeybindings::standard();

        // Picker rows are an open-time snapshot. Catalog updates appear after reopening.
        $items = self::buildItems($children, $statuses);
        $items = PickerListLabelFormatter::formatItems($items, $tui->getTerminal()->getColumns());
        $this->openItems = $items;
        $listWidget = new SelectListWidget(
            items: $items,
            maxVisible: SelectListKeybindings::MAX_VISIBLE,
            keybindings: $kb,
        );

        $picker = $this;

        // Arrow navigation uses SelectListWidget native highlight only.
        // Do not bake Accent into labels or rebuild items on SelectionChangeEvent.

        $listWidget->onSelect(static function (SelectEvent $event) use ($picker, $screen, $state): void {
            $item = $event->getItem();
            $artifactId = (string) ($item['value'] ?? '');
            $child = $state->subagentLiveCatalog->findByArtifactId($artifactId);
            if (null === $child) {
                $picker->closePicker();

                return;
            }

            $picker->enterLiveView($child, $state, $screen);
            $picker->closePicker();
        });

        $listWidget->onCancel(static function (CancelEvent $event) use ($picker): void {
            $picker->closePicker();
        });

        $listWidget->onInput(static function (string $data) use ($picker, $listWidget, $screen, $state): bool {
            if ('e' === $data || 'E' === $data) {
                $picker->exportSelected($listWidget, $screen, $state);

                return true;
            }

            if ('d' !== $data && 'D' !== $data) {
                return false;
            }

            $picker->dismissSelected($listWidget, $screen, $state);

            return true;
        });

        $this->overlay = new PickerOverlay();
        $this->overlay->mount($tui, $screen, $listWidget, $header);
    }

    private function buildPickerHeaderText(DefaultTheme $theme): string
    {
        $base = 'Agents live — Enter live view, e export, d dismisses finished, Ctrl+\ main, Esc cancel';
        $feedback = $this->state->subagentLiveView->pickerFeedbackMessage;
        if (null === $feedback || '' === trim($feedback)) {
            return $theme->muted($base);
        }

        return $theme->muted($base.' | '.$feedback);
    }

    private function showPickerFeedback(string $message): void
    {
        $state = $this->state;
        $state->subagentLiveView->pickerFeedbackMessage = $message;
        $state->subagentLiveView->lastPickerFeedbackWorkingMessage = null;
        $this->applyPickerFeedbackToUi($message, requestRender: true);
    }

    private function applyPickerFeedbackToUi(string $message, bool $requestRender): void
    {
        $state = $this->state;
        $screen = $this->screen;
        if (!$this->isOpen()) {
            return;
        }

        $state->subagentLiveView->lastPickerFeedbackWorkingMessage = $message;
        $screen->setWorkingMessage($message);

        $header = $this->headerWidget;
        if (null !== $header) {
            $header->setText($this->buildPickerHeaderText($screen->theme()));
        }

        if ($requestRender) {
            $screen->requestRender();
        }
    }

    private function exportSelected(
        SelectListWidget $listWidget,
        ChatScreen $screen,
        TuiSessionState $state,
    ): void {
        $selected = $listWidget->getSelectedItem();
        if (null === $selected) {
            $this->showPickerFeedback('No child agent selected to export.');

            return;
        }

        $artifactId = (string) ($selected['value'] ?? '');
        $child = $state->subagentLiveCatalog->findByArtifactId($artifactId);
        if (null === $child) {
            $this->showPickerFeedback('Selected child agent is no longer in the catalog.');

            return;
        }

        $parentSessionId = $state->sessionId;
        if ('' === $parentSessionId) {
            $this->showPickerFeedback('No active parent session — cannot export child run.');

            return;
        }

        try {
            $eventsPath = $this->childEventsPathResolver->eventsPath($parentSessionId, $artifactId);
        } catch (\InvalidArgumentException $e) {
            $this->showPickerFeedback($e->getMessage());

            return;
        }

        $outputPath = getcwd().'/hatfield-child-'.$artifactId.'.html';
        $title = rtrim('Child '.$child->agentName.' '.($child->agentId ?? ''));

        $result = $this->exportService->exportEventsFile(
            $eventsPath,
            $outputPath,
            $child->agentRunId,
            $title,
            '',
            '',
        );
        $this->showPickerFeedback(
            SessionExportOutcomeEnum::Exported === $result->outcome
                ? \sprintf('Child agent exported to: %s', $result->path)
                : $result->message,
        );
    }

    private function dismissSelected(
        SelectListWidget $listWidget,
        ChatScreen $screen,
        TuiSessionState $state,
    ): void {
        $selected = $listWidget->getSelectedItem();
        if (null === $selected) {
            return;
        }

        $artifactId = (string) ($selected['value'] ?? '');
        $child = $state->subagentLiveCatalog->findByArtifactId($artifactId);
        if (null === $child) {
            return;
        }

        if ($child->isRunning()) {
            $this->showPickerFeedback(\sprintf(
                'Cannot remove active subagent %s; wait for completion or cancel it first.',
                $child->agentName,
            ));

            return;
        }

        $removed = $state->subagentLiveCatalog->dismissArtifactId($artifactId);
        if (null === $removed) {
            return;
        }

        if ($state->subagentLiveView->active
            && null !== $state->subagentLiveView->selected
            && $state->subagentLiveView->selected->artifactId === $artifactId) {
            SubagentLiveMainReturn::returnToMain($state, $screen, $this->questionCoordinator, $this->questionController, $this->childPoller, $this->client, requestRender: false);
        }

        // Remove only the dismissed snapshot row; do not import other catalog updates mid-open.
        $this->openItems = array_values(array_filter(
            $this->openItems,
            static fn (array $item): bool => $item['value'] !== $artifactId,
        ));
        if ([] === $this->openItems) {
            $this->closePicker();
            $screen->setWorkingMessage(null);
            $screen->setStatus('agents-live', null);
            $screen->requestRender();

            return;
        }

        $listWidget->setItems($this->openItems);
        $listWidget->setSelectedIndex(0);

        $this->showPickerFeedback(\sprintf('Removed %s from /agents-live.', $removed->agentName));
    }

    private function enterLiveView(SubagentLiveChildDTO $child, TuiSessionState $state, ChatScreen $screen): void
    {
        $client = $this->client;
        $previous = $state->subagentLiveView->selected;
        if (null !== $previous && $previous->agentRunId !== $child->agentRunId) {
            // Drop previous child's active/queued HITL before switching visible owner.
            $this->questionCoordinator->removeForRun($previous->agentRunId);
            $this->questionController->close();
            $client->endObservingChildRun($previous->agentRunId);
            $this->childPoller->resetProjection();
            $state->subagentLiveView->clearProjectedState();
        }

        $client->beginObservingChildRun($child->agentRunId);

        $state->subagentLiveView->enter($child);

        $snapshot = $this->childSnapshotProvider->snapshot($child->agentRunId);
        $this->childPoller->replaySnapshot(
            $state->subagentLiveView,
            $snapshot,
            onHumanInputRequested: $this->onHumanInputRequested,
        );
        if ([] === $state->subagentLiveView->childTranscript()) {
            $state->subagentLiveView->replaceChildTranscript($state->subagentLiveView->placeholderTranscriptFor($child), entryOnly: true);
        }

        $screen->setTranscriptBlocks($state->subagentLiveView->childTranscript());
        $screen->syncQueuedUserMessages($state->subagentLiveView->childQueuedUserMessages);
        // Idle/terminal children use ChatScreen's empty-message finished path (● idle).
        $screen->setWorkingMessage($child->isRunning() ? 'Child agent working...' : null);
        // Child reasoning colours the editor frame while live; main footerReasoning is left alone.
        $screen->applyEditorBorderColor($child->reasoning ?? '');
        $screen->requestRender(true);
    }
}
