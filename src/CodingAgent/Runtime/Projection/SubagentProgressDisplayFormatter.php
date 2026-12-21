<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Projection;

use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\Tui\Transcript\SubagentResultRenderer;

use function Symfony\Component\String\u;

/**
 * Builds compact inline transcript text for structured subagent progress snapshots.
 *
 * ToolResult blocks retain the full progress text, including recent tools and
 * the assistant excerpt. {@see SubagentResultRenderer}
 * renders a smaller, height-stable card and directs users to /agents-live for details.
 *
 * Accepts typed snapshots only. Wire arrays are denormalized once at the
 * RuntimeEvent projection boundary before calling this formatter.
 *
 * The usage footer and compact token count are shared with the TUI progress
 * card, which joins footer parts with its own separator.
 */
final class SubagentProgressDisplayFormatter
{
    public function format(SubagentProgressSnapshotDTO $snapshot): string
    {
        return $this->formatSingle($snapshot);
    }

    /**
     * Usage footer: LLM steps, token counts, cost and model; empty while there is no usage yet.
     */
    public static function footer(SubagentProgressSnapshotDTO $data, string $separator = ' '): string
    {
        // Presentation: suppress all-zero usage footer even though identity is always present.
        if (
            0 === $data->inputTokens
            && 0 === $data->outputTokens
            && 0 === $data->reasoningTokens
            && $data->llmStepCount <= 0
            && (null === $data->cost || $data->cost <= 0.0)
        ) {
            return '';
        }

        $parts = [];
        if ($data->llmStepCount > 0) {
            $parts[] = 1 === $data->llmStepCount
                ? '1 LLM step'
                : \sprintf('%d LLM steps', $data->llmStepCount);
        }
        if ($data->inputTokens > 0 || $data->outputTokens > 0 || $data->reasoningTokens > 0) {
            $tokPart = \sprintf(
                'in:%s out:%s',
                self::formatTokenCount($data->inputTokens),
                self::formatTokenCount($data->outputTokens),
            );
            if ($data->reasoningTokens > 0) {
                $tokPart .= ' R'.self::formatTokenCount($data->reasoningTokens);
            }
            $parts[] = $tokPart;
        }
        if (null !== $data->cost && $data->cost > 0.0) {
            $parts[] = '$'.number_format($data->cost, 4, '.', '');
        }
        if ('' !== $data->model) {
            $parts[] = '' !== $data->reasoning
                ? $data->model.' (reasoning: '.$data->reasoning.')'
                : $data->model;
        }

        return implode($separator, $parts);
    }

    public static function compactTokens(SubagentProgressSnapshotDTO $data): ?string
    {
        if ($data->totalTokens > 0) {
            return self::formatTokenCount($data->totalTokens).' tok';
        }
        $sum = $data->inputTokens + $data->outputTokens + $data->reasoningTokens;
        if ($sum <= 0) {
            return null;
        }

        return self::formatTokenCount($sum).' tok';
    }

    private function formatSingle(SubagentProgressSnapshotDTO $progress): string
    {
        return implode("\n", $this->formatSingleWidgetLines($progress));
    }

    /**
     * @return list<string>
     */
    private function formatSingleWidgetLines(SubagentProgressSnapshotDTO $progress): array
    {
        $status = $progress->status;
        $lines = [];
        $lines[] = \sprintf('subagent %s', $progress->agentName);

        $lines = array_merge($lines, $this->formatSingleWidgetBodyLines($progress, $progress->agentName, $status));

        if (true === RunStatus::tryFrom($status)?->isTerminal()) {
            $lines[] = $this->retrieveGuidance($status);
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function formatSingleWidgetBodyLines(
        SubagentProgressSnapshotDTO $progress,
        string $agentName,
        string $status,
    ): array {
        $lines = [];

        $summary = $this->formatRunningSummary($status, $agentName, $progress);
        if ('' !== $summary) {
            $lines[] = $summary;
        }

        if ('' !== $progress->taskSummary) {
            $lines[] = 'Task: '.$this->truncate($progress->taskSummary, 120);
        }

        if (null !== $progress->agentId) {
            $lines[] = 'agent_id: '.$progress->agentId;
        }
        if (null !== $progress->artifactPath && '' !== $progress->artifactPath) {
            $lines[] = 'Artifacts: '.$progress->artifactPath;
        } else {
            $lines[] = 'Artifacts: '.$progress->artifactId;
        }

        $activeTool = $progress->activeTool ?? '';
        if ('' !== $activeTool && RunStatus::Running->value === $status) {
            $lines[] = '> '.$activeTool;
        }

        foreach ($progress->recentTools as $toolLine) {
            if ($toolLine === $activeTool) {
                continue;
            }
            $lines[] = '> '.$toolLine;
        }

        if (null !== $progress->assistantExcerpt && '' !== $progress->assistantExcerpt) {
            $lines[] = $this->truncate($progress->assistantExcerpt, 200);
        }

        $footer = self::footer($progress);
        if ('' !== $footer) {
            $lines[] = $footer;
        }

        return $lines;
    }

    private function formatRunningSummary(
        string $status,
        string $agentName,
        SubagentProgressSnapshotDTO $data,
    ): string {
        $parts = [\sprintf('%s %s', $status, $agentName)];
        if (null !== $data->cacheReadHitPercentage) {
            $parts[] = \sprintf('↻ %.0f%%', $data->cacheReadHitPercentage);
        }
        if (RunStatus::Running->value !== $status && true !== RunStatus::tryFrom($status)?->isTerminal()) {
            return implode(' | ', $parts);
        }

        if ($data->toolCount > 0) {
            $parts[] = \sprintf('%d tools', $data->toolCount);
        }
        $tok = self::compactTokens($data);
        if (null !== $tok) {
            $parts[] = $tok;
        }
        $parts[] = ActivityTimeFormatter::duration($data->elapsedMs);

        return implode(' | ', $parts);
    }

    private static function formatTokenCount(int $n): string
    {
        if ($n >= 1_000_000) {
            return rtrim(rtrim(number_format($n / 1_000_000, 1, '.', ''), '0'), '.').'M';
        }
        if ($n >= 1000) {
            return rtrim(rtrim(number_format($n / 1000, 1, '.', ''), '0'), '.').'k';
        }

        return (string) $n;
    }

    private function retrieveGuidance(string $status): string
    {
        if (RunStatus::Completed->value === $status) {
            return 'Use agent_retrieve for full details if the inline handoff is not enough.';
        }

        return 'Use agent_retrieve (metadata/events/history) for full child details.';
    }

    private function truncate(string $text, int $max): string
    {
        return u($text)->truncate($max, '…')->toString();
    }
}
