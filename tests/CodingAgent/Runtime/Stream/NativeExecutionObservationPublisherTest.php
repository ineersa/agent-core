<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Stream;

use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Controller\RuntimeEventEmitter;
use Ineersa\CodingAgent\Runtime\Stream\NativeExecutionObservationPublisher;
use Ineersa\CodingAgent\Session\Event\RunEventPublishedEvent;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;

final class NativeExecutionObservationPublisherTest extends IsolatedKernelTestCase
{
    public function testRoutesToRecordedRootWithoutLosingNativeOwner(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $root = $sessions->createSession('root');
        $other = $sessions->createSession('other');
        ChildRunFixture::create($container, $root, 'agent-child', 'child', 'worker');
        $relationships = $container->get(RunOperationalProjectionRepository::class);
        $relationships->replace(RunState::queued('nested')->with(['parentRunId' => 'child']));
        $relationships->replace(RunState::queued('cycle')->with(['parentRunId' => 'cycle']));
        $sink = new RecordingRuntimeEventSink();
        $publisher = $this->workerPublisher($sink);
        foreach ([$root, 'child', 'nested', $other, 'unknown', 'cycle'] as $owner) {
            $publisher->publish($owner, 'bash:1', true);
        }

        $events = iterator_to_array($sink->drain($root));
        $this->assertSame([$root, $root, $root], array_column($events, 'runId'));
        $this->assertSame([0, 0, 0], array_column($events, 'seq'));
        $this->assertSame([$root, 'child', 'nested'], array_column(array_column($events, 'payload'), 'owner_run_id'));
        $this->assertSame([$other], array_column(iterator_to_array($sink->drain($other)), 'runId'));
        foreach (['child', 'nested', 'unknown', 'cycle'] as $owner) {
            $this->assertSame([], iterator_to_array($sink->drain($owner)));
        }
    }

    public function testPublishedCanonicalChildLifecycleRoutesNestedAndResumedExecution(): void
    {
        $container = self::getContainer();
        $root = $container->get(HatfieldSessionStore::class)->createSession('root');
        ChildRunFixture::create($container, $root, 'agent-fork', 'fork-run', 'worker');
        $container->get(RunOperationalProjectionRepository::class)->replace(RunState::queued('nested')->with(['parentRunId' => 'fork-run']));
        $sink = new RecordingRuntimeEventSink();
        $publisher = $this->workerPublisher($sink);
        foreach ([
            [$root, RunEventTypeEnum::RunStarted, []],
            ['fork-run', RunEventTypeEnum::RunStarted, []],
            ['nested', RunEventTypeEnum::RunStarted, []],
            ['fork-run', RunEventTypeEnum::TurnAdvanced, []],
            ['fork-run', RunEventTypeEnum::AgentEnd, ['reason' => 'failed', 'error' => 'private error']],
            ['fork-run', RunEventTypeEnum::TurnAdvanced, ['resumes_execution' => true]],
            ['fork-run', RunEventTypeEnum::WaitingHuman, ['question_id' => 'private-id', 'approval_context' => [], 'tool_name' => 'test_tool', 'arguments' => ['foo' => 3], 'prompt' => 'private prompt']],
            ['fork-run', RunEventTypeEnum::AgentCommandApplied, ['kind' => 'human_response', 'question_id' => 'private-id', 'answer' => 'private answer']],
            ['fork-run', RunEventTypeEnum::ToolExecutionEnd, ['is_error' => true]],
            ['fork-run', RunEventTypeEnum::AgentEnd, ['reason' => 'cancelled']],
            ['nested', RunEventTypeEnum::AgentEnd, ['reason' => 'completed']],
            ['unknown', RunEventTypeEnum::AgentEnd, []],
            ['nested', RunEventTypeEnum::WaitingHuman, ['question_id' => 'child-q', 'prompt' => 'Choose?', 'choices' => [['label' => 'First', 'description' => 'One']], 'schema' => ['type' => 'string']]],
        ] as $i => [$run, $type, $payload]) {
            $publisher->onRunPublished(new RunEventPublishedEvent(new RunEvent($run, $i + 1, 1, $type->value, $payload)));
        }
        $events = $sink->drain($root);
        $this->assertSame(['child_execution.started', 'child_execution.started', 'child_execution.ended', 'child_execution.started', 'child_execution.input_observed', 'child_execution.input_observed', 'child_execution.ended', 'child_execution.ended', 'child_execution.input_observed'], array_column($events, 'type'));
        $this->assertSame(array_fill(0, 9, 0), array_column($events, 'seq'));
        $this->assertSame([
            ['child_run_id' => 'fork-run', 'child_sequence' => 2],
            ['child_run_id' => 'nested', 'child_sequence' => 3],
            ['child_run_id' => 'fork-run', 'child_sequence' => 5],
            ['child_run_id' => 'fork-run', 'child_sequence' => 6],
            ['child_run_id' => 'fork-run', 'child_sequence' => 7, 'request_id' => hash('sha256', 'private-id'), 'phase' => 'permission', 'tool_name' => 'test_tool', 'arguments' => ['foo' => 3]],
            ['child_run_id' => 'fork-run', 'child_sequence' => 8, 'request_id' => hash('sha256', 'private-id'), 'phase' => 'resolved'],
            ['child_run_id' => 'fork-run', 'child_sequence' => 10],
            ['child_run_id' => 'nested', 'child_sequence' => 11],
            ['child_run_id' => 'nested', 'child_sequence' => 13, 'request_id' => hash('sha256', 'child-q'), 'phase' => 'question', 'prompt' => 'Choose?', 'choices' => [['label' => 'First', 'description' => 'One']], 'schema' => ['type' => 'string']],
        ], array_column($events, 'payload'));
    }

    /** The publisher as a consumer worker runs it: no open controller, the stdout gate on. */
    private function workerPublisher(RecordingRuntimeEventSink $sink): NativeExecutionObservationPublisher
    {
        $container = self::getContainer();

        return new NativeExecutionObservationPublisher(
            $sink,
            true,
            $container->get(RuntimeEventEmitter::class),
            new NullLogger(),
            $container->get(HatfieldSessionStore::class),
            $container->get(RunOperationalProjectionRepository::class),
            $container->get(AgentChildRunDirectory::class),
        );
    }
}
