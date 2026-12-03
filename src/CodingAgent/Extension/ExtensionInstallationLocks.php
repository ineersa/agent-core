<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\CodingAgent\Extension\Exception\ExtensionUpdateException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final readonly class ExtensionInstallationLocks
{
    public function __construct(private LockFactory $lockFactory, private ClockInterface $clock)
    {
    }

    /**
     * @template T
     *
     * @param list<string>  $roots
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function run(array $roots, bool $exclusive, \Closure $operation): mixed
    {
        clearstatcache(true);
        $roots = array_values(array_filter(array_map(realpath(...), $roots), static fn (string|false $root): bool => false !== $root));
        // All participants take locks in the same order.
        $roots = array_values(array_unique($roots));
        sort($roots, \SORT_STRING);
        $locks = [];
        foreach ($roots as $root) {
            $locks[$root] = $this->lockFactory->createLock('hatfield-extension-update-'.hash('sha256', $root), ttl: null);
        }
        try {
            $this->acquire($locks, $exclusive);

            return $operation();
        } finally {
            // Never rely on destructors: Xdebug's develop mode retains the local
            // variables of caught exceptions, which kept these locks until exit.
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /** @param array<string, SharedLockInterface> $locks */
    private function acquire(array $locks, bool $exclusive): void
    {
        // One budget for the whole operation, independent of the number of roots.
        $deadline = (float) $this->clock->now()->format('U.u') + 60;
        foreach ($locks as $root => $lock) {
            while (true) {
                $remaining = $deadline - (float) $this->clock->now()->format('U.u');
                if ($remaining <= 0) {
                    throw new ExtensionUpdateException('Timed out waiting for the extension installation lock in '.$root);
                }
                if ($exclusive ? $lock->acquire() : $lock->acquireRead()) {
                    break;
                }
                // Flock's blocking acquisition has no timeout; yield between probes.
                $this->clock->sleep(min(0.1, $remaining));
            }
        }
        clearstatcache(true);
    }
}
