<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Tells when a detached Bash wrapper has exited, which is no child of the test and cannot be waited for.
 *
 * The launcher gives the wrapper none of the test's descriptors, so the wrapper opens a named pipe itself: Bash runs
 * the script BASH_ENV names before its command. All it starts inherits the pipe, which ends when the last of them is
 * gone. That is all it proves: assert on a single process itself.
 */
final class InheritedExitSignal
{
    /** Safety cap only: the end of the pipe is the event. */
    private const int CAP_SECONDS = 2;

    private readonly string $directory;

    /** @var resource */
    private $pipe;

    public function __construct()
    {
        $this->directory = TestDirectoryIsolation::createOsTempDir('exit-signal');
        Assert::assertTrue(posix_mkfifo($this->directory.'/pipe', 0600));
        // Open before the launch, so that the wrapper does not block; read-only, so that the test does not hold it.
        $pipe = fopen($this->directory.'/pipe', 'rn');
        Assert::assertIsResource($pipe);
        $this->pipe = $pipe;
        // The Bash processes the wrapper starts must not run this again. Bash takes a number from 10 for a named
        // descriptor; the wrapper uses 4 to 7 for itself.
        file_put_contents($this->directory.'/script', 'unset BASH_ENV; exec {exit_signal}>'.escapeshellarg($this->directory.'/pipe').'; echo $$ >&"$exit_signal"'."\n");
    }

    /**
     * @template T
     *
     * @param \Closure(): T $launch Starts the one wrapper to wait for
     *
     * @return T
     */
    public function launch(\Closure $launch): mixed
    {
        $previous = getenv('BASH_ENV');
        putenv('BASH_ENV='.$this->directory.'/script');
        try {
            return $launch();
        } finally {
            putenv(false === $previous ? 'BASH_ENV' : 'BASH_ENV='.$previous);
        }
    }

    public function awaitExit(?int $wrapperPid = null): void
    {
        // Written before the launch returned. Without it, the end of the pipe would only mean that nobody opened it.
        $announced = (int) fgets($this->pipe);
        Assert::assertGreaterThan(0, $announced, 'No wrapper opened the pipe.');
        Assert::assertSame($wrapperPid ?? $announced, $announced, 'Another process opened the pipe.');
        $read = [$this->pipe];
        $write = $except = null;
        Assert::assertSame(1, stream_select($read, $write, $except, self::CAP_SECONDS), \sprintf('Wrapper %d, or a process it started, is still running after %d seconds.', $announced, self::CAP_SECONDS));
        Assert::assertSame('', fread($this->pipe, 1), 'More than one process announced itself.');
    }

    public function close(): void
    {
        fclose($this->pipe);
        TestDirectoryIsolation::removeDirectory($this->directory);
    }
}
