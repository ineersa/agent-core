<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\History;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\HistoryTailDiscardService;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[CoversClass(HistoryTailDiscardService::class)]
final class HistoryTailDiscardServiceTest extends IsolatedKernelTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = TestDirectoryIsolation::createProjectTempDir('history-tail-discard');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tempDir);
        parent::tearDown();
    }

    /**
     * Thesis: mutate-behind-tip must append history_tail_discarded so forward turns
     * leave active history; without it, abandoned future stays selectable/replayable.
     */
    public function testDiscardForwardTailWhenBehindTip(): void
    {
        $runId = 'discard-test';
        $events = [
            $this->event($runId, 1, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
            $this->event($runId, 2, 1, RunEventTypeEnum::HistoryPositionSet->value, ['position_turn_no' => 1]),
            $this->event($runId, 3, 2, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 2]),
            $this->event($runId, 4, 2, RunEventTypeEnum::HistoryPositionSet->value, ['position_turn_no' => 2]),
            $this->event($runId, 5, 1, RunEventTypeEnum::HistoryPositionSet->value, [
                'position_turn_no' => 1,
                'reason' => 'history_select',
            ]),
        ];

        $sessionStore = $this->sessionStore();

        $service = new HistoryTailDiscardService(
            HistoryEventStoreFactory::create($sessionStore, $events),
            new NullLogger(),
            self::getContainer()->get(ActiveRunContextInterface::class),
            self::getContainer()->get(BackgroundCompletionReceiptRepository::class), self::getContainer()->get(CommandStoreInterface::class), self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class),
        );
        $state = new RunState(
            runId: $runId,
            status: RunStatus::Completed,
            version: 1,
            turnNo: 1,
            lastSeq: 5,
        );

        $result = $service->prepareForwardTailDiscard($runId, $state);

        $appended = $result;
        $this->assertNotNull($appended);
        $this->assertSame(0, $appended->seq);
        $this->assertInstanceOf(RunEvent::class, $appended);
        $this->assertSame(RunEventTypeEnum::HistoryTailDiscarded->value, $appended->type);
        $this->assertSame(1, $appended->payload['after_turn_no']);
    }

    public function testNoDiscardWhenAtTip(): void
    {
        $runId = 'discard-tip';
        $events = [
            $this->event($runId, 1, 1, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 1]),
            $this->event($runId, 2, 1, RunEventTypeEnum::HistoryPositionSet->value, ['position_turn_no' => 1]),
        ];

        $sessionStore = $this->sessionStore();

        $service = new HistoryTailDiscardService(
            HistoryEventStoreFactory::create($sessionStore, $events),
            new NullLogger(),
            self::getContainer()->get(ActiveRunContextInterface::class),
            self::getContainer()->get(BackgroundCompletionReceiptRepository::class), self::getContainer()->get(CommandStoreInterface::class), self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class),
        );
        $state = new RunState(
            runId: $runId,
            status: RunStatus::Completed,
            version: 1,
            turnNo: 1,
            lastSeq: 2,
        );

        $result = $service->prepareForwardTailDiscard($runId, $state);
        $this->assertNull($result);
    }

    public function testSparseDescendingNumbersDiscardByAnchorOrderWithoutPublishing(): void
    {
        $runId = 'sparse-discard';
        $sessionStore = $this->sessionStore();
        $store = HistoryEventStoreFactory::create($sessionStore, [
            $this->event($runId, 1, 100, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 100]),
            $this->event($runId, 2, 4, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 4]),
            $this->event($runId, 3, 100, RunEventTypeEnum::HistoryPositionSet->value, ['position_turn_no' => 100]),
        ]);
        $service = new HistoryTailDiscardService($store, new NullLogger(), self::getContainer()->get(ActiveRunContextInterface::class), self::getContainer()->get(BackgroundCompletionReceiptRepository::class), self::getContainer()->get(CommandStoreInterface::class), self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class));
        $state = new RunState(runId: $runId, status: RunStatus::Completed, version: 1, turnNo: 100, lastSeq: 3);
        $this->assertSame(100, $service->prepareForwardTailDiscard($runId, $state)?->payload['after_turn_no']);
        $this->assertNull($service->prepareForwardTailDiscard($runId, $state->with(['turnNo' => 99])));
        $this->assertNull($service->prepareForwardTailDiscard($runId, $state->with(['turnNo' => 4])));
        $this->assertSame(3, $store->latestSequenceFor($runId));
    }

    public function testPassiveGoalReminderAndItsAdvanceDoNotDiscardForwardHistory(): void
    {
        $container = self::getContainer();
        $commands = $container->get(CommandStoreInterface::class);
        $service = new HistoryTailDiscardService(HistoryEventStoreFactory::create($this->sessionStore()), new NullLogger(), $container->get(ActiveRunContextInterface::class), $container->get(BackgroundCompletionReceiptRepository::class), $commands, $container->get(DeferredToolCompletionRepositoryInterface::class));
        $payload = ['message' => ['metadata' => ['system_reminder' => true]]];
        $runId = 'goal-history';
        $this->assertFalse($service->isContextMutatingMessage(new ApplyCommand($runId, 1, 'goal', 1, 'goal', 'follow_up', $payload)));
        $commands->enqueue(new PendingCommand($runId, 'follow_up', 'goal', $payload));
        $advance = new AdvanceRun($runId, 1, 'advance', 1, 'advance');
        $this->assertFalse($service->isContextMutatingMessage($advance));
        $commands->enqueue(new PendingCommand($runId, 'follow_up', 'manual', ['message' => ['role' => 'user', 'content' => []]]));
        $this->assertTrue($service->isContextMutatingMessage($advance));
    }

    public function testDetectsMutatingMessages(): void
    {
        $sessionStore = $this->sessionStore();
        $service = new HistoryTailDiscardService(
            HistoryEventStoreFactory::create($sessionStore),
            new NullLogger(),
            self::getContainer()->get(ActiveRunContextInterface::class),
            self::getContainer()->get(BackgroundCompletionReceiptRepository::class), self::getContainer()->get(CommandStoreInterface::class), self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class),
        );

        $this->assertTrue($service->isContextMutatingMessage(new AdvanceRun(
            runId: 'r',
            turnNo: 1,
            stepId: 's',
            attempt: 1,
            idempotencyKey: 'k',
        )));
        $this->assertTrue($service->isContextMutatingMessage(new ApplyCommand(
            runId: 'r',
            turnNo: 1,
            stepId: 's',
            attempt: 1,
            idempotencyKey: 'k',
            kind: 'follow_up',
            payload: ['text' => 'x'],
        )));
        $this->assertFalse($service->isContextMutatingMessage(new ApplyCommand(
            runId: 'r',
            turnNo: 1,
            stepId: 's',
            attempt: 1,
            idempotencyKey: 'k',
            kind: 'select_history_turn',
            payload: [],
        )));
    }

    /**
     * Build isolated session storage for the indexed history fixture.
     */
    private function sessionStore(): HatfieldSessionStore
    {
        return new HatfieldSessionStore(
            appConfig: new AppConfig(
                tui: new TuiConfig(theme: 'default'),
                logging: new LoggingConfig(),
                cwd: $this->tempDir,
            ),
            entityManager: $this->createStub(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function event(string $runId, int $seq, int $turnNo, string $type, array $payload): RunEvent
    {
        return new RunEvent(
            runId: $runId,
            seq: $seq,
            turnNo: $turnNo,
            type: $type,
            payload: $payload,
        );
    }
}
