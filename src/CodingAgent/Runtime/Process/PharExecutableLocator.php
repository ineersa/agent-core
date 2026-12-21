<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Process;

/**
 * Resolves the agent executable for a PHAR distribution.
 *
 * Uses Phar::running() to detect the current PHAR path and returns the
 * command array [PHP_BINARY, <phar-path>]. This allows subprocess spawning
 * (controller, messenger consumers) to self-reference the same PHAR.
 *
 * Works in all environments where the code is running as a PHAR, including
 * Box 4.x-compiled PHARs that use an internal PHAR alias (where
 * Phar::running() returns empty). Falls back to extracting the physical
 * PHAR path from __FILE__ when standard detection fails.
 *
 * When not inside a PHAR (e.g. source checkout), throws an informative
 * exception; HatfieldExecutableLocator only asks it from inside a PHAR.
 */
final class PharExecutableLocator implements AppExecutableLocator
{
    public function command(): array
    {
        $path = $this->doResolve();

        // PHP-micro fuses the PHAR into the SFX binary. Children must relaunch
        // the fused executable alone (not "php <binary>"), including when
        // PHP_BINARY is empty on static/macOS targets.
        if (self::isFusedNativeExecutable($path)) {
            return [$path];
        }

        return [\PHP_BINARY, $path];
    }

    public function path(): string
    {
        return $this->doResolve();
    }

    /**
     * True when $path should launch without a separate PHP interpreter.
     *
     * Prefer PHP-micro's self identity: the running PHAR is native only when it is
     * that self. An $override that is not the self may still name another native copy
     * or hardlink, so it falls back to the PHP_BINARY signal: empty PHP_BINARY stays
     * native, and with a non-empty one a different PHAR/script stays "[php, path]".
     */
    public static function isFusedNativeExecutable(string $path, bool $override = false): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $resolvedPath = realpath($path);
        if (\function_exists('micro_get_self_filename')) {
            $self = (string) micro_get_self_filename();
            if ('' !== $self) {
                $resolvedSelf = realpath($self);
                $isSelf = (false !== $resolvedPath && false !== $resolvedSelf && $resolvedPath === $resolvedSelf)
                    || $path === $self;
                if ($isSelf || !$override) {
                    return $isSelf;
                }
            }
        }

        // constant() so PHPStan cannot treat PHP_BINARY as always non-empty; fused
        // PHP-micro leaves it empty at runtime and the artifact is self-executing.
        $phpBinary = \defined('PHP_BINARY') ? (string) \constant('PHP_BINARY') : '';
        if ('' === $phpBinary) {
            return true;
        }

        $resolvedPhp = realpath($phpBinary);
        if (false === $resolvedPath || false === $resolvedPhp) {
            return $path === $phpBinary;
        }

        return $resolvedPath === $resolvedPhp;
    }

    /**
     * @throws \RuntimeException when not running inside a PHAR
     */
    private function doResolve(): string
    {
        // 1. Standard PHAR detection — works for most PHAR archives including
        //    manually created ones and PHARs with a proper filesystem alias.
        $pharPath = \Phar::running(false);
        if ('' !== $pharPath) {
            return $pharPath;
        }

        // 2. Box 4.x+ PHAR detection via __FILE__ prefix.
        //    Box uses an internal auto-generated alias (Phar::mapPhar(...) with
        //    an alias name, not a filesystem path). When the PHAR stub requires
        //    the inner bin/console, __FILE__ becomes a phar:// URL like:
        //      phar://box-auto-generated-alias-XXXX/bin/console
        //    Phar::running() returns empty in this context because the PHP
        //    recognised PHAR stream does not expose the physical PHAR path.
        //
        //    We construct a Phar object from the phar:// URL, which resolves
        //    back to the physical PHAR file on disk.
        if (str_starts_with(__FILE__, 'phar://')) {
            $previous = null;
            try {
                $phar = new \Phar(__FILE__);
                $physicalPath = $phar->getPath();
                if ('' !== $physicalPath && is_file($physicalPath)) {
                    return $physicalPath;
                }

                throw new \RuntimeException(\sprintf('Phar path "%s" from %s does not exist or is not a file.', $physicalPath, __FILE__));
            } catch (\Throwable $e) {
                $previous = $e;
            }

            throw new \RuntimeException(\sprintf('Running inside a PHAR (%s) but unable to resolve the physical PHAR path. Phar::running() returned empty (Box auto-generated alias), and constructing a Phar object from __FILE__ failed: %s', __FILE__, $previous->getMessage()), 0, $previous);
        }

        throw new \RuntimeException('PharExecutableLocator requires running inside a PHAR. Use HatfieldExecutableLocator for source-checkout environments.');
    }
}
