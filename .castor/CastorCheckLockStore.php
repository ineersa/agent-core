<?php

declare(strict_types=1);

namespace CastorTasks;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * Symfony Lock store for the `castor check` lock: flock on a file opened close-on-exec.
 *
 * FlockStore opens its file without close-on-exec, so every process a check starts
 * inherits the locked open file description and holds the lock after the check
 * exits: one leaked test process blocked every later check of the repository.
 * Here only the check holds it, and the lane leaders it hands the handle to
 * explicitly ({@see castor_check_lane_spawn()}), so lanes still hold the lock when
 * the check dies before them.
 *
 * The file is the one FlockStore uses for the same resource, so a check from a
 * checkout that still uses FlockStore and one that uses this store exclude each other.
 */
final class CastorCheckLockStore implements PersistingStoreInterface
{
    /** @var array<string, resource> locked handles by resource name */
    private static array $held = [];

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * The handle this process holds the lock through, for lane leaders to keep.
     *
     * @return resource|null
     */
    public static function heldHandle(string $resource): mixed
    {
        return self::$held[$resource] ?? null;
    }

    public function save(Key $key): void
    {
        if ($key->hasState(self::class)) {
            return;
        }

        $path = $this->path((string) $key);
        // 'e' opens with O_CLOEXEC: no child gets the descriptor unless it is passed on purpose.
        $handle = @fopen($path, 'ceb');
        if (false === $handle) {
            throw new LockStorageException(\sprintf('Unable to open the castor check lock file "%s": %s', $path, error_get_last()['message'] ?? 'unknown error'));
        }
        if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
            fclose($handle);

            throw new LockConflictedException();
        }

        $key->setState(self::class, $handle);
        $key->markUnserializable();
        self::$held[(string) $key] = $handle;
    }

    public function delete(Key $key): void
    {
        if (!$key->hasState(self::class)) {
            return;
        }

        $handle = $key->getState(self::class);
        flock($handle, \LOCK_UN);
        fclose($handle);
        $key->removeState(self::class);
        unset(self::$held[(string) $key]);
    }

    public function exists(Key $key): bool
    {
        return $key->hasState(self::class);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        // flock does not expire.
    }

    /** FlockStore's file name for the resource, so both stores lock the same inode. */
    private function path(string $resource): string
    {
        return \sprintf(
            '%s/sf.%s.%s.lock',
            $this->directory,
            substr((string) preg_replace('/[^a-z0-9\._-]+/i', '-', $resource), 0, 50),
            strtr(substr(base64_encode(hash('sha256', $resource, true)), 0, 7), '/', '_'),
        );
    }
}
