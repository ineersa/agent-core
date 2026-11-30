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
        $finalized = $result->finalized();
        if ($finalized !== $result) {
            $modelNotifications = [];
        }
        $result = $finalized;
        // When a typed notification with delivery=tool_result_replace is present,
        // the model-facing tool content is that notification text — not the raw/full
        // output and not a JSON envelope. First matching typed row wins; DTO guarantees
        // nonblank text + toolCallId for this delivery.
        $structuredContent = $result->result['structuredContent'] ?? null;
        $hasStructuredContent = \is_array($result->result) && \array_key_exists('structuredContent', $result->result);
        $notificationText = null;
        foreach ($modelNotifications as $notif) {
            if ('tool_result_replace' === $notif->delivery) {
                $notificationText = $notif->text;
                break;
            }
        }

        if (null !== $notificationText) {
            $text = $notificationText;
            $structuredContent = null;
            $hasStructuredContent = false;
        } else {
            // Normal tool-result path: extract text from content parts.
            // Do NOT JSON-encode the full ToolCallResult with details.raw_result
            // — that duplication inflates model-facing text and triggers false
            // late-hook capping.  The raw_result lives on the AgentMessage
            // details for persistence but is not sent as provider text.
            $text = MessageContentText::join(
                \is_array($result->result['content'] ?? null)
                    ? $result->result['content']
                    : [],
                textPartsOnly: true,
            );

            // When content is empty but an error is present, use the error message.
            if ('' === $text && $result->isError && null !== $result->error) {
                $errorMessage = $result->error['message'] ?? $result->error['type'] ?? 'Tool error';
                $text = \is_string($errorMessage) ? $errorMessage : 'Tool error';
            }

            // If still empty, produce a compact label so the model knows what happened.
            if ('' === $text && !$hasStructuredContent) {
                $toolLabel = \is_string($result->result['tool_name'] ?? null) && '' !== $result->result['tool_name']
                    ? $result->result['tool_name']
                    : null;
                $text = null !== $toolLabel
                    ? $toolLabel.($result->isError ? ' failed' : ' completed')
                    : ($result->isError ? 'failed' : 'completed');
            }
        }

        $recovery = $result->result['details'] ?? [];
        $hint = $recovery['hint'] ?? $result->error['hint'] ?? null;
        if ($result->isError && \is_string($hint) && '' !== trim($hint) && !str_contains($text, $hint)) {
            $text .= ('' !== $text ? "\n" : '').'Hint: '.$hint;
        } elseif ($result->isError && !\is_string($hint) && true === ($recovery['retryable'] ?? $result->error['retryable'] ?? false)) {
            $text .= ('' !== $text ? "\n" : '').'Retryable: yes';
        }

        // Build content parts: start with the standard text part
        $content = '' === $text ? [] : [['type' => 'text', 'text' => $text]];

        // Copy attachment references declared by the tool into content parts.
        $rawResult = $result->result['details']['raw_result'] ?? null;
        $attachmentRefs = \is_array($rawResult)
            ? (\is_array($rawResult['attachment_refs'] ?? null) ? $rawResult['attachment_refs'] : null)
            : null;

        if (null !== $attachmentRefs) {
            foreach ($attachmentRefs as $ref) {
                if (!\is_array($ref)) {
                    continue;
                }

                $refType = $ref['type'] ?? null;
                $refPath = $ref['path'] ?? null;

                if (!\is_string($refType) || !\is_string($refPath) || '' === $refPath) {
                    continue;
                }

                $contentPart = [
                    'type' => $refType,
                    'path' => $refPath,
                ];

                $refMediaType = $ref['media_type'] ?? null;
                if (\is_string($refMediaType)) {
                    $contentPart['media_type'] = $refMediaType;
                }

                $refBytes = $ref['bytes'] ?? null;
                if (null !== $refBytes) {
                    $contentPart['bytes'] = $refBytes;
                }

                $refWidth = $ref['width'] ?? null;
                if (null !== $refWidth) {
                    $contentPart['width'] = $refWidth;
                }

                $refHeight = $ref['height'] ?? null;
                if (null !== $refHeight) {
                    $contentPart['height'] = $refHeight;
                }

                $content[] = $contentPart;
            }
        }

        $toolName = \is_string($result->result['tool_name'] ?? null) ? $result->result['tool_name'] : null;

        return new AgentMessage(
            role: 'tool',
            content: $content,
            toolCallId: $result->toolCallId,
            toolName: $toolName,
            details: \is_array($result->result) ? array_diff_key($result->result, ['structuredContent' => true]) : $result->result,
            structuredContent: $structuredContent,
            explicitNullStructuredContent: $hasStructuredContent && null === $structuredContent,
            isError: $result->isError,
            metadata: [
                'order_index' => $result->orderIndex,
            ],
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
