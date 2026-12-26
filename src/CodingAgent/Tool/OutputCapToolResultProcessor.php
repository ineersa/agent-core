<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolResultProcessorInterface;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Post-execution output capping via the generic ModelNotification system.
 *
 * Applies the generic result budget to the model-facing text and the
 * structured content after execution,
 * including for producers such as Bash that bound their text and structured
 * outcome themselves. Determines the cap from tool arguments
 * when a file-path argument is present, and when the output exceeds the
 * cap emits a generic ModelNotificationDTO with delivery=tool_result_replace.
 *
 * The notification text is exactly what the model will receive.
 * The visible ToolResult content is replaced with a compact status label
 * so the TUI ToolResult block does not leak raw/full output.
 */
final readonly class OutputCapToolResultProcessor implements ToolResultProcessorInterface
{
    public function __construct(
        private OutputCap $outputCap,
        private NormalizerInterface $normalizer,
        private ToolPayloadStoreInterface $payloads,
    ) {
    }

    public function process(ToolResult $result, ToolCall $toolCall): ToolResult
    {
        $runId = $toolCall->runId ?? ($toolCall->context['run_id'] ?? null);
        $attachmentOwner = $toolCall->context['attachment_owner_tool_call_id'] ?? $toolCall->toolCallId;
        $retain = \is_string($runId) && true === ($toolCall->context['retain_output'] ?? false);
        $persist = $retain ? fn (callable $write): string => $this->payloads->saveAttachment($runId, \is_string($attachmentOwner) ? $attachmentOwner : $toolCall->toolCallId, $write) : null;
        $path = $this->outputCap->resolveCapPath(
            $toolCall->toolName,
            $toolCall->arguments,
            $result->isError,
        );
        // The model receives the text; the structured value is retained beside
        // it. Cap when either does not fit, saving both. Bash bounds its text
        // and outcome together.
        $text = MessageContentText::join($result->content, textPartsOnly: true);
        if (null !== $result->structuredContent
            && (BashTool::NAME !== $toolCall->toolName || !$this->outputCap->isBoundedBashOutcome($result->structuredContent, $result->isError))) {
            $structured = MessageContentText::structuredJson($result->structuredContent);
            // The capped result drops both fields, so the saved output must
            // hold both whenever either one is over budget.
            if ('' === $text) {
                $text = $structured;
            } elseif (!$this->mirrors($text, $result->structuredContent)
                && (!$this->outputCap->fits($text, $path) || !$this->outputCap->fits($structured, $path))) {
                if (!$this->envelopeRepeats($text, $result->structuredContent)) {
                    $text .= "\n".$structured;
                } elseif ($this->outputCap->fits($text, $path)) {
                    // Only the redundant envelope is oversized. Keep the model-facing text inline.
                    return new ToolResult($result->toolCallId, $result->toolName, $result->content, $result->details, $result->isError);
                }
            }
        }
        if ('' === $text) {
            return $result;
        }

        $raw = \is_array($result->details) ? ($result->details['raw_result'] ?? null) : null;
        $captured = 'read' === $toolCall->toolName && \is_array($raw) ? ($raw['output_cap'] ?? null) : null;
        if (\is_array($captured) && \is_string($captured['saved_path'] ?? null) && \is_int($captured['byte_count'] ?? null)) {
            $savedPath = $captured['saved_path'];
            // Native read capture has already retained the full model-facing output.
            $bytes = $captured['byte_count'];
            $notice = '[Output capped: '.$bytes.' bytes > '.OutputCap::STREAM_BYTE_LIMIT."-byte safety limit]\nSaved full output: ".$savedPath;
            $capResult = new OutputCapResult($savedPath, null, null, null, $notice, $bytes);
        } else {
            $capResult = $this->outputCap->capIfNeeded($text, \is_string($runId) ? $runId : null, $path,
                $persist);
        }
        if (null === $capResult) {
            return $result;
        }

        // Build context-aware notice: read tools get original-path guidance,
        // generic tools use the default saved-artifact inspection notice.
        $noticeText = $this->outputCap->buildContextualNotice(
            $toolCall->toolName,
            $toolCall->arguments,
            $capResult,
        );

        $notificationId = hash('sha256', implode('|', [
            $toolCall->toolCallId,
            'output_cap',
            $capResult->savedPath,
        ]));

        $notification = new ModelNotificationDTO(
            id: $notificationId,
            source: 'output_cap',
            kind: 'output_capped',
            severity: 'warning',
            delivery: 'tool_result_replace',
            text: $noticeText,
            toolCallId: $toolCall->toolCallId,
            toolName: $toolCall->toolName,
            orderIndex: $toolCall->orderIndex,
            metadata: [
                'cap' => $capResult->cap,
                'char_count' => $capResult->charCount,
                'token_estimate' => $capResult->tokenEstimate,
                'byte_count' => $capResult->byteCount,
                'saved_path' => $capResult->savedPath,
                'path' => $path,
            ],
        );

        // Replace visible content with compact status label.
        $isError = $result->isError;
        $compactLabel = $isError
            ? $toolCall->toolName.' failed'
            : $toolCall->toolName.' completed';
        $compactContent = [[
            'type' => 'text',
            'text' => $compactLabel,
        ]];

        // Sanitize details: strip raw_result (full output) to prevent leakage
        // through canonical ToolResult details, AgentMessage history, and TUI.
        // Preserve attachment_refs if the original result carried any, and keep
        // only safe structured metadata (mode, timeout_seconds, etc.).
        $originalDetails = \is_array($result->details) ? $result->details : [];
        $safeDetails = $this->safeDetailsFromOriginal($originalDetails);

        $existingNotifications = \is_array($originalDetails['model_notifications'] ?? null)
            ? $originalDetails['model_notifications']
            : [];
        /** @var array<string, mixed> $notificationArray */
        $notificationArray = $this->normalizer->normalize($notification, null, [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);
        $existingNotifications[] = $notificationArray;
        $safeDetails['model_notifications'] = $existingNotifications;
        $safeDetails['output_cap'] = [
            'capped' => true,
            'cap' => $capResult->cap,
            'char_count' => $capResult->charCount,
            'token_estimate' => $capResult->tokenEstimate,
            'byte_count' => $capResult->byteCount,
            'saved_path' => $capResult->savedPath,
            'path' => $path,
        ];

        return new ToolResult(
            toolCallId: $result->toolCallId,
            toolName: $result->toolName,
            content: $compactContent,
            details: $safeDetails,
            isError: $isError,
        );
    }

    /**
     * MCP servers commonly send their structured content again as JSON text.
     * Saving both would store, and report the size of, the same value twice.
     */
    private function mirrors(string $text, mixed $structuredContent): bool
    {
        return json_validate($text) && json_decode($text, true) === $structuredContent;
    }

    /**
     * Whether an MCP result envelope holds nothing beyond the model-facing text:
     * plain text blocks, and at most a structured value that is the same JSON.
     */
    private function envelopeRepeats(string $text, mixed $envelope): bool
    {
        if (!\is_array($envelope) || !\is_array($envelope['content'] ?? null)
            || [] !== array_diff_key($envelope, ['content' => true, 'isError' => true, 'structuredContent' => true])) {
            return false;
        }
        foreach ($envelope['content'] as $block) {
            if (!\is_array($block) || 'text' !== ($block['type'] ?? null) || [] !== array_diff_key($block, ['type' => true, 'text' => true])) {
                return false;
            }
        }
        $blocks = MessageContentText::join($envelope['content'], textPartsOnly: true);

        // Without text blocks, the text was made from the structured value.
        return \array_key_exists('structuredContent', $envelope)
            ? \in_array($blocks, ['', $text], true) && $this->mirrors($text, $envelope['structuredContent'])
            : $blocks === $text;
    }

    /**
     * Build safe details from original result details when output was capped.
     *
     * Strips raw_result (full output) to prevent leakage through canonical
     * ToolResult details, AgentMessage history, and TUI projection.  Preserves
     * only attachment_refs (e.g. for image tools, though those don't typically
     * hit the cap) and explicitly whitelisted non-sensitive operational metadata.
     *
     * Execution-level metadata added later by {@see ToolExecutor::withExecutionMetadata()}
     * (beyond processor output) is not affected by this stripping.
     *
     * @param array<string, mixed> $original
     *
     * @return array<string, mixed>
     */
    private function safeDetailsFromOriginal(array $original): array
    {
        $safe = [];

        // Preserve attachment references if the tool produced them
        // (e.g. image tools — but those don't typically hit the cap).
        $rawResult = $original['raw_result'] ?? null;
        if (\is_array($rawResult)) {
            $attachmentRefs = $rawResult['attachment_refs'] ?? null;
            if (\is_array($attachmentRefs)) {
                $safe['raw_result'] = ['attachment_refs' => $attachmentRefs];
            }
        }

        // Forward only explicitly whitelisted non-sensitive operational metadata.
        // New keys must be reviewed before addition — raw output, error bodies,
        // and environment data must never appear here.
        foreach (['mode', 'duration_ms', 'sources', 'error_type', 'retryable', 'hint', 'cancelled', 'stale_due_to_cancel'] as $key) {
            if (\array_key_exists($key, $original)) {
                $safe[$key] = $original[$key];
            }
        }

        return $safe;
    }
}
