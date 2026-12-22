<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Handler;

use Ineersa\AgentCore\Domain\Tool\ToolResult;

final class ToolExecutionResultStore
{
    /** @var array<string, ToolResult> */
    private array $resultsByRunToolCall = [];

    public function findByRunToolCall(string $runId, string $toolCallId): ?ToolResult
    {
        return $this->resultsByRunToolCall[$this->runToolCallKey($runId, $toolCallId)] ?? null;
    }

    public function remember(string $runId, string $toolCallId, ToolResult $result): void
    {
        $this->resultsByRunToolCall[$this->runToolCallKey($runId, $toolCallId)] = $result;
    }

    public function releaseCompleted(string $runId, string $toolCallId): void
    {
        unset($this->resultsByRunToolCall[$this->runToolCallKey($runId, $toolCallId)]);
    }

    private function runToolCallKey(string $runId, string $toolCallId): string
    {
        return $runId.'|'.$toolCallId;
    }
}
