<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

final class CountingLockStore implements PersistingStoreInterface
{
    public int $held = 0;
    public int $peak = 0;

    public function __construct(private readonly PersistingStoreInterface $inner)
    {
    }

    public function save(Key $key): void
    {
        $alreadyHeld = $this->inner->exists($key);
        $this->inner->save($key);
        if (!$alreadyHeld) {
            $this->peak = max($this->peak, ++$this->held);
        }
    }

    public function delete(Key $key): void
    {
        $held = $this->inner->exists($key);
        $this->inner->delete($key);
        if ($held) {
            --$this->held;
        }
    }

    public function exists(Key $key): bool
    {
        return $this->inner->exists($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->inner->putOffExpiration($key, $ttl);
    }
}
