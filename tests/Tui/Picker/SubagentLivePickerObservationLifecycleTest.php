<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Picker;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SessionProviderTestFactory;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Listener\RuntimeQuestionEventHandler;
use Ineersa\Tui\Picker\SubagentLivePickerController;
use Ineersa\Tui\Question\QuestionController;
use Ineersa\Tui\Question\QuestionCoordinator;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveChildViewPoller;
use Ineersa\Tui\Runtime\SubagentLiveMainReturn;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\SessionEventsExportServiceFactory;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** @covers \Ineersa\Tui\Picker\SubagentLivePickerController */
final class SubagentLivePickerObservationLifecycleTest extends TestCase
{
    public function testEnterLiveViewBeginsObservationBeforeSnapshotReplay(): void
    {
        $harness = new VirtualTuiHarness(sessionId: 'obs-before-snapshot');
        $state = new TuiSessionState('obs-before-snapshot');
        $child = new SubagentLiveChildDTO('child-run-1', 'art-1', 'scout', SubagentLiveStatusEnum::Completed, 'task', 1, 'deepseek/deepseek-v4-flash', 'medium');
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($state->subagentLiveCatalog, new RuntimeEvent(
            type: 'tool_execution.output_delta',
            runId: 'obs-before-snapshot',
            seq: 1,
            payload: [
                'tool_call_id' => 'tc1',
                'tool_name' => 'subagent',
                'delta' => '',
                'subagent_progress' => [
                    'mode' => 'single',
                    'status' => 'completed',
                    'agent_name' => 'scout',
                    'artifact_id' => 'art-1',
                    'agent_run_id' => 'child-run-1',
                    'task_summary' => 'task',
                    'model' => 'deepseek/deepseek-v4-flash',
                    'reasoning' => 'medium', ],
            ],
        ));

        $spy = new ObservingSpyClient();
        $snapshotProvider = SessionProviderTestFactory::childSnapshots($this->createStub(EventStoreInterface::class));

        $questionCoordinator = new QuestionCoordinator();
        $questionController = new QuestionController($questionCoordinator, $harness->screen());
        $picker = new SubagentLivePickerController(
            $harness->tui(),
            $harness->screen(),
            $state,
            $spy,
            new SubagentLiveChildViewPoller(new TranscriptProjector(new EventDispatcher(), new TranscriptProjectionState()), new NullLogger(), SubagentProgressSerializerTestSupport::denormalizer()),
            $snapshotProvider,
            new SessionAgentArtifactPathResolver(ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), '/tmp')),
            SessionEventsExportServiceFactory::create(),
            $questionCoordinator,
            $questionController,
        );

        $method = new \ReflectionMethod(SubagentLivePickerController::class, 'enterLiveView');
        $method->invoke($picker, $child, $state, $harness->screen());

        $this->assertSame(['begin:child-run-1'], $spy->calls);
        $this->assertTrue($state->subagentLiveView->active);
    }

    /**
     * Leave silently drops coordinator questions; reopening reconstructs from the
     * child snapshot and rediscovers unresolved HITL.
     */
    #[Test]
    public function testReentryRereadsSnapshotAndReenqueuesUnresolvedHitl(): void
    {
        $harness = new VirtualTuiHarness(sessionId: 'hitl-reentry');
        $state = new TuiSessionState('hitl-reentry');
        $childRunId = 'child-run-waiting';
        $child = new SubagentLiveChildDTO(
            $childRunId,
            'art-waiting',
            'scout',
            SubagentLiveStatusEnum::WaitingHuman,
            'needs human',
            1,
            'deepseek/deepseek-v4-flash',
            'medium',
        );
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($state->subagentLiveCatalog, new RuntimeEvent(
            type: 'tool_execution.output_delta',
            runId: 'hitl-reentry',
            seq: 1,
            payload: [
                'tool_call_id' => 'tc1',
                'tool_name' => 'subagent',
                'delta' => '',
                'subagent_progress' => [
                    'mode' => 'single',
                    'status' => 'waiting_human',
                    'agent_name' => 'scout',
                    'artifact_id' => 'art-waiting',
                    'agent_run_id' => $childRunId,
                    'task_summary' => 'needs human',
                    'model' => 'deepseek/deepseek-v4-flash',
                    'reasoning' => 'medium',
                ],
            ],
        ));

        $coordinator = new QuestionCoordinator();
        $handler = new RuntimeQuestionEventHandler();
        $client = new ObservingSpyClient();
        $onHuman = static function (RuntimeEvent $event) use ($handler, $client, $coordinator, $state, $harness): void {
            $handler->handleHumanInputRequested($event, $client, $coordinator, $state, $harness->screen());
        };
        $controller = new QuestionController($coordinator, $harness->screen());

        $events = $this->createMock(EventStoreInterface::class);
        $events->expects($this->exactly(3))->method('allFor')->willReturnMap([
            [$childRunId, [new RunEvent($childRunId, 5, 1, 'waiting_human', [
                'question_id' => 'q_reentry',
                'ui_kind' => 'text',
                'prompt' => 'Which path should the scout inspect?',
                'schema' => ['type' => 'string'],
            ])]],
            ['child-other', []],
        ]);
        $snapshotProvider = SessionProviderTestFactory::childSnapshots($events);
        $poller = new SubagentLiveChildViewPoller(new TranscriptProjector(new EventDispatcher(), new TranscriptProjectionState()), new NullLogger(), SubagentProgressSerializerTestSupport::denormalizer());
        $picker = new SubagentLivePickerController(
            $harness->tui(),
            $harness->screen(),
            $state,
            $client,
            $poller,
            $snapshotProvider,
            new SessionAgentArtifactPathResolver(ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), '/tmp')),
            SessionEventsExportServiceFactory::create(),
            $coordinator,
            $controller,
            onHumanInputRequested: $onHuman,
        );

        $enter = new \ReflectionMethod(SubagentLivePickerController::class, 'enterLiveView');
        $enter->invoke($picker, $child, $state, $harness->screen());

        $requestId = 'hitl_'.substr(hash('sha256', $childRunId.'|q_reentry'), 0, 16);

        $this->assertTrue($coordinator->actionRequired());
        $this->assertSame($childRunId, $coordinator->activeRequest()?->runId);
        $this->assertTrue($coordinator->hasRequest($requestId));

        // Production leave: silent remove + exit (cache keeps transcript + lastSeq + replayEvents).
        SubagentLiveMainReturn::returnToMain($state, $harness->screen(), $coordinator, $controller, $poller, $client);
        $this->assertFalse($state->subagentLiveView->active);
        $this->assertFalse($coordinator->actionRequired());
        $this->assertFalse($coordinator->hasRequest($requestId));
        $this->assertSame([], $state->subagentLiveView->childTranscript());
        $this->assertSame(0, $state->subagentLiveView->childLastSeq);

        // Re-entry always rereads the durable snapshot and rediscovers unresolved HITL.
        $enter->invoke($picker, $child, $state, $harness->screen());

        $this->assertTrue($state->subagentLiveView->active);
        $this->assertTrue($coordinator->actionRequired());
        $this->assertSame($childRunId, $coordinator->activeRequest()?->runId);
        $this->assertTrue($coordinator->hasRequest($requestId));
        $this->assertSame(5, $state->subagentLiveView->childLastSeq);

        $request = $coordinator->activeRequest();
        $this->assertNotNull($request);
        $controller->open($request);
        $other = new SubagentLiveChildDTO('child-other', 'art-other', 'reviewer', SubagentLiveStatusEnum::Completed, 'other task', 2, 'deepseek/deepseek-v4-flash', 'medium');
        $enter->invoke($picker, $other, $state, $harness->screen());

        $this->assertTrue($state->subagentLiveView->active);
        $this->assertSame('child-other', $state->subagentLiveView->selected?->agentRunId);
        $this->assertFalse($coordinator->hasRequest($requestId));
        $this->assertFalse($controller->isOpen());
        $this->assertSame([
            'begin:'.$childRunId,
            'end:'.$childRunId,
            'begin:'.$childRunId,
            'end:'.$childRunId,
            'begin:child-other',
        ], $client->calls);
    }
}

final class ObservingSpyClient implements AgentSessionClient
{
    /** @var list<string> */
    public array $calls = [];

    public function beginObservingChildRun(string $childRunId): void
    {
        $this->calls[] = 'begin:'.$childRunId;
    }

    public function endObservingChildRun(string $childRunId): void
    {
        $this->calls[] = 'end:'.$childRunId;
    }

    /** @return list<BashBackgroundCandidateDTO> */
    public function foregroundBash(string $runId): array
    {
        return [];
    }

    /** @return list<never> */
    public function foregroundChildren(string $runId): array
    {
        return [];
    }

    public function backgroundWork(string $rootRunId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false): BackgroundWorkSnapshotDTO
    {
        return new BackgroundWorkSnapshotDTO([], []);
    }

    public function stopBackgroundProcess(string $runId, int $recordId): bool
    {
        throw new \LogicException('Unexpected background stop.');
    }

    public function start(StartRunRequest $request): RunHandle
    {
        throw new \RuntimeException('not used');
    }

    public function acknowledgeBootstrap(array $cut): void
    {
    }

    public function cancelBootstrap(string $runId): void
    {
    }

    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle
    {
        throw new \RuntimeException('not used');
    }

    public function send(string $runId, UserCommand $command): void
    {
    }

    public function events(string $runId, int $afterSeq = 0): iterable
    {
        return [];
    }

    /**
     * No-op shutdown: this spy owns no runtime to tear down.
     */
    public function shutdown(): void
    {
    }

    public function refreshMcpCatalog(string $runId, ?string $serverName = null): void
    {
    }

    public function cancel(string $runId): void
    {
    }

    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle
    {
        throw new \RuntimeException('not used');
    }

    public function repair(string $runId, bool $apply = true): RepairResult
    {
        return new RepairResult(false, false, 'No repairable corruption detected.');
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
    }
}
