<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Only lists candidates, for idle processes this test starts under its own
 * root; nothing is signalled, and closing their stdin ends them.
 */
final class StaleCheckWorkerCandidatesTest extends TestCase
{
    public function testProcessesOfAHatfieldSessionAreNeverCandidates(): void
    {
        require_once ProjectDir::get().'/.castor/tasks.php';

        $root = TestDirectoryIsolation::createOsTempDir('stale-check-workers');
        $input = new InputStream();
        $processes = [];
        $columns = getenv('COLUMNS');
        try {
            // ps cuts command lines at this width, which would hide the long worker paths.
            putenv('COLUMNS');
            $expected = [];
            foreach ([
                'stale phpunit' => ['vendor/bin/phpunit'],
                'stale castor check' => ['castor check'],
                'leaked phar messenger/controller' => [$root.'/var/tmp/phar/hatfield.phar', 'messenger:consume'],
                'leaked source messenger/controller' => [$root.'/bin/console', 'agent --controller'],
            ] as $reason => $arguments) {
                foreach ([false, 'session'] as $sessionId) {
                    $process = new Process([\PHP_BINARY, '-r', 'echo "ready"; fgets(STDIN);', '--', ...$arguments], $root, ['HATFIELD_SESSION_ID' => $sessionId], $input, 10);
                    $process->start();
                    $processes[] = $process;
                    // Output proves that the child already runs with its final arguments and environment.
                    $ready = static fn (): bool => 'ready' === $process->getOutput();
                    $this->assertTrue($ready() || $process->waitUntil($ready), $process->getErrorOutput());
                    if (false === $sessionId) {
                        $expected[$process->getPid()] = $reason;
                    }
                }
            }

            $candidates = array_column(collect_stale_check_worker_candidates($root), 'reason', 'pid');
            ksort($candidates);
            ksort($expected);
            $this->assertSame($expected, $candidates);
        } finally {
            putenv(false === $columns ? 'COLUMNS' : 'COLUMNS='.$columns);
            $input->close();
            foreach ($processes as $process) {
                $process->wait();
            }
            TestDirectoryIsolation::removeDirectory($root);
        }
    }
}
