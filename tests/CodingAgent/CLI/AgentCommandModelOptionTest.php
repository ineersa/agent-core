<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\CLI\AgentCommand;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\SettingsLayerEnum;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Migrations\StartupDatabaseMigrator;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Controller\HeadlessController;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SessionEventRecorder;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionClosingEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionSelectedEvent;
use Ineersa\Tui\Application\InteractiveMode;
use Ineersa\Tui\Application\SessionInitializer;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\ThemeRegistry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\InvokableCommand;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @covers \Ineersa\CodingAgent\CLI\AgentCommand
 *
 * Public startup contract for --resume/--model/--reasoning:
 *  - prompt-bearing launches still ride StartRunRequest,
 *  - prompt-less --resume with explicit options updates session selection
 *    through the real container AgentCommand before InteractiveMode::run,
 *    and leaves the user's default model and reasoning alone,
 *  - omitted resume options preserve the existing session selection,
 *  - invalid --reasoning fails before any model write.
 */
final class AgentCommandModelOptionTest extends IsolatedKernelTestCase
{
    private string $homeDir = '';
    private ?string $previousHome = null;
    private HatfieldSessionStore $sessionStore;
    private string $sessionId = '';

    /** @var array{async: bool, sigterm: callable|int|string|null, sigint: callable|int|string|null, sighup: callable|int|string|null, themes: array<string, ThemePalette>, migratorRan: bool}|null */
    private ?array $armedCleanup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->homeDir = TestDirectoryIsolation::createProjectTempDir('hatfield-agent-model-home', 0o750);
        TestDirectoryIsolation::createHatfieldTree($this->homeDir, withSessions: false);
        TestDirectoryIsolation::createHatfieldTree($this->isolatedCwd(), withSessions: true);

        $previousHome = $_SERVER['HOME'] ?? getenv('HOME') ?: null;
        $this->previousHome = \is_string($previousHome) ? $previousHome : null;
        $_SERVER['HOME'] = $this->homeDir;
        $_ENV['HOME'] = $this->homeDir;
        putenv('HOME='.$this->homeDir);

        /** @var HatfieldSessionStore $sessionStore */
        $sessionStore = self::getContainer()->get(HatfieldSessionStore::class);
        $this->sessionStore = $sessionStore;

        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $entity = new HatfieldSession();
        $entity->cwd = $this->isolatedCwd();
        $entity->model = 'llama_cpp_test/test';
        $entity->modelProvider = 'llama_cpp_test';
        $entity->modelName = 'test';
        $entity->reasoning = 'medium';
        $entityManager->persist($entity);
        $entityManager->flush();
        $this->sessionId = (string) $entity->id;
    }

    protected function tearDown(): void
    {
        $this->restoreArmedSharedState();

        if (null !== $this->previousHome) {
            $_SERVER['HOME'] = $this->previousHome;
            $_ENV['HOME'] = $this->previousHome;
            putenv('HOME='.$this->previousHome);
        } else {
            unset($_SERVER['HOME'], $_ENV['HOME']);
            putenv('HOME');
        }

        if ('' !== $this->homeDir) {
            TestDirectoryIsolation::removeDirectory($this->homeDir);
        }

        parent::tearDown();
    }

    #[Test]
    public function promptWithModelBuildsFullRequest(): void
    {
        $request = $this->buildInitialRequest('hello', 'llama_cpp_test/test', '');

        $this->assertNotNull($request);
        $this->assertSame('hello', $request->prompt);
        $this->assertSame('hello', $request->localPromptText);
        $this->assertSame('llama_cpp_test/test', $request->model);
        $this->assertNull($request->reasoning);
    }

    #[Test]
    public function promptStartsWithTheRequestedNonDefaultModel(): void
    {
        $request = $this->buildInitialRequest('hello', 'llama_cpp_test/alt', 'high');
        $state = self::getContainer()->get(SessionInitializer::class)->initialize(request: $request);

        $this->assertSame($state->sessionId, $state->request?->runId);
        $this->assertSame('llama_cpp_test/alt', $state->request?->model);
        $this->assertSame('high', $state->request?->reasoning);
        $this->assertSame('hello', $state->request?->prompt);
    }

    #[Test]
    public function promptWithoutOptionsBuildsPlainRequest(): void
    {
        $request = $this->buildInitialRequest('hello', '', '');

        $this->assertNotNull($request);
        $this->assertSame('hello', $request->prompt);
        $this->assertNull($request->model);
        $this->assertNull($request->reasoning);
    }

    #[Test]
    public function noPromptBuildsNoRequest(): void
    {
        $this->assertNull($this->buildInitialRequest('', 'llama_cpp_test/test', 'high'));
        $this->assertNull($this->buildInitialRequest('', '', ''));
    }

    #[Test]
    public function testDraftSelectionBelongsToAnAllocatedSession(): void
    {
        $initializer = self::getContainer()->get(SessionInitializer::class);
        $state = $initializer->initializeDraft(new StartRunRequest(prompt: '', model: 'llama_cpp_test/alt', reasoning: 'high'));

        $this->assertNotSame('', $state->sessionId);
        $this->assertNull($state->handle);
        $this->assertNull($state->request);
        $session = $this->sessionStore->findSession($state->sessionId);
        $this->assertTrue($session?->draft);
        $this->assertSame('llama_cpp_test/alt', $session->model);
        $this->assertSame('high', $session->reasoning);
    }

    #[Test]
    public function publicResumeRejectsPersistedDraft(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();
        $id = $this->sessionStore->createSession(draft: true);
        $this->expectExceptionMessage('Session not found: "'.$id.'"');
        $this->invokePublicAgentCommand(['command' => 'agent', '--resume' => $id]);
    }

    #[Test]
    public function temporaryRefusesResumeBeforeAnythingStarts(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();
        $id = $this->sessionStore->createSession('kept');

        $this->expectExceptionMessage('--temporary cannot be combined with --resume');
        $this->invokePublicAgentCommand(['command' => 'agent', '--temporary' => true, '--resume' => $id]);
    }

    #[Test]
    public function temporaryRefusesResumeLatest(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();
        $this->sessionStore->createSession('kept');

        $this->expectExceptionMessage('--temporary cannot be combined with --resume');
        $this->invokePublicAgentCommand(['command' => 'agent', '--temporary' => true, '--resume' => 'latest']);
    }

    #[Test]
    public function finalQuitDeletesTheEndedTemporarySessionAfterItsControllerStopped(): void
    {
        $temporary = $this->sessionStore->createSession('secret', temporary: true);
        $kept = $this->sessionStore->createSession('kept');
        $agentCommand = $this->resolveContainerAgentCommand();

        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('shutdown')->willReturnCallback(function () use ($temporary): void {
            // The controller wrote into the session directory: it must be stopped before the deletion.
            $this->assertTrue($this->sessionStore->exists($temporary));
        });
        $deleteEndedTemporarySession = new \ReflectionMethod(AgentCommand::class, 'deleteEndedTemporarySession');
        $deleteEndedTemporarySession->invoke($agentCommand, $client, $temporary);
        $this->assertNull($this->sessionStore->findSession($temporary));
        $this->assertDirectoryDoesNotExist($this->sessionStore->resolveSessionsBasePath().'/'.$temporary);

        // Removed by retention while its TUI stayed open: the controller may still write into
        // the directory, so it is stopped, and the missing row is not an error.
        $alreadyRemoved = $this->createMock(AgentSessionClient::class);
        $alreadyRemoved->expects($this->once())->method('shutdown');
        $deleteEndedTemporarySession->invoke($agentCommand, $alreadyRemoved, $temporary);

        // The final quit of an ordinary session leaves its client to process exit as before.
        $ordinary = $this->createMock(AgentSessionClient::class);
        $ordinary->expects($this->never())->method('shutdown');
        $deleteEndedTemporarySession->invoke($agentCommand, $ordinary, null);

        $this->assertNotNull($this->sessionStore->findSession($kept));
    }

    #[Test]
    public function publicStartupAbortClosesTheSelectedSessionWithTheOriginalError(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $publisher = self::getContainer()->get(ExtensionSessionEventPublisher::class);
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher->select($this->sessionId, true);
        try {
            $this->invokePublicAgentCommand(['command' => 'agent', '--resume' => $this->sessionId]);
            $this->fail('Armed InteractiveMode abort must propagate');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('is not registered', $exception->getMessage());
            $publisher->close();
            $this->assertEquals([
                new SessionSelectedEvent($this->sessionId, true),
                new SessionClosingEvent($this->sessionId, 'failure', $exception->getMessage()),
            ], $recorder->events);
        } finally {
            $dispatcher->removeSubscriber($recorder);
            $this->restoreArmedSharedState();
        }
    }

    #[Test]
    public function retiredInProcessTransportOptionIsRejectedBeforeStartup(): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('The "--transport" option does not exist.');

        $this->invokePublicAgentCommand([
            'command' => 'agent',
            '--resume' => $this->sessionId,
            '--transport' => 'in-process',
        ]);
    }

    #[Test]
    public function publicStartupCreatesProjectGitignoreWhenMissing(): void
    {
        $path = $this->isolatedCwd().'/.hatfield/.gitignore';
        unlink($path);
        $this->armInteractiveModeAbortBeforeSessionLoop();

        try {
            $this->invokePublicAgentCommand([
                'command' => 'agent',
                '--resume' => $this->sessionId,
            ]);
            $this->fail('Armed InteractiveMode abort must surface after startup');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is not registered', $e->getMessage());
        } finally {
            $this->restoreArmedSharedState();
        }

        $rules = file_get_contents($path);
        $this->assertIsString($rules);
        $this->assertStringContainsString("sessions/\n", $rules);
        $this->assertStringContainsString("cache-*/\n", $rules);
        $this->assertStringContainsString("state.sqlite*\n", $rules);
        $this->assertStringNotContainsString("\nsettings.yaml\n", $rules);
    }

    #[Test]
    public function publicStartupResumeAppliesExplicitOverridesBeforeInteractiveMode(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();
        // Ask the writer: the class-scoped container may have resolved HOME before this method's.
        $userSettings = self::getContainer()->get(SettingsOverrideWriter::class)->layerPath(SettingsLayerEnum::User, '');
        $userSettingsBefore = is_file($userSettings) ? file_get_contents($userSettings) : null;

        try {
            $this->invokePublicAgentCommand([
                'command' => 'agent',
                '--resume' => $this->sessionId,
                '--model' => 'llama_cpp_test/alt',
                '--reasoning' => 'high',
            ]);
            $this->fail('Armed InteractiveMode abort must surface after resume overrides apply');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Theme "', $e->getMessage());
            $this->assertStringContainsString('is not registered', $e->getMessage());
        } finally {
            $this->restoreArmedSharedState();
        }

        $session = $this->sessionStore->findSession($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('llama_cpp_test/alt', $session->model);
        $this->assertSame('llama_cpp_test', $session->modelProvider);
        $this->assertSame('alt', $session->modelName);
        $this->assertSame('high', $session->reasoning);
        // The overrides belong to the resumed session: the user's defaults stay as they were.
        $this->assertSame($userSettingsBefore, is_file($userSettings) ? file_get_contents($userSettings) : null);
        $ai = self::getContainer()->get(AppConfig::class)->ai;
        $this->assertSame('llama_cpp_test/test', $ai?->defaultModel);
        $this->assertSame('medium', $ai->defaultReasoning);
        $this->assertNull($this->buildInitialRequest('', 'llama_cpp_test/alt', 'high'));
    }

    #[Test]
    public function publicStartupResumePreservesSessionWhenOptionsOmitted(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();

        try {
            $this->invokePublicAgentCommand([
                'command' => 'agent',
                '--resume' => $this->sessionId,
            ]);
            $this->fail('Armed InteractiveMode abort must surface after public resume startup');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Theme "', $e->getMessage());
            $this->assertStringContainsString('is not registered', $e->getMessage());
        } finally {
            $this->restoreArmedSharedState();
        }

        $session = $this->sessionStore->findSession($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('llama_cpp_test/test', $session->model);
        $this->assertSame('medium', $session->reasoning);
    }

    #[Test]
    public function publicStartupResumeWithInvalidReasoningDoesNotChangeModel(): void
    {
        $this->armInteractiveModeAbortBeforeSessionLoop();

        try {
            $this->invokePublicAgentCommand([
                'command' => 'agent',
                '--resume' => $this->sessionId,
                '--model' => 'llama_cpp_test/test',
                '--reasoning' => 'super-genius',
            ]);
            $this->fail('Invalid --reasoning must fail before InteractiveMode starts');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid reasoning level "super-genius"', $e->getMessage());
        } finally {
            $this->restoreArmedSharedState();
        }

        $session = $this->sessionStore->findSession($this->sessionId);
        $this->assertNotNull($session);
        $this->assertSame('llama_cpp_test/test', $session->model);
        $this->assertSame('medium', $session->reasoning);
    }

    // Other startup cases initialize the shared command. A fresh process proves
    // construction before first use without depending on test order.
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function resolvingAgentCommandDoesNotInitializeModeSpecificDependencies(): void
    {
        $agentCommand = $this->resolveContainerAgentCommand();

        $this->assertLazyUninitialized($agentCommand, 'processClient', JsonlProcessAgentSessionClient::class);
        $this->assertLazyUninitialized($agentCommand, 'interactiveMode', InteractiveMode::class);
        $this->assertLazyUninitialized($agentCommand, 'controller', HeadlessController::class);

        $container = self::getContainer();
        $privates = new \ReflectionProperty(Container::class, 'privates');
        $this->assertArrayNotHasKey(JsonlProcessAgentSessionClient::class, $privates->getValue(self::$kernel->getContainer()));
        $client = (new \ReflectionProperty(AgentCommand::class, 'processClient'))->getValue($agentCommand);
        $realClient = (new \ReflectionClass($client))->initializeLazyObject($client);
        $this->assertSame($container->get(JsonlProcessAgentSessionClient::class), $realClient);
        $this->assertSame($realClient, $privates->getValue(self::$kernel->getContainer())[JsonlProcessAgentSessionClient::class]);
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        // Seed a second available model before AppConfig boots so public resume
        // can prove a real --model override without depending on host ~/.hatfield.
        file_put_contents($classCwd.'/.hatfield/settings.yaml', <<<'YAML'
ai:
    default_model: llama_cpp_test/test
    default_reasoning: medium
    providers:
        llama_cpp_test:
            type: generic
            enabled: true
            base_url: 'http://127.0.0.1:9052/v1'
            api: openai-completions
            api_key: dummy
            completions_path: /chat/completions
            supports_completions: true
            models:
                test:
                    id: test
                    name: test
                    context_window: 8192
                    max_tokens: 1024
                    input: [text]
                    tool_calling: true
                    reasoning: true
                    reasoning_levels: [off, low, medium, high]
                alt:
                    id: alt
                    name: alt
                    context_window: 8192
                    max_tokens: 1024
                    input: [text]
                    tool_calling: true
                    reasoning: true
                    reasoning_levels: [off, low, medium, high]
YAML);
    }

    /**
     * @param array<string, scalar> $input
     */
    private function invokePublicAgentCommand(array $input): int
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);

        return $application->run(new ArrayInput($input), new NullOutput());
    }

    /**
     * Force InteractiveMode::run to throw at theme resolution, after AgentCommand
     * has already applied resume overrides and before the TUI session loop starts.
     *
     * Snapshots shared signal / theme / migrator state so later cases and other
     * suites do not inherit InteractiveMode's process-wide handlers.
     */
    private function armInteractiveModeAbortBeforeSessionLoop(): void
    {
        $this->restoreArmedSharedState();

        $agentCommand = $this->resolveContainerAgentCommand();
        $migratorProperty = new \ReflectionProperty(AgentCommand::class, 'startupDatabaseMigrator');
        /** @var StartupDatabaseMigrator $migrator */
        $migrator = $migratorProperty->getValue($agentCommand);
        $ranProperty = new \ReflectionProperty($migrator, 'ran');
        $migratorRan = (bool) $ranProperty->getValue($migrator);
        // IsolatedKernelTestCase already migrated the test DB. Mark the shared
        // StartupDatabaseMigrator as ran so AgentCommand skips WAL re-entry
        // under DAMA before the resume override path under test.
        $ranProperty->setValue($migrator, true);

        $interactiveProperty = new \ReflectionProperty(AgentCommand::class, 'interactiveMode');
        /** @var InteractiveMode $interactiveMode */
        $interactiveMode = $interactiveProperty->getValue($agentCommand);

        $themeRegistryProperty = new \ReflectionProperty(InteractiveMode::class, 'themeRegistry');
        /** @var ThemeRegistry $themeRegistry */
        $themeRegistry = $themeRegistryProperty->getValue($interactiveMode);

        $themesProperty = new \ReflectionProperty(ThemeRegistry::class, 'themes');
        /** @var array<string, ThemePalette> $themes */
        $themes = $themesProperty->getValue($themeRegistry);

        $async = false;
        $sigterm = null;
        $sigint = null;
        $sighup = null;
        if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal') && \function_exists('pcntl_signal_get_handler')) {
            // Snapshot before InteractiveMode::run installs exit(0) handlers.
            $async = (bool) pcntl_async_signals();
            $sigterm = pcntl_signal_get_handler(\SIGTERM);
            $sigint = pcntl_signal_get_handler(\SIGINT);
            $sighup = pcntl_signal_get_handler(\SIGHUP);
        }

        $this->armedCleanup = [
            'async' => $async,
            'sigterm' => $sigterm,
            'sigint' => $sigint,
            'sighup' => $sighup,
            'themes' => $themes,
            'migratorRan' => $migratorRan,
        ];

        // Empty the registry so InteractiveMode aborts at getOrThrow after
        // AgentCommand has already applied resume overrides.
        $themesProperty->setValue($themeRegistry, []);
    }

    private function restoreArmedSharedState(): void
    {
        if (null === $this->armedCleanup) {
            return;
        }

        $cleanup = $this->armedCleanup;
        $this->armedCleanup = null;

        $agentCommand = $this->resolveContainerAgentCommand();

        $migratorProperty = new \ReflectionProperty(AgentCommand::class, 'startupDatabaseMigrator');
        /** @var StartupDatabaseMigrator $migrator */
        $migrator = $migratorProperty->getValue($agentCommand);
        $ranProperty = new \ReflectionProperty($migrator, 'ran');
        $ranProperty->setValue($migrator, $cleanup['migratorRan']);

        $interactiveProperty = new \ReflectionProperty(AgentCommand::class, 'interactiveMode');
        /** @var InteractiveMode $interactiveMode */
        $interactiveMode = $interactiveProperty->getValue($agentCommand);
        $themeRegistryProperty = new \ReflectionProperty(InteractiveMode::class, 'themeRegistry');
        /** @var ThemeRegistry $themeRegistry */
        $themeRegistry = $themeRegistryProperty->getValue($interactiveMode);
        $themesProperty = new \ReflectionProperty(ThemeRegistry::class, 'themes');
        $themesProperty->setValue($themeRegistry, $cleanup['themes']);

        if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal')) {
            // Restore the prior async flag exactly; never force false.
            pcntl_async_signals($cleanup['async']);
            if (null !== $cleanup['sigterm']) {
                pcntl_signal(\SIGTERM, $cleanup['sigterm']);
            }
            if (null !== $cleanup['sigint']) {
                pcntl_signal(\SIGINT, $cleanup['sigint']);
            }
            if (null !== $cleanup['sighup']) {
                pcntl_signal(\SIGHUP, $cleanup['sighup']);
            }
        }
    }

    private function resolveContainerAgentCommand(): AgentCommand
    {
        $application = new Application(self::$kernel);
        $command = $application->find('agent')->getCommand();

        $codeProperty = new \ReflectionProperty(Command::class, 'code');
        /** @var InvokableCommand $invokable */
        $invokable = $codeProperty->getValue($command);

        $invokableCodeProperty = new \ReflectionProperty(InvokableCommand::class, 'code');
        /** @var \Closure $closure */
        $closure = $invokableCodeProperty->getValue($invokable);
        $agentCommand = (new \ReflectionFunction($closure))->getClosureThis();
        $this->assertInstanceOf(AgentCommand::class, $agentCommand);

        return $agentCommand;
    }

    private function buildInitialRequest(string $prompt, string $model, string $reasoning): ?StartRunRequest
    {
        $method = new \ReflectionMethod(AgentCommand::class, 'buildInitialRequest');

        return $method->invoke(null, $prompt, $model, $reasoning);
    }

    /**
     * @param class-string $expectedType
     */
    private function assertLazyUninitialized(AgentCommand $agentCommand, string $property, string $expectedType): void
    {
        $value = (new \ReflectionProperty(AgentCommand::class, $property))->getValue($agentCommand);
        $this->assertInstanceOf($expectedType, $value);
        $this->assertTrue(
            (new \ReflectionClass($value))->isUninitializedLazyObject($value),
            \sprintf('Expected %s to remain uninitialized after AgentCommand resolution.', $property),
        );
    }
}
