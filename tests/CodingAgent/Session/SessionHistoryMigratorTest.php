<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\CodingAgent\Session\SessionHistoryMigrator;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SessionHistoryMigratorTest extends IsolatedKernelTestCase
{
    public function testDryRunMigrationRerunAndCleanupAfterAppend(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('session-migration');
        try {
            $top = $directory.'/'.basename($directory).'/events.jsonl';
            $child = $directory.'/'.basename($directory).'/artifacts/agents/child/events.jsonl';
            (new Filesystem())->mkdir([\dirname($top), \dirname($child)]);
            $old = '{"schema_version":"1.0","run_id":"'.basename($directory).'","seq":1,"turn_no":1,"type":"agent_end","payload":[]}'."\n";
            file_put_contents($top, $old);
            file_put_contents($child, str_replace(basename($directory), basename($directory).'-child', $old));
            $service = self::getContainer()->get(SessionHistoryMigrator::class);
            $report = static function (string $path, string $status, int $input, int $output): void {
                self::assertNotSame('', $path);
                self::assertNotSame('', $status);
                self::assertGreaterThan(0, $input + $output);
            };
            $service->migrate($directory, true, false, $report);
            $this->assertSame($old, file_get_contents($top));
            $this->assertSame([$top], glob(\dirname($top).'/events*'));
            $service->migrate($directory, false, false, $report);
            $new = str_replace('1.0', '2.0', $old);
            $this->assertSame($new, file_get_contents($top));
            $this->assertStringContainsString('"schema_version":"2.0"', file_get_contents($child));
            $service->migrate($directory, false, false, $report);
            file_put_contents($top, str_replace('"seq":1', '"seq":2', $new), \FILE_APPEND);
            $service->migrate($directory, true, true, $report);
            $this->assertFileExists($top.'.v1.bak');
            $service->migrate($directory, false, true, $report);
            $this->assertFileDoesNotExist($top.'.v1.bak');
            $this->assertFileDoesNotExist($child.'.v1.bak');
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testInterruptedDetachmentResumesWithoutPublishingPendingBytes(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('session-migration-pending');
        try {
            $path = $directory.'/'.basename($directory).'/events.jsonl';
            (new Filesystem())->mkdir(\dirname($path));
            $old = '{"schema_version":"1.0","run_id":"'.basename($directory).'","seq":1,"turn_no":1,"type":"agent_end","payload":[]}'."\n";
            $staged = str_replace('"seq":1', '"seq":2', $old);
            $physical = $old.substr($staged, 0, 20);
            file_put_contents($path, $physical);
            file_put_contents($path.'.append.staged', $staged);
            file_put_contents($path.'.append.work', 'unreadable operational work');
            $identity = stat($path);
            $this->assertIsArray($identity);
            $pending = json_encode(['version' => 1, 'transition' => true, 'offset' => \strlen($old), 'device' => $identity['dev'], 'inode' => $identity['ino'], 'boundary_length' => 0, 'boundary_hash' => hash('sha256', ''), 'length' => \strlen($staged), 'stage_hash' => hash('sha256', $staged), 'work_hash' => hash('sha256', 'unreadable operational work')], \JSON_THROW_ON_ERROR);
            file_put_contents($path.'.append.pending.json', $pending);
            $collision = $path.'.v1-retained.append.work';
            file_put_contents($collision, 'unrelated');
            $service = self::getContainer()->get(SessionHistoryMigrator::class);
            $report = static function (): void {};
            try {
                $service->migrate($directory, false, false, $report);
                $this->fail('An unrelated quarantine file must not be overwritten.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Cannot verify retained append evidence', $exception->getMessage());
            }
            $this->assertSame('unrelated', file_get_contents($collision));
            $this->assertSame(str_replace('1.0', '2.0', $old), file_get_contents($path));
            $this->assertSame($physical, file_get_contents($path.'.v1.bak'));
            $this->assertSame($pending, file_get_contents($path.'.append.pending.json'));
            unlink($collision);
            $service->migrate($directory, false, false, $report);
            $this->assertFileDoesNotExist($path.'.append.pending.json');
            $this->assertSame($pending, file_get_contents($path.'.v1-retained.append.pending.json'));
            $this->assertSame($staged, file_get_contents($path.'.v1-retained.append.staged'));
            $this->assertSame('unreadable operational work', file_get_contents($collision));
            $service->migrate($directory, false, true, $report);
            $this->assertFileExists($collision);
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testFirstPendingAppendCanBeDetachedAndEmptyPrefixBackupCleaned(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('session-migration-first');
        try {
            $root = $directory.'/'.basename($directory);
            $paths = [$root.'/events.jsonl' => '', $root.'/artifacts/agents/child/events.jsonl' => '{"schema_ver'];
            $service = self::getContainer()->get(SessionHistoryMigrator::class);
            $report = static function (): void {};
            foreach ($paths as $path => $physical) {
                (new Filesystem())->mkdir(\dirname($path));
                file_put_contents($path, $physical);
                $identity = stat($path);
                $this->assertIsArray($identity);
                $staged = $physical.'rest of pending record';
                $work = 'unreadable operational work';
                $manifest = json_encode(['version' => 1, 'transition' => true, 'offset' => 0, 'device' => $identity['dev'], 'inode' => $identity['ino'], 'boundary_length' => 0, 'boundary_hash' => hash('sha256', ''), 'length' => \strlen($staged), 'stage_hash' => hash('sha256', $staged), 'work_hash' => hash('sha256', $work)], \JSON_THROW_ON_ERROR);
                file_put_contents($path.'.append.pending.json', $manifest);
                file_put_contents($path.'.append.staged', $staged);
                file_put_contents($path.'.append.work', $work);
                $collision = $path.'.v1-retained.append.work';
                file_put_contents($collision, 'unrelated');
                $reports = [];
                $service->migrate($directory, true, false, static function (string $path, string $status, int $input, int $output) use (&$reports): void {
                    $reports[$path] = [$status, $input, $output];
                });
                $this->assertSame(['would migrate', \strlen($physical), 0], $reports[$path]);
                $this->assertSame($physical, file_get_contents($path));
                try {
                    $service->migrate($directory, false, false, $report);
                    $this->fail('The conflicting retained work must not be overwritten.');
                } catch (\RuntimeException $exception) {
                    $this->assertStringContainsString('Cannot verify retained append evidence', $exception->getMessage());
                }
                $this->assertSame('', file_get_contents($path));
                $this->assertSame($physical, file_get_contents($path.'.v1.bak'));
                unlink($collision);
                $service->migrate($directory, false, false, $report);
                $this->assertSame($manifest, file_get_contents($path.'.v1-retained.append.pending.json'));
                $this->assertFileDoesNotExist($path.'.append.pending.json');
                $v2 = json_encode(['schema_version' => '2.0', 'run_id' => basename($directory).'-'.hash('sha256', $path), 'seq' => 1, 'turn_no' => 1, 'type' => 'agent_end', 'payload' => []], \JSON_THROW_ON_ERROR)."\n";
                file_put_contents($path, $v2, \FILE_APPEND);
                rename($path, $path.'.replacement-test');
                file_put_contents($path, $v2);
                $service->migrate($directory, false, true, $report);
                $this->assertFileExists($path.'.v1.bak');
                rename($path.'.replacement-test', $path);
                $receipt = $path.'.v1-migration.json';
                $receiptBytes = file_get_contents($receipt);
                $data = json_decode($receiptBytes, true, flags: \JSON_THROW_ON_ERROR);
                unset($data['journal']);
                file_put_contents($receipt, json_encode($data, \JSON_THROW_ON_ERROR));
                $service->migrate($directory, false, true, $report);
                $this->assertFileExists($path.'.v1.bak');
                file_put_contents($receipt, $receiptBytes);
                $service->migrate($directory, false, true, $report);
                $this->assertFileDoesNotExist($path.'.v1.bak');
                $service->migrate($directory, false, false, $report);
                $this->assertSame($v2, file_get_contents($path));
                $this->assertSame($work, file_get_contents($collision));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testMalformedFileIsNotReplacedAndUnownedBackupIsNotDeleted(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('session-migration-malformed');
        try {
            $path = $directory.'/'.basename($directory).'/events.jsonl';
            (new Filesystem())->mkdir(\dirname($path));
            $old = '{"schema_version":"1.0","run_id":"'.basename($directory).'","seq":1,"turn_no":1,"type":"agent_end","payload":[]}';
            $broken = $old."\n{broken\n";
            file_put_contents($path, $broken);
            $service = self::getContainer()->get(SessionHistoryMigrator::class);
            $report = static function (): void {};
            try {
                $service->migrate($directory, false, false, $report);
                $this->fail('A malformed file must not be replaced.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('events.jsonl:2: Syntax error', $exception->getMessage());
            }
            $this->assertSame($broken, file_get_contents($path));
            $this->assertFileDoesNotExist($path.'.v1.bak');
            file_put_contents($path, $old."\n");
            $service->migrate($directory, false, false, $report);
            rename($path.'.v1.bak', $path.'.unrelated');
            symlink($path.'.unrelated', $path.'.v1.bak');
            $service->migrate($directory, false, true, $report);
            $this->assertTrue(is_link($path.'.v1.bak'));
            unlink($path.'.v1.bak');
            file_put_contents($path.'.v1.bak', $old."\n");
            $service->migrate($directory, false, true, $report);
            $this->assertFileExists($path.'.v1.bak');
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }
}
