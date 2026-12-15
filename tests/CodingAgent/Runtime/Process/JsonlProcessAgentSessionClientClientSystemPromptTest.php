<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Process;

use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeTransportException;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ControlledJsonlControllerFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\UnusedBackgroundProcessManagerFactory;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The text of a client system prompt reaches a loaded session through the client that attaches it. Real pipes to a
 * scripted controller, which is what shows when the text is stored: once the controller reported its runtime ready,
 * and before the controller is asked to attach the session.
 */
final class JsonlProcessAgentSessionClientClientSystemPromptTest extends PerMethodIsolatedKernelTestCase
{
    public function testAControllerThatReportsNoRuntimeLeavesTheClientsSystemPromptAsItWas(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-prompt');
        try {
            // It leaves at once: as a controller that found the lock of the session held by another live process,
            // which fails before it reports its runtime ready.
            file_put_contents($directory.'/controller.php', '<?php exit(3);');
            $sessionId = $this->sessionRunning('The old text.');
            $client = $this->clientOver($directory.'/controller.php');
            try {
                $client->attach($sessionId, 'The new text.');
                $this->fail('An attach to a controller that reported no runtime was answered.');
            } catch (RuntimeTransportException $e) {
                $this->assertStringStartsWith('Controller process exited while waiting for runtime.ready.', $e->getMessage());
            }

            // A controller that never owned the session stored nothing over what the session ran with.
            $this->assertSame('The old text.', self::getContainer()->get(HatfieldSessionStore::class)->findClientSystemPrompt($sessionId));
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testAStoreTheDatabaseRefusesStopsTheAttachBeforeTheControllerIsAskedToAttach(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-prompt-refused');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $sessionId = $this->sessionRunning('The old text.');
            self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
                "CREATE TRIGGER refuse_the_text BEFORE UPDATE OF client_system_prompt ON hatfield_session BEGIN SELECT RAISE(ABORT, 'refused by the test'); END",
            );

            try {
                $client->attach($sessionId, 'The new text.');
                $this->fail('An attach whose client system prompt was not stored was answered.');
            } catch (DatabaseException $e) {
                $this->assertStringContainsString('refused by the test', $e->getMessage());
            }

            // The controller logs every command it is given, and its input ends with the client: it was asked to
            // attach nothing. The session keeps the text it ran with.
            $client->shutdown();
            $this->assertNotContains('resume', $fixture->commandTypes());
            $this->assertSame('The old text.', self::getContainer()->get(HatfieldSessionStore::class)->findClientSystemPrompt($sessionId));
        } finally {
            $client->shutdown();
            $fixture->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testAClientSystemPromptIsStoredOnceTheControllerIsReadyAndTheControllerIsThenAskedToAttach(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-prompt-stored');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $sessionId = $this->sessionRunning('The old text.');

            $handle = $client->attach($sessionId, 'The new text.');

            $this->assertSame($sessionId, $handle->runId);
            $this->assertSame('The new text.', self::getContainer()->get(HatfieldSessionStore::class)->findClientSystemPrompt($sessionId));
            // The controller reports its runtime ready before it is asked for anything, and is then asked to attach
            // the session it was given the text for.
            $fixture->connect();
            $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
        } finally {
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);
            $client->shutdown();
            $fixture->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testAnAttachWithoutAClientSystemPromptKeepsWhatTheSessionRanWith(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-prompt-kept');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $sessionId = $this->sessionRunning('The text to keep.');

            $client->attach($sessionId);

            $this->assertSame('The text to keep.', self::getContainer()->get(HatfieldSessionStore::class)->findClientSystemPrompt($sessionId));
            $fixture->connect();
            $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
        } finally {
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);
            $client->shutdown();
            $fixture->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    /** The extension session events of this process are given an ordinary session it attaches, never an isolated one. */
    #[DataProvider('isolation')]
    public function testAnIsolatedSessionIsNeverSelectedForTheExtensionSessionEvents(bool $isolated): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-prompt-isolated');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        $publisher = self::getContainer()->get(ExtensionSessionEventPublisher::class);
        try {
            $sessionId = $this->sessionRunning('The client text.');
            self::getContainer()->get(HatfieldSessionStore::class)->updateMetadata($sessionId, ['client_system_prompt_override' => $isolated]);

            $client->attach($sessionId);

            $this->assertSame($isolated ? '' : $sessionId, $publisher->sessionId());
            $fixture->connect();
            $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
        } finally {
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);
            $client->shutdown();
            $fixture->close();
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function isolation(): iterable
    {
        yield 'isolated' => [true];
        yield 'appended' => [false];
    }

    /** A session that ran with the given client system prompt, as one a front-end loads again. */
    private function sessionRunning(string $clientSystemPrompt): string
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $store->updateMetadata($sessionId, ['client_system_prompt' => $clientSystemPrompt]);

        return $sessionId;
    }

    /** The client over the controller at $script, with the session store of this project. */
    private function clientOver(string $script): JsonlProcessAgentSessionClient
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('getConnection');
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects($this->never())->method('getManagerForClass');
        $locator = new class($script) implements AppExecutableLocator {
            public function __construct(private readonly string $script)
            {
            }

            public function command(): array
            {
                return [\PHP_BINARY, $this->script];
            }

            public function path(): string
            {
                return $this->script;
            }
        };

        return new JsonlProcessAgentSessionClient(
            backgroundProcesses: UnusedBackgroundProcessManagerFactory::create($entityManager, $registry),
            runtimeConfig: new RuntimeProcessConfig(executableLocator: $locator, runtimeCwd: \dirname($script)),
            promptTemplatesConfig: new PromptTemplatesRuntimeConfig(),
            toolFilterConfig: new ToolFilterRuntimeConfig(),
            logger: new TestLogger(),
            sessionStore: self::getContainer()->get(HatfieldSessionStore::class),
            childBackground: self::getContainer()->get(ChildInvocationBackgroundService::class),
            backgroundWork: self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            extensionEvents: self::getContainer()->get(ExtensionSessionEventPublisher::class),
        );
    }
}
