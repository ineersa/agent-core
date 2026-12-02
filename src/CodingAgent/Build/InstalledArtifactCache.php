<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Build;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;

/** Lifetime locks live outside removable identities and are never unlinked. */
final class InstalledArtifactCache
{
    public function root(): string
    {
        $override = getenv('HATFIELD_CACHE_DIR');
        if (false !== $override && '' !== $override) {
            $cwd = getenv('HATFIELD_CWD');

            return Path::makeAbsolute($override, (string) (false !== $cwd && '' !== $cwd ? $cwd : getcwd()));
        }
        foreach (['XDG_CACHE_HOME' => '/hatfield', 'HOME' => '/.cache/hatfield'] as $name => $suffix) {
            $value = getenv($name);
            if (false === $value || '' === $value) {
                continue;
            }
            if (!Path::isAbsolute($value)) {
                throw new \RuntimeException($name.' must be an absolute path for installed Hatfield cache resolution, got "'.$value.'".');
            }

            return rtrim($value, '/').$suffix;
        }
        throw new \RuntimeException('Unable to determine installed Hatfield cache root: set HATFIELD_CACHE_DIR, XDG_CACHE_HOME, or HOME.');
    }

    public function acquireCache(string $root, string $environment, string $identity): SharedLockInterface
    {
        $lock = $this->lock($root.'/.locks', $identity);
        $lock->acquireRead(true);
        // Cleanup may have finished just before our shared acquisition. Recreate
        // only AFTER acquiring protection, never before waiting for the collector.
        (new Filesystem())->mkdir($root.'/'.$environment.'/'.$identity);

        return $lock;
    }

    public function acquireArtifact(string $artifact): ?SharedLockInterface
    {
        $resolved = realpath($artifact);
        $artifact = false !== $resolved ? $resolved : $artifact;
        if ('.hatfield-versions' !== basename(\dirname($artifact)) || !preg_match('/^[a-f0-9]{64}$/D', basename($artifact))) {
            return null;
        }
        // Install-local lock namespace: independent of HOME, cache override and
        // environment, so a process using another cache root still protects code.
        $lock = $this->lock(\dirname($artifact).'/.locks', $this->identity($artifact));
        $lock->acquireRead(true);

        return $lock;
    }

    private function identity(string $artifact): string
    {
        $path = realpath($artifact);
        $hash = hash_file('sha256', $artifact);
        if (false === $path || false === $hash) {
            throw new \RuntimeException('Unable to resolve or hash installed artifact: '.$artifact);
        }

        return $hash.'-'.hash('sha256', $path);
    }

    public function cleanup(string $root, ?string $installDirectory = null): void
    {
        if (is_dir($root)) {
            $root = $this->resolvedRoot($root);
            foreach (new \DirectoryIterator($root) as $environment) {
                if ($environment->isDot() || !$environment->isDir() || $environment->isLink() || str_starts_with($environment->getFilename(), '.')) {
                    continue;
                }
                foreach (new \DirectoryIterator($environment->getPathname()) as $entry) {
                    if (!preg_match('/^[a-f0-9]{64}-[a-f0-9]{64}$/D', $entry->getFilename()) || !$entry->isDir() || $entry->isLink()) {
                        continue;
                    }
                    $lock = $this->lock($root.'/.locks', $entry->getFilename());
                    if (!$lock->acquire()) {
                        continue;
                    }
                    try {
                        // Legacy caches have no holder: the first cleanup assumes
                        // pre-lock sessions were restarted; they are NOT protected.
                        $this->removeContained($root, $entry->getPathname());
                    } finally {
                        $lock->release();
                    }
                }
            }
        }
        if (null !== $installDirectory && is_dir($installDirectory.'/.hatfield-versions')) {
            $this->cleanupArtifacts($installDirectory);
        }
    }

    private function cleanupArtifacts(string $installDirectory): void
    {
        $installDirectory = $this->resolvedRoot($installDirectory);
        $root = $this->resolvedRoot($installDirectory.'/.hatfield-versions');
        foreach (new \DirectoryIterator($root) as $entry) {
            if (!$entry->isFile() || $entry->isLink() || !preg_match('/^[a-f0-9]{64}$/D', $entry->getFilename())) {
                continue;
            }
            $path = $entry->getPathname();
            if (hash_file('sha256', $path) !== $entry->getFilename()) {
                continue; // Unknown/corrupt files are not ours to delete.
            }
            $lock = $this->lock($root.'/.locks', $this->identity($path));
            if (!$lock->acquire()) {
                continue;
            }
            try {
                clearstatcache(true);
                // Retain current AND previous for startup before shared locking.
                // A start spanning two installs is not protected; launching old
                // artifact paths directly is unsupported. No launcher handshake.
                if ($path !== realpath($installDirectory.'/hatfield') && $path !== realpath($root.'/previous')) {
                    $this->removeContained($root, $path);
                }
            } finally {
                $lock->release();
            }
        }
    }

    private function lock(string $directory, string $identity): SharedLockInterface
    {
        $filesystem = new Filesystem();
        $filesystem->mkdir($directory);
        $this->resolvedRoot($directory);

        return (new LockFactory(new FlockStore($directory)))->createLock($identity);
    }

    private function resolvedRoot(string $root): string
    {
        $absolute = Path::makeAbsolute($root, (string) getcwd());
        $resolved = realpath($root);
        if (false === $resolved || $resolved !== $absolute) {
            throw new \RuntimeException('Refusing installed-artifact cleanup through a symlink or unresolved path: '.$root);
        }

        return $resolved;
    }

    private function removeContained(string $root, string $path): void
    {
        clearstatcache(true);
        $resolved = realpath($path);
        if (false === $resolved || $resolved !== $path || !Path::isBasePath($root, $resolved) || $resolved === $root || !$this->hasNoSymlinks($path)) {
            return;
        }
        (new Filesystem())->remove($path);
    }

    private function hasNoSymlinks(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (is_dir($path)) {
            foreach (new \DirectoryIterator($path) as $entry) {
                if (!$entry->isDot() && !$this->hasNoSymlinks($entry->getPathname())) {
                    return false;
                }
            }
        }

        return true;
    }
}
