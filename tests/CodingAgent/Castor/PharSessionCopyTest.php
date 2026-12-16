<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Session copies remain immutable across rebuilds and overlapping launches.
 */
final class PharSessionCopyTest extends TestCase
{
    public function testMaterializeReusesContentAddressedPathWithoutRewrite(): void
    {
        self::requireHelpers();

        $work = TestDirectoryIsolation::createOsTempDir('phar-session-copy');
        try {
            $artifact = $work.'/canonical.phar';
            $payload = 'fake phar payload '.bin2hex(random_bytes(16));
            file_put_contents($artifact, $payload);

            $sessionsDir = $work.'/sessions';
            $copy = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);
            $copyAgain = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);

            $this->assertSame($sessionsDir.'/'.hash('sha256', $payload).'/hatfield.phar', $copy);
            $this->assertSame($copy, $copyAgain, 'same build must reuse the immutable session copy path');
            $this->assertFileExists($copy);
            $this->assertSame(
                hash_file('sha256', $artifact),
                hash_file('sha256', $copy),
                'session copy must be byte-identical to the canonical artifact',
            );
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    public function testDifferentBuildPreservesPreviousSessionArtifact(): void
    {
        self::requireHelpers();

        $work = TestDirectoryIsolation::createOsTempDir('phar-session-copy');
        try {
            $artifact = $work.'/canonical.phar';
            $sessionsDir = $work.'/sessions';

            file_put_contents($artifact, 'payload v1');
            $first = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);

            file_put_contents($artifact, 'payload v2');
            $second = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);

            $this->assertNotSame($first, $second, 'new build must not replace a live session artifact');
            $this->assertSame('payload v1', file_get_contents($first));
            $this->assertSame('payload v2', file_get_contents($second));
            $this->assertSame('payload v2', file_get_contents($artifact), 'source artifact must remain untouched');
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    public function testMaterializationLockDoesNotExcludeLateReaders(): void
    {
        self::requireHelpers();

        $work = TestDirectoryIsolation::createOsTempDir('phar-session-copy');
        $readers = [];
        try {
            $artifact = $work.'/canonical.phar';
            $sessionsDir = $work.'/sessions';
            $this->assertSame($work, realpath($work));
            $this->assertFalse(is_link($artifact) || is_link($sessionsDir));
            file_put_contents($artifact, 'v1');
            $first = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);
            $second = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);
            $this->assertSame($first, $second);

            // Separate processes let one reader exit while another retains just the path.
            // EOF releases each independently; the timeout is only a safety cap.
            foreach ([$first, $second] as $path) {
                $input = new InputStream();
                $reader = new Process([
                    \PHP_BINARY, '-r', 'echo file_get_contents($argv[1]); fgets(STDIN);', $path,
                ], $work, ['HATFIELD_SESSION_ID' => false], $input, 5);
                $reader->start();
                $readers[] = [$reader, $input];
                // start() can already have buffered the output before waitUntil installs its callback.
                $ready = static fn (): bool => 'v1' === $reader->getOutput();
                $this->assertTrue($ready() || $reader->waitUntil($ready), $reader->getErrorOutput());
            }

            file_put_contents($artifact, 'v2');
            $new = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);
            $this->assertStringEqualsFile($new, 'v2');
            $lock = (new LockFactory(new FlockStore($sessionsDir)))->createLock(hash('sha256', 'v1'));
            $this->assertTrue($lock->acquire(false));
            try {
                [[$exiting, $release], [$remaining]] = $readers;
                $this->assertTrue($exiting->isRunning());
                $release->close();
                $this->assertSame(0, $exiting->wait());

                // A new worker can open the old path without going through materialization.
                $late = new Process([\PHP_BINARY, '-r', 'echo file_get_contents($argv[1]);', $second], $work, ['HATFIELD_SESSION_ID' => false]);
                $this->assertSame('v1', $late->mustRun()->getOutput());
                $this->assertTrue($remaining->isRunning());
            } finally {
                $lock->release();
            }
        } finally {
            foreach ($readers as [$reader, $input]) {
                $input->close();
                $reader->wait();
            }
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    public function testCorruptDestFailsWithoutReplacingLiveArtifact(): void
    {
        self::requireHelpers();

        $work = TestDirectoryIsolation::createOsTempDir('phar-session-copy');
        try {
            $artifact = $work.'/canonical.phar';
            $payload = 'fake phar payload '.bin2hex(random_bytes(16));
            file_put_contents($artifact, $payload);

            $sessionsDir = $work.'/sessions';
            $copy = \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);

            file_put_contents($copy, 'corrupted');
            try {
                \CastorTasks\phar_materialize_session_copy($artifact, $sessionsDir);
                $this->fail('Expected corrupt session copy to be rejected');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Corrupt immutable session PHAR', $exception->getMessage());
            }
            $this->assertSame('corrupted', file_get_contents($copy));
        } finally {
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    private static function requireHelpers(): void
    {
        $root = ProjectDir::get();
        $helpersPhp = $root.'/.castor/helpers.php';
        self::assertFileExists($helpersPhp);
        require_once $helpersPhp;
        self::assertTrue(
            \function_exists('CastorTasks\phar_materialize_session_copy'),
            'phar_materialize_session_copy must load from .castor/helpers.php',
        );
    }
}
