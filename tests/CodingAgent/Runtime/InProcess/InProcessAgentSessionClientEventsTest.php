<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Agent\Context\AgentsContextBuilder;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpClientServerCatalogPruner;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapSpoolStore;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapTransfer;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextDiscovery;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextRenderer;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\BashBackgroundRequestService;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeRuntimeContextBuilder;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;

/**
 * @covers \Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient
 */
final class InProcessAgentSessionClientEventsTest extends IsolatedKernelTestCase
{
    private const string RUN_ID = 'in-process-events';

    private static ReverseOnlyEventStore $eventStore;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Only the client's reads use this fixture; background dependencies retain the prepared store.
        self::$eventStore = new ReverseOnlyEventStore();
    }

    #[Test]
    public function eventsYieldsTransientsThenChronologicalUnseenCanonicalEventsWithoutAllFor(): void
    {
        self::$eventStore->replace([
            new RunEvent(self::RUN_ID, 1, 0, RunEventTypeEnum::RunStarted->value, []),
            new RunEvent(self::RUN_ID, 2, 0, RunEventTypeEnum::ToolBatchCommitted->value, []),
            new RunEvent(self::RUN_ID, 4, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
        ]);
        $transientSink = new InMemoryRuntimeEventSink();
        $transientSink->emit(new RuntimeEvent(
            RuntimeEventTypeEnum::AssistantTextDelta->value,
            self::RUN_ID,
            0,
            ['block_id' => 'text-1', 'delta' => 'streamed'],
        ));

        $events = iterator_to_array($this->client($transientSink)->events(self::RUN_ID, 1));

        $this->assertSame([0, 4], array_map(static fn (RuntimeEvent $event): int => $event->seq, $events));
        $this->assertSame(RuntimeEventTypeEnum::AssistantTextDelta->value, $events[0]->type);
        $this->assertSame(RuntimeEventTypeEnum::TurnStarted->value, $events[1]->type);
        $this->assertSame(1, self::$eventStore->reverseForCalls);
        $this->assertSame(0, self::$eventStore->allForCalls);
    }

    #[Test]
    public function eventsReturnsNoRepeatedCursorEventsAndDeliversTerminalFollowUp(): void
    {
        $history = [
            new RunEvent(self::RUN_ID, 1, 0, RunEventTypeEnum::RunStarted->value, []),
            new RunEvent(self::RUN_ID, 3, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
        ];
        self::$eventStore->replace($history);

        $this->assertSame([], iterator_to_array($this->client()->events(self::RUN_ID, 3)));
        $this->assertSame(0, self::$eventStore->allForCalls);

        $history[] = new RunEvent(self::RUN_ID, 5, 1, RunEventTypeEnum::AgentEnd->value, ['status' => 'completed']);
        self::$eventStore->replace($history);
        $followUp = iterator_to_array($this->client()->events(self::RUN_ID, 3));

        $this->assertSame([5], array_map(static fn (RuntimeEvent $event): int => $event->seq, $followUp));
        $this->assertSame(RuntimeEventTypeEnum::RunCompleted->value, $followUp[0]->type);
        $this->assertSame(0, self::$eventStore->allForCalls);
    }

    #[Test]
    public function eventsReadsOnlyLargeHistoryTailAfterCursor(): void
    {
        $events = [];
        for ($seq = 1; $seq <= 2000; ++$seq) {
            $events[] = new RunEvent(
                self::RUN_ID,
                $seq,
                1,
                RunEventTypeEnum::TurnAdvanced->value,
                ['turn_no' => 1],
            );
        }
        self::$eventStore->replace($events);

        $unseen = iterator_to_array($this->client()->events(self::RUN_ID, 1997));

        $this->assertSame([1998, 1999, 2000], array_map(static fn (RuntimeEvent $event): int => $event->seq, $unseen));
        $this->assertSame(1, self::$eventStore->reverseForYieldedEvents);
        $this->assertSame(0, self::$eventStore->allForCalls);
    }

    #[Test]
    public function eventsReplaysAllVisibleCanonicalEventsWhenCursorIsZero(): void
    {
        self::$eventStore->replace([
            new RunEvent(self::RUN_ID, 1, 0, RunEventTypeEnum::RunStarted->value, []),
            new RunEvent(self::RUN_ID, 3, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
        ]);

        $events = iterator_to_array($this->client()->events(self::RUN_ID));

        $this->assertSame([1, 3], array_map(static fn (RuntimeEvent $event): int => $event->seq, $events));
        $this->assertSame(0, self::$eventStore->allForCalls);
    }

    #[Test]
    public function attachRefreshesGeneratedInstructionsOnEveryResume(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();
        $bus = new TestMessageBus();
        $client = $this->client(commandBus: $bus);

        $this->assertSame($runId, $client->attach($runId)->runId);
        $this->assertCount(1, $bus->messages);
        $refresh = $bus->messages[0];
        $this->assertInstanceOf(AttachRun::class, $refresh);
        $this->assertSame($runId, $refresh->runId);
        $this->assertSame('system', $refresh->messages[0]->role);
        $this->assertNotEmpty($refresh->messages[0]->content);

        $client->attach($runId);
        $this->assertCount(2, $bus->messages);
        $this->assertInstanceOf(AttachRun::class, $bus->messages[1]);
    }

    #[Test]
    public function attachRejectsMissingSessionWithoutDispatchingRefresh(): void
    {
        $bus = new TestMessageBus();
        try {
            $this->client(commandBus: $bus)->attach('missing-session');
            $this->fail('Missing session must not acquire refreshed state.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Session "missing-session" not found.', $error->getMessage());
        }
        $this->assertSame([], $bus->messages);
    }

    public function testRefreshRefusesNamedAndAllCommandsWithoutEnqueueing(): void
    {
        $bus = new TestMessageBus();
        $client = $this->client(commandBus: $bus, withMcp: true);
        foreach (['browser', null] as $serverName) {
            try {
                $client->refreshMcpCatalog('run', $serverName);
            } catch (\RuntimeException $error) {
                $this->assertSame('MCP reconnect is unsupported in in-process mode: no MCP consumer is running.', $error->getMessage());

                continue;
            }
            $this->fail('In-process refresh must not report acceptance.');
        }
        $this->assertSame([], $bus->messages);
    }

    private function client(?InMemoryRuntimeEventSink $transientSink = null, ?TestMessageBus $commandBus = null, bool $withMcp = false): InProcessAgentSessionClient
    {
        $container = self::getContainer();

        return new InProcessAgentSessionClient(
            runner: $this->createStub(AgentRunnerInterface::class),
            eventStore: self::$eventStore,
            mapper: $container->get(RuntimeEventMapper::class),
            systemPromptBuilder: $container->get(SystemPromptBuilder::class),
            agentsContextDiscovery: $container->get(AgentsContextDiscovery::class),
            agentsContextRenderer: $container->get(AgentsContextRenderer::class),
            skillsContextBuilder: $container->get(SkillsContextBuilder::class),
            agentsContextBuilder: $container->get(AgentsContextBuilder::class),
            promptTemplateService: $container->get(PromptTemplateService::class),
            sessionMetaStore: $container->get(HatfieldSessionStore::class),
            modelResolver: $container->get(ModelResolver::class),
            commandBus: $commandBus ?? new TestMessageBus(),
            backgroundRequests: self::getContainer()->get(BashBackgroundRequestService::class),
            backgroundProcesses: self::getContainer()->get(BackgroundProcessManager::class),
            childBackground: self::getContainer()->get(ChildInvocationBackgroundService::class),
            backgroundWork: self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            bootstrapSpools: self::getContainer()->get(SessionBootstrapSpoolStore::class),
            bootstrapTransfer: self::getContainer()->get(SessionBootstrapTransfer::class),
            mcpContext: self::getContainer()->get(McpContextBuilder::class),
            codeModeContext: self::getContainer()->get(CodeModeRuntimeContextBuilder::class),
            hatfieldToolsContext: self::getContainer()->get(HatfieldToolsContextBuilder::class),
            toolSets: self::getContainer()->get(SubagentToolSetResolver::class),
            toolSurface: self::getContainer()->get(ToolSurfaceToolSetResolver::class),
            scratch: self::getContainer()->get(SessionScratchDirectory::class),
            mcpClientServers: self::getContainer()->get(McpClientServerCatalogPruner::class),
            transientSink: $transientSink,
            mcpDispatcher: $withMcp ? new McpSessionLifecycleDispatcher($commandBus ?? new TestMessageBus(), new NullLogger()) : null,
        );
    }
}

/**
 * @internal
 */
final class ReverseOnlyEventStore implements EventStoreInterface
{
    public int $allForCalls = 0;

    public int $reverseForCalls = 0;

    public int $reverseForYieldedEvents = 0;

    /** @var list<RunEvent> */
    private array $events = [];

    /** @param list<RunEvent> $events */
    public function replace(array $events): void
    {
        $this->events = $events;
        $this->allForCalls = 0;
        $this->reverseForCalls = 0;
        $this->reverseForYieldedEvents = 0;
    }

    public function latestSequenceFor(string $runId): ?int
    {
        foreach ($this->reverseFor($runId) as $event) {
            return $event->seq;
        }

        return null;
    }

    public function firstFor(string $runId): ?RunEvent
    {
        foreach ($this->events as $event) {
            if ($event->runId === $runId) {
                return $event;
            }
        }

        return null;
    }

    public function rangeFor(string $runId, int $startSeq, int $endSeq): iterable
    {
        foreach ($this->events as $event) {
            if ($event->runId === $runId && $event->seq >= $startSeq && $event->seq <= $endSeq) {
                yield $event;
            }
        }
    }

    public function reverseFor(string $runId): iterable
    {
        ++$this->reverseForCalls;
        for ($index = \count($this->events) - 1; $index >= 0; --$index) {
            if ($this->events[$index]->runId === $runId) {
                ++$this->reverseForYieldedEvents;
                yield $this->events[$index];
            }
        }
    }

    public function allFor(string $runId): array
    {
        ++$this->allForCalls;

        throw new \LogicException('InProcessAgentSessionClient must use bounded canonical ranges.');
    }
}
