<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\TransformContextHookInterface;
use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ToolResultType;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Defense-in-depth LLM-bound output capping for tool-result text.
 *
 * Producers such as Bash may bound their own payload before returning it.
 * OutputCapToolResultProcessor applies the generic post-execution budget.
 *
 * This hook remains as a safety net for any tool-role AgentMessage
 * that reaches the LLM boundary with oversized text — for example
 * extension tools, third-party tools, or messages that
 * bypass the normal ToolExecutor→tool result processor pipeline.
 *
 * The hook uses structured model_notifications metadata for skip
 * detection instead of text-marker detection to avoid double-capping
 * messages that the primary processor already handled. When it does
 * cap a message, it attaches a generic model_notification so downstream
 * consumers can detect the cap without parsing text.
 *
 * Image content parts (image_ref) are preserved unchanged.
 */
final readonly class OutputCapLlmTransformHook implements TransformContextHookInterface
{
    public function __construct(
        private OutputCap $outputCap,
        private NormalizerInterface&DenormalizerInterface $serializer,
    ) {
    }

    public function transformContext(array $messages, ?CancellationTokenInterface $cancelToken = null, ?string $runId = null): array
    {
        $transformed = [];

        foreach ($messages as $message) {
            $transformed[] = $this->transformMessage($message, $runId);
        }

        return $transformed;
    }

    private function transformMessage(AgentMessage $message, ?string $runId): AgentMessage
    {
        $response = $message->toolResponse;
        if (!$response instanceof ToolResult) {
            return $message;
        }

        if (BashTool::NAME === $message->toolName && [] === $response->content
            && null !== $map = $this->outputCap->capBashOutcome($response->structuredContent, $response->isError, $runId)) {
            return $map === $response->structuredContent ? $message : new AgentMessage(
                role: $message->role,
                content: [],
                timestamp: $message->timestamp,
                name: $message->name,
                toolCallId: $message->toolCallId,
                toolName: $message->toolName,
                metadata: $message->metadata,
                toolResponse: new ToolResult($response->toolCallId, $response->toolName, [], $response->details, $response->isError, $map),
            );
        }

        // Skip messages already capped by the primary tool-result processor.
        // Detection uses structured model_notifications in details instead of text markers.
        if ($this->hasDeliveryToolResultReplace(
            \is_array($response->details['model_notifications'] ?? null)
                ? $response->details['model_notifications']
                : null,
        )) {
            return $message;
        }

        if ([] === $response->content && \in_array($message->toolName, [ChildLaunchToolName::SUBAGENT, AgentResumeToolHandler::NAME], true)
            && $this->outputCap->isBoundedChildOmission($response->structuredContent)) {
            return $message;
        }

        // Collect all text content and non-text parts.
        $textParts = [];
        $nonTextParts = [];

        foreach ($response->content as $part) {
            if (!\is_array($part)) {
                continue;
            }

            // Preserve image_ref parts unchanged.
            if (ToolResultType::IMAGE_REF === ($part['type'] ?? null)) {
                $nonTextParts[] = $part;

                continue;
            }

            $text = $part['text'] ?? null;
            if (\is_string($text) && '' !== $text) {
                $textParts[] = $text;
            }
        }

        $combinedText = $this->outputCap->outputForRetention(implode("\n", $textParts), $response->structuredContent, $response->explicitNullStructuredContent);

        // If there is no text content but details exists, the converter
        // will fall back to stringifying details (buildToolMessages).
        // Cap that fallback so no raw details reach the LLM.
        if ('' === $combinedText && null !== $response->details) {
            $detailsText = $this->stringify($response->details);
            if ('' !== $detailsText) {
                $combinedText = $detailsText;
            }
        }

        // No text or details to cap — pass through unchanged.
        if ('' === $combinedText) {
            return $message;
        }

        // Apply the same path/category decision as the primary processor so
        // document-style tools (read .md, hatfield_docs read, fork/subagent/
        // agent_retrieve) are not recapped at the lower defaultCap.
        $arguments = \is_array($message->metadata['arguments'] ?? null)
            ? $message->metadata['arguments']
            : [];
        $path = $this->outputCap->resolveCapPath(
            $message->toolName,
            $arguments,
            $response->isError,
        );

        // Apply capping with a structured result.
        $capResult = $this->outputCap->capIfNeeded($combinedText, $runId, $path);

        if (null === $capResult) {
            // Text fits within the applicable cap — pass through unchanged.
            return $message;
        }

        // Build context-aware notice: read tools get original-path guidance,
        // generic tools use the default saved-artifact inspection notice.
        $noticeText = $this->outputCap->buildContextualNotice(
            $message->toolName,
            $arguments,
            $capResult,
        );

        // Build new content: a text part with the capped notice,
        // plus all preserved non-text parts (image_refs).
        $newContent = [['type' => 'text', 'text' => $noticeText]];
        foreach ($nonTextParts as $part) {
            $newContent[] = $part;
        }

        // Canonical tool_result_replace requires a nonblank toolCallId. Fail clearly
        // rather than synthesizing 'none' or soft-compat IDs.
        $toolCallId = $message->toolCallId;
        if (null === $toolCallId || '' === trim($toolCallId)) {
            throw new \InvalidArgumentException('OutputCapLlmTransformHook cannot emit tool_result_replace without a nonblank toolCallId on the tool-role message.');
        }

        // Build a generic model notification for downstream consumers
        // (agent message history preserves exact model-facing text).
        // Stable ID from tool_call_id + cap + original content hash so repeated
        // transforms of the same oversized message share a content identity.
        // TUI projection uses event seq to show each occurrence. The ID does NOT
        // include savedPath or noticeText, both of which vary per invocation.
        $notificationId = hash('sha256', implode('|', [
            $toolCallId,
            'output_cap',
            (string) $capResult->cap,
            hash('sha256', $combinedText),
        ]));

        $notification = new ModelNotificationDTO(
            id: $notificationId,
            source: 'output_cap',
            kind: 'output_capped',
            severity: 'warning',
            delivery: 'tool_result_replace',
            text: $noticeText,
            toolCallId: $toolCallId,
            toolName: $message->toolName,
            metadata: [
                'cap' => $capResult->cap,
                'char_count' => $capResult->charCount,
                'token_estimate' => $capResult->tokenEstimate,
                'saved_path' => $capResult->savedPath,
            ],
        );
        /** @var array<string, mixed> $notificationArray */
        $notificationArray = $this->serializer->normalize($notification, null, [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);

        // Attach the generic notification to both metadata (for the model history)
        // and details (so downstream skip detection works on re-capping).
        $metadata = $message->metadata;
        $metadata['model_notifications'] = [$notificationArray];

        $response = $message->toolResponse;
        if (!$response instanceof ToolResult) {
            return $message;
        }
        $details = \is_array($response->details) ? $response->details : [];
        $existing = \is_array($details['model_notifications'] ?? null)
            ? $details['model_notifications']
            : [];
        $existing[] = $notificationArray;
        $details['model_notifications'] = $existing;

        return new AgentMessage(
            role: $message->role,
            content: [],
            timestamp: $message->timestamp,
            name: $message->name,
            toolCallId: $message->toolCallId,
            toolName: $message->toolName,
            toolResponse: new ToolResult($response->toolCallId, $response->toolName, $newContent, $details, $response->isError),
            metadata: $metadata,
        );
    }

    private function stringify(mixed $value): string
    {
        if (\is_string($value)) {
            return $value;
        }

        $encoded = json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return false === $encoded ? '{}' : $encoded;
    }

    /**
     * Check whether any notification in the list uses delivery=tool_result_replace.
     *
     * @param list<mixed>|array<int|string, mixed>|null $notifications
     */
    private function hasDeliveryToolResultReplace(?array $notifications): bool
    {
        if (null === $notifications || [] === $notifications) {
            return false;
        }

        /** @var list<ModelNotificationDTO> $typed */
        $typed = $this->serializer->denormalize($notifications, ModelNotificationDTO::class.'[]');
        foreach ($typed as $notif) {
            if ('tool_result_replace' === $notif->delivery) {
                return true;
            }
        }

        return false;
    }
}
