<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Process;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ControlledJsonlControllerFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\UnusedBackgroundProcessManagerFactory;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;

/**
 * The MCP servers a client gives a session reach the controller of that session through the client that starts or
 * attaches it, in the shape of a configured server. Real pipes to a scripted controller, which logs every command
 * it is given.
 */
final class JsonlProcessAgentSessionClientClientMcpServersTest extends IsolatedKernelTestCase
{
    private const array ECHO = [
        'name' => 'echo',
        'command' => 'php',
        'args' => ['server.php'],
        'env' => ['TOKEN' => 'the-clients-token'],
    ];
    private const array NOTES = [
        'name' => 'notes',
        'url' => 'https://example.test/mcp',
        'headers' => ['Authorization' => 'Bearer the-clients-header'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Controller pipe fixtures require a non-root process owner.');
        }
    }

    public function testTheServersAClientGivesRideTheCommandThatStartsTheRun(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-servers-start');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $client->start(new StartRunRequest(prompt: 'Read notes.txt', runId: 'run-started', mcpServers: [self::ECHO, self::NOTES]));
            $fixture->connect();

            $start = $fixture->commands()[1];
            $this->assertSame('start_run', $start['type']);
            $this->assertSame([self::ECHO, self::NOTES], $start['payload']['mcp_servers']);
        } finally {
            $this->end($directory, $fixture, $client);
        }
    }

    public function testARunStartedWithoutServersCarriesNoneOnTheWire(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-servers-none');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $client->start(new StartRunRequest(prompt: 'Read notes.txt', runId: 'run-plain'));
            $fixture->connect();

            $this->assertArrayNotHasKey('mcp_servers', $fixture->commands()[1]['payload']);
        } finally {
            $this->end($directory, $fixture, $client);
        }
    }

    public function testTheServersAClientGivesRideTheCommandThatAttachesTheSession(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-servers-attach');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $client->attach('run-attached', null, [self::ECHO]);
            $fixture->connect();

            $resume = $fixture->commands()[1];
            $this->assertSame('resume', $resume['type']);
            $this->assertSame('run-attached', $resume['runId']);
            $this->assertSame(['mcp_servers' => [self::ECHO]], $resume['payload']);
        } finally {
            $this->end($directory, $fixture, $client);
        }
    }

    public function testASessionKeepsTheServersAClientGaveWhenItsControllerIsReplaced(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-servers-replaced');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $client->attach('run-replaced', null, [self::ECHO]);
            $fixture->connect();
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);

            // The next read finds no controller and replaces it, which resumes the session.
            iterator_to_array($client->events('run-replaced'));
            $fixture->connect();

            $commands = $fixture->commands();
            $this->assertSame(['spawn', 'resume', 'spawn', 'resume'], array_column($commands, 'type'));
            // The controller that took over is given the servers as the one that died was.
            $this->assertSame(['mcp_servers' => [self::ECHO]], $commands[3]['payload']);
        } finally {
            $this->end($directory, $fixture, $client);
        }
    }

    public function testAControllerReplacedByALoadCarriesTheServersThatLoadGives(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('jsonl-client-servers-reloaded');
        $fixture = new ControlledJsonlControllerFixture($directory);
        $client = $this->clientOver($fixture->script);
        try {
            $client->attach('run-reloaded', null, [self::ECHO]);
            $fixture->connect();
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);

            // The load finds no controller, replaces it and resumes the session itself: with what this load gives.
            $client->attach('run-reloaded', null, [self::NOTES]);
            $fixture->connect();

            $commands = $fixture->commands();
            $this->assertSame(['spawn', 'resume', 'spawn', 'resume'], array_column($commands, 'type'));
            $this->assertSame(['mcp_servers' => [self::NOTES]], $commands[3]['payload']);
        } finally {
            $this->end($directory, $fixture, $client);
        }
    }

    private function end(string $directory, ControlledJsonlControllerFixture $fixture, JsonlProcessAgentSessionClient $client): void
    {
        $client->shutdown();
        $fixture->close();
        TestDirectoryIsolation::removeDirectory($directory);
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
                // Without the marker of a production controller, so that stopping it is no signal to a tagged process.
                return ['/usr/bin/env', '-u', 'HATFIELD_SESSION_ID', \PHP_BINARY, $this->script];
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
