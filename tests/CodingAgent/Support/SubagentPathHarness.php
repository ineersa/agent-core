<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\LlmStepResult;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use PHPUnit\Framework\Assert;
use Psr\Log\AbstractLogger;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/**
 * Drives a parent run and its children through the configured buses, one received message at a time.
 *
 * It knows runs, tool calls, model answers and queues only, so a test written with it states what the
 * subagent path does and not how the path is built.
 */
final class SubagentPathHarness
{
    public const string MODEL = 'llama_cpp_test/test';

    /** @var array<string, ExecuteLlmStep> model requests that wait for an answer, by run */
    private array $requests = [];

    /** @var list<Envelope> tool calls taken from their queue, kept for redelivery */
    private array $toolDeliveries = [];

    private OwnerQueueTransport $owner;
    private SqlBreakpoint $sql;

    public function __construct(private ContainerInterface $container)
    {
        $this->bind($container);
    }

    public static function writeAgentDefinition(string $projectDirectory, string $name = 'scout', string $tool = 'read'): void
    {
        $directory = $projectDirectory.'/.hatfield/agents';
        if (!is_dir($directory)) {
            mkdir($directory, 0o750, true);
        }
        file_put_contents($directory.'/'.$name.'.md', "---\nname: {$name}\ndescription: Test child\ntools:\n    - {$tool}\n---\n\nInspect and report.\n");
    }

    /** Starts a parent session and pumps until its first model request. */
    public function startParent(): string
    {
        $parent = $this->container->get(HatfieldSessionStore::class)->createSession('subagent path');
        $this->container->get(AgentRunnerInterface::class)->start(new StartRunInput(
            messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'delegate']])],
            runId: $parent,
            metadata: new RunMetadata(model: self::MODEL, reasoning: 'medium'),
        ));
        $this->pump();
        Assert::assertTrue($this->awaitsModel($parent));

        return $parent;
    }

    /**
     * A new controller opens the session with the container of a rebooted kernel. The queued owner messages and loaded runs of the old process
     * are lost; an open model request stays answerable, as it does when its queue redelivers it.
     *
     * @param \Closure(): void|null $first what another consumer does before the owner handles what is queued
     */
    public function restart(ContainerInterface $container, string $session, ?\Closure $first = null): void
    {
        $this->bind($container);
        $container->get('event_dispatcher')->dispatch(new ControllerSessionStartingEvent($session));
        $container->get('event_dispatcher')->dispatch(new WorkerStartedEvent(new Worker(['run_control' => $this->owner], $container->get('agent.command.bus'))));
        $container->get('agent.command.bus')->dispatch(new Envelope(new AttachRun($session, [], 'attach'), [new ReceivedStamp('run_control')]));
        null === $first || $first();
        $this->pump();
    }

    /** @param \Closure(object): void|null $listener called with each message just before it enters the owner queue */
    public function beforeOwnerSend(?\Closure $listener): void
    {
        $this->owner->beforeSend = $listener;
    }

    public function awaitsModel(string $runId): bool
    {
        return isset($this->requests[$runId]);
    }

    /** @param array<string, array{string, array<string, mixed>}> $calls tool name and arguments by call id */
    public function modelCalls(string $runId, array $calls): void
    {
        $content = [];
        foreach ($calls as $id => [$name, $arguments]) {
            $content[] = new ToolCall($id, $name, $arguments);
        }
        $this->answer($runId, new AssistantMessage(...$content), 'tool_calls');
    }

    /** @param bool $pump false leaves the answer at the end of the owner queue */
    public function modelSays(string $runId, string $text, bool $pump = true): void
    {
        $this->answer($runId, new AssistantMessage(new Text($text)), 'stop', $pump);
    }

    /** Handles the oldest due owner message only. */
    public function handleNext(): bool
    {
        if (null === $envelope = $this->receive('run_control')) {
            return false;
        }
        $this->container->get('agent.command.bus')->dispatch($envelope->with(new ReceivedStamp('run_control')));
        $this->collectModelRequests();

        return true;
    }

    /** Handles every due owner message, and queued model requests, until nothing is due. */
    public function pump(): void
    {
        while ($this->handleNext()) {
        }
        $this->collectModelRequests();
    }

    /** Runs every queued tool call in its worker, then the owner messages that follow. */
    public function runTools(): void
    {
        while (null !== $envelope = $this->receive('tool')) {
            $this->toolDeliveries[] = $delivery = $envelope->with(new ReceivedStamp('tool'));
            $this->container->get('agent.execution.bus')->dispatch($delivery);
        }
        $this->pump();
    }

    /**
     * Runs the queued tool call and kills its worker when a message of the given class reaches the owner queue.
     *
     * An abandoned fiber unwinds like a killed process: locks are released, but no catch block runs.
     *
     * @param class-string $message
     */
    public function killToolWorkerAt(string $message, bool $queued): void
    {
        $hook = static function (object $sent) use ($message): void {
            if ($sent instanceof $message) {
                \Fiber::suspend();
            }
        };
        $queued ? $this->owner->afterSend = $hook : $this->owner->beforeSend = $hook;
        $worker = $this->toolWorker();
        $worker->start();
        Assert::assertTrue($worker->isSuspended(), 'The tool worker never sent '.$message.'.');
        $this->owner->beforeSend = $this->owner->afterSend = null;
        unset($worker);
        gc_collect_cycles();
    }

    /** The queued tool call in its worker, not started yet. */
    public function toolWorker(): \Fiber
    {
        $envelope = $this->receive('tool') ?? Assert::fail('No tool call is queued.');
        $this->toolDeliveries[] = $delivery = $envelope->with(new ReceivedStamp('tool'));

        return new \Fiber(fn () => $this->container->get('agent.execution.bus')->dispatch($delivery));
    }

    /**
     * Runs a process of the session up to the moment just before it sends these SQL statements, in this order, or
     * just after it queues an owner message of these classes. Without one it runs to its end.
     *
     * The other processes can commit meanwhile, unless the process has an open transaction: all of them share one
     * connection. The test needs the {@see SqlLoggingKernel}.
     *
     * @param \Fiber<mixed, mixed, mixed, mixed> $process
     */
    public function runUntil(\Fiber $process, string ...$moments): void
    {
        foreach ($moments as $moment) {
            $this->sql->breakpoint = $moment;
            $this->owner->afterSend = static function (object $sent) use ($moment): void {
                if ($sent instanceof $moment) {
                    \Fiber::suspend();
                }
            };
            $process->isStarted() ? $process->resume() : $process->start();
            $this->sql->breakpoint = $this->owner->afterSend = null;
            Assert::assertTrue($process->isSuspended(), 'The process never reached '.$moment.'.');
        }
        if ([] === $moments) {
            $process->isStarted() ? $process->resume() : $process->start();
            Assert::assertTrue($process->isTerminated());
        }
    }

    /** The first statement that contains the second text, sent after one that contains the first, fails once. */
    public function failStatement(string $after, string $statement): void
    {
        $this->sql->failures = [$after, $statement];
    }

    /**
     * Takes the oldest owner message of a class from the queue, to deliver it later than the ones behind it.
     *
     * @param class-string $message
     */
    public function takeOwnerMessage(string $message): object
    {
        foreach ($this->owner->get() as $envelope) {
            if ($envelope->getMessage() instanceof $message) {
                $this->owner->ack($envelope);

                return $envelope->getMessage();
            }
        }
        Assert::fail('No '.$message.' is queued.');
    }

    /** Delivers the last tool call again, as a broker does after its consumer died. */
    public function redeliverTool(bool $pump = true): void
    {
        $this->container->get('agent.execution.bus')->dispatch($this->toolDeliveries[array_key_last($this->toolDeliveries)]);
        if ($pump) {
            $this->pump();
        }
    }

    /** @return list<array<string, mixed>> results of one tool call in the run's canonical history */
    public function results(string $runId, string $toolCallId): array
    {
        return array_values(array_filter(
            array_column($this->payloads($runId, 'tool_execution_end'), 'tool_result'),
            static fn (array $result): bool => $toolCallId === $result['tool_call_id'],
        ));
    }

    /** @return list<array<string, mixed>> payloads of the run's canonical events of one type */
    public function payloads(string $runId, string $type): array
    {
        $payloads = [];
        foreach ($this->container->get(EventStoreInterface::class)->allFor($runId) as $event) {
            if ($type === $event->type) {
                $payloads[] = $event->payload;
            }
        }

        return $payloads;
    }

    private function bind(ContainerInterface $container): void
    {
        $this->container = $container;
        // The application binds ClockInterface to the native clock, so Clock::set() alone does not reach its services.
        $container->set(NativeClock::class, Clock::get());
        // The default lock files are shared by all test processes, and each of them has a run "1". Waiting for such a
        // lock suspends the fiber of a tool worker, which would look like one of the moments the tests stop it at.
        $container->set('lock.default.factory', new LockFactory(new FlockStore($container->getParameter('app.cwd').'/.hatfield')));
        $this->sql = new SqlBreakpoint();
        if ($container->has('test.sql_logger')) {
            $container->set('test.sql_logger', $this->sql);
        }
        $container->set('messenger.transport.run_control', $this->owner = new OwnerQueueTransport(null, Clock::get()));
    }

    private function answer(string $runId, AssistantMessage $message, string $stopReason, bool $pump = true): void
    {
        $request = $this->requests[$runId] ?? Assert::fail('Run '.$runId.' has no open model request.');
        unset($this->requests[$runId]);
        $this->container->get('agent.command.bus')->dispatch(new LlmStepResult(
            $runId, $request->turnNo(), $request->stepId(), $request->attempt(), $request->idempotencyKey(),
            $message, [], $stopReason, toolsRef: $request->toolsRef, model: self::MODEL, reasoning: 'medium',
        ));
        if ($pump) {
            $this->pump();
        }
    }

    private function collectModelRequests(): void
    {
        while (null !== $envelope = $this->receive('llm')) {
            $request = $envelope->getMessage();
            if ($request instanceof ExecuteLlmStep) {
                $this->requests[$request->runId()] = $request;
            }
        }
    }

    private function receive(string $queue): ?Envelope
    {
        if (!$this->container->has('messenger.transport.'.$queue)) {
            return null;
        }
        $transport = $this->container->get('messenger.transport.'.$queue);
        foreach ($transport->get() as $envelope) {
            $transport->ack($envelope);

            return $envelope;
        }

        return null;
    }
}

/** @internal The owner queue, with a seam on both sides of a send. */
final class OwnerQueueTransport extends InMemoryTransport
{
    public ?\Closure $beforeSend = null;
    public ?\Closure $afterSend = null;

    public function send(Envelope $envelope): Envelope
    {
        null === $this->beforeSend || ($this->beforeSend)($envelope->getMessage());
        $sent = parent::send($envelope);
        null === $this->afterSend || ($this->afterSend)($envelope->getMessage());

        return $sent;
    }
}

/** @internal Suspends the current fiber, or fails, just before a statement that contains the text is sent. */
final class SqlBreakpoint extends AbstractLogger
{
    public ?string $breakpoint = null;

    /** @var list<string> the last one fails, once those before it were seen */
    public array $failures = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if (null !== $this->breakpoint && null !== \Fiber::getCurrent() && str_contains($context['sql'] ?? $message, $this->breakpoint)) {
            $this->breakpoint = null;
            \Fiber::suspend();
        }
        if ([] !== $this->failures && str_contains($context['sql'] ?? $message, $this->failures[0])) {
            array_shift($this->failures);
            if ([] === $this->failures) {
                throw new \RuntimeException('database is locked');
            }
        }
    }
}
