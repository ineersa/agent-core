<?php

declare(strict_types=1);

namespace Ineersa\Tui\Transcript;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\TuiTheme;
use Symfony\Component\Clock\Clock;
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

    /** @var list<float> */
    private array $startedAt = [];

    public function __construct(
        private readonly TranscriptBlockWidgetFactory $factory,
        private readonly TuiTheme $theme,
    ) {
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
        $this->startedAt = [];
        $tools = $kinds = [];
        $thinking = null;
        foreach ($node->members as $member) {
            $block = $member->primary;
            if (null === $block) {
                continue;
            }
            $timing = $member->secondary ?? $block;
            if (TranscriptBlockKindEnum::AssistantThinking === $block->kind) {
                $thinking ??= $block;
            } else {
                $tools[$member->key] = $block;
                $name = (string) ($block->meta['tool_name'] ?? 'tool');
                $kinds[$name] = ($kinds[$name] ?? 0) + 1;
            }
            if (isset($node->runningMembers[$member->key]) && \is_string($timing->meta['started_at'] ?? null) && TranscriptBlockKindEnum::AssistantThinking !== $block->kind) {
                $this->startedAt[] = (float) new \DateTimeImmutable($timing->meta['started_at'])->format('U.u');
            } elseif (\is_int($timing->meta['duration_ms'] ?? null)) {
                $this->durationMs = ($this->durationMs ?? 0) + max(0, $timing->meta['duration_ms']);
            }
        }
        if ([] === $tools && null !== $thinking && !$this->factory->thinkingVisible()) {
            $this->clearScheduledTick();
            $this->add($this->factory->buildWidget($thinking, $this->theme));

            return;
        }

        $this->label = match (\count($tools)) {
            0 => 'Thinking',
            1 => $this->factory->compactToolLine(reset($tools), $this->theme, ''),
            default => \count($tools).' tool calls',
        };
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
            $this->add(new TextWidget('  ⎿ '.implode(', ', $summary), truncate: true));

            return;
        }
        $active = array_intersect_key($tools, $node->runningMembers);
        foreach (\array_slice($active, 0, self::MAX_RUNNING_LINES) as $block) {
            $this->add(new TextWidget($this->factory->compactToolLine($block, $this->theme, '  ⎿ '), truncate: true));
        }
        if (\count($active) > self::MAX_RUNNING_LINES) {
            $this->add(new TextWidget('    +'.(\count($active) - self::MAX_RUNNING_LINES).' more', truncate: true));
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

    private function refreshHeader(): void
    {
        $duration = $this->durationMs;
        if ([] !== $this->startedAt) {
            $now = (float) Clock::get()->now()->format('U.u');
            foreach ($this->startedAt as $start) {
                $duration = ($duration ?? 0) + max(0, (int) (($now - $start) * 1000));
            }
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
        $this->header?->setText($this->theme->color($this->running ? ThemeColorEnum::Working : ThemeColorEnum::Success, $indicator).' '.$this->label.$suffix);
    }
}
