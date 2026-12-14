<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result;

use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Session\History\RunPresentationDTO;

use function Symfony\Component\String\u;

/**
 * Builds handoff markdown and user-visible result strings for foreground child runs.
 */
final class SubagentChildRunHandoffRenderer
{
    public function buildHandoffMarkdown(
        AgentArtifactStatusEnum $status,
        ?string $summary,
        ?string $failureReason,
        ?string $needsClarification,
        ?string $agentId = null,
        ?string $agentName = null,
        ?RunPresentationDTO $childPresentation = null,
    ): string {
        if (AgentArtifactStatusEnum::Cancelled === $status) {
            return $this->buildCancelledHandoffMarkdown(
                agentId: $agentId,
                agentName: $agentName,
                summary: $summary,
                childPresentation: $childPresentation,
            );
        }

        if (AgentArtifactStatusEnum::Failed === $status) {
            return $this->buildFailedHandoffMarkdown(
                agentId: $agentId,
                agentName: $agentName,
                summary: $summary,
                failureReason: $failureReason,
                needsClarification: $needsClarification,
                childPresentation: $childPresentation,
            );
        }

        $lines = [
            '# Subagent handoff',
            '',
            'Status: '.$status->value,
        ];

        if (null !== $summary) {
            $lines[] = '';
            $lines[] = '## Result';
            $lines[] = '';
            $lines[] = $summary;
        }

        if (null !== $failureReason) {
            $lines[] = '';
            $lines[] = '## Failure reason';
            $lines[] = '';
            $lines[] = $failureReason;
        }

        if (null !== $needsClarification) {
            $lines[] = '';
            $lines[] = '## Needs clarification';
            $lines[] = '';
            $lines[] = $needsClarification;
        }

        return implode("\n", $lines)."\n";
    }

    /** A child interrupted before its reservation has no agent_id and nothing to retrieve. */
    public function formatParentCancelledSingleMessage(string $displayName, ?string $agentId): string
    {
        // A child cancelled before its reservation has nothing to retrieve.
        return \sprintf("Subagent %s cancelled by parent run.\n%sStatus: cancelled%s", $displayName, $this->agentIdLine($agentId),
            null === $agentId ? '' : "\nUse agent_retrieve (metadata/events/history) for partial child details.");
    }

    public function formatChildCancelledMessage(string $displayName, string $agentId): string
    {
        return \sprintf("Subagent %s was cancelled.\n%sStatus: cancelled\nUse agent_retrieve (metadata/events/history) for partial child details.", $displayName, $this->agentIdLine($agentId));
    }

    public function formatCompletedResult(string $displayName, string $agentId, string $model, string $reasoning, string $finalMessages): string
    {
        $text = \sprintf(
            "Subagent %s completed.\n%s%s\n\nHandoff:\n\n%s",
            $displayName,
            $this->agentIdLine($agentId),
            $this->modelLine($model, $reasoning),
            $finalMessages,
        );

        return $this->limitInlineHandoff($text, $agentId, 'completed', $this->modelLine($model, $reasoning));
    }

    public function formatFailedResult(string $displayName, string $agentId, string $model, string $reasoning, string $errorMsg): string
    {
        $text = \sprintf("Subagent %s failed: %s\n%s%s",
            $displayName, $errorMsg, $this->agentIdLine($agentId), $this->modelLine($model, $reasoning));

        return $this->limitInlineHandoff($text, $agentId, 'failed', $this->modelLine($model, $reasoning));
    }

    public function formatTimeoutResult(string $displayName, int $timeoutSeconds, string $taskSummary, ?string $agentId): string
    {
        $text = rtrim(\sprintf("Subagent %s timed out after %d seconds. Task: %s\n%s",
            $displayName, $timeoutSeconds, $taskSummary, $this->agentIdLine($agentId)), "\n");

        return $this->limitInlineHandoff($text, $agentId, 'timed out');
    }

    private function agentIdLine(?string $agentId): string
    {
        return null === $agentId || '' === $agentId ? '' : 'agent_id: '.$agentId."\n";
    }

    /** The model and the level the child ran at, which can differ from a requested level the model lacks. */
    private function modelLine(string $model, string $reasoning): string
    {
        return \sprintf('Model: %s (reasoning: %s)', $model, $reasoning);
    }

    private function limitInlineHandoff(string $text, ?string $agentId, string $status, ?string $modelLine = null): string
    {
        if (u($text)->length() <= 50000) {
            return $text;
        }

        return rtrim(\sprintf(
            "Subagent %s. Response exceeds 50,000 characters. Inline handoff omitted.\n%s%s%s",
            $status,
            $this->agentIdLine($agentId),
            null === $modelLine ? '' : $modelLine."\n",
            null === $agentId ? '' : 'Use agent_retrieve with this agent_id to inspect the handoff.',
        ), "\n");
    }

    private function buildCancelledHandoffMarkdown(
        ?string $agentId,
        ?string $agentName,
        ?string $summary,
        ?RunPresentationDTO $childPresentation,
    ): string {
        $template = <<<'MD'
# Subagent handoff

Status: cancelled
{agent_line}{agent_id_line}
## Cancellation

{summary_text}
{partial_context_block}{retrieval_hint}
MD;

        $summaryText = null !== $summary ? trim($summary) : '';

        return $this->renderTerminalHandoffMarkdown(
            template: $template,
            agentId: $agentId,
            agentName: $agentName,
            bodyText: '' !== $summaryText ? $summaryText : 'Child run was cancelled.',
            childPresentation: $childPresentation,
        );
    }

    private function buildFailedHandoffMarkdown(
        ?string $agentId,
        ?string $agentName,
        ?string $summary,
        ?string $failureReason,
        ?string $needsClarification,
        ?RunPresentationDTO $childPresentation,
    ): string {
        // Session 37: durable child state existed after Codex WebSocket send failure,
        // but failed handoff only kept the generic transport error. Reuse cancelled
        // partial-context rendering so retained work is visible without reloading state.
        $template = <<<'MD'
# Subagent handoff

Status: failed
{agent_line}{agent_id_line}
## Result

{result_text}

## Failure reason

{failure_text}
{needs_clarification_block}{partial_context_block}{retrieval_hint}
MD;

        $resultText = null !== $summary ? trim($summary) : '';
        $failureText = null !== $failureReason ? trim($failureReason) : '';
        if ('' === $failureText) {
            $failureText = '' !== $resultText ? $resultText : 'Run failed without error message.';
        }
        if ('' === $resultText) {
            $resultText = $failureText;
        }

        $needsBlock = '';
        if (null !== $needsClarification && '' !== trim($needsClarification)) {
            $needsBlock = "\n## Needs clarification\n\n".trim($needsClarification)."\n";
        }

        return $this->renderTerminalHandoffMarkdown(
            template: $template,
            agentId: $agentId,
            agentName: $agentName,
            bodyText: $resultText,
            childPresentation: $childPresentation,
            extraReplacements: [
                '{result_text}' => $resultText,
                '{failure_text}' => $failureText,
                '{needs_clarification_block}' => $needsBlock,
            ],
        );
    }

    /**
     * @param array<string, string> $extraReplacements
     */
    private function renderTerminalHandoffMarkdown(
        string $template,
        ?string $agentId,
        ?string $agentName,
        string $bodyText,
        ?RunPresentationDTO $childPresentation,
        array $extraReplacements = [],
    ): string {
        $replacements = [
            '{agent_line}' => (null !== $agentName && '' !== $agentName) ? 'Agent: {agent_name}'."\n" : '',
            '{agent_id_line}' => (null !== $agentId && '' !== $agentId) ? 'agent_id: {agent_id}'."\n" : '',
            '{summary_text}' => $bodyText,
            '{partial_context_block}' => '',
            '{retrieval_hint}' => '',
        ] + $extraReplacements;

        if (null !== $childPresentation) {
            $lastActivity = $this->summarizeLastKnownActivity($childPresentation);
            $excerpt = $childPresentation->assistantExcerpt;
            $includeExcerpt = $childPresentation->includeAssistantExcerpt;
            $partial = <<<'MD'

## Partial context

- turn_no: {turn_no}
- last_seq: {last_seq}
- message_count: {message_count}
- pending_tool_calls: {pending_tool_calls}
{last_activity_line}{assistant_excerpt_block}
MD;
            $partialReplacements = [
                '{turn_no}' => (string) $childPresentation->turnNo,
                '{last_seq}' => (string) $childPresentation->lastSeq,
                '{message_count}' => (string) $childPresentation->messageCount,
                '{pending_tool_calls}' => (string) $childPresentation->pendingToolCallCount,
                '{last_activity_line}' => '' !== $lastActivity ? '- last_known_activity: {last_activity}'."\n" : '',
                '{assistant_excerpt_block}' => $includeExcerpt ? "\n## Last assistant excerpt\n\n{assistant_excerpt}\n" : '',
            ];
            $partial = strtr($partial, $partialReplacements);
            if ('' !== $lastActivity) {
                $partial = strtr($partial, ['{last_activity}' => $lastActivity]);
            }
            if ($includeExcerpt) {
                $partial = strtr($partial, ['{assistant_excerpt}' => $this->truncateHandoffText($excerpt, 800)]);
            }
            $replacements['{partial_context_block}'] = $partial;
            $replacements['{retrieval_hint}'] = "\nUse agent_retrieve (metadata/events/history) for more child details.\n";
        }

        $markdown = strtr($template, $replacements);
        $valueMap = [
            '{agent_id}' => $agentId ?? '',
            '{agent_name}' => $agentName ?? '',
        ];

        return strtr($markdown, $valueMap);
    }

    private function summarizeLastKnownActivity(RunPresentationDTO $state): string
    {
        if ($state->pendingToolCallCount > 0) {
            $firstId = null !== $state->firstPendingToolCallId && '' !== $state->firstPendingToolCallId ? $state->firstPendingToolCallId : 'tool_call';

            return 'pending tool_call: '.$this->truncateHandoffText($firstId, 120);
        }

        if ($state->hasAssistantMessage) {
            return 'assistant message at turn '.$state->turnNo;
        }

        return 'run status '.$state->status->value;
    }

    private function truncateHandoffText(string $text, int $maxLen): string
    {
        $trimmed = trim($text);

        return u($trimmed)->truncate($maxLen, '...')->toString();
    }
}
