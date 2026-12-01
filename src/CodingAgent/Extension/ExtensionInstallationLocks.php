<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\CodingAgent\Extension\Exception\ExtensionUpdateException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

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
        $locks = $this->acquireLocks($roots, $exclusive);
        try {
            return $operation();
        } finally {
            unset($locks); // Symfony locks auto-release when their last reference is dropped.
        }
    }

    /** @param list<string> $roots
     * @return list<LockInterface>
     */
    private function acquireLocks(array $roots, bool $exclusive): array
    {
        // All participants take locks in the same order, with one budget for
        // the whole operation, independent of the number of roots.
        $roots = array_values(array_unique($roots));
        sort($roots, \SORT_STRING);
        $deadline = (float) $this->clock->now()->format('U.u') + 60;
        $locks = [];
        foreach ($roots as $root) {
            $lock = $this->lockFactory->createLock('hatfield-extension-update-'.hash('sha256', $root), ttl: null);
            while (true) {
                $remaining = $deadline - (float) $this->clock->now()->format('U.u');
                if ($remaining <= 0) {
                    throw new ExtensionUpdateException('Timed out waiting for the extension installation lock in '.$root);
                }
                if ($exclusive ? $lock->acquire() : $lock->acquireRead()) {
                    $locks[] = $lock;
                    break;
                }
                // Flock's blocking acquisition has no timeout; yield between probes.
                $this->clock->sleep(min(0.1, $remaining));
            }
        }
        clearstatcache(true);

        return $locks;
    }
}
