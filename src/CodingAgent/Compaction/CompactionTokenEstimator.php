<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Compaction;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Symfony\Component\String\UnicodeString;

/**
 * Token estimation from what the model receives, using Unicode-safe
 * character counts and a 3.25 chars/token divisor.
 *
 * Counts the text, the thinking, and the name and arguments of tool calls —
 * no JSON envelope, no other metadata or details, no images.
 *
 * Follows AgentMessageConverter semantics:
 *   - Concatenates non-empty text content parts with newline.
 *   - For custom roles, includes the `[role] ` prefix.
 *   - For tool messages, uses the text content that would be sent
 *     (not details.raw_result).
 */
final class CompactionTokenEstimator
{
    /** Characters-per-token divisor for estimation */
    private const float CHARS_PER_TOKEN = 3.25;

    /**
     * Estimate token count for a list of AgentMessages.
     *
     * @param list<AgentMessage> $messages
     */
    public function estimateTokens(array $messages): int
    {
        $total = 0;

        foreach ($messages as $message) {
            $total += $this->estimateMessageTokens($message);
        }

        return $total;
    }

    /**
     * Estimate tokens for a single AgentMessage: its text, thinking
     * and tool calls.
     */
    public function estimateMessageTokens(AgentMessage $message): int
    {
        $text = $this->messageToText($message).$this->thinkingAndToolCalls($message);

        if ('' === $text) {
            return 0;
        }

        $length = (new UnicodeString($text))->length();

        return (int) ceil($length / self::CHARS_PER_TOKEN);
    }

    /**
     * Extract the model-facing text content from an AgentMessage.
     *
     * Follows AgentMessageConverter semantics:
     *   - Concatenates non-empty text content parts with newline.
     *   - For custom roles, includes the `[role] ` prefix.
     *   - For tool messages, uses the text content that would be sent
     *     (not details.raw_result).
     *   - Does not include metadata, details, or JSON envelope. Tool calls
     *     are left out: this text is also shown in digests.
     */
    public function messageToText(AgentMessage $message): string
    {
        $text = MessageContentText::join($message->content, textPartsOnly: false);

        if ('tool' === $message->role && '' === $text && null !== $message->structuredContent) {
            $text = MessageContentText::structuredJson($message->structuredContent);
        }

        if ($message->isCustomRole()) {
            $text = \sprintf('[%s] %s', $message->role, $text);
        }

        return $text;
    }

    /** What AgentMessageConverter sends of an assistant message beside its text. */
    private function thinkingAndToolCalls(AgentMessage $message): string
    {
        if ('assistant' !== $message->role) {
            return '';
        }

        // Thinking kept in the content is part of the text already; the details then hold a copy for display.
        $thinking = $message->details['thinking'] ?? null;
        $inContent = array_any($message->content, static fn (mixed $part): bool => 'thinking' === ($part['type'] ?? null) && \is_string($part['text'] ?? null));
        $sent = \is_string($thinking) && !$inContent ? $thinking : '';

        foreach ((array) ($message->metadata['tool_calls'] ?? []) as $toolCall) {
            if (\is_string($toolCall['name'] ?? null)) {
                $sent .= $toolCall['name'].MessageContentText::structuredJson($toolCall['arguments'] ?? []);
            }
        }

        return $sent;
    }
}
