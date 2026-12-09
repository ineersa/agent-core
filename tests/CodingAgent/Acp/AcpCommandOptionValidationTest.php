<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\CodingAgent\Acp\AcpCommand;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The option values of `hatfield acp` are checked before the agent speaks the protocol: an invalid
 * value fails the command with its error, and nothing of the protocol is written. The kernel runs
 * the command as the console does; the agent process is never started, so this proves the check
 * itself, which the process scenario of {@see AcpCommandTest} leaves to the valid options.
 */
#[CoversClass(AcpCommand::class)]
final class AcpCommandOptionValidationTest extends IsolatedKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The isolated kernel's test database is migrated before the suite runs. DAMA's transaction
        // blocks the migrator's WAL re-entry, so the shared migrator is marked as ran — the same the
        // CLI model option test does for the same command flow.
        $application = new Application(self::$kernel);
        $command = $application->find('acp')->getCommand();
        $codeProperty = new \ReflectionProperty($command, 'code');
        /** @var object $invokable */
        $invokable = $codeProperty->getValue($command);
        $invokableCodeProperty = new \ReflectionProperty($invokable, 'code');
        /** @var \Closure $closure */
        $closure = $invokableCodeProperty->getValue($invokable);
        $acpCommand = (new \ReflectionFunction($closure))->getClosureThis();
        $this->assertInstanceOf(AcpCommand::class, $acpCommand);
        $migratorProperty = new \ReflectionProperty(AcpCommand::class, 'startupDatabaseMigrator');
        /** @var StartupDatabaseMigrator $migrator */
        $migrator = $migratorProperty->getValue($acpCommand);
        $ranProperty = new \ReflectionProperty($migrator, 'ran');
        $ranProperty->setValue($migrator, true);
    }

    #[TestWith([['--model' => 'nope'], 'Invalid --model value "nope".'])]
    #[TestWith([['--model' => 'llama_cpp_test/missing'], 'Model "llama_cpp_test/missing" is not available.'])]
    #[TestWith([['--reasoning' => 'sideways'], 'Invalid reasoning level "sideways".'])]
    public function testAnInvalidModelOrReasoningValueFailsTheCommandBeforeTheAgentSpeaksTheProtocol(array $arguments, string $message): void
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('acp'));

        $failure = null;
        try {
            $tester->execute($arguments, ['interactive' => false]);
        } catch (\Throwable $e) {
            $failure = $e;
        }

        $this->assertNotNull($failure, 'The command served the agent although an option value is invalid.');
        $this->assertStringContainsString($message, $failure->getMessage());
        $this->assertSame('', $tester->getDisplay(), 'The agent wrote to the protocol stream although an option value is invalid.');
    }
}
