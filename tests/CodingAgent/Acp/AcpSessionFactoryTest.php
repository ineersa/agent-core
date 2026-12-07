<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\Transport;
use Ineersa\CodingAgent\Acp\AcpEventUpdateMapper;
use Ineersa\CodingAgent\Acp\AcpHistoryReplayer;
use Ineersa\CodingAgent\Acp\AcpQuestionMapper;
use Ineersa\CodingAgent\Acp\AcpSessionFactory;
use Ineersa\CodingAgent\Acp\DTO\AcpClientCapabilities;
use Ineersa\CodingAgent\Acp\DTO\AcpProcessOptions;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\SessionTranscriptProviderInterface;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Acp\Support\RecordingAcpTransport;
use Ineersa\CodingAgent\Tests\Acp\Support\SessionClientLocator;
use Ineersa\CodingAgent\Tests\Acp\Support\UncalledAcpAgent;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * How sessions come into being: a new one is a stored draft, a loaded one is the stored session it names,
 * each gets a client of its own from the container, and each goes by what the client can show.
 */
#[AllowMockObjectsWithoutExpectations]
final class AcpSessionFactoryTest extends IsolatedKernelTestCase
{
    public function testANewSessionIsAStoredDraftAndALoadedOneIsTheSessionItNamesEachOnItsOwnClient(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $clients = new SessionClientLocator([
            $this->createMock(AgentSessionClient::class),
            $this->createMock(AgentSessionClient::class),
        ]);
        $factory = $this->factory($clients, $store);
        $connection = $this->connection(new RecordingAcpTransport());

        $draft = $factory->draft($connection, new AcpClientCapabilities());
        $loaded = $factory->loaded($connection, 'stored-session', new AcpClientCapabilities());

        // A draft is stored, and is no session to resume until its first prompt promoted it.
        $this->assertNotNull($store->findSession($draft->sessionId()));
        $this->assertFalse($store->isResumable($draft->sessionId()));
        $this->assertSame('stored-session', $loaded->sessionId());
        $this->assertNotSame($draft->sessionId(), $loaded->sessionId());

        // One client of the process-mode kind per session: a client drives one controller.
        $this->assertSame([JsonlProcessAgentSessionClient::class, JsonlProcessAgentSessionClient::class], $clients->requests);
    }

    public function testANewSessionStartsWithWhatTheProcessOptionsSayAndIsTemporaryOnlyWhenTheySaySo(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $clients = new SessionClientLocator([
            $this->createMock(AgentSessionClient::class),
            $this->createMock(AgentSessionClient::class),
        ]);
        $factory = $this->factory($clients, $store);
        $connection = $this->connection(new RecordingAcpTransport());

        $temporary = $factory->draft($connection, new AcpClientCapabilities(), new AcpProcessOptions(
            temporary: true,
            model: new AiModelReference('acp_provider', 'acp_model'),
            reasoning: 'xhigh',
        ));
        $kept = $factory->draft($connection, new AcpClientCapabilities());

        // The draft carries the selection of the process: its model, and its reasoning level as far as that model
        // supports it. No model of this container supports thinking levels, so the level is off.
        $row = $store->findSession($temporary->sessionId());
        $this->assertTrue($row->temporary);
        $this->assertSame('acp_provider/acp_model', $row->model);
        $this->assertSame('acp_provider', $row->modelProvider);
        $this->assertSame('acp_model', $row->modelName);
        $this->assertSame('off', $row->reasoning);
        $this->assertFalse($store->isResumable($temporary->sessionId()));
        // Without the options a session is kept, as before, and its draft holds what the draft of the TUI holds:
        // the selection a session of the user starts on, from the first prompt on.
        $selection = self::getContainer()->get(ModelSelectionService::class);
        $row = $store->findSession($kept->sessionId());
        $defaultModel = $selection->resolveInitialModel();
        $this->assertFalse($row->temporary);
        $this->assertSame($defaultModel?->toString(), $row->model);
        $this->assertSame(
            $selection->effectiveDisplayReasoning($selection->resolveInitialReasoning(), $defaultModel),
            $row->reasoning,
        );
    }

    public function testASessionReportsToItsClientOnlyWhatTheClientCanShow(): void
    {
        // A runtime that reports a failure the turn goes on after: a notice for a client that shows them.
        $reporting = $this->createMock(AgentSessionClient::class);
        $reporting->method('events')->willReturn([
            new RuntimeEvent(RuntimeEventTypeEnum::LlmRequestRetrying->value, '', 0, ['reason' => 'HTTP 503.']),
        ]);
        $clients = new SessionClientLocator([$reporting, $reporting, $reporting, $reporting]);
        $factory = $this->factory($clients, self::getContainer()->get(HatfieldSessionStore::class));
        $withoutNotices = new RecordingAcpTransport();
        $withNotices = new RecordingAcpTransport();

        $factory->draft($this->connection($withoutNotices), new AcpClientCapabilities())->drain();
        $factory->loaded($this->connection($withoutNotices), 'stored-session', new AcpClientCapabilities())->drain();
        $factory->draft($this->connection($withNotices), new AcpClientCapabilities(notices: true))->drain();
        $factory->loaded($this->connection($withNotices), 'stored-session', new AcpClientCapabilities(notices: true))->drain();

        $this->assertSame(
            ['agent_message_chunk', 'agent_message_chunk'],
            array_column(array_column($withoutNotices->sessionUpdates(), 'update'), 'sessionUpdate'),
        );
        $this->assertSame(
            ['notice', 'notice'],
            array_column(array_column($withNotices->sessionUpdates(), 'update'), 'sessionUpdate'),
        );
    }

    public function testTheContainerHandsOutANewClientForEverySessionThatAsksForOne(): void
    {
        $container = self::getContainer();

        // Never shared: the client of one session keeps one controller and one extension event context.
        $this->assertNotSame($container->get('acp.session_client'), $container->get('acp.session_client'));
    }

    private function factory(ContainerInterface $clients, HatfieldSessionStore $store): AcpSessionFactory
    {
        return new AcpSessionFactory(
            $clients,
            $store,
            new AcpEventUpdateMapper(),
            new AcpQuestionMapper(),
            new AcpHistoryReplayer(),
            $this->createMock(SessionTranscriptProviderInterface::class),
            new NullLogger(),
            self::getContainer()->get(ModelSelectionService::class),
        );
    }

    private function connection(Transport $transport): AgentConnection
    {
        return new AgentConnection(
            static fn (): Agent => new UncalledAcpAgent(),
            $transport,
            new NullLogger(),
        );
    }
}
