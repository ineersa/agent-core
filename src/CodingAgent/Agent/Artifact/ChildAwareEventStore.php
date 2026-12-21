<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Artifact;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Session\SessionRunEventStore;

/**
 * Child-aware decorator for EventStoreInterface that delegates between parent-scoped and
 * child-scoped stores transparently.
 *
 * For parent (top-level) run IDs, delegates to SessionRunEventStore.
 * For child agent run IDs, creates per-instance AgentChildRunEventStore
 * and delegates to it.
 *
 * Child run location uses AgentChildRunDirectory. Existing canonical sessions
 * are remembered as parents, so each commit phase does not repeat discovery.
 */
final class ChildAwareEventStore implements PreparedTransitionEventStoreInterface, RunHistorySourceProviderInterface
{
    /** @var array<string, AgentChildRunEventStore> agentRunId → store */
    private array $childStores = [];

    /** @var array<string, true> canonical session IDs confirmed in the session table */
    private array $parentRuns = [];

    public function __construct(
        private readonly EventStoreInterface $parentStore,
        private readonly AgentChildRunEventStoreFactory $childStoreFactory,
        private readonly AgentChildRunDirectory $childRunDirectory,
        private readonly HatfieldSessionStore $sessions,
    ) {
    }

    public function appendTransition(array $events, int $predecessorSeq): array
    {
        $store = $this->resolveChildStore($events[0]->runId) ?? $this->parentStore;
        if (!$store instanceof PreparedTransitionEventStoreInterface) {
            throw new \LogicException('Configured canonical store lacks transition preparation.');
        }

        return $store->appendTransition($events, $predecessorSeq);
    }

    public function verifiedPendingTransition(string $runId): ?VerifiedTransitionDTO
    {
        $store = $this->resolveChildStore($runId) ?? $this->parentStore;
        if (!$store instanceof PreparedTransitionEventStoreInterface) {
            throw new \LogicException('Configured canonical store lacks transition preparation.');
        }

        return $store->verifiedPendingTransition($runId);
    }

    public function verifiedPendingBatch(string $runId, VerifiedTransitionDTO $verified): array
    {
        $store = $this->resolveChildStore($runId) ?? $this->parentStore;
        if (!$store instanceof PreparedTransitionEventStoreInterface) {
            throw new \LogicException('Configured canonical store lacks transition preparation.');
        }

        return $store->verifiedPendingBatch($runId, $verified);
    }

    public function finalizeVerifiedTransition(string $runId, VerifiedTransitionDTO $verified, bool $committed): void
    {
        $store = $this->resolveChildStore($runId) ?? $this->parentStore;
        if (!$store instanceof PreparedTransitionEventStoreInterface) {
            throw new \LogicException('Configured canonical store lacks transition preparation.');
        }
        $store->finalizeVerifiedTransition($runId, $verified, $committed);
    }

    public function assertVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        $store = $this->resolveChildStore($runId) ?? $this->parentStore;
        if (!$store instanceof PreparedTransitionEventStoreInterface) {
            throw new \LogicException('Configured canonical store lacks transition preparation.');
        }
        $store->assertVerifiedTransition($runId, $verified);
    }

    public function assertTransitionReady(string $runId): void
    {
        $store = $this->resolveChildStore($runId) ?? $this->parentStore;
        if (!$store instanceof PreparedTransitionEventStoreInterface) {
            throw new \LogicException('Configured canonical store lacks transition preparation.');
        }
        $store->assertTransitionReady($runId);
    }

    public function historySource(string $runId): RunHistorySourceDTO
    {
        $child = $this->resolveChildStore($runId);
        if (null !== $child) {
            return $child->historySource();
        }
        if (!$this->parentStore instanceof SessionRunEventStore) {
            throw new \LogicException('Indexed replay requires the configured canonical session store.');
        }

        return $this->parentStore->historySource($runId);
    }

    public function latestSequenceFor(string $runId): ?int
    {
        $childStore = $this->resolveChildStore($runId);
        if (null !== $childStore) {
            return $childStore->latestSequenceFor($runId);
        }

        return $this->parentStore->latestSequenceFor($runId);
    }

    public function firstFor(string $runId): ?RunEvent
    {
        $childStore = $this->resolveChildStore($runId);
        if (null !== $childStore) {
            return $childStore->firstFor($runId);
        }

        return $this->parentStore->firstFor($runId);
    }

    public function rangeFor(string $runId, int $startSeq, int $endSeq): iterable
    {
        $childStore = $this->resolveChildStore($runId);
        if (null !== $childStore) {
            return $childStore->rangeFor($runId, $startSeq, $endSeq);
        }

        return $this->parentStore->rangeFor($runId, $startSeq, $endSeq);
    }

    public function reverseFor(string $runId): iterable
    {
        $childStore = $this->resolveChildStore($runId);
        if (null !== $childStore) {
            return $childStore->reverseFor($runId);
        }

        return $this->parentStore->reverseFor($runId);
    }

    public function allFor(string $runId): array
    {
        $childStore = $this->resolveChildStore($runId);
        if (null !== $childStore) {
            return $childStore->allFor($runId);
        }

        return $this->parentStore->allFor($runId);
    }

    /**
     * Resolve a child store for the given agentRunId, or null when the
     * run is not a known child run.
     */
    private function resolveChildStore(string $runId): ?AgentChildRunEventStore
    {
        if (isset($this->childStores[$runId])) {
            return $this->childStores[$runId];
        }
        if (isset($this->parentRuns[$runId])) {
            return null;
        }

        // Child run IDs are UUIDs, so an existing session row is never a child.
        // Only the canonical numeric spelling names that row ("01" may be a
        // child ID). Unknown runs are not remembered: another process may
        // reserve them as children later.
        if ((string) (int) $runId === $runId && $this->sessions->exists($runId)) {
            $this->parentRuns[$runId] = true;

            return null;
        }

        $entry = $this->childRunDirectory->locate($runId);
        if (null === $entry) {
            return null;
        }

        $store = $this->childStoreFactory->create(
            parentRunId: $entry->parentRunId,
            agentRunId: $entry->agentRunId,
            artifactId: $entry->artifactId,
        );

        $this->childStores[$runId] = $store;

        return $store;
    }
}
