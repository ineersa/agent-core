<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Handler;

use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolResult;

final class ToolExecutionResultStore
{
    /** @var array<string, ToolResult|\JsonSerializable|DeferredToolCompletionOutcome> */
    private array $resultsByRunToolCall = [];

    /** @var array<string, ToolResult|\JsonSerializable|DeferredToolCompletionOutcome> */
    private array $resultsByToolIdempotency = [];

    public function findByRunToolCall(string $runId, string $toolCallId): ToolResult|\JsonSerializable|DeferredToolCompletionOutcome|null
    {
        return $this->resultsByRunToolCall[$this->runToolCallKey($runId, $toolCallId)] ?? null;
    }

    public function findByToolAndIdempotencyKey(string $toolName, string $toolIdempotencyKey): ToolResult|\JsonSerializable|DeferredToolCompletionOutcome|null
    {
        return $this->resultsByToolIdempotency[$this->toolIdempotencyKey($toolName, $toolIdempotencyKey)] ?? null;
    }

    public function remember(string $runId, string $toolCallId, string $toolName, ?string $toolIdempotencyKey, ToolResult|\JsonSerializable|DeferredToolCompletionOutcome $result): void
    {
        $this->resultsByRunToolCall[$this->runToolCallKey($runId, $toolCallId)] = $result;

        if (null === $toolIdempotencyKey || '' === $toolIdempotencyKey) {
            return;
        }

        $this->resultsByToolIdempotency[$this->toolIdempotencyKey($toolName, $toolIdempotencyKey)] = $result;
    }

    public function releaseCompleted(string $runId, string $toolCallId, string $toolName, ?string $toolIdempotencyKey): void
    {
        unset($this->resultsByRunToolCall[$this->runToolCallKey($runId, $toolCallId)]);

        if (null === $toolIdempotencyKey || '' === $toolIdempotencyKey) {
            return;
        }

        unset($this->resultsByToolIdempotency[$this->toolIdempotencyKey($toolName, $toolIdempotencyKey)]);
    }

    private function runToolCallKey(string $runId, string $toolCallId): string
    {
        return $runId.'|'.$toolCallId;
    }

    private function toolIdempotencyKey(string $toolName, string $toolIdempotencyKey): string
    {
        return $toolName.'|'.$toolIdempotencyKey;
    }
}
