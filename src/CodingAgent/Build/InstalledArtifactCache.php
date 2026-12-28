<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Build;

use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

/** Lifetime locks and publication coordination stay outside removable identities. */
final class InstalledArtifactCache
{
    private const string IDENTITY = '/^[a-f0-9]{64}-[a-f0-9]{64}$/D';
    private const string VERSION = '/^[a-f0-9]{64}(?:\.phar)?$/D';
    private const string VERSION_LINK = '#^\.hatfield-versions/[a-f0-9]{64}(?:\.phar)?$#D';
    private const string PART = '/^part-[a-f0-9]{40}\.tmp$/D';

    /** @var list<array{action: string, path: string, identity: string, reason: string}> */
    private array $events = [];

    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly SettingsPathResolver $settingsPaths = new SettingsPathResolver(''),
    ) {
    }

    public function root(): string
    {
        $override = getenv('HATFIELD_CACHE_DIR');
        if (false !== $override && '' !== $override) {
            if (Path::isAbsolute($override)) {
                return rtrim($override, '/');
            }
            $cwd = getenv('HATFIELD_CWD');
            if (false === $cwd || '' === $cwd) {
                $cwd = getcwd();
            }
            if (false === $cwd) {
                throw new \RuntimeException('Unable to determine runtime working directory. Set HATFIELD_CWD or ensure getcwd() returns a valid path.');
            }

            // Preserve getRuntimeDir's filesystem traversal semantics: lexically
            // collapsing symlink/.. can select a different physical directory.
            return rtrim($cwd.'/'.$override, '/');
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

    /** Validate the cleanup request before installed Kernel boot creates its cache. */
    public function cleanupRoot(): string
    {
        $override = getenv('HATFIELD_CACHE_DIR');
        if (false !== $override && '' !== $override && !Path::isAbsolute($override)) {
            $this->event('skip', $override, 'relative_cleanup_root');
            throw new \RuntimeException('Installed cache cleanup requires an absolute HATFIELD_CACHE_DIR: '.$override);
        }

        return $this->resolvedRoot($this->root());
    }

    public function acquireCache(string $root, string $environment, string $identity): SharedLockInterface
    {
        $lock = $this->lock($root.'/.locks', $environment.'/'.$identity);
        $lock->acquireRead(true);
        // A collector may finish before this acquisition. Recreate only AFTER
        // shared protection, never before waiting for the collector.
        $this->filesystem->mkdir($root.'/'.$environment.'/'.$identity);

        return $lock;
    }

    public function acquireArtifact(string $artifact): ?SharedLockInterface
    {
        $resolved = realpath($artifact);
        $artifact = false !== $resolved ? $resolved : $artifact;
        if ('.hatfield-versions' !== basename(\dirname($artifact)) || !preg_match(self::VERSION, basename($artifact))) {
            return null;
        }
        try {
            $lock = $this->lockFactory($this->artifactLockDirectory())->createLock($this->identity($artifact));
            $lock->acquireRead(true);

            return $lock;
        } catch (\Throwable $exception) {
            // Artifact locking must never prevent startup. Collection uses the
            // same lock path and fails closed on acquisition errors or conflicts.
            $errors = [];
            for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
                $errors[] = $cause->getMessage();
            }
            $session = getenv('HATFIELD_SESSION_ID');
            $this->logger->warning('installed_artifact.lock_unavailable', [
                'component' => 'installed_artifact', 'event_type' => 'installed_artifact.lock_unavailable',
                'identity' => basename($artifact), 'reason' => implode(': ', $errors),
                'session_id' => false === $session ? null : $session, 'run_id' => false === $session ? null : $session,
            ]);

            return null;
        }
    }

    /** Publish only complete immutable bytes; the stable pointer is switched last. */
    public function publish(string $source, string $installDirectory): string
    {
        if (!is_file($source) || is_link($source) || !is_readable($source) || !is_executable($source)) {
            throw new \RuntimeException('Install source must be a readable executable regular file: '.$source);
        }
        $installDirectory = $this->resolvedRoot($this->createInstallDirectory($installDirectory), allowWorkingDirectory: true);
        $versions = $installDirectory.'/.hatfield-versions';
        if (is_link($versions)) {
            throw new \RuntimeException('Refusing symlinked version directory: '.$versions);
        }
        // Existing shared installs are never chmod'ed. Private per-user versions
        // cannot serve readers unable to take the owner's artifact lifetime locks.
        $this->filesystem->mkdir($versions, 0 === posix_geteuid() ? 0755 : 0700);
        $versions = $this->resolvedRoot($versions, allowWorkingDirectory: true);
        $publication = $this->lock($versions.'/.locks', 'publication');
        $publication->acquire(true);
        try {
            $destination = $installDirectory.'/hatfield';
            if ((file_exists($destination) || is_link($destination)) && !is_file($destination)) {
                throw new \RuntimeException('Install destination is not a regular executable or symlink to one: '.$destination);
            }
            $current = $this->currentVersion($installDirectory, $versions);
            $repairRecord = false;
            try {
                $previous = $this->previousVersion($versions, $current);
            } catch (\Throwable $exception) {
                // Bad predecessor metadata blocks collection, not future installs.
                // The actual stable target still gives the new record its from.
                $previous = null;
                $repairRecord = true;
                $this->event('degrade', $versions.'/publication.json', 'publication_state_reinitialized: '.$exception->getMessage());
            }
            $hash = hash_file('sha256', $source);
            if (false === $hash) {
                throw new \RuntimeException('Unable to hash install source: '.$source);
            }
            $name = $hash.($this->isPharArchive($source) ? '.phar' : '');
            $version = $versions.'/'.$name;
            if (file_exists($version) || is_link($version)) {
                if (!$this->directEntry($versions, $version, false) || hash_file('sha256', $version) !== $hash || !is_executable($version)) {
                    throw new \RuntimeException('Existing immutable artifact is not the expected executable regular file: '.$version);
                }
            } else {
                $staged = $this->stage($versions);
                try {
                    $this->filesystem->copy($source, $staged, true);
                    $this->filesystem->chmod($staged, 0755);
                    if (hash_file('sha256', $staged) !== $hash) {
                        throw new \RuntimeException('Install source changed while staging: '.$source);
                    }
                    // Filesystem::hardlink removes an existing target first. POSIX
                    // link is intentionally no-clobber; publication mutex excludes
                    // legitimate competing publishers, so any failure is an error.
                    if (!@link($staged, $version)) {
                        throw new \RuntimeException((error_get_last()['message'] ?? 'link() failed').'; publishing '.$version);
                    }
                } finally {
                    $this->remove($versions, $staged, false, false, 'publication_staging');
                }
            }
            // Mode bits are not enough on a noexec mount. Execute at the final
            // filesystem location before changing either publication pointer.
            (new Process([$version, '--version']))->mustRun();
            if ($current !== $name || $repairRecord) {
                // Recovery is tied to the actual stable link, not write order:
                // before switch preserve previous; after switch preserve from.
                $record = ['from' => $current, 'previous' => $previous, 'to' => $name];
                $this->writePublication($versions, $record);
                $next = $versions.'/next';
                if (file_exists($next) || is_link($next)) {
                    if (!is_link($next) || !preg_match(self::VERSION_LINK, (string) readlink($next)) || realpath(\dirname($next)) !== $versions) {
                        throw new \RuntimeException('Refusing unknown publication pointer: '.$next);
                    }
                    $this->filesystem->remove($next);
                    $this->event('remove', $next, 'replace_owned_publication_pointer');
                }
                $this->filesystem->symlink('.hatfield-versions/'.$name, $next);
                // A relative target is interpreted at its FINAL location.
                $this->filesystem->rename($next, $destination, true);
            }

            return $version;
        } finally {
            $publication->release();
        }
    }

    /**
     * SplFileInfo carries the directory's filesystem metadata, including ownership.
     *
     * @return list<array{action: string, path: string, identity: string, reason: string}>
     */
    public function cleanup(string $root, ?\SplFileInfo $installDirectory = null, bool $dryRun = false): array
    {
        $this->events = [];
        $root = $this->resolvedRoot($root);
        // Validate every requested root before making ANY deletion.
        $install = null === $installDirectory ? null : $this->resolvedRoot($installDirectory->getPathname());
        $versions = null;
        if (null !== $install && (file_exists($install.'/.hatfield-versions') || is_link($install.'/.hatfield-versions'))) {
            $versions = $this->resolvedRoot($install.'/.hatfield-versions');
        }
        foreach (new \DirectoryIterator($root) as $environment) {
            if ($environment->isDot()) {
                continue;
            }
            $parent = $environment->getPathname();
            if ('.locks' === $environment->getFilename() || !$this->directEntry($root, $parent, true)) {
                $this->event('skip', $parent, 'not_environment_directory');
                continue;
            }
            foreach (new \DirectoryIterator($parent) as $entry) {
                if ($entry->isDot()) {
                    continue;
                }
                $path = $entry->getPathname();
                if (!preg_match(self::IDENTITY, $entry->getFilename()) || !$this->directEntry($parent, $path, true)) {
                    $this->event('skip', $path, 'not_identity_directory');
                    continue;
                }
                $lock = $this->lock($root.'/.locks', $environment->getFilename().'/'.$entry->getFilename());
                if (!$lock->acquire()) {
                    $this->event('skip', $path, 'live_cache_holder');
                    continue;
                }
                try {
                    if (!$this->directEntry($root, $parent, true)) {
                        $this->event('skip', $path, 'environment_parent_changed');
                        continue;
                    }
                    // Pre-lock identities have no holder: first cleanup assumes
                    // those sessions restarted, and does not protect them.
                    $this->remove($parent, $path, true, $dryRun, 'unheld_cache_identity');
                } finally {
                    $lock->release();
                }
            }
        }
        if (null !== $install && null !== $versions && null !== $installDirectory) {
            $this->cleanupArtifacts($installDirectory, $install, $versions, $dryRun);
        }

        return $this->events;
    }

    private function cleanupArtifacts(\SplFileInfo $metadata, string $install, string $versions, bool $dryRun): void
    {
        $uid = posix_geteuid();
        if (0 === $uid || $metadata->getOwner() !== $uid) {
            $this->event('skip', $versions, 'shared_or_root_owned_install');

            return;
        }
        if (fileowner($versions) !== $uid || (fileperms($versions) & 0077) !== 0) {
            $this->event('skip', $versions, 'versions_not_owner_private: owner must stop shared readers and tighten permissions to 0700 to opt in');

            return;
        }
        // Refuse all artifact and staging removal if the lifetime lock store
        // cannot be opened. Cache identities have already been handled separately.
        $directory = $this->artifactLockDirectory();
        $storeIdentity = $this->artifactLockDirectoryIdentity($directory);
        $artifactLocks = $this->lockFactory($directory);
        $publication = $this->lock($versions.'/.locks', 'publication');
        if (!$publication->acquire()) {
            $this->event('skip', $versions, 'publication_in_progress');

            return;
        }
        try {
            $current = $this->currentVersion($install, $versions);
            try {
                if (null === $current) {
                    throw new \RuntimeException('Stable command does not resolve to a recognized version: '.$install.'/hatfield');
                }
                $previous = $this->previousVersion($versions, $current, true);
            } catch (\Throwable $exception) {
                $this->event('skip', $versions, 'publication_state_refused: '.$exception->getMessage());

                return;
            }
            foreach (new \DirectoryIterator($versions) as $entry) {
                if ($entry->isDot()) {
                    continue;
                }
                $path = $entry->getPathname();
                $name = $entry->getFilename();
                $part = (bool) preg_match(self::PART, $name);
                if ((!$part && !preg_match(self::VERSION, $name)) || !$this->directEntry($versions, $path, false)) {
                    $this->event('skip', $path, 'not_version_file');
                    continue;
                }
                if ($part) {
                    $this->artifactLockDirectoryIdentity($directory, $storeIdentity);
                    $this->remove($versions, $path, false, $dryRun, 'interrupted_publication_staging');
                    continue;
                }
                // Current + previous protect startup before shared locking. Starts
                // spanning TWO installs and direct old-path launches are unsupported.
                if ($name === $current || $name === $previous) {
                    $this->event('skip', $path, 'current_or_previous_version');
                    continue;
                }
                if (hash_file('sha256', $path) !== $this->versionHash($name)) {
                    $this->event('skip', $path, 'content_hash_mismatch');
                    continue;
                }
                $this->artifactLockDirectoryIdentity($directory, $storeIdentity);
                $lock = $artifactLocks->createLock($this->identity($path));
                if (!$lock->acquire()) {
                    $this->event('skip', $path, 'live_artifact_holder');
                    continue;
                }
                try {
                    if (!$this->directEntry($install, $versions, true)) {
                        $this->event('skip', $path, 'versions_parent_changed');
                        continue;
                    }
                    $this->artifactLockDirectoryIdentity($directory, $storeIdentity);
                    $this->remove($versions, $path, false, $dryRun, 'unheld_old_version');
                } finally {
                    $lock->release();
                }
            }
        } finally {
            $publication->release();
        }
    }

    private function identity(string $artifact): string
    {
        $path = realpath($artifact);
        if (false === $path) {
            throw new \RuntimeException('Unable to resolve installed artifact: '.$artifact);
        }

        // Published immutable basenames already carry the content hash (with
        // an optional .phar suffix). Avoid rereading a fused executable on every
        // tiny pre-kernel helper launch.
        return basename($path).'-'.hash('sha256', $path);
    }

    private function artifactLockDirectory(): string
    {
        $home = $this->settingsPaths->getHomeDir();
        $resolvedHome = Path::isAbsolute($home) ? realpath($home) : false;
        if (false === $resolvedHome || realpath('/tmp') === $resolvedHome || !is_dir($resolvedHome)
            || !is_readable($resolvedHome) || !is_executable($resolvedHome)) {
            throw new \RuntimeException('Refusing unsafe, unreadable, or unresolved home for installed artifact locks: '.$home);
        }

        $directory = $this->lockDirectory($resolvedHome.'/.hatfield/installed-version-locks', 0700);
        if (!is_readable($directory) || !is_executable($directory)) {
            throw new \RuntimeException('Installed artifact lock directory is not readable or searchable: '.$directory);
        }

        return $directory;
    }

    /**
     * @param array{int, int}|null $expected
     *
     * @return array{int, int}
     */
    private function artifactLockDirectoryIdentity(string $directory, ?array $expected = null): array
    {
        // A pathname-backed FlockStore does not hold the directory inode open.
        // A replaced store can grant an exclusive lock beside a live shared holder.
        clearstatcache(true);
        $stat = @lstat($directory);
        if (false === $stat || ($stat['mode'] & 0170000) !== 0040000 || realpath($directory) !== $directory) {
            throw new \RuntimeException('Installed artifact lock directory is missing, unsafe, or no longer canonical: '.$directory);
        }
        $identity = [$stat['dev'], $stat['ino']];
        if (null !== $expected && $identity !== $expected) {
            throw new \RuntimeException('Installed artifact lock directory was replaced: '.$directory);
        }

        return $identity;
    }

    private function lock(string $directory, string $identity): SharedLockInterface
    {
        return $this->lockFactory($this->lockDirectory($directory))->createLock($identity);
    }

    private function lockDirectory(string $directory, int $mode = 0777): string
    {
        if (is_link($directory)) {
            $this->event('skip', $directory, 'symlinked_lifetime_lock_directory');
            throw new \RuntimeException('Refusing symlinked lifetime lock directory: '.$directory);
        }
        $this->filesystem->mkdir($directory, $mode);
        $parent = realpath(\dirname($directory));
        $resolved = false === $parent ? false : $parent.'/'.basename($directory);
        if (false === $resolved || !$this->directEntry($parent, $resolved, true)) {
            $this->event('skip', $directory, 'unsafe_lifetime_lock_directory');
            throw new \RuntimeException('Unable to resolve lock directory: '.$directory);
        }

        // Startup may use ordinary OS aliases (/var on macOS). Deletion has
        // separate strict root checks; lock acquisition is not deletion.
        return $resolved;
    }

    private function lockFactory(string $directory): LockFactory
    {
        return new LockFactory(new FlockStore($directory, removeOnRelease: true));
    }

    private function resolvedRoot(string $root, bool $allowWorkingDirectory = false): string
    {
        $resolved = realpath($root);
        $home = getenv('HOME');
        $forbidden = ['/', false === $home ? false : realpath($home)];
        if (!$allowWorkingDirectory) {
            $forbidden[] = realpath((string) getcwd());
        }
        if ('' === $root || !Path::isAbsolute($root) || false === $resolved || !is_dir($root)
            || is_link(rtrim($root, '/'))
            || \count(explode('/', trim($resolved, '/'))) < 2 || \in_array($resolved, $forbidden, true)) {
            $this->event('skip', $root, 'unsafe_or_unresolved_root');
            throw new \RuntimeException('Refusing unsafe, symlinked, or unresolved installed-artifact root: '.$root);
        }

        return $resolved;
    }

    private function directEntry(string $parent, string $path, bool $directory): bool
    {
        clearstatcache(true);
        $stat = @lstat($path);
        $expectedType = $directory ? 0040000 : 0100000;

        return false !== $stat && ($stat['mode'] & 0170000) === $expectedType
            && realpath($parent) === $parent && \dirname($path) === $parent
            && realpath($path) === $parent.'/'.basename($path);
    }

    private function remove(string $parent, string $path, bool $directory, bool $dryRun, string $reason): void
    {
        if (!$this->directEntry($parent, $path, $directory) || !$this->hasNoSymlinks($path)) {
            $this->event('skip', $path, 'unsafe_entry_or_nested_symlink');

            return;
        }
        if (!$dryRun) {
            $this->filesystem->remove($path);
        }
        $this->event($dryRun ? 'would_remove' : 'remove', $path, $reason);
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

    private function event(string $action, string $path, string $reason): void
    {
        $event = ['action' => $action, 'path' => $path, 'identity' => basename($path), 'reason' => $reason];
        $this->events[] = $event;
        $session = getenv('HATFIELD_SESSION_ID');
        $this->logger->info('installed_artifact.'.$action, $event + [
            'component' => 'installed_artifact', 'event_type' => 'installed_artifact.'.$action,
            'session_id' => false === $session ? null : $session, 'run_id' => false === $session ? null : $session,
        ]);
    }

    private function createInstallDirectory(string $directory): string
    {
        if (!Path::isAbsolute($directory) || is_link(rtrim($directory, '/'))) {
            throw new \RuntimeException('Refusing relative or symlinked install directory: '.$directory);
        }
        $parent = $directory;
        while (!file_exists($parent) && !is_link($parent)) {
            $next = \dirname($parent);
            if ($next === $parent) {
                throw new \RuntimeException('Cannot resolve install directory: '.$directory);
            }
            $parent = $next;
        }
        $resolved = realpath($parent);
        if (false === $resolved || !is_dir($resolved)) {
            throw new \RuntimeException('Refusing unresolved install parent: '.$parent);
        }
        // Ancestor aliases are normal on macOS/Fedora Atomic. Resolve once and
        // create only below that physical parent; the root itself cannot be a link.
        $directory = Path::makeAbsolute(Path::makeRelative($directory, $parent), $resolved);
        $this->filesystem->mkdir($directory);

        return $directory;
    }

    private function versionHash(string $name): string
    {
        // VERSION guarantees the leading 64 characters are the content hash.
        return substr($name, 0, 64);
    }

    /** PHP archives need a physical .phar suffix because Amp inspects Phar::running(false). */
    private function isPharArchive(string $source): bool
    {
        if (str_ends_with(strtolower($source), '.phar')) {
            return true;
        }

        error_clear_last();
        $handle = @fopen($source, 'rb');
        if (false === $handle) {
            throw new \RuntimeException('Unable to open install source for PHAR inspection: '.$source.': '.(error_get_last()['message'] ?? 'fopen() failed'));
        }
        try {
            error_clear_last();
            $head = @fread($handle, 1048576);
            if (false === $head) {
                throw new \RuntimeException('Unable to read install source header: '.$source.': '.(error_get_last()['message'] ?? 'fread() failed'));
            }
        } finally {
            fclose($handle);
        }

        // Fused PHP-micro binaries embed a PHAR but execute as native host
        // binaries, so only PHP archive files take the .phar suffix.
        foreach (["\x7fELF", 'MZ', "\xcf\xfa\xed\xfe", "\xce\xfa\xed\xfe", "\xfe\xed\xfa\xcf", "\xfe\xed\xfa\xce", "\xca\xfe\xba\xbe", "\xbe\xba\xfe\xca"] as $magic) {
            if (str_starts_with($head, $magic)) {
                return false;
            }
        }
        if (1 !== preg_match('/__HALT_COMPILER\s*\(\s*\)\s*;/i', $head, $match)) {
            return false;
        }
        $marker = strpos($head, $match[0]);
        if (false === $marker) {
            return false;
        }
        $offset = $marker + \strlen($match[0]);
        $tail = substr($head, $offset);
        if (1 === preg_match('/^[ \t]*\?>\r?\n?/', $tail, $close)) {
            $offset += \strlen($close[0]);
        }
        $size = filesize($source);
        if (false === $size) {
            throw new \RuntimeException('Unable to stat install source for PHAR inspection: '.$source);
        }
        if ($offset + 12 > \strlen($head)) {
            throw new \RuntimeException('Install source has a truncated PHAR manifest: '.$source);
        }
        $manifest = unpack('Vlength/Vfiles', substr($head, $offset, 8));
        if (false === $manifest || $manifest['length'] < 22 || $manifest['files'] < 1 || $offset + $manifest['length'] > $size) {
            throw new \RuntimeException('Install source has an invalid PHAR manifest: '.$source);
        }

        return true;
    }

    private function stage(string $versions): string
    {
        if (realpath($versions) !== $versions || is_link($versions)) {
            throw new \RuntimeException('Publication directory changed: '.$versions);
        }

        // A nonempty suffix selects Symfony's exclusive in-directory fopen path;
        // PHP tempnam's silent system-temp fallback is forbidden here.
        $path = $this->filesystem->tempnam($versions, 'part-'.bin2hex(random_bytes(16)), '.tmp');
        if (!$this->directEntry($versions, $path, false)) {
            throw new \RuntimeException('Staging allocation escaped the versions directory: '.$path);
        }

        return $path;
    }

    private function currentVersion(string $install, string $versions): ?string
    {
        $current = realpath($install.'/hatfield');
        if (false === $current || \dirname($current) !== $versions || !preg_match(self::VERSION, basename($current))) {
            return null;
        }

        return basename($current);
    }

    private function previousVersion(string $versions, ?string $current, bool $required = false): ?string
    {
        $path = $versions.'/publication.json';
        if (!file_exists($path) && !is_link($path)) {
            if ($required || null !== $current) {
                throw new \RuntimeException('Missing publication record: '.$path);
            }

            return null;
        }
        if (!$this->directEntry($versions, $path, false)) {
            throw new \RuntimeException('Refusing unsafe publication record: '.$path);
        }
        if (!is_readable($path)) {
            throw new \RuntimeException('Publication record is not readable: '.$path);
        }
        $record = (new JsonEncoder())->decode((string) file_get_contents($path), 'json');
        $hash = new Assert\Sequentially([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex(self::VERSION)]);
        $field = new Assert\AtLeastOneOf([new Assert\IsNull(), $hash]);
        $errors = Validation::createValidator()->validate($record, new Assert\Sequentially([
            new Assert\NotNull(), new Assert\Type('array'),
            new Assert\Collection(['from' => $field, 'previous' => $field, 'to' => $hash]),
        ]));
        if (\count($errors) > 0) {
            // Stringifying violations includes the scalar input root: never copy
            // publication-file contents into the error, output, or structured log.
            $codes = [];
            foreach ($errors as $error) {
                $codes[] = $error->getCode() ?? 'unknown_schema_error';
            }
            throw new \RuntimeException('Invalid publication record schema: '.implode(', ', $codes));
        }
        if ($current !== $record['to'] && $current !== $record['from']) {
            throw new \RuntimeException('Current link matches neither publication from nor to: '.$path);
        }

        return $current === $record['to'] ? $record['from'] : $record['previous'];
    }

    /** @param array{from: ?string, previous: ?string, to: string} $record */
    private function writePublication(string $versions, array $record): void
    {
        $target = $versions.'/publication.json';
        if ((file_exists($target) || is_link($target)) && !$this->directEntry($versions, $target, false)) {
            throw new \RuntimeException('Refusing unknown publication record: '.$target);
        }
        $staged = $this->stage($versions);
        try {
            $this->filesystem->appendToFile($staged, (new JsonEncoder())->encode($record, 'json'));
            $this->filesystem->rename($staged, $target, true);
        } finally {
            if (file_exists($staged)) {
                $this->remove($versions, $staged, false, false, 'publication_record_staging');
            }
        }
    }
}
