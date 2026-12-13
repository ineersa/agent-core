<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\CLI\CompletionFileIndexRefreshCommand;
use Ineersa\CodingAgent\CLI\FileMentionIndexBuilder;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[CoversClass(CompletionFileIndexRefreshCommand::class)]
final class CompletionFileIndexRefreshCommandTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createOsTempDir('editor09-cmd');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    #[Test]
    public function successWritesNoOutputAndReturnsSuccess(): void
    {
        // Create a minimal directory so the builder has something to scan.
        touch($this->tmpDir.'/some-file.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $command = $this->createCommand($this->tmpDir, $indexPath);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertEmpty($tester->getDisplay(), 'Should write no stdout output.');
    }

    #[Test]
    public function manualRefreshRebuildsIndexPublishedWithinCoalescingWindow(): void
    {
        touch($this->tmpDir.'/some-file.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        file_put_contents($indexPath, '{"path":"sentinel.php","dir":false}'."\n");
        $now = time();
        touch($indexPath, $now);

        $command = $this->createCommand($this->tmpDir, $indexPath, clock: new MockClock(new \DateTimeImmutable('@'.$now)));
        $tester = new CommandTester($command);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $content = file_get_contents($indexPath);
        $this->assertNotFalse($content);
        $this->assertStringContainsString('some-file.php', $content);
        $this->assertStringNotContainsString('sentinel.php', $content);
    }

    #[Test]
    public function commandIsNotTheScheduledRefreshOwner(): void
    {
        $this->assertSame([], (new \ReflectionClass(CompletionFileIndexRefreshCommand::class))->getAttributes(AsPeriodicTask::class));
    }

    #[Test]
    public function lockHeldWritesNoOutputAndReturnsSuccess(): void
    {
        touch($this->tmpDir.'/some-file.php');

        $indexPath = $this->tmpDir.'/index.jsonl';
        $lockFactory = $this->createLockFactory();

        // Pre-acquire the lock so the command's builder hits contention.
        $lock = $lockFactory->createLock(
            'file_mention_index.'.hash('xxh32', $indexPath),
            ttl: 300.0,
        );
        $this->assertTrue($lock->acquire(false), 'Should pre-acquire lock.');

        $command = $this->createCommand($this->tmpDir, $indexPath, $lockFactory);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertEmpty($tester->getDisplay(), 'Should write no stdout output on lock-held skip.');
    }

    #[Test]
    public function failureWritesNoOutputAndReturnsFailure(): void
    {
        $indexPath = $this->tmpDir.'/index.jsonl';
        $lockFactory = $this->createLockFactory();

        // Point the builder at a non-existent directory to trigger a
        // scan exception, exercising the RuntimeException catch branch.
        $command = $this->createCommand($this->tmpDir.'/nonexistent', $indexPath, $lockFactory);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertEmpty($tester->getDisplay(), 'Should write no stdout output on failure.');
    }

    private function createLockFactory(): LockFactory
    {
        return new LockFactory(new FlockStore($this->tmpDir));
    }

    private function createLogger(): LoggerInterface
    {
        return $this->createStub(LoggerInterface::class);
    }

    private function createCommand(string $cwd, string $indexPath, ?LockFactory $lockFactory = null, MockClock $clock = new MockClock()): Command
    {
        $builder = new FileMentionIndexBuilder(
            $cwd,
            $indexPath,
            logger: $this->createLogger(),
            lockFactory: $lockFactory ?? $this->createLockFactory(),
            clock: $clock,
        );

        return new CompletionFileIndexRefreshCommand($builder);
    }
}
