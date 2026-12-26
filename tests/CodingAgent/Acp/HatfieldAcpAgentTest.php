<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Amp\DeferredFuture;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ClientSessionCapabilities;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\ContentBlock\Image;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\EnvVariable;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\HttpHeader;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LoadSessionResponse;
use Ineersa\AcpSdk\Schema\McpCapabilities;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\McpServer\Http as HttpServer;
use Ineersa\AcpSdk\Schema\McpServer\Sse as SseServer;
use Ineersa\AcpSdk\Schema\McpServer\Stdio as StdioServer;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NoticeCapabilities;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionCapabilities;
use Ineersa\AcpSdk\Schema\SessionCloseCapabilities;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SessionDeleteCapabilities;
use Ineersa\AcpSdk\Schema\SessionSystemPromptCapabilities;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\Boolean as BooleanOption;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\AcpSdk\Transport\Transport;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Acp\AcpConfigOptionMapper;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpPromptRequestMapper;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSession;
use Ineersa\CodingAgent\Acp\AcpSessionFactory;
use Ineersa\CodingAgent\Acp\AcpSessionRegistry;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\Acp\HatfieldAcpAgent;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelDefinition;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\PromptsConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Markdown\MarkdownFrontmatterExtractor;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateArgumentParser;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateFrontmatterParser;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateLoader;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateSubstitutor;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Controller\ControllerSessionOwnerLockStore;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpConfigOptions;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\SessionClientLocator;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\Hatfield\ExtensionApi\DTO\AfterSessionDeletedHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionDeletedHookInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\Future\await;

/**
 * What the agent decides for a connection: the capabilities it answers, what a client that cannot show
 * a form implies for the tools of every run, and that a session the runtime did not attach is not kept
 * as loaded.
 *
 * One kernel per test: the tool filter it configures is the state of the container.
 */
#[AllowMockObjectsWithoutExpectations]
final class HatfieldAcpAgentTest extends PerMethodIsolatedKernelTestCase
{
    #[TestWith([false, 'templates'])]
    #[TestWith([true, 'templates'])]
    #[TestWith([false, 'empty'])]
    #[TestWith([true, 'empty'])]
    #[TestWith([false, 'failure'])]
    #[TestWith([true, 'failure'])]
    public function testPromptTemplateAdvertisementFollowsTheSessionResponse(bool $load, string $catalog): void
    {
        $project = TestDirectoryIsolation::createProjectTempDir('acp-templates');
        TestDirectoryIsolation::createHatfieldTree($project);
        $failure = new \RuntimeException('template discovery unavailable');
        $loaderLogger = $this->createStub(LoggerInterface::class);
        $loaderLogger->method('warning')->willThrowException($failure);
        if ('empty' !== $catalog) {
            $directory = $project.'/.hatfield/prompts';
            $this->assertFalse(is_link($project.'/.hatfield'));
            mkdir($directory);
            $this->assertStringStartsWith(realpath($project).'/', realpath($directory).'/');
            if ('failure' === $catalog) {
                file_put_contents($directory.'/broken.md', "---\ndescription: [\n---\nBroken");
            }
            file_put_contents($directory.'/review.md', "---\ndescription: Review changes\nargument-hint: <branch>\n---\nReview \$ARGUMENTS");
            file_put_contents($directory.'/summary.md', "---\ndescription: Summarize changes\n---\nSummarize");
        }
        $templates = new PromptTemplateService(new PromptTemplateLoader(
            new PromptsConfig(),
            new PromptTemplatesRuntimeConfig(), new SettingsPathResolver($project, $project), $project,
            new PromptTemplateFrontmatterParser(new MarkdownFrontmatterExtractor()), $loaderLogger,
        ), new PromptTemplateArgumentParser(), new PromptTemplateSubstitutor());
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $load ? $store->createSession('Existing') : null;
        $runtime = $load ? $this->attachingClient($sessionId) : $this->createStub(AgentSessionClient::class);
        $logger = new TestLogger();
        $registry = null;
        $agent = $this->agentOverRuntimes([$runtime], logger: $logger, registry: $registry, promptTemplates: $templates);

        // The SDK handles a real request in memory, so the recorded order includes its response,
        // not a test's imitation of when the handler would have answered.
        $request = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $load ? 'session/load' : 'session/new',
            'params' => ['cwd' => getcwd(), 'mcpServers' => [], ...($load ? ['sessionId' => $sessionId] : [])]], \JSON_THROW_ON_ERROR);
        $closed = new DeferredFuture();
        $answered = new DeferredFuture();
        $sent = [];
        $transport = $this->createMock(Transport::class);
        $transport->method('receive')->willReturnCallback(static function () use (&$request, $closed): ?string {
            if (null !== $request) {
                $next = $request;
                $request = null;

                return $next;
            }
            $closed->getFuture()->await();

            return null;
        });
        $transport->method('send')->willReturnCallback(static function (string $line) use (&$sent, $answered): void {
            $message = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            $sent[] = $message;
            if (1 === ($message['id'] ?? null)) {
                $answered->complete();
            }
        });
        $transport->method('close')->willReturnCallback(static function () use ($closed): void {
            if (!$closed->isComplete()) {
                $closed->complete();
            }
        });
        $connection = new AgentConnection(static fn () => $agent, $transport, $logger);
        $agent->bind($connection, '9.9.9');
        $reader = async($connection->run(...));
        try {
            $answered->getFuture()->await(new TimeoutCancellation(2));
            // Drain the deferred notification and another loop turn to detect duplicates without timing waits.
            for ($i = 0; $i < 2; ++$i) {
                $turn = new DeferredFuture();
                EventLoop::defer(static fn () => $turn->complete());
                $turn->getFuture()->await(new TimeoutCancellation(2));
            }
            $this->assertArrayHasKey('result', $sent[0]);
            if (!$load) {
                $sessionId = $sent[0]['result']['sessionId'];
            }
            $this->assertMatchesRegularExpression('/^[0-9]+$/', $sessionId);
            $this->assertCount('templates' === $catalog ? 2 : 1, $sent);
            if ('templates' === $catalog) {
                $this->assertSame('session/update', $sent[1]['method']);
                $this->assertSame(['sessionId' => $sessionId, 'update' => [
                    'sessionUpdate' => 'available_commands_update',
                    'availableCommands' => [
                        ['name' => 'review', 'description' => 'Review changes', 'input' => ['hint' => '<branch>']],
                        ['name' => 'summary', 'description' => 'Summarize changes'],
                    ],
                ]], $sent[1]['params']);
            }
            if ('failure' === $catalog) {
                $failures = array_values(array_filter($logger->records, static fn (array $record): bool => 'acp.available_commands_failed' === $record['message']));
                $this->assertCount(1, $failures);
                $this->assertSame($failure, $failures[0]['context']['exception']);
                $this->assertSame($sessionId, $failures[0]['context']['session_id']);
            }
        } finally {
            $connection->close();
            $reader->await(new TimeoutCancellation(2));
            foreach ($registry->all() as $session) {
                $session->shutdown();
            }
            TestDirectoryIsolation::removeDirectory($project);
        }
    }

    public function testInitializeAnswersTheProtocolAndAdvertisesOnlyWhatTheAgentHas(): void
    {
        $this->agent()->bind($this->connection(), '9.9.9');

        $response = $this->agent()->initialize(new InitializeRequest(1));

        $this->assertSame(1, $response->protocolVersion);
        // The client system prompt is offered in append mode alone: an empty object, so no mode is named.
        $this->assertEquals(
            new AgentCapabilities(
                loadSession: true,
                // The MCP servers a client may give: those Hatfield's MCP client has a transport for.
                mcpCapabilities: new McpCapabilities(http: true, sse: false),
                sessionCapabilities: new SessionCapabilities(delete: new SessionDeleteCapabilities(), close: new SessionCloseCapabilities(), systemPrompt: new SessionSystemPromptCapabilities()),
            ),
            $response->agentCapabilities,
        );
        $wire = json_encode($response->agentCapabilities->jsonSerialize(), \JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"sessionCapabilities":{"delete":{},"systemPrompt":{},"close":{}}', $wire);
        $this->assertStringNotContainsString('override', $wire);
        $this->assertStringContainsString('"mcpCapabilities":{"http":true,"sse":false}', $wire);
        $this->assertNull($response->authMethods);
        $this->assertEquals(new Implementation(name: 'hatfield', version: '9.9.9'), $response->agentInfo);
    }

    public function testAClientWithFormsKeepsAskHuman(): void
    {
        $this->agent()->initialize(new InitializeRequest(1, new ClientCapabilities(
            elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()),
        )));

        $this->assertNotNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));
        $this->assertNotContains(AskHumanTool::NAME, $this->excludedTools());
    }

    public function testAClientWithoutFormsHidesAskHumanFromEveryRunOfTheConnection(): void
    {
        $this->agent()->initialize(new InitializeRequest(1, new ClientCapabilities()));

        // Hidden from the registry, and named in what the controller of each session and its child runs inherit.
        $this->assertNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));
        $this->assertContains(AskHumanTool::NAME, $this->excludedTools());
        $this->assertSame(implode(',', $this->excludedTools()), $this->toolFilter()->processEnv()['HATFIELD_TOOLS_EXCLUDED']);
    }

    public function testAnInheritedExclusionClearedByEmptyCliFiltersStillHidesAskHumanFromAClientWithoutForms(): void
    {
        $filter = new ToolFilterRuntimeConfig();
        self::getContainer()->set(ToolFilterRuntimeConfig::class, $filter);

        // Extension loading applies the exclusion inherited from an enclosing Hatfield.
        $previous = getenv('HATFIELD_TOOLS_EXCLUDED');
        putenv('HATFIELD_TOOLS_EXCLUDED='.AskHumanTool::NAME);
        try {
            $filter->hydrateFromEnvironment();
            $filter->applyToRegistry($this->toolRegistry());
        } finally {
            putenv(false === $previous ? 'HATFIELD_TOOLS_EXCLUDED' : 'HATFIELD_TOOLS_EXCLUDED='.$previous);
        }
        $this->assertNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));

        // Startup then applies the empty CLI filters: the inherited exclusion is gone from the registry too.
        $filter->applyFromCli('', '', $this->toolRegistry());
        $this->assertNotNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));

        $this->agent()->initialize(new InitializeRequest(1, new ClientCapabilities()));

        // So the capability decision sees ask_human and records its exclusion for every run of the connection.
        $this->assertNull($this->toolRegistry()->toolDefinition(AskHumanTool::NAME));
        $this->assertSame([AskHumanTool::NAME], $this->excludedTools());
    }

    public function testALoadTheRuntimeFailsIsAnsweredWithItsErrorAndTheSessionIsLoadedAgainAfterIt(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        // The runtime of the first load reports that the session did not attach, as the controller does when its
        // attachment times out, and goes on waiting for a command. No view of the session follows.
        $failedReads = [[new RuntimeEvent(
            RuntimeEventTypeEnum::ProtocolError->value,
            $sessionId,
            0,
            ['error' => 'Session bootstrap timed out before attachment completed.'],
        )]];
        $failing = $this->createMock(AgentSessionClient::class);
        $failing->method('attach')->willReturn(new RunHandle($sessionId));
        $failing->method('events')->willReturnCallback(static function () use (&$failedReads): array {
            return array_shift($failedReads) ?? [];
        });
        // The runtime of the next load attaches.
        $attachedReads = [[new RuntimeEvent(
            RuntimeEventTypeEnum::SessionReady->value,
            $sessionId,
            0,
            ['canonical_seq' => 12, 'end_offset' => 340],
        )]];
        $attaching = $this->createMock(AgentSessionClient::class);
        $attaching->method('attach')->willReturn(new RunHandle($sessionId));
        $attaching->method('events')->willReturnCallback(static function () use (&$attachedReads): array {
            return array_shift($attachedReads) ?? [];
        });
        $transcripts = self::getContainer()->get(SessionTranscriptProvider::class);
        PreparedEventStoreSeeder::append(
            self::getContainer()->get(PreparedTransitionEventStoreInterface::class),
            RunEvent::forAppend($sessionId, 1, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Read notes.txt']),
        );
        $registry = new AcpSessionRegistry();
        $transport = new RecordingAcpTransport();
        $agent = new HatfieldAcpAgent(
            $registry,
            new AcpSessionFactory(
                new SessionClientLocator([$failing, $attaching]),
                $store,
                new AcpEventUpdateMapper(),
                new AcpQuestionMapper(),
                new AcpHistoryReplayer(),
                $transcripts,
                new NullLogger(),
                self::getContainer()->get(ModelResolver::class),
            ),
            $store,
            self::getContainer()->get(ToolFilterRuntimeConfig::class),
            self::getContainer()->get(ToolRegistry::class),
            new AcpPromptRequestMapper(),
            // Folded into the agent when the container is compiled: it is built as the container would.
            new AcpConfigOptionMapper(self::getContainer()->get(ModelSelectionService::class), self::getContainer()->get(ModelResolver::class)),
            self::getContainer()->get(ModelSelectionService::class),
            self::getContainer()->get(ModelResolver::class),
            new NullLogger(),
            mcpConfigLoader: self::getContainer()->get(McpConfigLoader::class),
            promptTemplates: self::getContainer()->get(PromptTemplateService::class),
            appConfig: self::getContainer()->get(AppConfig::class),
            dispatcher: self::getContainer()->get('event_dispatcher'),
            sessionOwnerLockFactory: self::getContainer()->get('test.hatfield.controller.session_owner.lock_factory'),
        );
        $agent->bind($this->connection($transport), '9.9.9');
        $request = new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId);

        try {
            await([async(static fn () => $agent->loadSession($request, new NullCancellation()))], new TimeoutCancellation(5));
            $this->fail('A load the runtime failed was answered.');
        } catch (JsonRpcException $e) {
            $this->assertSame('Session bootstrap timed out before attachment completed.', $e->error->message);
        }
        $this->assertNull($registry->find($sessionId));

        // The session is not kept as loaded: loading it again attaches a runtime to it, and replays the history.
        $loaded = await([async(static fn () => $agent->loadSession($request, new NullCancellation()))], new TimeoutCancellation(5))[0];

        $this->assertInstanceOf(LoadSessionResponse::class, $loaded);
        $this->assertSame(
            [
                AcpConfigOptionMapper::MODEL => ['category' => SessionConfigOptionCategory::Model, 'current' => 'llama_cpp_test/test', 'values' => ['llama_cpp_test/test']],
                AcpConfigOptionMapper::EFFORT => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'off', 'values' => ['off']],
            ],
            AcpConfigOptions::of($loaded->configOptions),
        );

        $session = $registry->find($sessionId);
        $this->assertSame($sessionId, $session?->sessionId());
        $this->assertFalse($session?->isFailed() ?? true);

        // The failed load was reported to the client, a client without notices, as the text of the agent.
        $this->assertSame(
            [
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => "Protocol error\nSession bootstrap timed out before attachment completed."]]],
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'user_message_chunk', 'content' => ['type' => 'text', 'text' => 'Read notes.txt']]],
            ],
            $transport->sessionUpdates(),
        );
        $session->shutdown();
    }

    public function testAnOpenSessionIsLoadedAgainWithoutItsRuntimeAndOtherServersOrAnotherPromptAreRefused(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        PreparedEventStoreSeeder::append(
            self::getContainer()->get(PreparedTransitionEventStoreInterface::class),
            RunEvent::forAppend($sessionId, 1, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Read notes.txt']),
        );
        $transport = new RecordingAcpTransport();
        $logger = new TestLogger();
        // One runtime alone: a load that asked for another would fail.
        $agent = $this->agentOverRuntimes([$this->attachingClient($sessionId)], logger: $logger, transport: $transport);
        $request = static fn (array $env, ?string $prompt, int $timeoutMs = 60000): LoadSessionRequest => new LoadSessionRequest(
            mcpServers: [new StdioServer(name: 'echo', command: 'php', args: ['server.php'], env: array_map(
                static fn (string $name, string $value): EnvVariable => new EnvVariable($name, $value), array_keys($env), $env,
            ), meta: ['hatfield.timeoutMs' => $timeoutMs])],
            cwd: (string) getcwd(),
            sessionId: $sessionId,
            systemPrompt: null === $prompt ? null : new SystemPrompt(mode: SystemPromptMode::Append, content: [new Text($prompt)]),
        );
        $env = ['TOKEN' => 'first-secret', 'MODE' => 'quiet'];
        $loaded = self::load($agent, $request($env, 'Answer in French.'));
        $replayed = $transport->sessionUpdates();
        $this->assertCount(1, $replayed);

        // The same values in another order, and no system prompt at all, are those the session has.
        foreach (['Answer in French.', null] as $prompt) {
            $transport->sent = [];
            $this->assertEquals($loaded, self::load($agent, $request(array_reverse($env, true), $prompt)));
            $this->assertSame($replayed, $transport->sessionUpdates());
        }

        $transport->sent = [];
        $otherServers = $this->refused(static fn () => self::load($agent, $request(['TOKEN' => 'second-secret', 'MODE' => 'quiet'], null)));
        $otherPrompt = $this->refused(static fn () => self::load($agent, $request($env, 'Answer in German.')));
        $otherLimit = $this->refused(static fn () => self::load($agent, $request($env, null, 90000)));
        $this->assertSame($otherServers->error->message, $otherLimit->error->message);
        foreach (['mcpServers' => $otherServers, 'systemPrompt' => $otherPrompt] as $what => $refusal) {
            $this->assertSame(ErrorCode::InvalidParams, $refusal->error->code);
            $this->assertStringContainsString($what, $refusal->error->message);
            $this->assertStringContainsString('session/close', $refusal->error->message);
        }
        $said = $otherServers->error->message.$otherPrompt->error->message.print_r($logger->records, true);
        foreach (['first-secret', 'second-secret', 'French', 'German'] as $value) {
            $this->assertStringNotContainsString($value, $said);
        }
        $this->assertSame([], $transport->sessionUpdates());
        $this->assertSame('Answer in French.', $store->findClientSystemPrompt($sessionId));
    }

    public function testAServerThatCannotBeTakenIsToldOnceWhenAnOpenSessionIsLoadedWithIt(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Read notes.txt');
        $transport = new RecordingAcpTransport();
        $registry = null;
        $agent = $this->agentOverRuntimes([$this->attachingClient($sessionId)], registry: $registry, transport: $transport);
        self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId));
        $withRefused = new LoadSessionRequest(mcpServers: [new StdioServer(name: '', command: 'php', args: [], env: [])], cwd: (string) getcwd(), sessionId: $sessionId);

        self::load($agent, $withRefused);
        self::load($agent, $withRefused);
        // Told with the next prompt, as after any load; the prompt itself is ended by the close.
        $turn = async(static fn () => $agent->prompt(new PromptRequest($sessionId, [new Text('Read notes.txt')]), new NullCancellation()));
        $close = async(static fn () => $agent->closeSession(new CloseSessionRequest($sessionId)));
        await([$turn, $close], new TimeoutCancellation(4));

        $this->assertCount(1, array_filter($transport->sessionUpdates(), static fn (array $params): bool => str_contains((string) json_encode($params), 'without a name was not taken')));
    }

    public function testAClosedSessionIsLoadedAgainOnAnotherRuntimeAndClosingItTwiceOrAnUnknownOneAnswersTheSame(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $stopped = 0;
        $runtime = $this->attachingClient($sessionId);
        $runtime->method('shutdown')->willReturnCallback(static function () use (&$stopped): void {
            ++$stopped;
        });
        $registry = null;
        $agent = $this->agentOverRuntimes([$runtime, $this->attachingClient($sessionId)], registry: $registry);
        $load = new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId);
        self::load($agent, $load);

        $this->assertEquals(new CloseSessionResponse(), $agent->closeSession(new CloseSessionRequest($sessionId)));
        $this->assertSame(1, $stopped);
        $this->assertNull($registry->find($sessionId));
        $this->assertEquals(new CloseSessionResponse(), $agent->closeSession(new CloseSessionRequest($sessionId)));
        $this->assertEquals(new CloseSessionResponse(), $agent->closeSession(new CloseSessionRequest('999999')));
        $this->assertSame(1, $stopped);

        self::load($agent, $load);
        $this->assertFalse($registry->find($sessionId)?->isFailed() ?? true);
    }

    public function testADeletedSessionIsGoneWhetherItWasStoredOrOpenAndTheExtensionsAreTold(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $stored = $store->createSession('Stored');
        $running = $store->createSession('Running');
        $kept = $store->createSession('Kept');
        $told = [];
        $hook = $this->createStub(AfterSessionDeletedHookInterface::class);
        $hook->method('onAfterSessionDeleted')->willReturnCallback(static function (AfterSessionDeletedHookContextDTO $context) use (&$told): void {
            $told[] = $context->runId;
        });
        self::getContainer()->get(ExtensionHookRegistry::class)->addSessionDeletedHook($hook);
        $runtime = $this->attachingClient($running);
        $order = [];
        $runtime->method('shutdown')->willReturnCallback(static function () use (&$order, $store, $running): void {
            $order[] = $store->exists($running) ? 'stopped before the deletion' : 'stopped after the deletion';
        });
        $registry = null;
        $agent = $this->agentOverRuntimes([$runtime], registry: $registry);
        self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $running));

        $turn = async(static fn () => $agent->prompt(new PromptRequest($running, [new Text('Read notes.txt')]), new NullCancellation()));
        $deleted = async(static fn () => $agent->deleteSession(new DeleteSessionRequest($running)));
        [$answer, $response] = await([$turn, $deleted], new TimeoutCancellation(8));

        $this->assertSame(StopReason::Cancelled, $answer->stopReason);
        $this->assertEquals(new DeleteSessionResponse(), $response);
        $this->assertSame(['stopped before the deletion'], $order);
        $this->assertNull($registry->find($running));

        // A stored one, and then both once more, and one that never was.
        foreach ([$stored, $stored, $running, '999999', 'no-session'] as $sessionId) {
            $this->assertEquals(new DeleteSessionResponse(), $agent->deleteSession(new DeleteSessionRequest($sessionId)));
        }
        foreach ([$stored, $running] as $sessionId) {
            $this->assertFalse($store->exists($sessionId));
            $this->assertDirectoryDoesNotExist($store->resolveSessionsBasePath().'/'.$sessionId);
            $refusal = $this->refused(static fn () => self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId)));
            $this->assertSame(ErrorCode::ResourceNotFound, $refusal->error->code);
        }
        $this->assertSame([$running, $stored], $told);
        $this->assertTrue($store->isResumable($kept));
    }

    public function testASessionOfAnotherProcessIsNotDeleted(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $owned = $store->createSession('Owned');
        $draft = $store->createSession(draft: true);
        $temporary = $store->createSession('Temporary', temporary: true);
        $agent = $this->agentOverRuntimes([]);
        // As the controller of another process holds it while the session is open there.
        $owner = self::getContainer()->get('test.hatfield.controller.session_owner.lock_factory')->createLock(
            ControllerSessionOwnerLockStore::resource(self::getContainer()->get(AppConfig::class)->cwd, $owned),
            ttl: null,
        );
        $this->assertTrue($owner->acquire());

        $refusal = $this->refused(static fn () => $agent->deleteSession(new DeleteSessionRequest($owned)));
        $this->assertSame(ErrorCode::InvalidParams, $refusal->error->code);
        $this->assertStringContainsString('is in use by another process', $refusal->error->message);
        // Another spelling of the id names no session, and so no way around the owner; the others hold no lock.
        foreach (['0'.$owned, $draft, $temporary] as $sessionId) {
            $this->assertEquals(new DeleteSessionResponse(), $agent->deleteSession(new DeleteSessionRequest($sessionId)));
        }
        foreach ([$owned, $draft, $temporary] as $sessionId) {
            $this->assertTrue($store->exists($sessionId));
            $this->assertDirectoryExists($store->resolveSessionsBasePath().'/'.$sessionId);
        }

        $owner->release();
        $agent->deleteSession(new DeleteSessionRequest($owned));
        $this->assertFalse($store->exists($owned));
    }

    public function testDeletionIgnoresDirectoriesWithNonPositiveIds(): void
    {
        $agent = $this->agentOverRuntimes([]);
        $base = self::getContainer()->get(HatfieldSessionStore::class)->resolveSessionsBasePath();
        foreach (['0', '-1'] as $id) {
            mkdir($base.'/'.$id, recursive: true);
            $agent->deleteSession(new DeleteSessionRequest($id));
            $this->assertDirectoryExists($base.'/'.$id);
        }
    }

    public function testAnOpenIsolatedSessionCannotBeLoaded(): void
    {
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9', new AcpProcessOptions(isolation: true));
        $cwd = (string) getcwd();
        $session = $agent->newSession(new NewSessionRequest(cwd: $cwd, mcpServers: [], systemPrompt: new SystemPrompt(SystemPromptMode::Override, [new Text('Replace everything.')])), new NullCancellation());
        $refusal = $this->refused(static fn () => self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: $cwd, sessionId: $session->sessionId)));
        $this->assertSame(ErrorCode::InvalidParams, $refusal->error->code);
    }

    public function testADeletionThatLeftFilesIsFinishedByTheNextRequest(): void
    {
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Root bypasses the filesystem permission contract.');
        }
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $directory = $store->resolveSessionsBasePath().'/'.$sessionId;
        $agent = $this->agentOverRuntimes([]);
        $hook = $this->createMock(AfterSessionDeletedHookInterface::class);
        $hook->expects($this->once())->method('onAfterSessionDeleted')->with($this->callback(static fn (AfterSessionDeletedHookContextDTO $context): bool => $sessionId === $context->runId && !is_dir($directory)));
        self::getContainer()->get(ExtensionHookRegistry::class)->addSessionDeletedHook($hook);
        mkdir($directory.'/blocked');
        file_put_contents($directory.'/blocked/file', 'fixture');
        chmod($directory.'/blocked', 0o500);
        try {
            // Asked again while the cause is there, it fails again.
            foreach ([1, 2] as $request) {
                $refusal = $this->refused(static fn () => $agent->deleteSession(new DeleteSessionRequest($sessionId)));
                $this->assertSame(ErrorCode::InternalError, $refusal->error->code);
                $this->assertDirectoryExists($directory);
            }
        } finally {
            chmod($directory.'/blocked', 0o700);
        }

        $agent->deleteSession(new DeleteSessionRequest($sessionId));

        $this->assertDirectoryDoesNotExist($directory);
    }

    public function testASessionWhoseCloseFailsIsNotDeleted(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $runtime = $this->attachingClient($sessionId);
        $failures = [new \RuntimeException('The controller does not stop.')];
        $runtime->method('shutdown')->willReturnCallback(static function () use (&$failures): void {
            if (null !== $failure = array_shift($failures)) {
                throw $failure;
            }
        });
        $agent = $this->agentOverRuntimes([$runtime]);
        self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId));

        $refusal = $this->refused(static fn () => $agent->deleteSession(new DeleteSessionRequest($sessionId)));

        $this->assertSame('The controller does not stop.', $refusal->error->message);
        $this->assertTrue($store->isResumable($sessionId));

        $agent->deleteSession(new DeleteSessionRequest($sessionId));
        $this->assertFalse($store->exists($sessionId));
    }

    public function testAProcessThatServesTemporarySessionsDeletesNone(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $this->agent()->bind($this->connection(), '9.9.9', new AcpProcessOptions(temporary: true));

        $this->assertNull($this->agent()->initialize(new InitializeRequest(1))->agentCapabilities->sessionCapabilities->delete);
        $refusal = $this->refused(fn () => $this->agent()->deleteSession(new DeleteSessionRequest($sessionId)));

        $this->assertSame(ErrorCode::MethodNotFound, $refusal->error->code);
        $this->assertTrue($store->isResumable($sessionId));
    }

    public function testASessionThatIsStillLoadingIsNotLoadedTwiceAndCanBeClosed(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Read notes.txt');
        // A runtime that attached and does not report the session ready.
        $runtime = $this->createMock(AgentSessionClient::class);
        $runtime->method('attach')->willReturn(new RunHandle($sessionId));
        $runtime->method('events')->willReturn([]);
        $registry = null;
        $agent = $this->agentOverRuntimes([$runtime], registry: $registry);
        $request = new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId);

        $first = async(fn (): JsonRpcException => $this->refused(static fn () => $agent->loadSession($request, new NullCancellation())));
        $second = async(fn (): JsonRpcException => $this->refused(static fn () => $agent->loadSession($request, new NullCancellation())));
        $close = async(static fn () => $agent->closeSession(new CloseSessionRequest($sessionId)));
        [$closed, $refused] = await([$first, $second, $close], new TimeoutCancellation(5));

        $this->assertStringContainsString('is already loading', $refused->error->message);
        $this->assertSame('The session was closed.', $closed->error->message);
        $this->assertNull($registry->find($sessionId));
    }

    public function testSessionLoadIsRefusedWhileTheProcessServesTemporarySessions(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $registry = self::getContainer()->get(AcpSessionRegistry::class);
        $this->agent()->bind($this->connection(), '9.9.9', new AcpProcessOptions(temporary: true));

        try {
            await([async(fn () => $this->agent()->loadSession(
                new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId),
                new NullCancellation(),
            ))], new TimeoutCancellation(5));
            $this->fail('A session was loaded by an agent that serves temporary sessions.');
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::InvalidParams, $e->error->code);
            $this->assertSame('session/load cannot be used with --temporary: a temporary session is deleted when it ends and cannot be resumed.', $e->error->message);
        }

        // Nothing was attached or started: the stored session is as it was, and the agent holds no session.
        $this->assertSame([], $registry->all());
        $this->assertTrue($store->isResumable($sessionId));
    }

    public function testANewSessionStoresTheTextOfTheClientsSystemPrompt(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');

        $withText = $agent->newSession(new NewSessionRequest(
            cwd: (string) getcwd(),
            mcpServers: [],
            systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text('Answer in French.'), new Text(''), new Text('Keep it short.')]),
        ), new NullCancellation())->sessionId;
        $without = $this->newSession($agent);
        // The reader names the mode by its enum; a caller that names it by its name is read the same.
        $byName = $agent->newSession(new NewSessionRequest(
            cwd: (string) getcwd(),
            mcpServers: [],
            systemPrompt: new SystemPrompt('append', [new Text('By its name.')]),
        ), new NullCancellation())->sessionId;

        // Text blocks are joined by newlines, as the blocks of a prompt are; an empty block adds nothing.
        $this->assertSame("Answer in French.\nKeep it short.", $store->findClientSystemPrompt($withText));
        $this->assertNull($store->findClientSystemPrompt($without));
        $this->assertSame('By its name.', $store->findClientSystemPrompt($byName));
    }

    public function testASessionLoadedWithASystemPromptGetsItAndOneLoadedWithoutKeepsWhatItHad(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $replaced = $store->createSession('First');
        $store->updateMetadata($replaced, ['client_system_prompt' => 'The old text.']);
        $kept = $store->createSession('Second');
        $store->updateMetadata($kept, ['client_system_prompt' => 'The text to keep.']);
        $textHanded = null;
        $agent = $this->agentOverRuntimes([$this->attachingClient($replaced, $textHanded), $this->attachingClient($kept)]);

        self::load($agent, new LoadSessionRequest(
            mcpServers: [],
            cwd: (string) getcwd(),
            sessionId: $replaced,
            systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text('The new text.')]),
        ));
        self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $kept));

        $this->assertSame('The new text.', $store->findClientSystemPrompt($replaced));
        // The text reaches the runtime that attaches, which is what stores it: the controller builds the session's
        // context when it attaches.
        $this->assertSame('The new text.', $textHanded);
        $this->assertSame('The text to keep.', $store->findClientSystemPrompt($kept));
    }

    public function testASystemPromptTheClientWroteAsNullIsAsAnOmittedOne(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $kept = $store->createSession('First');
        $store->updateMetadata($kept, ['client_system_prompt' => 'The text to keep.']);
        $textHanded = null;
        // A session is created and never prompted; the other is loaded.
        $agent = $this->agentOverRuntimes([$this->attachingClient('draft'), $this->attachingClient($kept, $textHanded)]);

        // Through the SDK's reader, as the agent reads the request. It keeps a null the client wrote apart from an
        // omitted member; neither is a system prompt.
        $created = $agent->newSession(NewSessionRequest::fromArray(['cwd' => (string) getcwd(), 'systemPrompt' => null]), new NullCancellation())->sessionId;
        self::load($agent, LoadSessionRequest::fromArray(['cwd' => (string) getcwd(), 'sessionId' => $kept, 'systemPrompt' => null]));

        $this->assertNull($store->findClientSystemPrompt($created));
        $this->assertNull($textHanded);
        $this->assertSame('The text to keep.', $store->findClientSystemPrompt($kept));
    }

    public function testALoadAnotherLiveProcessRefusesLeavesTheStoredSystemPromptAsItWas(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('First');
        $store->updateMetadata($sessionId, ['client_system_prompt' => 'The old text.']);
        // The runtime cannot attach: another live process owns the session, as a controller answers when the
        // lock of the session is taken. No view of the session follows.
        $refusing = $this->createMock(AgentSessionClient::class);
        $refusing->method('attach')->willThrowException(new \RuntimeException(\sprintf('Session "%s" is owned by another live process.', $sessionId)));
        $textHanded = null;
        $registry = null;
        $agent = $this->agentOverRuntimes([$refusing, $this->attachingClient($sessionId, $textHanded)], registry: $registry);
        $withText = new SystemPrompt(SystemPromptMode::Append, [new Text('The new text.')]);

        try {
            self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId, systemPrompt: $withText));
            $this->fail('A load another live process refused was answered.');
        } catch (JsonRpcException $e) {
            $this->assertSame(\sprintf('Session "%s" is owned by another live process.', $sessionId), $e->error->message);
        }

        // The refused load holds no view of the session, and changed nothing the session had: the text it carried
        // was not stored over the one the session ran with.
        $this->assertNull($registry->find($sessionId));
        $this->assertSame('The old text.', $store->findClientSystemPrompt($sessionId));

        // A load that is accepted stores the text it carries, before its runtime attaches.
        self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId, systemPrompt: $withText));
        $this->assertSame('The new text.', $textHanded);
        $this->assertSame('The new text.', $store->findClientSystemPrompt($sessionId));
    }

    /** @return iterable<string, array{SystemPrompt, string}> */
    public static function systemPromptsTheAgentRefuses(): iterable
    {
        yield 'a mode the agent does not offer' => [
            new SystemPrompt(SystemPromptMode::Override, [new Text('Replace everything.')]),
            'systemPrompt.mode must be "append"',
        ];
        yield 'a mode nothing defines' => [
            new SystemPrompt('prepend', [new Text('Before everything.')]),
            'systemPrompt.mode must be "append"',
        ];
        yield 'a block that is not text' => [
            new SystemPrompt(SystemPromptMode::Append, [new Text('Answer briefly.'), new Image('aW1hZ2U=', 'image/png')]),
            'Unsupported systemPrompt block type "image" at position 1',
        ];
        yield 'an empty list' => [
            new SystemPrompt(SystemPromptMode::Append, []),
            'systemPrompt.content carries no text',
        ];
        yield 'blocks without text' => [
            new SystemPrompt(SystemPromptMode::Append, [new Text('')]),
            'systemPrompt.content carries no text',
        ];
    }

    #[DataProvider('systemPromptsTheAgentRefuses')]
    public function testASystemPromptTheAgentDoesNotTakeIsRefusedBeforeAnythingIsCreatedOrAttached(SystemPrompt $systemPrompt, string $message): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $existing = $store->createSession('Read notes.txt');
        // No runtime is offered: a load that went on would ask for one and fail.
        $agent = $this->agentOverRuntimes([]);
        $rows = static fn (): int => (int) self::getContainer()->get('doctrine.dbal.default_connection')->fetchOne('SELECT COUNT(*) FROM hatfield_session');
        $before = $rows();

        foreach ([
            static fn () => $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: [], systemPrompt: $systemPrompt), new NullCancellation()),
            static fn () => self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $existing, systemPrompt: $systemPrompt)),
        ] as $call) {
            $refusal = $this->refused($call);
            $this->assertSame(ErrorCode::InvalidParams, $refusal->error->code);
            $this->assertStringContainsString($message, $refusal->error->message);
        }

        $this->assertSame($before, $rows(), 'No session row was created.');
        $this->assertNull($store->findClientSystemPrompt($existing));
        $this->assertTrue($store->isResumable($existing));
    }

    public function testALoadWhoseSystemPromptCannotBeStoredLeavesTheFailedSessionToBeLoadedAgain(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $sessionId = $store->createSession('Read notes.txt');
        $registry = null;
        $agent = $this->agentWhoseTurnFailed($sessionId, registry: $registry);
        $cwd = (string) getcwd();
        $withText = new SystemPrompt(SystemPromptMode::Append, [new Text('The new text.')]);
        $this->assertTrue($registry->find($sessionId)?->isFailed());

        // The database refuses the store the runtime makes as it attaches.
        $connection->executeStatement(
            "CREATE TRIGGER refuse_the_text BEFORE UPDATE OF client_system_prompt ON hatfield_session BEGIN SELECT RAISE(ABORT, 'refused by the test'); END",
        );
        try {
            self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: $cwd, sessionId: $sessionId, systemPrompt: $withText));
            $this->fail('A load whose system prompt was not stored was answered.');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('refused by the test', $e->getMessage());
        }
        // The error is the database's, as it is. As after any load whose runtime did not attach, the connection
        // holds no view of the session, and nothing of the text was stored.
        $this->assertNull($registry->find($sessionId));
        $this->assertNull($store->findClientSystemPrompt($sessionId));

        // So a retry is not refused as a session already loaded: one that carries no text, and so asks nothing of
        // the database that the failed write closed for this process, is answered.
        $response = self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: $cwd, sessionId: $sessionId));
        $this->assertInstanceOf(LoadSessionResponse::class, $response);
        $this->assertFalse($registry->find($sessionId)->isFailed());
    }

    public function testFailedShutdownRefusesLoadAndKeepsTheFailedSession(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('Read notes.txt');
        $registry = null;
        $agent = $this->agentWhoseTurnFailed($sessionId, $registry, failShutdown: true);
        $failed = $registry->find($sessionId);
        $refusal = $this->refused(static fn () => self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId)));
        $this->assertSame(ErrorCode::InternalError, $refusal->error->code);
        $this->assertSame('Shutdown refused.', $refusal->error->message);
        $this->assertSame($failed, $registry->find($sessionId));
    }

    public function testALoadWithASystemPromptReplacesTheFailedSession(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        $registry = null;
        $agent = $this->agentWhoseTurnFailed($sessionId, registry: $registry);
        $failed = $registry->find($sessionId);
        $this->assertTrue($failed->isFailed());

        $response = self::load($agent, new LoadSessionRequest(
            mcpServers: [],
            cwd: (string) getcwd(),
            sessionId: $sessionId,
            systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text('The new text.')]),
        ));

        // The session with the error is gone: the connection holds the loaded one, under the id the client asked
        // for, and the row the text.
        $this->assertInstanceOf(LoadSessionResponse::class, $response);
        $this->assertNotSame($failed, $registry->find($sessionId));
        $this->assertFalse($registry->find($sessionId)->isFailed());
        $this->assertSame('The new text.', $store->findClientSystemPrompt($sessionId));
    }

    public function testTheClientsSystemPromptTextIsNeverLogged(): void
    {
        $logger = new TestLogger();
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('Read notes.txt');
        // A runtime for the session that is created and one for the session that is loaded.
        $agent = $this->agentOverRuntimes([$this->attachingClient('draft'), $this->attachingClient($sessionId)], logger: $logger);
        $text = 'Answer in French, briefly, and never in a log-52c9.';
        $systemPrompt = new SystemPrompt(SystemPromptMode::Append, [new Text($text)]);
        // A server the agent cannot take makes it log a warning, so the logger is shown to be the one it uses.
        $servers = [new SseServer(name: 'client', url: 'http://127.0.0.1:9/sse', headers: [])];

        $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: $servers, systemPrompt: $systemPrompt), new NullCancellation());
        self::load($agent, new LoadSessionRequest(mcpServers: $servers, cwd: (string) getcwd(), sessionId: $sessionId, systemPrompt: $systemPrompt));
        try {
            $agent->newSession(new NewSessionRequest(
                cwd: (string) getcwd(),
                mcpServers: [],
                systemPrompt: new SystemPrompt(SystemPromptMode::Override, [new Text($text)]),
            ), new NullCancellation());
            $this->fail('A system prompt in override mode was taken.');
        } catch (JsonRpcException $e) {
            // A refusal names what it refuses, never the text.
            $this->assertStringNotContainsString($text, $e->error->message);
        }

        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString($text, $record['message'].' '.json_encode($record['context'], \JSON_THROW_ON_ERROR));
        }
        // Two warnings about the servers the client named: this is the logger the agent uses.
        $this->assertCount(2, $logger->records);
    }

    public function testANewSessionIsATemporaryDraftWithWhatTheProcessStartsItsSessionsWith(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $registry = self::getContainer()->get(AcpSessionRegistry::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9', new AcpProcessOptions(
            temporary: true,
            model: new AiModelReference('acp_provider', 'acp_model'),
            reasoning: 'low',
        ));

        $sessionId = $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: []), new NullCancellation())->sessionId;

        // The draft carries the selection of the process; no model of this container supports thinking levels.
        $row = $store->findSession($sessionId);
        $this->assertTrue($row->draft);
        $this->assertTrue($row->temporary);
        $this->assertSame('acp_provider/acp_model', $row->model);
        $this->assertSame('off', $row->reasoning);
        $this->assertFalse($store->isResumable($sessionId));
        $this->assertDirectoryExists($store->resolveSessionsBasePath().'/'.$sessionId);

        // The connection ends: the temporary draft goes with it.
        $registry->find($sessionId)->shutdown();

        $this->assertNull($store->findSession($sessionId));
        $this->assertDirectoryDoesNotExist($store->resolveSessionsBasePath().'/'.$sessionId);
    }

    public function testANewSessionAnswersTheOptionsOfItsModelAndItsEffort(): void
    {
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');

        $created = $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: []), new NullCancellation());

        // The one model of this container, and "off" alone: no model here has thinking levels.
        $this->assertSame(
            [
                AcpConfigOptionMapper::MODEL => ['category' => SessionConfigOptionCategory::Model, 'current' => 'llama_cpp_test/test', 'values' => ['llama_cpp_test/test']],
                AcpConfigOptionMapper::EFFORT => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'off', 'values' => ['off']],
            ],
            AcpConfigOptions::of($created->configOptions),
        );
    }

    public function testAModelSetChangesThatSessionOnlyAndAnswersTheOptionsWithTheEffortClamped(): void
    {
        $this->offerAModelWithThinkingLevels();
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $changed = $this->newSession($agent);
        $other = $this->newSession($agent);

        $effort = [AcpConfigOptionMapper::EFFORT => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'off', 'values' => ['off', 'low', 'high']]];

        // A model with thinking levels: the answer is the whole list, so the effort gains its levels at once.
        $switched = AcpConfigOptions::of(self::set($agent, $changed, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/thinking'));
        $this->assertSame(
            ['category' => SessionConfigOptionCategory::Model, 'current' => 'llama_cpp_test/thinking', 'values' => ['llama_cpp_test/test', 'llama_cpp_test/thinking']],
            $switched[AcpConfigOptionMapper::MODEL],
        );
        $this->assertSame($effort[AcpConfigOptionMapper::EFFORT], $switched[AcpConfigOptionMapper::EFFORT]);
        $effort[AcpConfigOptionMapper::EFFORT]['current'] = 'high';
        $this->assertSame($effort, self::effortOf($this->set($agent, $changed, AcpConfigOptionMapper::EFFORT, 'high')));
        // The other session of the same agent still runs on what it started with.
        $this->assertSame(['llama_cpp_test/test', 'off'], $this->rowOf($store, $other));
        // Back to a model without thinking levels: the effort is clamped to the one it has, and the list says so.
        $effort[AcpConfigOptionMapper::EFFORT]['current'] = 'off';
        $effort[AcpConfigOptionMapper::EFFORT]['values'] = ['off'];
        $this->assertSame($effort, self::effortOf($this->set($agent, $changed, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/test')));

        // The row of the session says what its options said. That no default is written is
        // ModelSelectionServiceTest's to prove, over a home of its own.
        $this->assertSame(['llama_cpp_test/test', 'off'], $this->rowOf($store, $changed));
    }

    public function testAnEffortIsRefusedForAModelThatDoesNotThinkHoweverItsDefinitionDeclaresLevels(): void
    {
        $this->offerTestProviderModel('silent', ['reasoning' => false, 'thinking_level_map' => ['low' => 'low', 'high' => 'high']]);
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $sessionId = $this->newSession($agent);

        // Onto the model: it declares levels it does not think at, so the effort is "off" alone.
        $options = AcpConfigOptions::of(self::set($agent, $sessionId, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/silent'));
        $this->assertSame(['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'off', 'values' => ['off']], $options[AcpConfigOptionMapper::EFFORT]);

        $refused = $this->refused(static fn () => self::set($agent, $sessionId, AcpConfigOptionMapper::EFFORT, 'high'));

        $this->assertSame(ErrorCode::InvalidParams, $refused->error->code);
        $this->assertSame(\sprintf('Value "high" is not one the option "effort" offers for the model of session "%s": off.', $sessionId), $refused->error->message);
        $this->assertSame(['llama_cpp_test/silent', 'off'], $this->rowOf($store, $sessionId));
    }

    public function testAModelWithoutDeclaredLevelsTakesEveryEffortAndIsShownAtTheOneSet(): void
    {
        $this->offerTestProviderModel('bare', ['reasoning' => true]);
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $sessionId = $this->newSession($agent);
        $everyLevel = ['off', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

        // The session keeps the level it had, and every level is one the model keeps: none can be sent to it.
        $options = AcpConfigOptions::of(self::set($agent, $sessionId, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/bare'));
        $this->assertSame(['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'off', 'values' => $everyLevel], $options[AcpConfigOptionMapper::EFFORT]);
        $this->assertSame('medium', AcpConfigOptions::of(self::set($agent, $sessionId, AcpConfigOptionMapper::EFFORT, 'medium'))[AcpConfigOptionMapper::EFFORT]['current']);
        $this->assertSame(['llama_cpp_test/bare', 'medium'], $this->rowOf($store, $sessionId));
    }

    #[TestWith(['id'])]
    #[TestWith(['sideways'])]
    public function testASetTypedInAWayNoVariantKnowsIsReadAsAValue(string $type): void
    {
        $this->offerAModelWithThinkingLevels();
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $sessionId = $this->newSession($agent);

        // Through the SDK's reader, which says so itself: a request typed in a way no variant knows is a value id
        // when it names a string value, whatever that type is.
        $request = SetSessionConfigOptionRequest::fromArray(['type' => $type, 'sessionId' => $sessionId, 'configId' => AcpConfigOptionMapper::MODEL, 'value' => 'llama_cpp_test/thinking']);
        $this->assertInstanceOf(ValueId::class, $request);

        $typed = $agent->setSessionConfigOption($request);

        $this->assertSame('llama_cpp_test/thinking', AcpConfigOptions::of($typed->configOptions)[AcpConfigOptionMapper::MODEL]['current']);
        $this->assertSame(['low', 'high'], \array_slice(AcpConfigOptions::of($typed->configOptions)[AcpConfigOptionMapper::EFFORT]['values'], 1));
    }

    public function testAnEffortTheModelDoesNotOfferIsRefusedAndChangesNothing(): void
    {
        $this->offerAModelWithThinkingLevels();
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $sessionId = $this->newSession($agent);

        // The session is on the model without thinking levels, although another offers "high".
        $refused = $this->refused(static fn () => self::set($agent, $sessionId, AcpConfigOptionMapper::EFFORT, 'high'));

        $this->assertSame(ErrorCode::InvalidParams, $refused->error->code);
        $this->assertSame(\sprintf('Value "high" is not one the option "effort" offers for the model of session "%s": off.', $sessionId), $refused->error->message);
        $this->assertSame(['llama_cpp_test/test', 'off'], $this->rowOf($store, $sessionId));
    }

    #[TestWith(['effort', 'sideways', 'Invalid reasoning level "sideways". Valid levels: off, minimal, low, medium, high, xhigh, max.'])]
    #[TestWith(['model', 'nope', 'Invalid value "nope" for the option "model": a model is "provider/model".'])]
    #[TestWith(['model', 'llama_cpp_test/missing', 'Model "llama_cpp_test/missing" is not available.'])]
    public function testAValueTheSelectionRefusesIsRefusedWithItsMessageAndChangesNothing(string $configId, string $value, string $message): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $sessionId = $this->newSession($agent);

        $refused = $this->refused(static fn () => self::set($agent, $sessionId, $configId, $value));

        $this->assertSame(ErrorCode::InvalidParams, $refused->error->code);
        $this->assertSame($message, $refused->error->message);
        $this->assertSame(['llama_cpp_test/test', 'off'], $this->rowOf($store, $sessionId));
    }

    public function testAnUnknownOptionOrShapeIsRefusedAndAnUnknownSessionIsNotFound(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $agent = $this->agent();
        $agent->bind($this->connection(), '9.9.9');
        $sessionId = $this->newSession($agent);

        $unknown = $this->refused(static fn () => self::set($agent, $sessionId, 'temperature', '1'));
        $this->assertSame(ErrorCode::InvalidParams, $unknown->error->code);
        $this->assertSame('Unknown session config option "temperature": this agent has "model" and "effort".', $unknown->error->message);
        $boolean = $this->refused(static fn () => $agent->setSessionConfigOption(new BooleanOption(sessionId: $sessionId, configId: AcpConfigOptionMapper::MODEL, value: true)));
        $this->assertSame(ErrorCode::InvalidParams, $boolean->error->code);
        $this->assertSame(\sprintf('The option "model" of session "%s" takes a value, not true or false.', $sessionId), $boolean->error->message);
        $shapeless = $this->refused(static fn () => $agent->setSessionConfigOption(SetSessionConfigOptionRequest::fromArray(['sessionId' => $sessionId, 'configId' => AcpConfigOptionMapper::MODEL])));
        $this->assertSame(ErrorCode::InvalidParams, $shapeless->error->code);
        // With the reader's reason beside the shape the method takes.
        $this->assertSame('session/set_config_option takes {sessionId, configId, value}: SetSessionConfigOptionRequest.value is required.', $shapeless->error->message);
        // A value typed as an id that is no string: the reader keeps it as it came, with the reader's reason.
        $notAString = $this->refused(static fn () => $agent->setSessionConfigOption(SetSessionConfigOptionRequest::fromArray(['type' => 'id', 'sessionId' => $sessionId, 'configId' => AcpConfigOptionMapper::MODEL, 'value' => true])));
        $this->assertSame(ErrorCode::InvalidParams, $notAString->error->code);
        $this->assertSame('session/set_config_option takes {sessionId, configId, value}: SetSessionConfigOptionRequest.value must be a string.', $notAString->error->message);
        // A session this agent does not serve.
        $missing = $this->refused(static fn () => self::set($agent, '424242', AcpConfigOptionMapper::MODEL, 'llama_cpp_test/test'));
        $this->assertSame(ErrorCode::ResourceNotFound, $missing->error->code);
        $this->assertSame('Session not found: "424242".', $missing->error->message);

        $this->assertSame(['llama_cpp_test/test', 'off'], $this->rowOf($store, $sessionId));
    }

    public function testASetOnAFailedSessionIsRefusedWithItsError(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession('First');
        // A runtime that reports the failure of the turn on its second read; the first is what precedes the turn.
        $reads = [
            [],
            [new RuntimeEvent(RuntimeEventTypeEnum::RunFailed->value, $sessionId, 0, ['error' => 'The provider is away.', 'reason' => 'failed'])],
        ];
        $client = $this->createMock(AgentSessionClient::class);
        $client->method('events')->willReturnCallback(static function () use (&$reads): array {
            return array_shift($reads) ?? [];
        });
        $connection = $this->connection();
        $session = new AcpSession(
            sessionId: $sessionId,
            draft: false,
            temporary: false,
            capabilities: new AcpClientCapabilities(),
            client: $client,
            connection: $connection,
            mapper: new AcpEventUpdateMapper(),
            questionMapper: new AcpQuestionMapper(),
            replayer: new AcpHistoryReplayer(),
            transcripts: self::getContainer()->get(SessionTranscriptProvider::class),
            sessionStore: $store,
            logger: new NullLogger(),
            modelResolver: self::getContainer()->get(ModelResolver::class),
        );
        self::getContainer()->get(AcpSessionRegistry::class)->add($session);
        $agent = $this->agent();
        $agent->bind($connection, '9.9.9');

        try {
            await([async(static fn () => $session->prompt('First', new NullCancellation()))], new TimeoutCancellation(5));
            $this->fail('The turn was answered where a failure was expected.');
        } catch (JsonRpcException $e) {
            $this->assertSame('The provider is away.', $e->error->message);
        }
        $this->assertTrue($session->isFailed());

        // The error the session keeps, as a prompt gets it.
        $refused = $this->refused(static fn () => self::set($agent, $sessionId, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/test'));
        $this->assertSame('The provider is away.', $refused->error->message);
    }

    public function testTheMcpServersAClientGivesThatHatfieldCanTakeAreHandedToTheSessionAsConfiguredOnes(): void
    {
        $started = [];
        $reads = [[]];
        $runtime = $this->runtimeThatRuns($started, $reads);
        $transport = new RecordingAcpTransport();
        $agent = $this->agentOverRuntimes([$runtime], transport: $transport);

        $sessionId = $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: [
            new StdioServer(name: 'echo', command: 'php', args: ['server.php', '--quiet'], env: [new EnvVariable('TOKEN', 'the-clients-token')]),
            new HttpServer(name: 'notes', url: 'https://example.test/mcp', headers: [new HttpHeader('Authorization', 'Bearer the-clients-header')], meta: ['hatfield.timeoutMs' => 600000]),
            new StdioServer(name: 'bare', command: 'npx', args: [], env: [], meta: ['hatfield.timeoutMs' => 45000, 'example.other' => true]),
        ]), new NullCancellation())->sessionId;
        $reads[] = [new RuntimeEvent(RuntimeEventTypeEnum::RunCompleted->value, $sessionId, 1, [])];

        self::prompt($agent, $sessionId);

        $this->assertSame([[
            [
                'name' => 'echo',
                'command' => 'php',
                'args' => ['server.php', '--quiet'],
                'env' => ['TOKEN' => 'the-clients-token'],
            ],
            [
                'name' => 'notes',
                'url' => 'https://example.test/mcp',
                'timeoutMs' => 600000,
                'headers' => ['Authorization' => 'Bearer the-clients-header'],
            ],
            [
                'name' => 'bare',
                'command' => 'npx',
                'args' => [],
                'timeoutMs' => 45000,
            ],
        ]], $started);
        // Nothing was refused, so nothing was told.
        $this->assertSame([], $transport->sessionUpdates());
    }

    public function testAMcpServerNamedLikeAConfiguredOneIsRefusedInANoticeAndTheSessionRunsWithoutIt(): void
    {
        $project = TestDirectoryIsolation::createProjectTempDir('acp-server-named-configured');
        try {
            TestDirectoryIsolation::createHatfieldTree($project);
            file_put_contents($project.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
                'notes' => ['url' => 'https://configured.test/mcp'],
            ]], \JSON_THROW_ON_ERROR));
            $started = [];
            $reads = [[]];
            $transport = new RecordingAcpTransport();
            $agent = $this->agentOverRuntimes(
                [$this->runtimeThatRuns($started, $reads)],
                mcpConfigLoader: TestMcpConfigLoaderFactory::create(new SettingsPathResolver(appRoot: $project, homeDir: $project), $project),
                transport: $transport,
            );
            $agent->initialize(new InitializeRequest(1, new ClientCapabilities(
                session: new ClientSessionCapabilities(notices: new NoticeCapabilities()),
            )));

            $sessionId = $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: [
                // The name of a server configured for the project: it is never replaced from outside.
                new HttpServer(name: 'notes', url: 'https://example.test/other', headers: []),
                new HttpServer(name: 'api', url: 'https://example.test/mcp', headers: []),
            ]), new NullCancellation())->sessionId;
            $reads[] = [new RuntimeEvent(RuntimeEventTypeEnum::RunCompleted->value, $sessionId, 1, [])];

            self::prompt($agent, $sessionId);

            // The session was created and runs, with the one server whose name is not a configured one's.
            $this->assertSame([[['name' => 'api', 'url' => 'https://example.test/mcp']]], $started);
            // Told before anything else the session reports.
            $this->assertSame([
                self::refusedServer('notes', 'MCP server "notes": a server of this name is configured for this project; the configured one is used.'),
            ], array_map(static fn (array $sent): array => $sent['update'], $transport->sessionUpdates()));
        } finally {
            TestDirectoryIsolation::removeDirectory($project);
        }
    }

    public function testAServerTheAgentCannotTakeIsRefusedInANoticeOnceAndTheSessionRunsWithoutItAtANewSessionAndAtALoad(): void
    {
        $project = TestDirectoryIsolation::createProjectTempDir('acp-client-servers');
        try {
            TestDirectoryIsolation::createHatfieldTree($project);
            $started = [];
            $reads = [[]];
            $logger = new TestLogger();
            $transport = new RecordingAcpTransport();
            $loadedSessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('First');
            $handed = null;
            $runtimeOfTheLoad = $this->createMock(AgentSessionClient::class);
            $runtimeOfTheLoad->method('attach')->willReturnCallback(static function (string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []) use (&$handed): RunHandle {
                $handed = $clientMcpServers;

                return new RunHandle($runId);
            });
            $loadReads = [[new RuntimeEvent(RuntimeEventTypeEnum::SessionReady->value, $loadedSessionId, 0, ['canonical_seq' => 12, 'end_offset' => 340])]];
            $runtimeOfTheLoad->method('events')->willReturnCallback(static function () use (&$loadReads): array {
                return array_shift($loadReads) ?? [];
            });
            $agent = $this->agentOverRuntimes(
                [$this->runtimeThatRuns($started, $reads), $runtimeOfTheLoad],
                logger: $logger,
                mcpConfigLoader: TestMcpConfigLoaderFactory::create(new SettingsPathResolver(appRoot: $project, homeDir: $project), $project),
                transport: $transport,
            );
            $agent->initialize(new InitializeRequest(1, new ClientCapabilities(
                session: new ClientSessionCapabilities(notices: new NoticeCapabilities()),
            )));

            $sessionId = $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: [
                // A transport Hatfield's MCP client has none for.
                new SseServer(name: 'stream', url: 'https://example.test/sse', headers: []),
                // A declaration that is no server this agent can read.
                McpServer::fromArray(['type' => 'acp', 'name' => 'bridge', 'serverId' => 'bridge-1']),
                // A definition no configured server could be either, with a value no log may carry.
                new StdioServer(name: 'broken', command: '', args: [], env: [new EnvVariable('TOKEN', 'the-clients-secret')]),
                // A name that is a whole number: servers are kept by name, and such a name does not stay one.
                new StdioServer(name: '123', command: 'php', args: [], env: []),
                // A call limit no configured server could have.
                new HttpServer(name: 'never', url: 'https://example.test/mcp', headers: [], meta: ['hatfield.timeoutMs' => 0]),
                new HttpServer(name: 'api', url: 'https://example.test/mcp', headers: []),
            ]), new NullCancellation())->sessionId;
            $reads[] = [new RuntimeEvent(RuntimeEventTypeEnum::RunCompleted->value, $sessionId, 1, [])];

            self::prompt($agent, $sessionId);

            // The session was created and runs, with the one server that could be taken.
            $this->assertSame([[['name' => 'api', 'url' => 'https://example.test/mcp']]], $started);
            // Told before anything else the session reports, each with its reason.
            $notices = [
                self::refusedServer('stream', 'MCP server "stream": Hatfield has no transport for an "sse" server; declare it as "http" or "stdio".'),
                self::refusedServer('bridge', 'MCP server "bridge": McpServer.command is required.'),
                self::refusedServer('broken', 'MCP server "broken": "command": "command" must be a non-empty string.'),
                self::refusedServer('123', 'MCP server "123": a name that is a whole number cannot be taken: Hatfield keeps its servers by name. Name it otherwise.'),
                self::refusedServer('never', 'MCP server "never": "timeoutMs": "timeoutMs" must be a positive integer.'),
            ];
            $this->assertSame($notices, array_map(static fn (array $sent): array => $sent['update'], $transport->sessionUpdates()));
            $this->assertSame(['stream', 'bridge', 'broken', '123', 'never'], self::refusedServerNamesIn($logger));
            $this->assertStringNotContainsString('the-clients-secret', json_encode($logger->records, \JSON_THROW_ON_ERROR));

            // Said once: the next prompt is not told again.
            $reads[] = [];
            $reads[] = [new RuntimeEvent(RuntimeEventTypeEnum::RunCompleted->value, $sessionId, 2, [])];
            self::prompt($agent, $sessionId);
            $this->assertSame($notices, array_values(array_filter(
                array_map(static fn (array $sent): array => $sent['update'], $transport->sessionUpdates()),
                static fn (array $update): bool => 'notice' === ($update['sessionUpdate'] ?? null),
            )));

            // A load is told what it cannot take the same way, and the refusal is logged against the session loaded;
            // the runtime that attaches is given what could be taken.
            self::load($agent, new LoadSessionRequest(mcpServers: [
                new HttpServer(name: 'api', url: 'https://example.test/mcp', headers: []),
                new SseServer(name: 'stream', url: 'https://example.test/sse', headers: []),
            ], cwd: (string) getcwd(), sessionId: $loadedSessionId));

            $this->assertSame([['name' => 'api', 'url' => 'https://example.test/mcp']], $handed);
            $refusedAtTheLoad = array_values(array_filter(
                $logger->records,
                static fn (array $record): bool => 'acp.client_mcp_server_refused' === ($record['context']['event_type'] ?? null)
                    && $loadedSessionId === ($record['context']['session_id'] ?? null),
            ));
            $this->assertCount(1, $refusedAtTheLoad);
            $this->assertSame('stream', $refusedAtTheLoad[0]['context']['server_name']);
            $this->assertSame($loadedSessionId, $refusedAtTheLoad[0]['context']['run_id'], 'The id of a session is the id of its run');
        } finally {
            TestDirectoryIsolation::removeDirectory($project);
        }
    }

    public function testAReplacedDefaultModelIsToldOnceAtTheFirstPromptOfASessionThatUsesIt(): void
    {
        $appConfig = self::getContainer()->get(AppConfig::class);
        $appConfig->staleDefaultModel = 'openai/gpt-5';
        $this->offerAModelWithThinkingLevels();
        $transport = new RecordingAcpTransport();
        $started = [];
        // What the runtime of each session reports: its turn ends. The first one is prompted twice, and its
        // second prompt reads what is left of the first turn before its own.
        $completed = [new RuntimeEvent(RuntimeEventTypeEnum::RunCompleted->value, '', 1, [])];
        $first = [$completed, [], $completed];
        [$second, $third, $fourth] = [[$completed], [$completed], [$completed]];
        $agent = $this->agentOverRuntimes([
            $this->runtimeThatRuns($started, $first),
            $this->runtimeThatRuns($started, $second),
            $this->runtimeThatRuns($started, $third),
            $this->runtimeThatRuns($started, $fourth),
        ], transport: $transport);
        $agent->initialize(new InitializeRequest(1, new ClientCapabilities(
            session: new ClientSessionCapabilities(notices: new NoticeCapabilities()),
        )));

        try {
            $onTheDefault = $this->newSession($agent);
            $this->assertSame([], $transport->sessionUpdates());
            self::prompt($agent, $onTheDefault);
            self::prompt($agent, $onTheDefault);

            // The client chose a model for this one before it prompted.
            $onItsOwn = $this->newSession($agent);
            self::set($agent, $onItsOwn, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/thinking');
            self::prompt($agent, $onItsOwn);

            // It chose the replacement itself.
            $onTheReplacement = $this->newSession($agent);
            self::set($agent, $onTheReplacement, AcpConfigOptionMapper::MODEL, 'llama_cpp_test/test');
            self::prompt($agent, $onTheReplacement);

            // The process was started with --model.
            $agent->bind($this->connection($transport), '9.9.9', new AcpProcessOptions(model: new AiModelReference('llama_cpp_test', 'test')));
            self::prompt($agent, $this->newSession($agent));
        } finally {
            $appConfig->staleDefaultModel = null;
        }

        $this->assertSame(
            [[$onTheDefault, ['sessionUpdate' => 'notice', 'severity' => 'warning', 'title' => 'Default model', 'description' => 'openai/gpt-5: unavailable — using llama_cpp_test/test']]],
            array_map(static fn (array $sent): array => [$sent['sessionId'], $sent['update']], $transport->sessionUpdates()),
        );
    }

    /** @return list<string> */
    private static function refusedServerNamesIn(TestLogger $logger): array
    {
        return array_column(array_column(array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'acp.client_mcp_server_refused' === ($record['context']['event_type'] ?? null),
        )), 'context'), 'server_name');
    }

    private static function refusedServer(string $name, string $reason): array
    {
        return ['sessionUpdate' => 'notice', 'severity' => 'warning', 'title' => 'MCP server "'.$name.'" was not taken', 'description' => $reason];
    }

    private static function prompt(HatfieldAcpAgent $agent, string $sessionId): void
    {
        await([async(static fn () => $agent->prompt(new PromptRequest($sessionId, [new Text('Read notes.txt')]), new NullCancellation()))], new TimeoutCancellation(5));
    }

    /**
     * @param list<array<string, mixed>> $started
     * @param list<list<RuntimeEvent>>   $reads
     */
    private function runtimeThatRuns(array &$started, array &$reads): AgentSessionClient
    {
        $runtime = $this->createMock(AgentSessionClient::class);
        $runtime->method('start')->willReturnCallback(static function (StartRunRequest $request) use (&$started): RunHandle {
            $started[] = $request->mcpServers;

            return new RunHandle($request->runId);
        });
        $runtime->method('events')->willReturnCallback(static function () use (&$reads): array {
            return array_shift($reads) ?? [];
        });

        return $runtime;
    }

    /**
     * An agent serving one session whose turn failed, as a client has it after a failed run: the session is still
     * the client's, with its error, and a second runtime is ready for the load that replaces it.
     */
    private function agentWhoseTurnFailed(string $sessionId, ?AcpSessionRegistry &$registry = null, bool $failShutdown = false): HatfieldAcpAgent
    {
        // The runtime attaches, then reports that the turn failed: the session keeps that failure, and its error,
        // until the client loads it again.
        $reads = [
            [new RuntimeEvent(RuntimeEventTypeEnum::SessionReady->value, $sessionId, 0, ['canonical_seq' => 1, 'end_offset' => 1])],
            [],
            [new RuntimeEvent(RuntimeEventTypeEnum::RunFailed->value, $sessionId, 0, ['error' => 'The provider is away.', 'reason' => 'failed'])],
        ];
        $failing = $this->createMock(AgentSessionClient::class);
        $failing->method('attach')->willReturn(new RunHandle($sessionId));
        $failing->method('events')->willReturnCallback(static function () use (&$reads): array {
            return array_shift($reads) ?? [];
        });
        if ($failShutdown) {
            $failing->method('shutdown')->willThrowException(new \RuntimeException('Shutdown refused.'));
        }
        // A third runtime stands by for the load that follows the one replacing the failed session.
        $agent = $this->agentOverRuntimes([$failing, $this->attachingClient($sessionId), $this->attachingClient($sessionId)], registry: $registry);

        self::load($agent, new LoadSessionRequest(mcpServers: [], cwd: (string) getcwd(), sessionId: $sessionId));
        try {
            await([async(static fn () => $agent->prompt(new PromptRequest($sessionId, [new Text('Read notes.txt')]), new NullCancellation()))], new TimeoutCancellation(5));
            $this->fail('The turn was answered where a failure was expected.');
        } catch (JsonRpcException $e) {
            $this->assertSame('The provider is away.', $e->error->message);
        }

        return $agent;
    }

    private function newSession(HatfieldAcpAgent $agent): string
    {
        return $agent->newSession(new NewSessionRequest(cwd: (string) getcwd(), mcpServers: []), new NullCancellation())->sessionId;
    }

    /**
     * An agent over the given runtimes, one for each session it loads, in order; a load that finds none left fails.
     * It hands out its registry, and logs to the logger it is given.
     *
     * @param list<AgentSessionClient> $clients
     */
    private function agentOverRuntimes(
        array $clients,
        ?LoggerInterface $logger = null,
        ?AcpSessionRegistry &$registry = null,
        ?McpConfigLoader $mcpConfigLoader = null,
        ?RecordingAcpTransport $transport = null,
        ?PromptTemplateService $promptTemplates = null,
    ): HatfieldAcpAgent {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $transcripts = self::getContainer()->get(SessionTranscriptProvider::class);
        $logger ??= new NullLogger();
        $registry = new AcpSessionRegistry();
        $agent = new HatfieldAcpAgent(
            $registry,
            new AcpSessionFactory(
                new SessionClientLocator($clients),
                $store,
                new AcpEventUpdateMapper(),
                new AcpQuestionMapper(),
                new AcpHistoryReplayer(),
                $transcripts,
                $logger,
                self::getContainer()->get(ModelResolver::class),
            ),
            $store,
            self::getContainer()->get(ToolFilterRuntimeConfig::class),
            self::getContainer()->get(ToolRegistry::class),
            new AcpPromptRequestMapper(),
            // Folded into the agent when the container is compiled: it is built as the container would.
            new AcpConfigOptionMapper(self::getContainer()->get(ModelSelectionService::class), self::getContainer()->get(ModelResolver::class)),
            self::getContainer()->get(ModelSelectionService::class),
            self::getContainer()->get(ModelResolver::class),
            $logger,
            $mcpConfigLoader ?? self::getContainer()->get(McpConfigLoader::class),
            promptTemplates: $promptTemplates ?? self::getContainer()->get(PromptTemplateService::class),
            appConfig: self::getContainer()->get(AppConfig::class),
            dispatcher: self::getContainer()->get('event_dispatcher'),
            sessionOwnerLockFactory: self::getContainer()->get('test.hatfield.controller.session_owner.lock_factory'),
        );
        $agent->bind($this->connection($transport), '9.9.9');

        return $agent;
    }

    /**
     * A runtime that attaches to the session and reports it ready, with nothing to replay. It stores the text of a
     * client system prompt it is handed, as a runtime does once it owns the session, and reports through
     * $textHanded what it was given.
     */
    private function attachingClient(string $sessionId, ?string &$textHanded = null): AgentSessionClient
    {
        $reads = [[new RuntimeEvent(RuntimeEventTypeEnum::SessionReady->value, $sessionId, 0, ['canonical_seq' => 1, 'end_offset' => 1])]];
        $client = $this->createMock(AgentSessionClient::class);
        $client->method('attach')->willReturnCallback(static function (string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []) use (&$textHanded): RunHandle {
            $textHanded = $clientSystemPrompt;
            if (null !== $clientSystemPrompt) {
                self::getContainer()->get(HatfieldSessionStore::class)->updateMetadata($runId, ['client_system_prompt' => $clientSystemPrompt]);
            }

            return new RunHandle($runId);
        });
        $client->method('events')->willReturnCallback(static function () use (&$reads): array {
            return array_shift($reads) ?? [];
        });

        return $client;
    }

    private static function load(HatfieldAcpAgent $agent, LoadSessionRequest $request): LoadSessionResponse
    {
        return await([async(static fn () => $agent->loadSession($request, new NullCancellation()))], new TimeoutCancellation(5))[0];
    }

    /** @return array<string, mixed> The option list the agent answers with */
    private static function set(HatfieldAcpAgent $agent, string $sessionId, string $configId, string $value): array
    {
        return $agent->setSessionConfigOption(new ValueId(sessionId: $sessionId, configId: $configId, value: $value))->configOptions;
    }

    /** @return array{string, string} The model and the reasoning the row of the session names */
    private function rowOf(HatfieldSessionStore $store, string $sessionId): array
    {
        $row = $store->findModelMetadata($sessionId);

        return [$row->model, $row->reasoning];
    }

    /** @return array<string, mixed> The effort option alone, as the tests compare it */
    private static function effortOf(array $options): array
    {
        return [AcpConfigOptionMapper::EFFORT => AcpConfigOptions::of($options)[AcpConfigOptionMapper::EFFORT]];
    }

    private function refused(callable $call): JsonRpcException
    {
        try {
            $call();
        } catch (JsonRpcException $e) {
            return $e;
        }

        return $this->fail('The request was answered where a refusal was expected.');
    }

    /** Offers, for this test only, a second model of the test provider, with the thinking levels low and high. */
    private function offerAModelWithThinkingLevels(): void
    {
        $this->offerTestProviderModel('thinking', ['reasoning' => true, 'thinking_level_map' => ['low' => 'low', 'high' => 'high']]);
    }

    /** Offers, for this test only, one more model of the test provider, which then supports thinking levels. */
    private function offerTestProviderModel(string $name, array $definition): void
    {
        $appConfig = self::getContainer()->get(AppConfig::class);
        $ai = $appConfig->ai;
        $provider = $ai->providers['llama_cpp_test'];
        $providers = $ai->providers;
        $providers['llama_cpp_test'] = new AiProviderConfig(
            id: $provider->id,
            type: $provider->type,
            enabled: $provider->enabled,
            baseUrl: $provider->baseUrl,
            apiKey: $provider->apiKey,
            completionsPath: $provider->completionsPath,
            embeddingsPath: $provider->embeddingsPath,
            supportsCompletions: $provider->supportsCompletions,
            supportsEmbeddings: $provider->supportsEmbeddings,
            supportsThinkingLevels: true,
            compatibility: $provider->compatibility,
            models: [...$provider->models, $name => AiModelDefinition::fromArray([
                'name' => $name,
                'context_window' => 32768,
                'max_tokens' => 256,
                'input' => ['text'],
                'tool_calling' => true,
                'cost' => ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0],
                ...$definition,
            ], $name)],
        );
        // What the service does after a write of the defaults: the process sees the new catalogue at once.
        $appConfig->ai = new AiConfig(defaultModel: $ai->defaultModel, defaultReasoning: $ai->defaultReasoning, providers: $providers, favoriteModels: $ai->favoriteModels);
        $appConfig->catalog = new HatfieldModelCatalog($appConfig->ai);
    }

    private function agent(): HatfieldAcpAgent
    {
        return self::getContainer()->get(HatfieldAcpAgent::class);
    }

    private function connection(?Transport $transport = null): AgentConnection
    {
        return new AgentConnection(
            static fn () => new UncalledAcpAgent(),
            $transport ?? new RecordingAcpTransport(),
            new NullLogger(),
        );
    }

    private function toolRegistry(): ToolRegistry
    {
        return self::getContainer()->get(ToolRegistry::class);
    }

    private function toolFilter(): ToolFilterRuntimeConfig
    {
        return self::getContainer()->get(ToolFilterRuntimeConfig::class);
    }

    /** @return list<string> The tools the controller of a session does not offer, as its argv names them; none without the option */
    private function excludedTools(): array
    {
        foreach ($this->toolFilter()->controllerArgs() as $argument) {
            if (str_starts_with($argument, '--tools-excluded=')) {
                return ToolFilterRuntimeConfig::parseToolNameList(substr($argument, \strlen('--tools-excluded=')));
            }
        }

        return [];
    }
}
