<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Support\Builder;

use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Tool\ToolResult;

/**
 * Builder for ToolCallResult messages in tests.
 *
 * Defaults: runId="run-test", turnNo=1, stepId="step-1", attempt=1,
 * deterministic idempotency key, toolCallId="tool-call-1", orderIndex=0,
 * successful result payload ['tool_name' => 'web_search', 'content' => [['type' => 'text', 'text' => 'ok']]],
 * isError=false, error=null.
 *
 * @phpstan-type ErrorPayload array<string, mixed>|null
 */
final class ToolCallResultBuilder
{
    private string $runId = 'run-test';
    private int $turnNo = 1;
    private string $stepId = 'step-1';
    private int $attempt = 1;
    private ?string $idempotencyKey = null;
    private string $toolCallId = 'tool-call-1';
    private int $orderIndex = 0;

    private ?ToolResult $result;

    private string $toolName = 'web_search';
    private array $arguments = [];
    private bool $standalone = false;
    private ?string $mode = null;
    private ?string $toolIdempotencyKey = null;

    private bool $isError = false;

    /** @var ErrorPayload */
    private ?array $error = null;

    private function __construct()
    {
        $this->result = new ToolResult('', 'web_search', [['type' => 'text', 'text' => 'ok']]);
    }

    /**
     * Create a builder with success defaults.
     */
    public static function success(string $runId = 'run-test'): self
    {
        return (new self())->withRunId($runId)->withIsError(false);
    }

    /**
     * Create a builder pre-configured for an error result.
     */
    public static function error(string $runId = 'run-test', string $message = 'Tool execution failed'): self
    {
        return (new self())->withRunId($runId)
            ->withIsError(true)
            ->withError(['message' => $message])
            ->withResult(new ToolResult('', 'web_search', [['type' => 'text', 'text' => $message]], isError: true));
    }

    public static function create(string $runId = 'run-test'): self
    {
        return (new self())->withRunId($runId);
    }

    public function withRunId(string $runId): self
    {
        $this->runId = $runId;

        return $this;
    }

    public function withTurnNo(int $turnNo): self
    {
        $this->turnNo = $turnNo;

        return $this;
    }

    public function withStepId(string $stepId): self
    {
        $this->stepId = $stepId;

        return $this;
    }

    public function withIdempotencyKey(string $idempotencyKey): self
    {
        $this->idempotencyKey = $idempotencyKey;

        return $this;
    }

    public function withToolCallId(string $toolCallId): self
    {
        $this->toolCallId = $toolCallId;

        return $this;
    }

    public function withOrderIndex(int $orderIndex): self
    {
        $this->orderIndex = $orderIndex;

        return $this;
    }

    public function withResult(?ToolResult $result, array $arguments = [], bool $standalone = false, ?string $mode = null, ?string $toolIdempotencyKey = null): self
    {
        $this->result = $result;
        $this->toolName = $result?->toolName ?? '';
        $this->arguments = $arguments;
        $this->standalone = $standalone;
        $this->mode = $mode;
        $this->toolIdempotencyKey = $toolIdempotencyKey;

        return $this;
    }

    public function withIsError(bool $isError): self
    {
        $this->isError = $isError;

        return $this;
    }

    /**
     * @param ErrorPayload $error
     */
    public function withError(?array $error): self
    {
        $this->error = $error;

        return $this;
    }

    public function build(): ToolCallResult
    {
        $idempotencyKey = $this->idempotencyKey ?? hash('sha256', \sprintf(
            'tool-result|%s|%s|%s|%d',
            $this->runId,
            $this->toolCallId,
            $this->stepId,
            $this->attempt,
        ));

        return new ToolCallResult(
            runId: $this->runId,
            turnNo: $this->turnNo,
            stepId: $this->stepId,
            attempt: $this->attempt,
            idempotencyKey: $idempotencyKey,
            toolCallId: $this->toolCallId,
            orderIndex: $this->orderIndex,
            result: null === $this->result ? null : new ToolResult(
                $this->toolCallId, $this->result->toolName, $this->result->content, $this->result->details,
                $this->isError, $this->result->structuredContent, $this->result->explicitNullStructuredContent,
            ),
            isError: $this->isError,
            error: $this->error,
            toolName: $this->toolName,
            arguments: $this->arguments,
            mode: $this->mode,
            toolIdempotencyKey: $this->toolIdempotencyKey,
            standalone: $this->standalone,
        );
    }
}
