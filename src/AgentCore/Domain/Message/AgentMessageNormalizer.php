<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Message;

use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Result\ToolCall;

final readonly class AgentMessageNormalizer
{
    public function assistantMessage(AssistantMessage $assistantMessage, ?string $sourceModel = null): AgentMessage
    {
        $content = $this->orderedAssistantContent($assistantMessage);

        $metadata = [];
        if (null !== $sourceModel && '' !== $sourceModel) {
            $metadata['source_model'] = $sourceModel;
        }
        $toolCalls = $this->normalizeToolCalls($assistantMessage->getToolCalls());
        if ([] !== $toolCalls) {
            $metadata['tool_calls'] = $toolCalls;
        }

        $details = $this->extractDisplayThinkingDetails($assistantMessage);

        return new AgentMessage(
            role: 'assistant',
            content: $content,
            details: [] !== $details ? $details : null,
            metadata: $metadata,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function assistantMessagePayload(AssistantMessage $assistantMessage): array
    {
        $content = $this->orderedAssistantContent($assistantMessage);
        $payload = [
            'role' => 'assistant',
            'content' => [] === $content ? null : $content,
        ];

        $toolCalls = $this->normalizeToolCalls($assistantMessage->getToolCalls());
        if ([] !== $toolCalls) {
            $payload['tool_calls'] = $toolCalls;
        }

        $details = $this->extractDisplayThinkingDetails($assistantMessage);

        if ([] !== $details) {
            $payload['details'] = $details;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function humanResponseMessage(array $payload): ?AgentMessage
    {
        if (!\array_key_exists('answer', $payload)) {
            return null;
        }

        $content = json_encode([
            'question_id' => \is_string($payload['question_id'] ?? null) ? $payload['question_id'] : null,
            'answer' => $payload['answer'],
        ]);

        if (false === $content) {
            $content = '{}';
        }

        return new AgentMessage(
            role: 'user',
            content: [[
                'type' => 'text',
                'text' => $content,
            ]],
            metadata: \is_string($payload['question_id'] ?? null)
                ? ['question_id' => $payload['question_id']]
                : [],
        );
    }

    /**
     * @param list<ModelNotificationDTO> $modelNotifications typed notifications already
     *                                                       decoded at the ToolCallResult details boundary
     */
    public function toolMessage(ToolCallResult $result, array $modelNotifications = []): AgentMessage
    {
        $result = $result->finalized();
        if (null === $result->result) {
            throw new \LogicException('Non-terminal tool outcomes cannot be projected as tool messages.');
        }

        return new AgentMessage(
            role: 'tool',
            content: [],
            toolCallId: $result->toolCallId,
            toolName: $result->toolName,
            metadata: ['order_index' => $result->orderIndex, 'invocation_key' => $result->idempotencyKey(), 'arguments' => $result->arguments, 'mode' => $result->mode, 'tool_idempotency_key' => $result->toolIdempotencyKey],
            toolResponse: $result->result,
        );
    }

    /**
     * Extracts thinking details from the 0.9 content-based AssistantMessage.
     *
     * Display aggregate stays in details.thinking. Ordered signatures for same-model
     * replay live in content parts of type thinking so interleaving with text is preserved.
     *
     * @return array{thinking?: string|null}
     */
    private function extractDisplayThinkingDetails(AssistantMessage $assistantMessage): array
    {
        if (!$assistantMessage->hasThinking()) {
            return [];
        }

        $thinkingParts = $assistantMessage->getThinking();

        // Concatenate all thinking content blocks.
        $thinkingContent = implode('', array_map(
            static fn (Thinking $t): string => $t->getContent(),
            $thinkingParts,
        ));

        return array_filter([
            'thinking' => '' !== $thinkingContent ? $thinkingContent : null,
        ], static fn (mixed $value): bool => null !== $value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orderedAssistantContent(AssistantMessage $assistantMessage): array
    {
        $content = [];
        $toolIndex = 0;

        foreach ($assistantMessage->getContent() as $part) {
            if ($part instanceof ToolCall) {
                // IDs and executable arguments remain in tool_calls; this slot records order.
                $content[] = ['type' => 'tool_call', 'tool_call_index' => $toolIndex++];
                continue;
            }
            if ($part instanceof Text) {
                $text = $part->getText();
                if ('' === $text && null === $part->getSignature()) {
                    continue;
                }
                $entry = [
                    'type' => 'text',
                    'text' => $text,
                ];
                if (null !== $part->getSignature()) {
                    $entry['text_signature'] = $part->getSignature();
                }
                $content[] = $entry;
                continue;
            }

            if ($part instanceof Thinking) {
                $entry = ['type' => 'thinking', 'text' => $part->getContent()];
                $signature = $part->getSignature();
                if (\is_string($signature) && '' !== $signature) {
                    $entry['thinking_signature'] = $signature;
                }
                $content[] = $entry;
            }
        }

        return $content;
    }

    /**
     * @param ?list<ToolCall> $toolCalls
     *
     * @return list<array{id: string, name: string, arguments: array<string, mixed>, order_index: int}>
     */
    private function normalizeToolCalls(?array $toolCalls): array
    {
        if (null === $toolCalls) {
            return [];
        }

        $normalized = [];

        foreach ($toolCalls as $index => $toolCall) {
            if (!$toolCall instanceof ToolCall) {
                continue;
            }

            $normalized[] = [
                'id' => $toolCall->getId(),
                'name' => $toolCall->getName(),
                'arguments' => $toolCall->getArguments(),
                'order_index' => $index,
            ];
        }

        return $normalized;
    }
}
