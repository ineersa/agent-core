<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolResultProcessorInterface;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/**
 * Promotes extension-handler cancelled/timed_out control flags into ToolResult details.
 *
 * Only extension-owned structured outcomes can promote these flags. The flags
 * support cancellation arbitration without changing the payload or error status.
 */
final readonly class ExtensionToolControlFlagToolResultProcessor implements ToolResultProcessorInterface
{
    public function __construct(
        private ToolRegistryInterface $toolRegistry,
    ) {
    }

    public function process(ToolResult $result, ToolCall $toolCall): ToolResult
    {
        $definition = $this->toolRegistry->toolDefinition($toolCall->toolName);
        if (null === $definition || null === $definition->extensionOwnerClass) {
            return $result;
        }

        $details = \is_array($result->details) ? $result->details : [];
        $rawResult = $result->structuredContent;
        if (!\is_array($rawResult)) {
            return $result;
        }

        $cancelled = true === ($rawResult['cancelled'] ?? false);
        $timedOut = true === ($rawResult['timed_out'] ?? false);
        if (!$cancelled && !$timedOut) {
            return $result;
        }

        // When deadline and run-cancel race, also surface cancelled so pre-existing
        // ToolExecutor post-invoke arbitration preserves the handler-owned timed_out map.
        if ($timedOut && !$cancelled && $this->isCancellationRequested($toolCall)) {
            $cancelled = true;
        }

        $promoted = $details;
        if ($cancelled) {
            $promoted['cancelled'] = true;
        }
        if ($timedOut) {
            $promoted['timed_out'] = true;
        }

        // Do not promote timeout_seconds or message — structuredContent already preserves
        // the documented handler outcome; ToolExecutor owns ambient timeout metadata.

        return new ToolResult(
            toolCallId: $result->toolCallId,
            toolName: $result->toolName,
            content: $result->content,
            details: $promoted,
            isError: $result->isError,
            structuredContent: $result->structuredContent,
            explicitNullStructuredContent: $result->explicitNullStructuredContent,
        );
    }

    private function isCancellationRequested(ToolCall $toolCall): bool
    {
        $token = $toolCall->context['cancel_token'] ?? null;

        return $token instanceof CancellationTokenInterface && $token->isCancellationRequested();
    }
}
