<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Extension\Exception\ExtensionUpdateException;
use Ineersa\CodingAgent\Extension\ExtensionInstallationLocks;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

final class ExtensionInstallationLocksTest extends TestCase
{
    private string $directory;
    private LockFactory $factory;

    protected function setUp(): void
    {
        $this->directory = TestDirectoryIsolation::createOsTempDir('extension-installation-locks');
        $this->factory = new LockFactory(new FlockStore($this->directory.'/locks'));
        mkdir($this->directory.'/a');
        mkdir($this->directory.'/b');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->directory);
    }

    public function testSharedReadersExcludeWritersAndWholeRootAliasesShareOneExclusiveLock(): void
    {
        $root = $this->directory.'/a';
        $alias = $this->directory.'/alias';
        symlink($root, $alias);
        $locks = new ExtensionInstallationLocks($this->factory, new MockClock());
        $probe = $this->lock($root);
        $locks->run([$alias], exclusive: false, operation: function () use ($probe): void {
            $this->assertFalse($probe->acquire());
            $this->assertTrue($probe->acquireRead());
            $probe->release();
        });
        $locks->run([$alias, $root], exclusive: true, operation: function () use ($probe): void {
            $this->assertFalse($probe->acquireRead());
            $this->assertFalse($probe->acquire());
        });
        $this->assertTrue($probe->acquire());
        $probe->release();
    }

    public function testRootsAreOrderedAndShareOneTimeoutBudgetWithCleanup(): void
    {
        $a = $this->directory.'/a';
        $b = $this->directory.'/b';
        $first = $this->lock($a);
        $second = $this->lock($b);
        $this->assertTrue($first->acquire());
        $this->assertTrue($second->acquire());
        $probe = $this->lock($a);
        $clock = new MockClock();
        $start = $clock->now()->getTimestamp();
        $simulated = $this->createMock(ClockInterface::class);
        $simulated->method('now')->willReturnCallback($clock->now(...));
        $simulated->expects($this->exactly(2))->method('sleep')->willReturnCallback(function () use ($clock, $start, $first, $probe): void {
            if ($clock->now()->getTimestamp() === $start) {
                $first->release();
                $clock->sleep(25);

                return;
            }
            $this->assertFalse($probe->acquire(), 'The first root must already have been locked despite reverse input order.');
            $clock->sleep(35);
        });
        $locks = new ExtensionInstallationLocks($this->factory, $simulated);
        try {
            $this->expectException(ExtensionUpdateException::class);
            $this->expectExceptionMessage('Timed out waiting for the extension installation lock in '.$b);
            $locks->run([$b, $a], exclusive: false, operation: fn () => $this->fail('Loading must not run on timeout.'));
        } finally {
            $this->assertSame($start + 60, $clock->now()->getTimestamp());
            $this->assertTrue($probe->acquire(), 'Timeout must release the previously acquired root.');
            $probe->release();
            $second->release();
        }
    }

    public function testLocksAreReleasedWhileTheirObjectsAreStillReferenced(): void
    {
        $retained = [];
        $factory = $this->createStub(LockFactory::class);
        $factory->method('createLock')->willReturnCallback(function (string $resource) use (&$retained): LockInterface {
            return $retained[] = $this->factory->createLock($resource, ttl: null);
        });
        $locks = new ExtensionInstallationLocks($factory, new MockClock());
        $probe = $this->lock($this->directory.'/a');

        foreach ([false, true] as $exclusive) {
            $locks->run([$this->directory.'/a'], $exclusive, static fn (): null => null);
            $this->assertTrue($probe->acquire());
            $probe->release();

            try {
                $locks->run([$this->directory.'/a'], $exclusive, static fn () => throw new \LogicException('Operation failed'));
                $this->fail('The operation failure must propagate.');
            } catch (\LogicException $e) {
                $this->assertSame('Operation failed', $e->getMessage());
            }
            $this->assertTrue($probe->acquire());
            $probe->release();
        }
        $this->assertCount(4, $retained);
    }

    private function lock(string $root): LockInterface
    {
        return $this->factory->createLock('hatfield-extension-update-'.hash('sha256', $root), ttl: null);
    }
}
