<?php

declare(strict_types=1);

namespace Ineersa\Tui\Listener;

use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkDTO;
use Ineersa\CodingAgent\Runtime\Projection\ActivityTimeFormatter;
use Ineersa\Tui\Command\CommandResult;
use Ineersa\Tui\Command\NoOp;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\SlashCommandHandler;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Footer\ContextUsageFormatter;
use Ineersa\Tui\Picker\PickerListLabelFormatter;
use Ineersa\Tui\Picker\PickerOverlay;
use Ineersa\Tui\Runtime\TuiRuntimeContext;
use Ineersa\Tui\Utility\ThrowableMessage;
use Ineersa\Tui\Widget\LiveTextWidget;
use Ineersa\Tui\Widget\SelectListKeybindings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\FocusEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Event\SelectionChangeEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

final class BackgroundProcessCommandHandler implements SlashCommandHandler
{
    private readonly PickerOverlay $overlay;
    private ?BackgroundWorkDTO $pending = null;
    private ?BackgroundWorkDTO $requested = null;
    private ?string $requestedRoot = null;
    private ?string $pendingNotice = null;
    private float $lastStatusPoll = 0.0;

    public function __construct(private readonly TuiRuntimeContext $context, private readonly LoggerInterface $logger)
    {
        $this->overlay = new PickerOverlay();
        $context->ticks->add(function (): ?bool {
            $this->pollOperationalStatus();

            return null;
        });
        $context->tui->addListener(function (FocusEvent $event): void {
            if ($this->overlay->isOpen() && $event->getPrevious() === $this->overlay->listWidget() && $event->getTarget() !== $this->overlay->listWidget()) {
                // A question, dialog or live-view switch owns the new focus.
                // Dismiss our snapshot without stealing focus or fetching again.
                $this->overlay->close();
            }
        });
    }

    public function handle(SlashCommand $command): CommandResult
    {
        if ($this->overlay->isOpen()) {
            return new NoOp();
        }
        $context = $this->context;
        $runId = $context->state->handle->runId ?? $context->state->sessionId;
        try {
            $opening = $context->client->backgroundWork($runId);
            $context->state->subagentLiveCatalog->synchronizeOperationalStatus($opening->children);
            $snapshot = array_values(array_filter($opening->work, static fn (BackgroundWorkDTO $work): bool => !$work->terminal && 'bash' === $work->kind));
        } catch (\Throwable $e) {
            $this->reportFailure($e, $runId);

            return new NoOp();
        }
        if ([] === $snapshot) {
            return new TranscriptMessage('No background Bash work running. Use Ctrl+\\ for agents.', 'system');
        }

        $items = [];
        $now = Clock::get()->now()->getTimestamp();
        $columns = $context->tui->getTerminal()->getColumns();
        foreach ($snapshot as $index => $process) {
            $age = null === $process->startedAt ? '' : ' · '.ActivityTimeFormatter::elapsed($process->startedAt->getTimestamp(), $now);
            $identity = null === $process->pid ? $process->id : 'PID '.$process->pid.' |';
            $items[] = [
                'value' => (string) $index,
                'label' => $identity.' ['.$process->status.']'.$age.' | '.$this->label($process),
            ];
        }
        $selected = 0;
        $this->pending = null;
        $header = new LiveTextWidget(function (RenderContext $render) use ($snapshot, $now, &$selected): string {
            if (null !== $this->pending) {
                return 'Cancel this background work?';
            }

            return $this->details($snapshot[$selected], $now, $render->getColumns());
        }, truncate: true);
        $items = PickerListLabelFormatter::formatItems($items, $columns);
        $list = new SelectListWidget(items: $items, maxVisible: SelectListKeybindings::MAX_VISIBLE);
        $list->onSelectionChange(function (SelectionChangeEvent $event) use ($header, &$selected): void {
            if (null === $this->pending) {
                $selected = (int) $event->getItem()['value'];
                $header->invalidate();
            }
        });
        // Confirmation cancellation restores this exact opening snapshot, never
        // a fresh query. Reopening /bg is the only way to refresh the list.
        $restore = function () use ($list, $items, $header, &$selected): void {
            $this->pending = null;
            $header->invalidate();
            $list->setItems($items)->setSelectedIndex($selected);
        };
        $close = function () use ($context, $list): void {
            // Move focus first: removing the focused widget emits FocusEvent,
            // which would otherwise reenter PickerOverlay::close().
            if ($context->tui->getFocus() === $list) {
                $context->tui->setFocus($context->screen->editorWidget());
            }
            $this->overlay->close();
        };
        $list->onCancel(function () use ($restore, $close): void {
            null !== $this->pending ? $restore() : $close();
        });
        $list->onSelect(function (SelectEvent $event) use ($context, $runId, $snapshot, $list, $header, &$selected, $restore, $close): void {
            if ($context->tui->getFocus() !== $list || $context->sessionServices->questionCoordinator->actionRequired() || $context->sessionServices->questionController->isOpen()) {
                return;
            }
            if (null === $this->pending) {
                $selected = (int) $event->getItem()['value'];
                if (!$snapshot[$selected]->stoppable) {
                    return;
                }
                $this->pending = $snapshot[$selected];
                $header->invalidate();
                $list->setItems([['value' => 'no', 'label' => 'No'], ['value' => 'yes', 'label' => 'Yes']]);

                return;
            }
            if ('yes' !== $event->getItem()['value']) {
                $restore();

                return;
            }
            $process = $this->pending;
            $close();
            if ($context->state->visibleQuestionOwnerRunId() !== $runId) {
                $context->screen->setStatus('error', 'The visible session changed; reopen /bg.');
                $context->screen->requestRender();

                return;
            }
            try {
                // Revalidate the immutable invocation against current root ownership.
                // The opening snapshot is presentation, not execution authority.
                $current = $context->client->backgroundWork($runId, $process->processId);
                $target = array_find($current->work, static fn (BackgroundWorkDTO $work): bool => $work->id === $process->id && $work->kind === $process->kind);
                if (null === $target) {
                    $this->reportUnavailable($runId);

                    return;
                }
                $this->requested = $target;
                $this->requestedRoot = $runId;
                if (!$target->terminal) {
                    if (null !== $target->processId) {
                        $context->client->stopBackgroundProcess($target->runIds[0], $target->processId);
                    }
                }
                $this->pendingNotice = 'Cancellation requested for '.$this->label($target);
                $context->screen->setStatus('background', $this->pendingNotice);
                $this->lastStatusPoll = 0.0;
                $this->pollOperationalStatus();
            } catch (\Throwable $e) {
                $this->requested = null;
                $context->screen->setStatus('background', null);
                $this->reportFailure($e, $runId);
            }
            $context->screen->requestRender();
        });
        $this->overlay->mount($context->tui, $context->screen, $list, $header);

        return new NoOp();
    }

    private function pollOperationalStatus(): void
    {
        $context = $this->context;
        if ($context->state->draft || !$context->state->sessionReady || hrtime(true) / 1_000_000_000 - $this->lastStatusPoll < 0.5) {
            return;
        }
        $runId = $context->state->handle->runId ?? $context->state->sessionId;
        if ('' === $runId) {
            return;
        }
        if (null !== $this->requested && $context->screen->status('background') !== $this->pendingNotice) {
            // A newer UI notice owns this row; never replace it with an older result.
            $this->requested = null;
        }
        if (null !== $this->requested && $this->requestedRoot !== $runId) {
            $context->screen->setStatus('background', null);
            $this->requested = null;

            return;
        }
        $this->lastStatusPoll = hrtime(true) / 1_000_000_000;
        try {
            $observedChildren = $context->state->subagentLiveCatalog->activeRunIds();
            $snapshot = $context->client->backgroundWork($runId, $this->requested?->processId, $observedChildren);
            $context->state->subagentLiveCatalog->synchronizeOperationalStatus($snapshot->children);
            $rows = [];
            foreach ($snapshot->work as $work) {
                if ($work->terminal || 'bash' !== $work->kind) {
                    continue;
                }
                $rows[] = [
                    'kind' => $work->kind, 'label' => $this->label($work), 'status' => $work->status,
                    ...null === $work->startedAt ? [] : ['suffix' => ActivityTimeFormatter::elapsed($work->startedAt->getTimestamp())],
                ];
            }
            // Operational children retain canonical batch launch order. The
            // picker catalog's attention/activity sort must not move these rows.
            foreach ($snapshot->children as $operationalChild) {
                $child = $context->state->subagentLiveCatalog->findByArtifactId($operationalChild->artifactId);
                if (null === $child || $child->isTerminal() || (!$child->backgrounded && !$child->needsAttention())) {
                    continue;
                }
                $usage = ContextUsageFormatter::format($child->model, $child->latestInputTokens, $child->contextWindow);
                $suffix = trim(($usage->text ?? '').' '.FooterStateInitializer::shortModelName($child->model));
                if (null !== $operationalChild->startedAt) {
                    $suffix = ActivityTimeFormatter::elapsed($operationalChild->startedAt->getTimestamp()).' · '.$suffix;
                }
                $rows[] = [
                    'kind' => 'agent',
                    'label' => ltrim(($child->agentId ?? '').' '.$child->agentName).' — '.$child->taskSummary,
                    'status' => $child->needsAttention() ? '⚠ needs input' : $child->statusLabel(),
                    'suffix' => $suffix,
                    'needs_input' => $child->needsAttention(),
                ];
            }
            // The existing snapshot already excludes expired schedules. One row
            // is enough even when many definitions share the same cadence.
            if ([] !== ($snapshot->schedules ?? [])) {
                $next = null;
                foreach ($snapshot->schedules as $schedule) {
                    if (null !== $schedule->nextRunAt && (null === $next || $schedule->nextRunAt < $next)) {
                        $next = $schedule->nextRunAt;
                    }
                }
                $rows[] = [
                    'kind' => 'schedule', 'status' => '',
                    'label' => '/schedule  '.\count($snapshot->schedules).' active · '.(null === $next ? 'no repeats left' : 'next '.ActivityTimeFormatter::local($next->getTimestamp())),
                ];
            }
            $context->screen->setBackgroundRows($rows);
            if (null === $this->requested) {
                return;
            }
            $requested = $this->requested;
            $actual = array_find($snapshot->work, static fn (BackgroundWorkDTO $work): bool => $work->kind === $requested->kind && $work->id === $requested->id);
            if (null === $actual) {
                $this->reportUnavailable($runId);

                return;
            }
            if ($actual->terminal) {
                $context->screen->setTransientStatus('background', $this->label($actual).': '.$actual->status.'.');
                $this->requested = null;
                $context->screen->requestRender();
            }
        } catch (\Throwable $e) {
            $hadRequest = null !== $this->requested;
            $this->requested = null;
            if ($hadRequest) {
                $context->screen->setStatus('background', null);
            }
            $this->reportFailure($e, $runId);
        }
    }

    private function reportFailure(\Throwable $e, string $runId): void
    {
        $this->logger->warning('background_process.command_failed', [
            'component' => 'tui.background_process',
            'event_type' => 'background_process.command_failed',
            'run_id' => $runId,
            'session_id' => $runId,
            'exception_class' => $e::class,
        ]);
        $this->context->screen->setTransientStatus('background-error', 'Background work action failed: '.ThrowableMessage::sanitize($e));
        $this->context->screen->requestRender();
    }

    private function reportUnavailable(string $runId): void
    {
        $this->requested = null;
        $this->logger->warning('background_work.unavailable', [
            'component' => 'tui.background_process', 'event_type' => 'background_work.unavailable',
            'run_id' => $runId, 'session_id' => $runId,
        ]);
        $this->context->screen->setTransientStatus('background', 'Background work is unavailable; termination is not confirmed.');
        $this->context->screen->requestRender();
    }

    private function details(BackgroundWorkDTO $work, int $now, int $columns): string
    {
        $title = ($columns < 35 ? 'Bash' : 'Background Bash').' · snapshot '.ActivityTimeFormatter::local($now);
        $controls = $work->stoppable ? 'Enter: cancel? · Esc: close' : 'Read-only · Esc: close';
        $owner = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($work->owner));
        $identity = null === $work->pid ? $owner : 'PID '.$work->pid.' | '.$owner;
        $start = null === $work->startedAt ? '' : 'Started '.ActivityTimeFormatter::local($work->startedAt->getTimestamp());
        $lines = [];
        foreach ([[$title, $controls], [$start, $identity]] as $parts) {
            $parts = array_filter($parts, static fn (string $part): bool => '' !== $part);
            $line = implode(' · ', $parts);
            $lines[] = AnsiUtils::visibleWidth($line) <= $columns ? $line : implode("\n", $parts);
        }
        // Bound the preview but retain the last argument, including after a resize.
        $command = $this->label($work);
        $width = AnsiUtils::visibleWidth($command);
        if ($width > $columns) {
            $tail = min($width - $columns, max(1, $columns - 1));
            $command = AnsiUtils::sliceByColumn($command, 0, $columns)."\n"
                .($width > $columns + $tail ? '…' : '')
                .AnsiUtils::sliceByColumn($command, $width - $tail, $tail, strict: true);
        }

        return implode("\n", $lines)."\n".$command;
    }

    private function label(BackgroundWorkDTO $work): string
    {
        return StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(str_replace(["\r", "\n"], ' ', $work->command)));
    }
}
