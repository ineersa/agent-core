<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Support;

use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Domain\Coordination\FinalizeToolBatchDTO;
use Ineersa\AgentCore\Domain\Coordination\RegisterToolBatchDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use PHPUnit\Framework\Assert;

/**
 * Runs real handlers over one run and, after each of them, compares the whole
 * live state with a replay of every event the handlers produced so far. Events
 * pass through their stored JSON form, as they do in a session.
 */
final class LiveReplayRun
{
    public RunState $live;

    /** @var list<RunEvent> */
    public array $events = [];

    public readonly ToolBatchCollector $batches;
    public readonly InMemoryCommandStore $commands;
    private readonly TestToolBatchStore $batchStore;
    private readonly RunStateReducer $reducer;

    public function __construct(public readonly string $runId = 'run-live-replay')
    {
        $this->live = RunState::queued($runId);
        $this->commands = new InMemoryCommandStore();
        $this->batches = new ToolBatchCollector($this->batchStore = new TestToolBatchStore());
        $this->reducer = self::reducer();
    }

    public static function reducer(): RunStateReducer
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();

        return new RunStateReducer($serializer, new ToolExecutionEndPayloadCodec($serializer), new AgentMessageNormalizer(), new ReplayAssistantMessageFactory());
    }

    public function handle(RunMessageHandler $handler, object $message): HandlerResult
    {
        $result = $handler->handle($message, $this->live);
        Assert::assertNotNull($result->nextState, $handler::class.' ignored '.$message::class);
        $this->live = $result->nextState;
        $this->record($result->events);
        foreach ($result->postCommitActions as $action) {
            if ($action instanceof RegisterToolBatchDTO || $action instanceof FinalizeToolBatchDTO) {
                CoordinationActionTestRunner::run($action, batches: $this->batchStore);
            }
        }
        $this->assertReplayed($handler::class);

        return $result;
    }

    /**
     * Take over a transition that a component other than a handler committed.
     *
     * @param list<RunEvent> $events
     */
    public function committed(RunState $live, array $events, string $by): void
    {
        $this->live = $live;
        $this->record($events);
        $this->assertReplayed($by);
    }

    /** Continue as a restarted process would: from the replayed state. */
    public function restart(): void
    {
        $this->live = $this->replay();
    }

    /** @param list<RunEvent> $events */
    private function record(array $events): void
    {
        $normalizer = new EventPayloadNormalizer();
        foreach ($events as $event) {
            $stored = $normalizer->denormalizeRunEvent(json_decode(json_encode($normalizer->normalizeRunEvent($event), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
            Assert::assertNotNull($stored);
            $this->events[] = $stored;
        }
    }

    private function assertReplayed(string $after): void
    {
        Assert::assertEquals($this->live, $this->replay(), 'Replayed state differs after '.$after);
    }

    private function replay(): RunState
    {
        return $this->reducer->replay(RunState::queued($this->runId), $this->events);
    }
}
