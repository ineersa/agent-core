<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Handler;

use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolResult;

/**
 * Maps tool execution outcomes to the canonical ToolCallResult envelope.
 *
 * Each outcome retains its authorized invocation identity. A suspension settles
 * that invocation; a human answer authorizes a new invocation for the same
 * logical tool call, so its later outcome cannot collide with the suspension.
 */
final class ToolCallResultFactory
{
    public const string SYNTHETIC_USER_CANCEL_MESSAGE = 'Tool execution cancelled by user.';

    public static function syntheticCancelledToolResult(
        string $runId,
        int $turnNo,
        string $stepId,
        string $toolCallId,
        string $toolName,
        int $orderIndex,
    ): ToolCallResult {
        $cancelMessage = self::SYNTHETIC_USER_CANCEL_MESSAGE;

        return new ToolCallResult(
            runId: $runId,
            turnNo: $turnNo,
            stepId: $stepId,
            attempt: 1,
            idempotencyKey: hash('sha256', \sprintf('cancel-%s-%s', $runId, $toolCallId)),
            toolCallId: $toolCallId,
            orderIndex: $orderIndex,
            result: new ToolResult($toolCallId, $toolName, [['type' => 'text', 'text' => $cancelMessage]], isError: true),
            toolName: $toolName,
            isError: true,
            error: [
                'type' => 'cancelled',
                'message' => $cancelMessage,
            ],
        );
    }

    /**
     * Owner-prepared deferred correlation fields from an ExecuteToolCall envelope.
     */
    public static function correlationFromExecuteToolCall(ExecuteToolCall $call, string $deferredId): DeferredToolCompletionCorrelation
    {
        return new DeferredToolCompletionCorrelation(
            deferredId: $deferredId,
            runId: $call->runId(),
            turnNo: $call->turnNo(),
            stepId: $call->stepId(),
            attempt: $call->attempt(),
            idempotencyKey: $call->idempotencyKey(),
            toolCallId: $call->toolCallId,
            toolName: $call->toolName,
            arguments: $call->args,
            orderIndex: $call->orderIndex,
            toolIdempotencyKey: $call->toolIdempotencyKey,
            mode: $call->mode,
            timeoutSeconds: $call->timeoutSeconds,
            argSchema: $call->argSchema,
            toolsRef: $call->toolsRef,
        );
    }

    public static function fromExecuteToolCallAndToolResult(ExecuteToolCall $message, ToolResult|\JsonSerializable $toolResult, ToolResponseRegistry $registry): ToolCallResult
    {
        $details = $toolResult instanceof ToolResult && \is_array($toolResult->details) ? $toolResult->details : [];
        $toolIdempotencyKey = \is_string($details['tool_idempotency_key'] ?? null)
            ? $details['tool_idempotency_key']
            : $message->toolIdempotencyKey;
        $error = null;
        if ($toolResult instanceof ToolResult && $toolResult->isError && true === ($details['cancelled'] ?? false)) {
            $error = [
                'type' => 'cancelled',
                'message' => (string) ($toolResult->content[0]['text'] ?? 'Tool execution cancelled.'),
            ];
            if (isset($details['retryable'])) {
                $error['retryable'] = $details['retryable'];
            }
            if (\array_key_exists('hint', $details)) {
                $error['hint'] = $details['hint'];
            }
        }

        return (new ToolCallResult(
            runId: $message->runId(),
            turnNo: $message->turnNo(),
            stepId: $message->stepId(),
            attempt: $message->attempt(),
            idempotencyKey: $message->idempotencyKey(),
            toolCallId: $message->toolCallId,
            orderIndex: $message->orderIndex,
            result: $toolResult,
            isError: $registry->isError($toolResult),
            toolName: $message->toolName,
            arguments: $message->args,
            mode: $message->mode,
            toolIdempotencyKey: $toolIdempotencyKey,
            error: $error,
        ))->finalized();
    }

    /**
     * Map a typed non-terminal human-input suspension into the existing ToolCallResult envelope.
     *
     * Invariant: the PendingHumanInputRequestDTO produced by ToolExecutor/toolbox is preserved
     * raw — no payload rewrite, no continuation_ref backfill, no string kind router. Correlation
     * (run/turn/step/toolCall) lives on the envelope; `$pendingHumanInput` alone marks the
     * non-terminal variant for ToolCallResultHandler admission.
     *
     * The question identity stays in the typed request; the envelope identifies its invocation.
     */
    public static function fromExecuteToolCallAndHumanInputSuspension(
        ExecuteToolCall $message,
        ToolExecutionHumanInputSuspension $suspension,
    ): ToolCallResult {
        return (new ToolCallResult(
            runId: $message->runId(),
            turnNo: $message->turnNo(),
            stepId: $message->stepId(),
            attempt: $message->attempt(),
            idempotencyKey: $message->idempotencyKey(),
            toolCallId: $message->toolCallId,
            orderIndex: $message->orderIndex,
            result: null,
            isError: false,
            error: null,
            pendingHumanInput: $suspension->request,
        ))->finalized();
    }

    public static function fromExecuteToolCallAndThrowable(ExecuteToolCall $message, \Throwable $exception): ToolCallResult
    {
        $errorType = $exception::class;
        $details = [
            'error_type' => $errorType,
        ];

        if ($exception instanceof ToolCallException) {
            $details['retryable'] = $exception->retryable();
            $details['hint'] = $exception->hint();
        }

        $error = [
            'type' => $errorType,
            'message' => $exception->getMessage(),
        ];
        if ($exception instanceof ToolCallException) {
            $error['retryable'] = $exception->retryable();
            $error['hint'] = $exception->hint();
        }

        return (new ToolCallResult(
            runId: $message->runId(),
            turnNo: $message->turnNo(),
            stepId: $message->stepId(),
            attempt: $message->attempt(),
            idempotencyKey: $message->idempotencyKey(),
            toolCallId: $message->toolCallId,
            orderIndex: $message->orderIndex,
            result: new ToolResult($message->toolCallId, $message->toolName, [['type' => 'text', 'text' => $exception->getMessage()]], $details, true),
            toolName: $message->toolName,
            arguments: $message->args,
            mode: $message->mode,
            toolIdempotencyKey: $message->toolIdempotencyKey,
            isError: true,
            error: $error,
        ))->finalized();
    }

    /**
     * @param array<int, array<string, mixed>> $content
     * @param array<string, mixed>|null        $details
     * @param array<string, mixed>|null        $error
     */
    public static function fromDeferredCorrelationAndCompletion(
        DeferredToolCompletionCorrelation $correlation,
        array $content,
        ?array $details = null,
        bool $isError = false,
        ?array $error = null,
        mixed $structuredContent = null,
        bool $explicitNullStructuredContent = false,
    ): ToolCallResult {
        return (new ToolCallResult(
            runId: $correlation->runId,
            turnNo: $correlation->turnNo,
            stepId: $correlation->stepId,
            attempt: $correlation->attempt,
            // Publish against the authorized invocation identity captured at deferred registration.
            idempotencyKey: $correlation->idempotencyKey,
            toolCallId: $correlation->toolCallId,
            orderIndex: $correlation->orderIndex,
            result: new ToolResult($correlation->toolCallId, $correlation->toolName, $content, $details, $isError, $structuredContent, $explicitNullStructuredContent),
            toolName: $correlation->toolName,
            arguments: $correlation->arguments,
            mode: $correlation->mode,
            toolIdempotencyKey: \is_string($details['tool_idempotency_key'] ?? null) ? $details['tool_idempotency_key'] : $correlation->toolIdempotencyKey,
            isError: $isError,
            error: $error,
        ))->finalized();
    }
}
