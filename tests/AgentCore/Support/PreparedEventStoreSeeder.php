<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Support;

use Ineersa\AgentCore\Application\Pipeline\LocalMetadataCoordinator;
use Ineersa\AgentCore\Application\Pipeline\TransitionPlanFactory;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Psr\Container\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Test-only seeding through the supported prepared-transition API.
 * Finalizes each write with the verified transition identity so later
 * production commits do not see leftover intent.
 */
final class PreparedEventStoreSeeder
{
    public static function append(PreparedTransitionEventStoreInterface $store, RunEvent $event): RunEvent
    {
        return self::appendMany($store, [$event])[0];
    }

    /**
     * @param list<RunEvent> $events
     *
     * @return list<RunEvent>
     */
    public static function appendMany(PreparedTransitionEventStoreInterface $store, array $events): array
    {
        if ([] === $events) {
            return [];
        }

        $runId = $events[0]->runId;
        foreach ($events as $event) {
            if ($event->runId !== $runId) {
                throw new \InvalidArgumentException('PreparedEventStoreSeeder requires one run identity.');
            }
        }

        $persisted = $store->appendTransition($events, $store->latestSequenceFor($runId) ?? 0);
        $pending = $store->verifiedPendingTransition($runId);
        if (null === $pending) {
            throw new \RuntimeException('PreparedEventStoreSeeder requires a verified pending transition.');
        }
        $store->finalizeVerifiedTransition($runId, $pending, true);

        return $persisted;
    }

    /** Simulate process loss immediately after the real metadata transaction.
     * @param list<RunEvent> $events
     * @param list<object>   $actions
     */
    public static function commitBeforePublication(ContainerInterface $container, string $runId, int $predecessor, array $events, array $actions = []): void
    {
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        if ([] !== $events) {
            $store->appendTransition($events, $predecessor);
            $pending = $store->verifiedPendingTransition($runId);
        } else {
            $pending = new VerifiedTransitionDTO(Uuid::v7()->toRfc4122(), $runId, [], $predecessor);
        }
        $plan = $container->get(TransitionPlanFactory::class)->create($runId, $pending, [], $actions);
        $container->get(LocalMetadataCoordinator::class)->apply($plan, static fn () => null);
    }
}
