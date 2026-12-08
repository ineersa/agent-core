<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Transport\Transport;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpPromptRequestMapper;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSessionFactory;
use Ineersa\CodingAgent\Acp\AcpSessionRegistry;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\Acp\HatfieldAcpAgent;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\SessionClientLocator;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\AskHumanTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\NullLogger;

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
    public function testInitializeAnswersTheProtocolAndAdvertisesOnlyWhatTheAgentHas(): void
    {
        $this->agent()->bind($this->connection(), '9.9.9');

        $response = $this->agent()->initialize(new InitializeRequest(1));

        $this->assertSame(1, $response->protocolVersion);
        $this->assertEquals(new AgentCapabilities(loadSession: true), $response->agentCapabilities);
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
        // With code mode enabled no tool is excluded by settings, so empty CLI filters leave an empty denylist.
        $filter = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: true));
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
        $transcripts = $this->createMock(SessionTranscriptProviderInterface::class);
        $transcripts->method('transcriptAtPosition')->willReturn(new SessionTranscriptSnapshotDTO([
            new TranscriptBlock('u1', TranscriptBlockKindEnum::UserMessage, $sessionId, 1, 'Read notes.txt'),
        ]));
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
                self::getContainer()->get(ModelSelectionService::class),
            ),
            $store,
            self::getContainer()->get(ToolFilterRuntimeConfig::class),
            self::getContainer()->get(ToolRegistryInterface::class),
            new AcpPromptRequestMapper(),
            new NullLogger(),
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
        await([async(static fn () => $agent->loadSession($request, new NullCancellation()))], new TimeoutCancellation(5));

        $loaded = $registry->find($sessionId);
        $this->assertSame($sessionId, $loaded?->sessionId());
        $this->assertFalse($loaded?->isFailed() ?? true);
        // The failed load was reported to the client, a client without notices, as the text of the agent.
        $this->assertSame(
            [
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => "Protocol error\nSession bootstrap timed out before attachment completed."]]],
                ['sessionId' => $sessionId, 'update' => ['sessionUpdate' => 'user_message_chunk', 'content' => ['type' => 'text', 'text' => 'Read notes.txt']]],
            ],
            $transport->sessionUpdates(),
        );
        $loaded->shutdown();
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

    private function toolRegistry(): ToolRegistryInterface
    {
        return self::getContainer()->get(ToolRegistryInterface::class);
    }

    private function toolFilter(): ToolFilterRuntimeConfig
    {
        return self::getContainer()->get(ToolFilterRuntimeConfig::class);
    }

    /** @return list<string> The tools the controller of a session does not offer, as its argv names them */
    private function excludedTools(): array
    {
        foreach ($this->toolFilter()->controllerArgs() as $argument) {
            if (str_starts_with($argument, '--tools-excluded=')) {
                return ToolFilterRuntimeConfig::parseToolNameList(substr($argument, \strlen('--tools-excluded=')));
            }
        }

        return $this->fail('The controller arguments name no excluded tools.');
    }
}
