<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\CodingAgent\Acp\AcpCommand;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\EditFileTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * `hatfield acp` as the console runs it, up to where its agent would start. The option values are
 * checked before the agent speaks the protocol: an invalid value fails the command with its error,
 * and nothing of the protocol is written. The tool options reach the runtime with the tool of code
 * mode excluded, whatever the settings say. The agent process is never started, so this proves the
 * command itself, which the process scenarios of {@see AcpCommandTest} leave to their valid starts.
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

    /**
     * The tool options the agent is given, and what its startup must leave: the exclusions as the runtime
     * configuration keeps them, the arguments the controller of a session is started with, the environment a
     * consumer that replaces one inherits, and whether the edit tool is offered.
     *
     * @return iterable<string, array{options: array<string, string>, excluded: string, arguments: list<string>, env: array<string, string>, edit: bool}>
     */
    public static function toolOptionsOfTheAgent(): iterable
    {
        yield 'nothing given' => [
            'options' => [],
            'excluded' => '',
            'arguments' => ['--tools-excluded=code_mode'],
            'env' => ['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => 'code_mode', 'HATFIELD_TOOL_SURFACE' => 'direct'],
            'edit' => true,
        ];
        yield 'code mode asked for' => [
            'options' => ['--tools' => 'code_mode'],
            'excluded' => '',
            'arguments' => ['--tools=code_mode', '--tools-excluded=code_mode'],
            'env' => ['HATFIELD_TOOLS' => 'code_mode', 'HATFIELD_TOOLS_EXCLUDED' => 'code_mode', 'HATFIELD_TOOL_SURFACE' => 'direct'],
            'edit' => false,
        ];
        yield 'another tool excluded' => [
            'options' => ['--tools-excluded' => 'bash'],
            'excluded' => 'bash',
            'arguments' => ['--tools-excluded=bash,code_mode'],
            'env' => ['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => 'bash,code_mode', 'HATFIELD_TOOL_SURFACE' => 'direct'],
            'edit' => true,
        ];
        yield 'code mode excluded already' => [
            'options' => ['--tools-excluded' => 'code_mode'],
            'excluded' => 'code_mode',
            'arguments' => ['--tools-excluded=code_mode'],
            'env' => ['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => 'code_mode', 'HATFIELD_TOOL_SURFACE' => 'direct'],
            'edit' => true,
        ];
    }

    /**
     * Every session runs on the direct surface, so with code mode off, whatever the settings say; the project of
     * this class has it on. The surface adds the tool to the exclusions every process of a session is started
     * with, and travels in their environment to the consumers and their child runs. An exclusion wins over the
     * allowlist, so `--tools` cannot bring the tool back.
     *
     * @param array<string, string> $options
     * @param list<string>          $arguments
     * @param array<string, string> $env
     */
    #[DataProvider('toolOptionsOfTheAgent')]
    public function testTheAgentAlwaysStartsOnTheDirectSurfaceWithoutCodeMode(array $options, string $excluded, array $arguments, array $env, bool $edit): void
    {
        $container = self::getContainer();
        // The premise: the settings ask for the cli surface and code mode, so only the command keeps them out.
        $this->assertTrue($container->get(CodeModeConfig::class)->enabled, 'The project does not have code mode on, so this test would prove nothing.');
        $this->assertSame(ToolSurfaceModeEnum::Cli, $container->get(AppConfig::class)->tools->surface, 'The project does not ask for the cli surface.');

        $this->runTheAgentUpToItsStartup($options);

        $filter = $container->get(ToolFilterRuntimeConfig::class);
        $this->assertSame(ToolSurfaceModeEnum::Direct, $filter->surface, 'The agent does not run on the direct surface.');
        $this->assertSame($excluded, $filter->toolsExcluded, 'The startup changed the exclusions it was given.');
        // What the controller of every session is started with, and what a consumer that replaces one inherits.
        $this->assertSame($arguments, $filter->controllerArgs(), 'The controller of a session would be started with other tool options.');
        $this->assertSame($env, $filter->processEnv(), 'The processes of a session would inherit other tool options.');

        // The process of the agent itself: the tool is not one it offers or would run, and the tools stay direct.
        $registry = $container->get(ToolRegistryInterface::class);
        $this->assertNull($registry->toolDefinition(CodeModeTool::NAME), 'The agent would offer the tool of code mode.');
        $this->assertNotContains(CodeModeTool::NAME, $registry->activeToolNames(), 'The tool of code mode is among the tools of the agent.');
        $this->assertSame(
            $edit,
            null !== $registry->toolDefinition(EditFileTool::NAME),
            $edit ? 'The edit tool is not offered directly.' : 'The edit tool is offered although code mode alone was allowed.',
        );
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        // The project asks for the cli surface and code mode, as a project may: the command must run on the direct
        // surface and exclude the tool all the same. The file is the one the harness wrote for this class, and its
        // model catalog stays.
        $target = $classCwd.'/.hatfield/settings.yaml';
        self::assertSame($classCwd.'/.hatfield', realpath(\dirname($target)));
        self::assertFalse(is_link($target));
        $settings = Yaml::parseFile($target);
        self::assertIsArray($settings);
        $settings['tools']['surface'] = 'cli';
        $settings['tools']['code_mode']['enabled'] = true;
        file_put_contents($target, Yaml::dump($settings, 8, 4));
    }

    /**
     * Runs `acp` as the console does. An invalid model stops the command where its startup is applied and its agent
     * is not started yet: that is as far as a test can run it, since the agent would speak the protocol on the
     * streams of this process.
     *
     * @param array<string, string> $options
     */
    private function runTheAgentUpToItsStartup(array $options): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('acp'));

        $failure = null;
        try {
            $tester->execute($options + ['--model' => 'nope'], ['interactive' => false]);
        } catch (\Throwable $e) {
            $failure = $e;
        }

        $this->assertNotNull($failure, 'The agent was started: an invalid model did not stop the command.');
        $this->assertStringContainsString('Invalid --model value "nope".', $failure->getMessage(), 'The command did not stop where its startup was applied.');
        $this->assertSame('', $tester->getDisplay(), 'The agent wrote to the protocol stream.');
    }
}
