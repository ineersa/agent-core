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
 * A load that finds the controller of a session gone replaces it and resumes the session with the servers that load
 * gives, not with those an earlier start or attach left. Real pipes to a scripted controller, which logs every
 * command it is given.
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
