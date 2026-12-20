<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract;

/**
 * An effect that names one record of its own transition. The canonical store
 * binds it to that record's allocated sequence and exclusive end offset while
 * staging the append, before the transition work is encoded.
 */
interface CanonicalStartRecordBoundEffectInterface
{
    public function runId(): string;

    public function isBoundToCanonicalStartRecord(): bool;

    /** @param array<string, mixed> $record one staged canonical record as decoded from the archive */
    public function isCanonicalStartRecord(array $record): bool;

    public function bindCanonicalStartRecord(int $seq, int $endOffset): self;
}
