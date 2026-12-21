<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;

/** Commit local state, publish the exact staged suffix, then release external work. */
final readonly class TransitionFinalizer
{
    public function __construct(
        private PreparedTransitionEventStoreInterface $store,
        private StepDispatcher $dispatcher,
        private LocalMetadataCoordinator $localMetadata,
        private TransitionPlanFactory $plans,
        private RunLockManager $locks,
        private RunTracer $tracer,
    ) {
    }

    /**
     * @param list<object>     $effects
     * @param list<object>     $actions
     * @param callable(): void $publishContext
     */
    public function complete(string $runId, VerifiedTransitionDTO $verified, array $effects, array $actions, callable $publishContext): void
    {
        $plan = $this->plans->create($runId, $verified, $effects, $actions);
        if ([] !== $verified->eventSequences) {
            $this->store->assertVerifiedTransition($runId, $verified);
        }
        $this->probe('local_metadata', $runId, fn () => $this->localMetadata->apply($plan, $publishContext));
        if ([] !== $verified->eventSequences) {
            $this->probe('canonical_finalize', $runId, fn () => $this->store->finalizeVerifiedTransition($runId, $verified, true));
        }
        // No transport send belongs to the SQL decision or blocks the owner lock.
        $this->locks->afterRelease($runId, function () use ($plan): void {
            // An observation wakeup can fail after the decision is irrevocable.
            // Keep the original failure (including correlated repair failures),
            // but never strand independent execution behind that failed send.
            try {
                $this->probe('coordination', $plan->runId, fn () => $this->dispatcher->dispatchCoordinationActions($plan->syncActions, $plan->verified));
            } finally {
                $this->probe('effects_after_release', $plan->runId, fn () => $this->dispatcher->dispatchEffects($plan->messages));
            }
        });
    }

    /** @param callable(): void $operation */
    private function probe(string $phase, string $runId, callable $operation): void
    {
        $this->tracer->inSpan('latency_probe.finalize.'.$phase, ['latency_probe' => true, 'run_id' => $runId], $operation);
    }
}
