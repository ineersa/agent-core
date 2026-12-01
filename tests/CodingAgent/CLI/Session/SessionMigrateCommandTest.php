<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI\Session;

use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class SessionMigrateCommandTest extends IsolatedKernelTestCase
{
    public function testDefaultProjectDryRunMigrationAndCleanup(): void
    {
        $project = $this->isolatedCwd();
        $id = basename($project).'-migration';
        $path = $project.'/.hatfield/sessions/'.$id.'/events.jsonl';
        (new Filesystem())->mkdir(\dirname($path));
        $original = json_encode(['schema_version' => '1.0', 'run_id' => $id, 'seq' => 1, 'turn_no' => 0, 'type' => 'agent_end', 'payload' => []], \JSON_THROW_ON_ERROR)."\n";
        file_put_contents($path, $original);
        $tester = new CommandTester((new Application(self::$kernel))->find('session:migrate'));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString($path.': would migrate', $tester->getDisplay());
        $this->assertStringContainsString(\sprintf('Estimated backup size: %d bytes; peak temporary file: %d bytes.', \strlen($original), \strlen($original)), $tester->getDisplay());
        $this->assertSame($original, file_get_contents($path));
        $this->assertFileDoesNotExist($path.'.v1.bak');
        $this->assertFileDoesNotExist($path.'.v1-migration.json');

        $this->assertSame(Command::SUCCESS, $tester->execute(['--cwd' => $project]));
        $this->assertStringContainsString($path.': migrated', $tester->getDisplay());
        $this->assertSame(str_replace('"1.0"', '"2.0"', $original), file_get_contents($path));
        $this->assertSame($original, file_get_contents($path.'.v1.bak'));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--cleanup-backups' => true, '--dry-run' => true]));
        $this->assertStringContainsString('would clean backup', $tester->getDisplay());
        $this->assertFileExists($path.'.v1.bak');
        $this->assertSame(Command::SUCCESS, $tester->execute(['--cleanup-backups' => true]));
        $this->assertStringContainsString('cleaned backup', $tester->getDisplay());
        $this->assertFileDoesNotExist($path.'.v1.bak');
    }

    public function testInvalidProjectAndMalformedLogReturnNonzeroWithDiagnostics(): void
    {
        $project = $this->isolatedCwd();
        $tester = new CommandTester((new Application(self::$kernel))->find('session:migrate'));
        $this->assertSame(Command::INVALID, $tester->execute(['--cwd' => $project.'/not-a-project'], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString('Invalid project working directory.', $tester->getErrorOutput());

        $path = $project.'/.hatfield/sessions/malformed/events.jsonl';
        (new Filesystem())->mkdir(\dirname($path));
        file_put_contents($path, "{broken\n");
        $this->assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString($path.':1: Syntax error', $tester->getErrorOutput());
        $this->assertSame("{broken\n", file_get_contents($path));
    }

    public function testValidJsonWithMissingRequiredHistoryFieldsIsNotPublished(): void
    {
        $project = $this->isolatedCwd();
        $id = basename($project).'-incomplete';
        $path = $project.'/.hatfield/sessions/'.$id.'/events.jsonl';
        (new Filesystem())->mkdir(\dirname($path));
        $event = ['schema_version' => '1.0', 'run_id' => $id, 'seq' => 1, 'turn_no' => 0];
        $tester = new CommandTester((new Application(self::$kernel))->find('session:migrate'));
        foreach ([
            [['payload' => []], 'Legacy event [type]: This field is missing.'],
            [['type' => 'agent_end'], 'Legacy event [payload]: This field is missing.'],
            [['type' => 'tool_execution_end', 'payload' => ['tool_result' => ['run_id' => $id]]], 'Legacy tool result envelope [turn_no]: This field is missing.'],
        ] as [$fields, $diagnostic]) {
            $original = json_encode($event + $fields, \JSON_THROW_ON_ERROR)."\n";
            file_put_contents($path, $original);
            $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
            $this->assertStringContainsString($path.':1 (seq 1): '.$diagnostic, $tester->getErrorOutput());
            $this->assertSame($original, file_get_contents($path));
            $this->assertFileDoesNotExist($path.'.v1.bak');
            $this->assertFileDoesNotExist($path.'.v1-migration.json');
        }
    }
}
