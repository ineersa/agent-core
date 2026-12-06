<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\TuiTheme;
use Symfony\Component\Clock\Clock;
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
    private ?TextWidget $header = null;
    private string $label = '';
    private bool $running = false;
    private int $frame = 0;
    private ?int $durationMs = null;

    private ?float $earliestStart = null;
    private ?TranscriptBlock $singleTool = null;

    public function __construct(
        private readonly TranscriptBlockWidgetFactory $factory,
        private readonly TuiTheme $theme,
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
        $this->earliestStart = null;
        $this->singleTool = null;
        $tools = $kinds = $active = [];
        $thinkingDuration = null;
        foreach ($node->members as $member) {
            $block = $member->primary;
            if (null === $block) {
                continue;
            }
            if (TranscriptBlockKindEnum::AssistantThinking === $block->kind) {
                $duration = $block->meta['duration_ms'] ?? null;
                if (\is_int($duration)) {
                    $thinkingDuration = ($thinkingDuration ?? 0) + max(0, $duration);
                }
                continue;
            }
            $id = $block->meta['tool_call_id'] ?? null;
            $key = \is_string($id) && '' !== $id ? 'call:'.$id : 'node:'.$member->key;
            // An early standalone result can also appear as the paired result
            // of a later call. Render one execution, using the call's arguments.
            if (!isset($tools[$key]) || TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $tools[$key] = [$block, $member->secondary ?? $block, isset($node->runningMembers[$member->key])];
            }
        }
        $earliest = $latest = null;
        $hasCompleteTiming = true;
        foreach ($tools as [$block, $timing, $running]) {
            $name = (string) ($block->meta['tool_name'] ?? 'tool');
            $kinds[$name] = ($kinds[$name] ?? 0) + 1;
            if ($running) {
                $active[] = $block;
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
            $this->singleTool = reset($tools)[0];
        }
        $this->label = [] === $tools ? 'Thinking' : \count($tools).' tool calls';
        $this->header = new TextWidget(truncate: true);
        $this->add($this->header);
        $this->refreshHeader();
        if ($this->running) {
            $this->startScheduledTick(0.25);
        } else {
            $this->clearScheduledTick();
        }
        if (\count($tools) <= 1) {
            return;
        }
        if (!$this->running) {
            $summary = [];
            foreach ($kinds as $name => $count) {
                $summary[] = $name.' ×'.$count;
            }
            $this->addDetail('⎿ '.implode(', ', $summary));

            return;
        }
        foreach (\array_slice($active, 0, self::MAX_RUNNING_LINES) as $block) {
            $this->addDetail($this->factory->compactToolLine($block, $this->theme, '⎿ '));
        }
        if (\count($active) > self::MAX_RUNNING_LINES) {
            $this->addDetail('+'.(\count($active) - self::MAX_RUNNING_LINES).' more');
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
        $this->refreshHeader();
    }

    private function addDetail(string $line): void
    {
        $widget = new TextWidget($line, truncate: true);
        $widget->setStyle(new Style(padding: new Padding(0, 0, 0, 2)));
        $this->add($widget);
    }

    private function refreshHeader(): void
    {
        $duration = $this->durationMs;
        if (null !== $this->earliestStart) {
            $now = (float) Clock::get()->now()->format('U.u');
            $duration = max(0, (int) round(($now - $this->earliestStart) * 1000));
        }
        $indicator = $this->running ? self::SPINNER[$this->frame] : '●';
        $suffix = '';
        if (null !== $duration) {
            $seconds = intdiv($duration, 1000);
            $elapsed = match (true) {
                !$this->running && $duration < 1000 => $duration.'ms',
                $seconds < 60 => $seconds.'s',
                default => intdiv($seconds, 60).'m'.($seconds % 60).'s',
            };
            $suffix = $this->theme->color(ThemeColorEnum::Dim, ' · '.$elapsed);
        }
        $label = null === $this->singleTool ? $this->label.$suffix : $this->factory->compactToolLine($this->singleTool, $this->theme, '', $suffix);
        $this->header?->setText($this->theme->color($this->running ? ThemeColorEnum::Working : ThemeColorEnum::Success, $indicator).' '.$label);
    }
}
