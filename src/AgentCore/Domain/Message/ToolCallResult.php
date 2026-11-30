<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Message;

use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;

/**
 * Canonical tool-worker → run_control envelope.
 *
 * Ordinary completed tool outcomes use `$result` / `$isError`.
 * When `$pendingHumanInput` is non-null this envelope is a typed NON-TERMINAL
 * human-input suspension: it must not be collected as a finished tool result
 * and must not append a tool message or mark pendingToolCalls complete.
 *
 * Pending human input is included in durable worker results so redelivery
 * preserves suspension semantics.
 */
final readonly class ToolCallResult extends AbstractAgentBusMessage
{
    /**
     * @param array<string, mixed>|null $error
     * @param array<string, mixed>      $arguments
     */
    public function __construct(
        string $runId,
        int $turnNo,
        string $stepId,
        int $attempt,
        string $idempotencyKey,
        public string $toolCallId,
        public int $orderIndex,
        public ToolResult|\JsonSerializable|null $result = null,
        public bool $isError = false,
        public ?array $error = null,
        public ?PendingHumanInputRequestDTO $pendingHumanInput = null,
        public string $toolName = '',
        public array $arguments = [],
        public ?string $mode = null,
        public ?string $toolIdempotencyKey = null,
        public bool $standalone = false,
    ) {
        parent::__construct($runId, $turnNo, $stepId, $attempt, $idempotencyKey);
    }

    /** Finalize before dispatch and again on owner admission after PHP deserialization. */
    public function finalized(): self
    {
        $native = $this->result instanceof ToolResult ? $this->result : null;
        $failure = ToolResultText::failureMessage($native?->content)
            ?? ToolResultText::failureMessage($native?->details)
            ?? ToolResultText::failureMessage($native?->structuredContent)
            ?? ToolResultText::failureMessage([$this->toolName, $this->mode, $this->toolIdempotencyKey])
            ?? ToolResultText::failureMessage($this->arguments)
            ?? ToolResultText::failureMessage($this->error)
            ?? ToolResultText::failureMessage($this->pendingHumanInput?->waitingHumanEventPayload())
            ?? ToolResultText::failureMessage($this->pendingHumanInput?->questionId);
        if (null === $failure) {
            return $this;
        }

        return $this->withRepresentationFailure($failure);
    }

    public function withRepresentationFailure(string $failure): self
    {
        $name = ToolResultText::isValid($this->toolName) ? $this->toolName : '';

        return new self(
            $this->runId(), $this->turnNo(), $this->stepId(), $this->attempt(), $this->idempotencyKey(),
            $this->toolCallId, $this->orderIndex,
            new ToolResult($this->toolCallId, $name, [['type' => 'text', 'text' => $failure]], ['retryable' => false], true),
            true, ['message' => $failure, 'retryable' => false], toolName: $name,
            arguments: ToolResultText::isValid($this->arguments) ? $this->arguments : [],
            mode: ToolResultText::isValid($this->mode) ? $this->mode : null,
            toolIdempotencyKey: ToolResultText::isValid($this->toolIdempotencyKey) ? $this->toolIdempotencyKey : null,
            standalone: $this->standalone,
        );
    }

    public function isHumanInputSuspension(): bool
    {
        return null !== $this->pendingHumanInput;
    }
}
