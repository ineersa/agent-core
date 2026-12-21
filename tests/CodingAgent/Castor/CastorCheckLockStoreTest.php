<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use CastorTasks\CastorCheckLockStore;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Key;

/**
 * A leaked process that inherited the `castor check` lock kept every later check
 * waiting. Only the check and the lane leaders it hands the handle to may hold it.
 */
final class CastorCheckLockStoreTest extends TestCase
{
    public function testOnlyTheCheckAndItsLaneLeadersHoldTheLock(): void
    {
        require_once ProjectDir::get().'/.castor/process.php';
        require_once ProjectDir::get().'/.castor/CastorCheckLockStore.php';

        $work = TestDirectoryIsolation::createProjectTempDir('castor-check-lock');
        $store = new CastorCheckLockStore($work);
        $key = new Key('castor-check-inherit-'.bin2hex(random_bytes(4)));
        $store->save($key);

        try {
            $lockPath = $this->openLockPath((string) realpath($work));
            $this->assertNotNull($lockPath, 'The check does not hold the lock file open.');

            // `ls` lists the descriptors it was started with.
            $this->assertStringNotContainsString($lockPath, (string) shell_exec('ls -l /proc/self/fd'), 'A process the check starts inherits the lock.');

            $lane = run_commands_parallel(
                ['lane' => ['cmd' => 'ls -l /proc/self/fd; echo LANE-LEADER; ls -l /proc/$$/fd']],
                ['lane' => 10],
                CastorCheckLockStore::heldHandle((string) $key),
            )['lane'];

            $this->assertSame(0, $lane['exitCode'], $lane['output']);
            [$laneCommand, $laneLeader] = explode('LANE-LEADER', $lane['output'], 2) + [1 => ''];
            $this->assertStringNotContainsString($lockPath, $laneCommand, 'A lane command inherits the lock.');
            $this->assertStringContainsString($lockPath, $laneLeader, 'The lane leader does not hold the lock, so a lane could outlive a killed check unlocked.');
        } finally {
            $store->delete($key);
            TestDirectoryIsolation::removeDirectory($work);
        }
    }

    private function openLockPath(string $directory): ?string
    {
        foreach (glob('/proc/self/fd/*') ?: [] as $fd) {
            $target = (string) @readlink($fd);
            if (str_starts_with($target, $directory.'/sf.')) {
                return $target;
            }
        }

        return null;
    }
}
