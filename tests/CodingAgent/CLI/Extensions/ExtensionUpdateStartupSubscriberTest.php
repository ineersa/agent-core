<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI\Extensions;

use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\CLI\Extensions\ExtensionUpdateStartupSubscriber;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ExtensionsConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\ExtensionUpdateService;
use Ineersa\CodingAgent\Tests\Support\ExtensionUpdateFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

// Process isolation is semantic, not synchronization: the startup-once marker
// and PHP's declared extension classes deliberately survive kernel /reload.
#[PreserveGlobalState(false)]
final class ExtensionUpdateStartupSubscriberTest extends TestCase
{
    private ExtensionUpdateFixture $fixture;
    private ExtensionUpdateService $updates;
    private AppConfig $config;
    private TestLogger $logger;
    private string|false $sessionEnvironment;

    protected function setUp(): void
    {
        $this->logger = new TestLogger();
        $this->fixture = new ExtensionUpdateFixture();
        $this->updates = $this->fixture->service(...AttributeSerializerValidatorTestFactory::create());
        $this->config = new AppConfig(tui: new TuiConfig(theme: 'test'), logging: new LoggingConfig(), cwd: $this->fixture->project());
        $this->sessionEnvironment = getenv('HATFIELD_SESSION_ID');
        putenv('HATFIELD_SESSION_ID');
    }

    protected function tearDown(): void
    {
        $this->updates->cleanup();
        $this->fixture->close();
        putenv(false === $this->sessionEnvironment ? 'HATFIELD_SESSION_ID' : 'HATFIELD_SESSION_ID='.$this->sessionEnvironment);
    }

    #[RunInSeparateProcess]
    public function testAutomaticUpdateCompletesBeforeExtensionLoadingAndReloadNeverHotReplacesClasses(): void
    {
        $this->fixture->seed(dependency: true);
        $this->fixture->writePackage('project', '1.1.0', '^1.1');
        $this->fixture->writeDependency('project', '1.1.0');
        $loaded = false;
        $output = $this->dispatch('', afterGate: function () use (&$loaded): void {
            require $this->fixture->root('project').'/vendor/autoload.php';
            self::assertSame('1.1.0', \constant('HatfieldUpdateFixture\\Version::VALUE'));
            $loaded = true;
        });
        $this->assertTrue($loaded);
        $this->assertStringContainsString('Extension updates completed', $output);
        $this->assertStringNotContainsString('Apply exactly', $output);
        $this->fixture->writePackage('project', '1.2.0', '^1.1');
        $this->assertSame('', $this->dispatch(''));
        $this->assertSame('1.1.0', $this->fixture->loadedVersion());
    }

    #[RunInSeparateProcess]
    public function testDisabledLeavesAllPackagesAndLockfilesUntouchedBeforeContinuing(): void
    {
        $this->fixture->seed('home');
        $this->fixture->seed('project');
        $this->fixture->writeAuthentication();
        $this->fixture->writePackage('home', '1.1.0');
        $this->fixture->writePackage('project', '1.2.0');
        $this->config = new AppConfig(tui: new TuiConfig(theme: 'test'), logging: new LoggingConfig(), extensions: new ExtensionsConfig(autoUpdate: false), cwd: $this->fixture->project());
        $beforeHome = $this->fixture->snapshot('home');
        $beforeProject = $this->fixture->snapshot();
        $continued = false;
        $output = $this->dispatch("no\n", afterGate: static function () use (&$continued): void { $continued = true; });
        $this->assertTrue($continued);
        $this->assertSame($beforeHome, $this->fixture->snapshot('home'));
        $this->assertSame($beforeProject, $this->fixture->snapshot());
        $this->assertSame('', $output);
        $this->assertSame([], glob($this->fixture->directory.'/cache/extension-update-plans/*', \GLOB_ONLYDIR));
    }

    #[RunInSeparateProcess]
    public function testUpToDateDoesNotInstallOrPrompt(): void
    {
        $this->fixture->seed();
        $output = $this->dispatch('');
        $this->assertStringNotContainsString('Apply exactly', $output);
        $this->assertStringNotContainsString('composer.lock SHA256', $output);
    }

    #[RunInSeparateProcess]
    public function testCheckFailureWarnsAndContinuesWithInstalledPackages(): void
    {
        $this->fixture->seed();
        $this->fixture->writePackage('project', '2.0.0');
        $continued = false;
        $output = $this->dispatch('', afterGate: function () use (&$continued): void {
            $continued = true;
            self::assertSame('1.0.0', $this->fixture->loadedVersion());
        });
        $this->assertTrue($continued);
        $this->assertStringContainsString('check failed', $output);
        $this->assertStringContainsString('could not be resolved', $output);
        $this->assertSame('warning', $this->logger->records[0]['level']);
        $this->assertStringContainsString('could not be resolved', $this->logger->records[0]['context']['exception']->getMessage());
    }

    #[RunInSeparateProcess]
    public function testDisabledOwningStartupDoesNotEnableUpdatesOnSameProcessReload(): void
    {
        $this->fixture->seed();
        $this->fixture->writePackage('project', '1.1.0');
        $enabled = $this->config;
        $this->config = new AppConfig(tui: new TuiConfig(theme: 'test'), logging: new LoggingConfig(), extensions: new ExtensionsConfig(autoUpdate: false), cwd: $this->fixture->project());
        $this->assertSame('', $this->dispatch(''));
        $this->config = $enabled;
        $this->assertSame('', $this->dispatch(''));
        $this->assertSame('1.0.0', $this->fixture->loadedVersion());
    }

    public static function cleanupCases(): iterable
    {
        yield 'successful resolution' => ['1.1.0', false];
        yield 'failed resolution' => ['2.0.0', true];
    }

    #[RunInSeparateProcess]
    #[DataProvider('cleanupCases')]
    public function testWorkspaceCleanupFailureWarnsAndContinuesWithoutInstalling(string $available, bool $resolutionFailed): void
    {
        $this->fixture->seed();
        $this->fixture->writePackage('project', $available);
        [$serializer, $validator] = AttributeSerializerValidatorTestFactory::create();
        $filesystem = $this->createPartialMock(Filesystem::class, ['remove']);
        $filesystem->expects($this->once())->method('remove')->willThrowException(new \RuntimeException('fixture cleanup denied'));
        $this->updates = $this->fixture->service($serializer, $validator, filesystem: $filesystem);
        $before = $this->fixture->snapshot();
        $continued = false;
        try {
            $output = $this->dispatch('', afterGate: static function () use (&$continued): void { $continued = true; });
            $this->assertTrue($continued);
            $this->assertSame($before, $this->fixture->snapshot());
            $workspace = glob($this->fixture->directory.'/cache/extension-update-plans/*', \GLOB_ONLYDIR)[0];
            $log = $this->logger->records[0];
            $this->assertSame('warning', $log['level']);
            foreach ([$workspace, 'fixture cleanup denied', ...($resolutionFailed ? ['could not be resolved'] : [])] as $message) {
                $this->assertStringContainsString((string) preg_replace('/\s+/', '', $message), (string) preg_replace('/\s+/', '', $output));
                $this->assertStringContainsString($message, $log['context']['exception']->getMessage());
            }
        } finally {
            $this->updates = $this->fixture->service($serializer, $validator);
        }
    }

    // The eligible positive control consumes the process-wide startup-once marker.
    #[RunInSeparateProcess]
    public function testWorkersChildrenAndNoninteractiveInvocationsNeverCheckOrPrompt(): void
    {
        // Any check must fail before Composer can run; the escape stays wholly
        // inside the disposable fixture and is never used for a file write.
        $root = $this->fixture->root('project');
        $this->fixture->filesystem->mkdir($root);
        $this->fixture->filesystem->symlink($this->fixture->directory, $root.'/vendor');
        $this->assertSame('', $this->dispatch('', commandName: 'messenger:consume'));
        $this->assertSame('', $this->dispatch('', options: ['--headless' => true]));
        $this->assertSame('', $this->dispatch('', options: ['--controller' => true]));
        $this->assertSame('', $this->dispatch('', interactive: false));
        putenv('HATFIELD_SESSION_ID=owned-child');
        $this->assertSame('', $this->dispatch(''));

        putenv('HATFIELD_SESSION_ID');
        // The console wraps the warning at the terminal width, so compare without whitespace.
        $this->assertStringContainsString('Composerpathescapestheextensioninstallation', (string) preg_replace('/\s+/', '', $this->dispatch('')));
    }

    /** @param array<string, bool> $options */
    private function dispatch(string $answer, string $commandName = 'agent', array $options = [], bool $interactive = true, ?\Closure $afterGate = null): string
    {
        $command = new Command($commandName);
        $command->addOption('headless', mode: InputOption::VALUE_NONE);
        $command->addOption('controller', mode: InputOption::VALUE_NONE);
        $input = new ArrayInput($options, $command->getDefinition());
        $input->setInteractive($interactive);
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $answer);
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput();
        $events = new EventDispatcher();
        $events->addSubscriber(new ExtensionUpdateStartupSubscriber($this->updates, $this->config, $this->logger));
        if (null !== $afterGate) {
            // Same priority as the existing ExtensionLoaderSubscriber. Loading
            // before the gate would retain 1.0.0 even after Composer installs 1.1.0.
            $events->addListener(ConsoleEvents::COMMAND, $afterGate, 0);
        }
        try {
            $events->dispatch(new ConsoleCommandEvent($command, $input, $output), ConsoleEvents::COMMAND);

            return $output->fetch();
        } finally {
            fclose($stream);
        }
    }
}
