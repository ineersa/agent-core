<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\ActivityTimeFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Widget\LiveTextWidget;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\ScheduledTickTrait;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\WidgetContext;

/** One bounded transcript node, whether live, done, or committed. */
final class TranscriptActivityGroupWidget extends ContainerWidget implements MutableTranscriptWidget
{
    use ScheduledTickTrait;

    private const int MAX_RUNNING_LINES = 3;
    private const array SPINNER = ['◐', '◓', '◑', '◒'];

    private ?TranscriptVisualNode $source = null;
    private ?LiveTextWidget $header = null;
    private string $label = '';
    private bool $running = false;
    private int $frame = 0;
    private ?int $durationMs = null;

    private ?int $bashStart = null;
    private ?float $earliestStart = null;
    private ?TranscriptBlock $singleTool = null;
    private bool $singleToolPreparing = false;
    private bool $singleToolCapped = false;

    public function __construct(
        private readonly TranscriptBlockWidgetFactory $factory,
        private readonly DefaultTheme $theme,
    ) {
        $this->setStyle(new Style(padding: new Padding(0, 0, 0, 2)));
    }

    public function canBind(TranscriptVisualNode $node): bool
    {
        return TranscriptVisualNode::KIND_GROUP === $node->kind;
    }

    public function apply(TranscriptVisualNode $node): void
    {
        if ($this->source?->sameSources($node)) {
            return;
        }
        $this->source = $node;
        $this->clear();
        $this->header = null;
        $this->running = [] !== $node->runningMembers;
        $this->durationMs = null;
        $this->bashStart = null;
        $this->earliestStart = null;
        $this->singleTool = null;
        $this->singleToolPreparing = false;
        $this->singleToolCapped = false;
        $tools = $kinds = $active = $capped = $preparing = [];
        $thinkingDuration = null;
        $thinking = false;
        foreach ($node->members as $member) {
            $block = $member->primary;
            if (null === $block) {
                continue;
            }
            $id = $block->meta['tool_call_id'] ?? null;
            $key = \is_string($id) && '' !== $id ? 'call:'.$id : 'node:'.$member->key;
            if (TranscriptBlockKindEnum::AssistantThinking === $block->kind) {
                $duration = $block->meta['duration_ms'] ?? null;
                if (\is_int($duration)) {
                    $thinkingDuration = ($thinkingDuration ?? 0) + max(0, $duration);
                }
                $thinking = $thinking || $block->streaming;
                continue;
            }
            if ($this->factory->isCappedOutputNotice($block)) {
                // Folded notice of a call in this group: counted in the summary, never printed.
                $capped[$key] = true;
                continue;
            }
            // An early standalone result can also appear as the paired result
            // of a later call. Render one execution, using the call's arguments.
            if (!isset($tools[$key]) || TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $tools[$key] = [$block, $member->secondary ?? $block, isset($node->runningMembers[$member->key])];
            }
        }
        $earliest = $latest = null;
        $hasCompleteTiming = true;
        $cappedKinds = [];
        foreach ($tools as $key => [$block, $timing, $running]) {
            $name = (string) ($block->meta['tool_name'] ?? 'tool');
            $kinds[$name] = ($kinds[$name] ?? 0) + 1;
            if (isset($capped[$key])) {
                $cappedKinds[$name] = ($cappedKinds[$name] ?? 0) + 1;
            }
            // Arguments still stream and execution has not started: no parsed arguments
            // and no result exist yet, so only the tool name is known.
            if (TranscriptBlockKindEnum::ToolCall === $block->kind && $block->streaming && $timing === $block) {
                $preparing[$key] = true;
            }
            if ($running) {
                $active[] = [$block, isset($preparing[$key])];
            }
            $startedAt = $timing->meta['started_at'] ?? null;
            $duration = $timing->meta['duration_ms'] ?? null;
            if (!\is_string($startedAt) || (!$running && !\is_int($duration))) {
                $hasCompleteTiming = false;
                continue;
            }
            $start = (float) new \DateTimeImmutable($startedAt)->format('U.u');
            $earliest = min($earliest ?? $start, $start);
            if (\is_int($duration) && !$running) {
                $end = $start + max(0, $duration) / 1000;
                $latest = max($latest ?? $end, $end);
            }
        }
        if ([] === $tools) {
            $this->durationMs = $thinkingDuration;
        } elseif ($hasCompleteTiming && null !== $earliest) {
            if ($this->running) {
                $this->earliestStart = $earliest;
            } elseif (null !== $latest) {
                $this->durationMs = max(0, (int) round(($latest - $earliest) * 1000));
            }
        }
        if (1 === \count($tools)) {
            $key = array_key_first($tools);
            $this->singleTool = $tools[$key][0];
            if (isset($kinds['bash']) && null !== $earliest) {
                $this->bashStart = (int) $earliest;
            }
            $this->singleToolPreparing = isset($preparing[$key]);
            $this->singleToolCapped = isset($capped[$key]);
        }
        $this->label = [] === $tools ? 'Thinking' : \count($tools).' tool calls';
        $this->header = new LiveTextWidget($this->headerText(...), truncate: true);
        $this->add($this->header);
        if ($this->running) {
            $this->startScheduledTick(0.25);
        } else {
            $this->clearScheduledTick();
        }
        if ([] === $tools) {
            // A thinking-only group keeps its single row; its thought text is never previewed.
            return;
        }
        if (\count($tools) > 1) {
            // A single call is its own header line and gets no repeat under it.
            foreach (\array_slice($active, 0, self::MAX_RUNNING_LINES) as [$block, $isPreparing]) {
                $this->addDetail($this->factory->toolRenderer()->compactToolLine($block, $this->theme, '⎿ ', $isPreparing ? ' (preparing…)' : ''));
            }
            if (\count($active) > self::MAX_RUNNING_LINES) {
                $this->addDetail('+'.(\count($active) - self::MAX_RUNNING_LINES).' more');
            }
        }
        if ($thinking) {
            $this->addDetail('⎿ Thinking…');
        }
        if (\count($tools) > 1) {
            // The summary is one truncated line, and the marker is the only sign that output
            // was capped: capped kinds lead so that it cannot fall off the right edge.
            $kinds = array_intersect_key($kinds, $cappedKinds) + array_diff_key($kinds, $cappedKinds);
            $summary = [];
            foreach ($kinds as $name => $count) {
                $summary[] = $name.' ×'.$count.(isset($cappedKinds[$name]) ? ' ('.$cappedKinds[$name].' capped)' : '');
            }
            $this->addDetail('⎿ '.implode(', ', $summary));
        }
    }

    protected function resolveScheduledTickContext(): ?WidgetContext
    {
        return $this->getContext();
    }

    protected function onAttach(WidgetContext $context): void
    {
        parent::onAttach($context);
        $this->resumeScheduledTick();
    }

    protected function onDetach(): void
    {
        $this->stopScheduledTick();
        parent::onDetach();
    }

    protected function onScheduledTick(): void
    {
        $this->frame = ($this->frame + 1) % \count(self::SPINNER);
        $this->header?->invalidate();
    }

    private function addDetail(string $line): void
    {
        $widget = new TextWidget($line, truncate: true);
        $widget->setStyle(new Style(padding: new Padding(0, 0, 0, 2)));
        $this->add($widget);
    }

    private function headerText(RenderContext $context): string
    {
        $duration = $this->durationMs;
        if (null !== $this->earliestStart) {
            $now = (float) Clock::get()->now()->format('U.u');
            $duration = max(0, (int) round(($now - $this->earliestStart) * 1000));
        }
        $indicator = $this->running ? self::SPINNER[$this->frame] : '●';
        // A single call is its own line. Its markers sit before the argument preview, where
        // a truncated long line cannot cut them off.
        $suffix = match (true) {
            $this->singleToolPreparing => ' (preparing…)',
            $this->singleToolCapped => ' (capped)',
            default => '',
        };
        if (null !== $duration) {
            $elapsed = ActivityTimeFormatter::duration($duration, $this->running);
            $suffix .= $this->theme->color(ThemeColorEnum::Dim, ' · '.$elapsed);
        }
        // Leave room for the command itself before adding the optional wall clock.
        if (null !== $this->bashStart && $context->getColumns() >= 48) {
            $suffix .= $this->theme->color(ThemeColorEnum::Dim, ' · '.ActivityTimeFormatter::local($this->bashStart));
        }
        $label = null === $this->singleTool ? $this->label.$suffix : $this->factory->toolRenderer()->compactToolLine($this->singleTool, $this->theme, '', $suffix);

        return $this->theme->color($this->running ? ThemeColorEnum::Working : ThemeColorEnum::Success, $indicator).' '.$label;
    }
}
