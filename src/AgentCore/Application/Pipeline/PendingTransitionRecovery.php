<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Pipeline;

use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;

/** Under the owner lock, finish only the bytes SQLite committed. Never replay SQL or sends. */
final readonly class PendingTransitionRecovery
{
    public function __construct(
        private PreparedTransitionEventStoreInterface $store,
        private ActiveRunContextInterface $registry,
        private ApplicationDbTransactionInterface $transactions,
    ) {
    }

    public function recover(string $runId): void
    {
        $pending = $this->store->verifiedPendingTransition($runId);
        if (null === $pending) {
            return;
        }
        if ($pending->runId !== $runId) {
            throw new \RuntimeException('Pending transition run identity mismatch.');
        }
        // A database error is not a negative decision. Leave all evidence in place.
        $committed = $this->transactions->committedTransition($runId) === $pending->identity;
        try {
            $this->store->finalizeVerifiedTransition($runId, $pending, $committed);
        } finally {
            // Rebuild from the published cut, even if a publication listener failed.
            $this->registry->release($runId);
        }
    }
}
