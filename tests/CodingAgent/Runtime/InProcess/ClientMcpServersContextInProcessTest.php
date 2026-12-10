<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Yaml\Yaml;

/**
 * With code mode on, every MCP server is reached through mcp_tool(), so the mcp_servers context is where the model
 * learns of one: the servers an ACP client gave the session at session/new or session/load are listed there beside
 * the configured ones. The runner is replaced by one that only records what it is given, so no model turn runs.
 *
 * @covers \Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient::start
 * @covers \Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient::attach
 */
final class ClientMcpServersContextInProcessTest extends IsolatedKernelTestCase
{
    private const array CLIENT_SERVER = ['name' => 'client-docs', 'command' => 'not-launched', 'args' => []];

    private StartCapturingNoopAgentRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        /* @var StartCapturingNoopAgentRunner $runner */
        $this->runner = self::getContainer()->get(AgentRunnerInterface::class);
        $this->runner->starts = [];
    }

    public function testAStartListsTheServersTheClientGaveBesideTheConfiguredOnes(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();

        $this->client()->start(new StartRunRequest(prompt: 'hi', runId: $sessionId, mcpServers: [self::CLIENT_SERVER]));

        $this->assertSame(
            ["<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\nconfigured: Configured service\nclient-docs: use describeServer()\n</mcp_servers>"],
            self::mcpServersTexts($this->startedMessages()),
        );
    }

    public function testAStartWithoutClientServersListsTheConfiguredOnesAlone(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();

        $this->client()->start(new StartRunRequest(prompt: 'hi', runId: $sessionId));

        $this->assertSame(
            ["<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\nconfigured: Configured service\n</mcp_servers>"],
            self::mcpServersTexts($this->startedMessages()),
        );
    }

    public function testASessionLoadListsTheServersTheClientGaveAndALoadWithoutThemDoesNot(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();
        // The session was started before, so attaching to it recovers a run that has a history.
        PreparedEventStoreSeeder::append(
            self::getContainer()->get(PreparedTransitionEventStoreInterface::class),
            RunEvent::forAppend($sessionId, 0, 'run_started', ['payload' => [
                'metadata' => ['model' => 'test/model', 'session' => []],
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Earlier question.']]]],
            ]]),
        );

        $this->attach($sessionId, [self::CLIENT_SERVER]);
        $this->attach($sessionId, []);

        $refreshed = array_values(array_filter(
            self::getContainer()->get(SessionRunEventStore::class)->allFor($sessionId),
            static fn ($event): bool => 'context_refreshed' === $event->type,
        ));
        $this->assertCount(2, $refreshed);
        $this->assertStringContainsString("\nclient-docs: use describeServer()\n", implode('', self::mcpServersTexts($refreshed[0]->payload['messages'])));
        $this->assertSame(
            ["<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\nconfigured: Configured service\n</mcp_servers>"],
            self::mcpServersTexts($refreshed[1]->payload['messages']),
        );
    }

    /**
     * The catalog of a session outlives the servers its client gave, which no file keeps. A session/load that does
     * not give a server again drops it from the catalog before the session can run a turn, so no request is offered
     * its tools while MCP discovery has yet to write the new catalog.
     */
    public function testASessionLoadDropsTheClientServersItDoesNotGiveAgainBeforeTheSessionRuns(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();
        $this->assertMatchesRegularExpression('/^\d+$/', $sessionId, 'Session ids are whole numbers in string form, the case integer array keys break.');
        PreparedEventStoreSeeder::append(
            self::getContainer()->get(PreparedTransitionEventStoreInterface::class),
            RunEvent::forAppend($sessionId, 0, 'run_started', ['payload' => [
                'metadata' => ['model' => 'test/model', 'session' => []],
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Earlier question.']]]],
            ]]),
        );
        $catalogs = self::getContainer()->get(McpToolCatalogStoreInterface::class);
        $server = static fn (string $name, bool $client): array => [
            'serverName' => $name, 'transport' => 'stdio', 'status' => 'connected', 'client' => $client,
            'tools' => [['hatfieldName' => $name.'_lookup', 'serverName' => $name, 'mcpName' => 'lookup', 'description' => 'Lookup', 'inputSchema' => ['type' => 'object']]],
        ];
        // As the earlier load left it: the configured server and two the client gave then.
        $catalogs->write($sessionId, McpToolCatalogDTO::fromArray(['runId' => $sessionId, 'generation' => 3, 'servers' => [
            'configured' => $server('configured', false),
            'gone' => $server('gone', true),
            'kept' => $server('kept', true),
        ]]));

        // The client gives one of them again; the attach has not been handled yet, so no turn can run.
        $this->client()->attach($sessionId, clientMcpServers: [['name' => 'kept', 'command' => 'not-launched', 'args' => []]]);

        $catalog = $catalogs->read($sessionId);
        $this->assertNotNull($catalog);
        $this->assertSame(['configured', 'kept'], array_keys($catalog->servers));
        $this->assertSame(4, $catalog->generation, 'A new generation, so readers see the change.');
        // What the tool-set resolver registers for the session's requests from now on.
        self::getContainer()->get(McpToolRegistrar::class)->registerUsingCatalogFrom($sessionId, $sessionId);
        $registry = self::getContainer()->get(ToolRegistryInterface::class);
        $this->assertNotNull($registry->toolDefinition('kept_lookup'));
        $this->assertNull($registry->toolDefinition('gone_lookup'));
    }

    protected static function configureBootedClassContainer(): void
    {
        // The spy replaces the runner before any service resolves it: the container is shared by the methods.
        self::getContainer()->set(AgentRunnerInterface::class, new StartCapturingNoopAgentRunner());
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        // One model, so a start resolves its model without depending on anyone's personal settings; code mode on.
        file_put_contents($classCwd.'/.hatfield/settings.yaml', Yaml::dump([
            'ai' => [
                'default_model' => 'test/model',
                'default_reasoning' => 'off',
                'providers' => [
                    'test' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://model.invalid/v1',
                        'api_key' => 'dummy',
                        'models' => [
                            'model' => ['name' => 'model', 'context_window' => 32768, 'max_tokens' => 256, 'input' => ['text']],
                        ],
                    ],
                ],
            ],
            'tools' => ['code_mode' => ['enabled' => true]],
        ], 4, 2));
        // Never launched: the context is built from the configuration, and no MCP consumer runs here.
        file_put_contents($classCwd.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
            'configured' => ['command' => 'not-launched', 'description' => 'Configured service'],
        ]], \JSON_THROW_ON_ERROR));
    }

    private function client(): InProcessAgentSessionClient
    {
        /* @var InProcessAgentSessionClient */
        return self::getContainer()->get(InProcessAgentSessionClient::class);
    }

    /**
     * Attaches the runtime as a session/load does, then lets the owner handle what the attach queued, as its
     * run-control consumer does.
     *
     * @param list<array<string, mixed>> $clientMcpServers
     */
    private function attach(string $sessionId, array $clientMcpServers): void
    {
        $this->client()->attach($sessionId, clientMcpServers: $clientMcpServers);
        $container = self::getContainer();
        /** @var InMemoryTransport $runControl */
        $runControl = $container->get('messenger.transport.run_control');
        $sent = $runControl->getSent();
        $container->get('agent.command.bus')->dispatch($sent[array_key_last($sent)]->with(new ReceivedStamp('run_control')));
    }

    /** @return list<array<string, mixed>> The messages the last start handed the runner */
    private function startedMessages(): array
    {
        $input = $this->runner->starts[0] ?? $this->fail('No start reached the runner.');

        return array_map(static fn (AgentMessage $message): array => $message->toArray(), $input->messages);
    }

    /**
     * @param list<array<string, mixed>> $messages
     *
     * @return list<string>
     */
    private static function mcpServersTexts(array $messages): array
    {
        $texts = [];
        foreach ($messages as $message) {
            if ('mcp_servers' === ($message['metadata']['source'] ?? null)) {
                $texts[] = implode('', array_column($message['content'], 'text'));
            }
        }

        return $texts;
    }
}
