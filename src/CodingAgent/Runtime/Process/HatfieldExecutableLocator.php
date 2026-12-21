<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Process;

/**
 * Resolves the agent executable that subprocesses relaunch, in this order:
 *
 *   1. HATFIELD_BINARY_PATH: an absolute path, or one relative to the runtime cwd
 *      (tests, custom installs). A set override that names no readable file is an error.
 *   2. The running PHAR, or the fused native binary that embeds it.
 *   3. The source checkout's bin/console under the kernel project directory.
 *
 * Independent of the runtime working directory, so --cwd and isolated Hatfield
 * project directories never change which binary consumers and controllers run.
 */
final readonly class HatfieldExecutableLocator implements AppExecutableLocator
{
    public function __construct(
        private PharExecutableLocator $phar,
        private string $projectDir,
        private string $runtimeCwd = '',
    ) {
    }

    public function command(): array
    {
        $override = $this->override();
        if (null !== $override) {
            // Fused PHP-micro / static native binary: relaunch as a single argv
            // element so controller/Messenger children do not try to invoke
            // "php <self>" with a separate (often empty) PHP interpreter.
            return PharExecutableLocator::isFusedNativeExecutable($override, override: true) ? [$override] : [\PHP_BINARY, $override];
        }
        if (str_starts_with(__FILE__, 'phar://')) {
            return $this->phar->command();
        }

        return [\PHP_BINARY, $this->projectDir.'/bin/console'];
    }

    public function path(): string
    {
        return $this->override()
            ?? (str_starts_with(__FILE__, 'phar://') ? $this->phar->path() : $this->projectDir.'/bin/console');
    }

    /**
     * @throws \RuntimeException when HATFIELD_BINARY_PATH is set but names no readable file
     */
    private function override(): ?string
    {
        $binaryPath = getenv('HATFIELD_BINARY_PATH');
        if (false === $binaryPath || '' === $binaryPath) {
            return null;
        }

        // Resolve relative paths against the runtime cwd.
        if (!str_starts_with($binaryPath, '/')) {
            $cwd = '' !== $this->runtimeCwd ? $this->runtimeCwd : ((false !== ($c = getcwd())) ? $c : '');
            if ('' !== $cwd) {
                $binaryPath = $cwd.'/'.$binaryPath;
            }
        }

        if (!is_file($binaryPath)) {
            throw new \RuntimeException(\sprintf('HATFIELD_BINARY_PATH resolved to a non-existent file: %s', $binaryPath));
        }

        if (!is_readable($binaryPath)) {
            throw new \RuntimeException(\sprintf('HATFIELD_BINARY_PATH resolved to a non-readable file: %s', $binaryPath));
        }

        return $binaryPath;
    }
}
