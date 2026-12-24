<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\ReadableResourceStream;
use Amp\TimeoutCancellation;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;

final class FileRunSequenceAllocatorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('file-seq-alloc');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    public function testMissingCounterAndMissingLogAllocatesOne(): void
    {
        $counter = $this->tmpDir.'/sequence.cursor';
        $allocator = new FileRunSequenceAllocator();

        $this->assertSame(1, $allocator->allocateBlock($counter, 1)[0]);
        $this->assertSame("1\n", file_get_contents($counter));
        $this->assertSame(2, $allocator->allocateBlock($counter, 1)[0]);
    }

    public function testBootstrapFromExistingLogMaxFiveAllocatesSix(): void
    {
        $dir = $this->tmpDir.'/run';
        mkdir(directory: $dir, recursive: true);
        $events = $dir.'/events.jsonl';
        file_put_contents($events, '{"seq":1}'."\n".'{"seq":5}'."\n".'{"seq":3}'."\n");
        $counter = FileRunSequenceAllocator::counterPathForEventsLog($events);
        $allocator = new FileRunSequenceAllocator();

        $this->assertSame(6, $allocator->allocateBlock($counter, 1, static fn (): int => 5)[0]);
        $this->assertSame("6\n", file_get_contents($counter));
    }

    public function testExistingCounterTenDoesNotCallBootstrap(): void
    {
        $counter = $this->tmpDir.'/sequence.cursor';
        file_put_contents($counter, "10\n");
        $allocator = new FileRunSequenceAllocator();
        $bootstrapCalls = 0;

        $next = $allocator->allocateBlock($counter, 1, static function () use (&$bootstrapCalls): int {
            ++$bootstrapCalls;

            return 99;
        })[0];

        $this->assertSame(11, $next);
        $this->assertSame(0, $bootstrapCalls);
        $this->assertSame("11\n", file_get_contents($counter));
    }

    public function testAllocateBlockWritesFinalHighWater(): void
    {
        $counter = $this->tmpDir.'/sequence.cursor';
        file_put_contents($counter, "10\n");
        $allocator = new FileRunSequenceAllocator();

        $block = $allocator->allocateBlock($counter, 3);

        $this->assertSame([11, 12, 13], $block);
        $this->assertSame("13\n", file_get_contents($counter));
    }

    public function testCorruptCounterThrows(): void
    {
        $counter = $this->tmpDir.'/sequence.cursor';
        file_put_contents($counter, "not-a-number\n");
        $allocator = new FileRunSequenceAllocator();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('corrupt');
        $allocator->allocateBlock($counter, 1)[0];
    }

    /**
     * Real OS processes contend on one sequence.cursor: each reports ready and allocates once its stdin ends,
     * which the parent does for all of them after the last one is ready.
     */
    public function testConcurrentProcessesReceiveUniqueSequences(): void
    {
        $workerFile = $this->tmpDir.'/worker.php';
        file_put_contents($workerFile, <<<'PHP'
<?php
declare(strict_types=1);
[, $autoload, $counter, $count] = $argv;
require $autoload;
$allocator = new Ineersa\CodingAgent\Session\FileRunSequenceAllocator();
echo "ready\n";
stream_get_contents(STDIN);
$allocated = [];
for ($i = 0; $i < (int) $count; ++$i) {
    $allocated[] = $allocator->allocateBlock($counter, 1)[0];
}
echo implode(',', $allocated);
PHP);

        $workerCount = 4;
        $perWorker = 8;
        // One budget for all that the workers write; their exit has its own 2 seconds.
        $budget = new TimeoutCancellation(8);
        $workers = $outputs = $allSeqs = [];
        try {
            for ($w = 0; $w < $workerCount; ++$w) {
                $proc = proc_open(
                    [\PHP_BINARY, $workerFile, \dirname(__DIR__, 3).'/vendor/autoload.php', $this->tmpDir.'/sequence.cursor', (string) $perWorker],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => \STDERR],
                    $pipes,
                );
                $this->assertIsResource($proc, 'Failed to start worker process '.$w);
                $workers[$w] = ['proc' => $proc, 'stdin' => $pipes[0]];
                $outputs[$w] = new BufferedReader(new ReadableResourceStream($pipes[1]));
            }
            foreach ($outputs as $output) {
                $this->assertSame('ready', $output->readUntil("\n", $budget));
            }
            foreach ($workers as $worker) {
                fclose($worker['stdin']);
            }
            foreach ($outputs as $output) {
                $seqs = array_map(intval(...), explode(',', $output->buffer($budget)));
                $this->assertCount($perWorker, $seqs);
                $allSeqs = [...$allSeqs, ...$seqs];
            }
            // Safety cap only: the alarm interrupts the wait for a worker that does not end.
            pcntl_signal(\SIGALRM, static fn (): null => null, false);
            pcntl_alarm(2);
            foreach ($workers as $w => $worker) {
                $status = proc_get_status($worker['proc']);
                $this->assertTrue(!$status['running'] || pcntl_waitid(\P_PID, $status['pid'], $info, \WEXITED | \WNOWAIT), 'Worker '.$w.' did not end');
                $this->assertSame(0, proc_close($worker['proc']), 'Worker '.$w);
            }
        } finally {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
            foreach ($workers as $worker) {
                if (\is_resource($worker['proc'])) {
                    proc_terminate($worker['proc'], \SIGKILL);
                    proc_close($worker['proc']);
                }
            }
        }

        $this->assertSame($allSeqs, array_values(array_unique($allSeqs)), 'Duplicate sequence numbers across processes');
        sort($allSeqs);
        $this->assertSame(range(1, $workerCount * $perWorker), $allSeqs);
    }
}
