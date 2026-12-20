<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Message;

use Ineersa\AgentCore\Contract\CanonicalStartRecordBoundEffectInterface;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;

/**
 * One LLM turn whose input is the canonical history up to and including its
 * `turn_advanced` start record. It carries the operation identity, the exact
 * tools reference, the start record's sequence and exclusive end offset, and
 * the digest of the prepared input, never history content or archive paths.
 *
 * The producer creates it unbound; the canonical store binds it to the record
 * it actually wrote. Only a bound reference may be delivered.
 */
final readonly class ExecuteLlmStepReference extends AbstractAgentBusMessage implements CanonicalStartRecordBoundEffectInterface
{
    public function __construct(
        string $runId,
        int $turnNo,
        string $stepId,
        int $attempt,
        string $idempotencyKey,
        public string $toolsRef,
        public int $digestVersion,
        public string $digest,
        public ?int $startSeq = null,
        public ?int $endOffset = null,
    ) {
        parent::__construct($runId, $turnNo, $stepId, $attempt, $idempotencyKey);
    }

    public function isBoundToCanonicalStartRecord(): bool
    {
        return null !== $this->startSeq && null !== $this->endOffset;
    }

    /** Matches type, run and operation identity and the recorded input, never position alone. */
    public function isCanonicalStartRecord(array $record): bool
    {
        $payload = \is_array($record['payload'] ?? null) ? $record['payload'] : [];

        return RunEventTypeEnum::TurnAdvanced->value === ($record['type'] ?? null)
            && $this->runId() === ($record['run_id'] ?? null)
            && (null === $this->startSeq || $this->startSeq === ($record['seq'] ?? null))
            && $this->idempotencyKey() === ($payload['operation_idempotency_key'] ?? null)
            && $this->turnNo() === ($payload['turn_no'] ?? null)
            && $this->stepId() === ($payload['step_id'] ?? null)
            && $this->attempt() === ($payload['operation_attempt'] ?? null)
            && ['version' => $this->digestVersion, 'digest' => $this->digest, 'tools_ref' => $this->toolsRef] === ($payload['llm_input'] ?? null);
    }

    public function bindCanonicalStartRecord(int $seq, int $endOffset): self
    {
        if ($this->isBoundToCanonicalStartRecord()) {
            throw new \LogicException('LLM input reference is already bound to its start record.');
        }

        return new self($this->runId(), $this->turnNo(), $this->stepId(), $this->attempt(), $this->idempotencyKey(), $this->toolsRef, $this->digestVersion, $this->digest, $seq, $endOffset);
    }
}
