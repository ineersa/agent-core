<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Process;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeTransportException;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\AssistantStreamProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\JsonlCodec;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Tests\Support\ControlledJsonlControllerFixture;
use Ineersa\CodingAgent\Tests\Support\ExplicitSessionStoreFactory;
use Ineersa\CodingAgent\Tests\Support\SessionEventRecorder;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\Support\UnusedBackgroundProcessManagerFactory;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionClosingEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\SessionSelectedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\TurnCompletedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\TurnStartedEvent;
use Ineersa\Hatfield\ExtensionApi\Session\Event\UserPromptSubmittedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient::events
 * @covers \Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient::start
 */
final class JsonlProcessAgentSessionClientEventBufferTest extends IsolatedKernelTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        if (0 === posix_geteuid()) {
            $this->markTestSkipped('Controller pipe fixtures require a non-root process owner.');
        }
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('jsonl-event-buffer');
    }

    protected function tearDown(): void
    {
        if (isset($this->tmpDir)) {
            TestDirectoryIsolation::removeDirectory($this->tmpDir);
        }
        parent::tearDown();
    }

    public function testStartBuffersLaterEventsFromSameStdoutReadChunk(): void
    {
        $runId = 'batch-run-'.bin2hex(random_bytes(4));
        $client = $this->createStartBatchFakeControllerClient();

        $handle = $client->start(new StartRunRequest(prompt: 'hello', runId: $runId));

        $this->assertSame($runId, $handle->runId);
        $this->assertSame('running', $handle->status);

        $drained = iterator_to_array($client->events($runId));
        $types = array_map(static fn ($e) => $e->type, $drained);

        $this->assertSame(
            [
                RuntimeEventTypeEnum::TurnStarted->value,
                RuntimeEventTypeEnum::RunCompleted->value,
            ],
            $types,
            'Events after run.started in the same stdout chunk must be buffered for events()',
        );

        $secondDrain = iterator_to_array($client->events($runId));
        $this->assertSame([], $secondDrain, 'Buffered post-start events must be delivered exactly once');
    }

    public function testStartPublishesLiveMainEventsToExtensionsUntilShutdown(): void
    {
        $runId = 'extension-run-'.bin2hex(random_bytes(4));
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new TestLogger());
        $client = $this->createStartBatchFakeControllerClient(extensionEvents: $publisher);

        $client->start(new StartRunRequest(prompt: 'hello', runId: $runId, localPromptText: 'hello'));
        iterator_to_array($client->events($runId));
        iterator_to_array($client->events($runId));

        $this->assertEquals([
            new SessionSelectedEvent($runId, false),
            new UserPromptSubmittedEvent($runId, 'hello'),
            new TurnStartedEvent($runId, 2, null),
            new TurnCompletedEvent($runId, 3),
        ], $recorder->events);
        $client->shutdown();
        $this->assertSame('', $publisher->sessionId(), 'Reload and switch shut the client down without a graceful close.');
        $this->assertCount(4, $recorder->events);
    }

    public function testAttachPublishesOnlyEventsAfterSessionReady(): void
    {
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new TestLogger());
        $client = $this->createIdleClient(extensionEvents: $publisher);
        $descriptor = new SessionBootstrapDescriptorDTO('parent-run', str_repeat('a', 32), 2, 50, 100, 1, 1, 1, str_repeat('0', 64));
        $reflection = new \ReflectionClass($client);
        $reflection->getProperty('bootstrapDescriptor')->setValue($client, $descriptor);
        $reflection->getProperty('suffixCursor')->setValue($client, 50);
        $reflection->getProperty('bootstrapAcknowledged')->setValue($client, true);
        $ready = ['bootstrap_id' => $descriptor->bootstrapId, 'view_epoch' => 2, 'canonical_seq' => 50, 'end_offset' => 100];
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, 'parent-run', 49),
            json_encode(['type' => RuntimeEventTypeEnum::SessionReady->value, 'runId' => 'parent-run', 'seq' => 0, 'payload' => $ready], \JSON_THROW_ON_ERROR),
            // Persisted before its delayed stdout copy: already part of the restored cut.
            $this->jsonlEvent(RuntimeEventTypeEnum::RunCompleted->value, 'parent-run', 50),
            $this->jsonlEvent(RuntimeEventTypeEnum::RunCompleted->value, 'parent-run', 51),
        ]);
        iterator_to_array($client->events('parent-run'));

        $this->assertEquals([
            new SessionSelectedEvent('parent-run', true),
            new TurnCompletedEvent('parent-run', 51),
        ], $recorder->events, 'Catch-up before session.ready is history, not a live event.');
    }

    public function testRuntimeReadyBuffersLaterEventsFromSameStdoutReadChunk(): void
    {
        $runId = 'ready-batch-'.bin2hex(random_bytes(4));
        $client = $this->createRuntimeReadyBatchFakeControllerClient($runId);

        $handle = $client->start(new StartRunRequest(prompt: 'hello', runId: $runId));

        $this->assertSame($runId, $handle->runId);

        $drained = iterator_to_array($client->events($runId));
        $types = array_map(static fn ($e) => $e->type, $drained);

        $this->assertContains(RuntimeEventTypeEnum::TurnStarted->value, $types);
        $this->assertContains(RuntimeEventTypeEnum::RunCompleted->value, $types);
    }

    public function testParentPollBuffersChildEventFromControllerStreamForLaterChildDrain(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run-a';
        $client = $this->createIdleClient();
        $client->beginObservingChildRun($childRunId);
        // The runtime reports its refusal of an answer as a durable status update of the run asked: only an observed
        // run keeps it, which is why the ACP session observes a subagent whose question it waits for.
        $refused = 'human_response rejected: question_id does not match the active pending request (expected "q-3").';
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1),
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $childRunId, 2),
            json_encode([
                'type' => RuntimeEventTypeEnum::StatusUpdated->value,
                'runId' => $childRunId,
                'seq' => 3,
                'payload' => [
                    'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
                    'debug.raw_payload' => ['kind' => CoreCommandKind::HumanResponse, 'reason' => $refused],
                ],
            ], \JSON_THROW_ON_ERROR),
        ]);

        $parentFirst = iterator_to_array($client->events($parentRunId));
        $this->assertCount(1, $parentFirst);
        $this->assertSame($parentRunId, $parentFirst[0]->runId);
        $this->assertSame(1, $parentFirst[0]->seq);

        $childDrain = iterator_to_array($client->events($childRunId));
        $this->assertCount(2, $childDrain);
        $this->assertSame($childRunId, $childDrain[0]->runId);
        $this->assertSame(2, $childDrain[0]->seq);
        $this->assertSame(RuntimeEventTypeEnum::StatusUpdated->value, $childDrain[1]->type);
        $this->assertSame(3, $childDrain[1]->seq);
        $this->assertSame(RunEventTypeEnum::AgentCommandRejected->value, $childDrain[1]->payload['debug.raw_type']);
        $this->assertSame($refused, $childDrain[1]->payload['debug.raw_payload']['reason']);
    }

    public function testRootDrainsChildOwnedBackgroundJobFromControllerJsonl(): void
    {
        $client = $this->createIdleClient();
        $client->beginObservingChildRun('child-run');
        $this->injectStdoutJsonlLines($client, [json_encode([
            'v' => 1,
            'type' => RuntimeEventTypeEnum::BackgroundJobStarted->value,
            'runId' => 'parent-run',
            'seq' => 0,
            'payload' => ['job_id' => 'bash:1', 'owner_run_id' => 'child-run'],
        ], \JSON_THROW_ON_ERROR)]);

        $this->assertSame([], iterator_to_array($client->events('child-run')));
        $events = iterator_to_array($client->events('parent-run'));
        $this->assertCount(1, $events);
        $this->assertSame('parent-run', $events[0]->runId);
        $this->assertSame('child-run', $events[0]->payload['owner_run_id']);
    }

    public function testMultipleChildRunIdsStayIsolatedWhenParentPollsSharedStreamFirst(): void
    {
        $parentRunId = 'parent-run';
        $childA = 'child-agent-a';
        $childB = 'child-agent-b';
        $client = $this->createIdleClient();
        $client->beginObservingChildRun($childA);
        $client->beginObservingChildRun($childB);
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $childA, 10),
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 11),
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $childB, 12),
        ]);

        $parent = iterator_to_array($client->events($parentRunId));
        $this->assertCount(1, $parent);
        $this->assertSame($parentRunId, $parent[0]->runId);

        $drainA = iterator_to_array($client->events($childA));
        $this->assertCount(1, $drainA);
        $this->assertSame($childA, $drainA[0]->runId);
        $this->assertSame(10, $drainA[0]->seq);

        $drainB = iterator_to_array($client->events($childB));
        $this->assertCount(1, $drainB);
        $this->assertSame($childB, $drainB[0]->runId);
        $this->assertNotContains($childB, array_map(static fn (RuntimeEvent $e): string => $e->runId, $drainA));
    }

    public function testEventsReBuffersNonMatchingRunIdsFromInternalBuffer(): void
    {
        $client = $this->createIdleClient();
        $ref = new \ReflectionClass($client);
        $compact = $ref->getProperty('compactEventBuffer')->getValue($client);
        $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::TurnStarted->value, 'child-run', 0, []));
        $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::HumanInputRequested->value, 'parent-run', 0, ['question_id' => 'q']));

        $childDrain = iterator_to_array($client->events('child-run'));
        $this->assertCount(1, $childDrain);
        $this->assertSame('child-run', $childDrain[0]->runId);

        $parentDrain = iterator_to_array($client->events('parent-run'));
        $this->assertCount(1, $parentDrain);
        $this->assertSame('parent-run', $parentDrain[0]->runId);
        $this->assertSame(RuntimeEventTypeEnum::HumanInputRequested->value, $parentDrain[0]->type);
    }

    public function testBufferWatermarkLogsWhenThresholdExceeded(): void
    {
        $logger = new TestLogger();
        $client = $this->createIdleClient($logger);
        $ref = new \ReflectionClass($client);

        $warn = new \ReflectionClassConstant(JsonlProcessAgentSessionClient::class, 'EVENT_BUFFER_WARNING_THRESHOLD');
        $max = new \ReflectionClassConstant(JsonlProcessAgentSessionClient::class, 'EVENT_BUFFER_CAPACITY_LOG_THRESHOLD');
        $this->assertSame(1000, $warn->getValue());
        $this->assertSame(10000, $max->getValue());

        $compact = $ref->getProperty('compactEventBuffer')->getValue($client);
        for ($i = 0; $i < 1001; ++$i) {
            $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::HumanInputRequested->value, 'parent-run', 0, [
                'question_id' => 'q'.$i,
            ]));
        }
        $ref->getMethod('bufferEvent')->invoke($client, new RuntimeEvent(RuntimeEventTypeEnum::TurnStarted->value, 'parent-run', 0, []), 'test');

        $warnings = array_filter($logger->records, static fn (array $r): bool => 'jsonl_event_buffer.watermark' === ($r['context']['event_type'] ?? ''));
        $this->assertCount(1, $warnings);
    }

    public function testAlternatingEventsDrainEmptiesCompactTailWithoutWatermarkSpam(): void
    {
        $logger = new TestLogger();
        $client = $this->createIdleClient($logger);
        $ref = new \ReflectionClass($client);
        $compact = $ref->getProperty('compactEventBuffer')->getValue($client);
        for ($i = 0; $i < 1200; ++$i) {
            $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'parent-run', 0, [
                'block_id' => 'p',
                'text' => 'a',
            ]));
            $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, 'child-run', 0, [
                'block_id' => 'c',
                'text' => 'b',
            ]));
        }

        for ($cycle = 0; $cycle < 20; ++$cycle) {
            iterator_to_array($client->events('child-run'));
            iterator_to_array($client->events('parent-run'));
        }

        $this->assertSame(0, $compact->totalTailCount());

        $warnings = array_filter($logger->records, static fn (array $r): bool => 'jsonl_event_buffer.watermark' === ($r['context']['event_type'] ?? ''));
        $this->assertCount(0, $warnings);
    }

    public function testParentPollBuffersOnlyCompactTailForChildStream(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run';
        $client = $this->createIdleClient();
        $blockId = 'assistant-block';
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextDelta->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => ['block_id' => $blockId, 'text' => 'partial'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextCompleted->value,
                'runId' => $childRunId,
                'seq' => 42,
                'payload' => ['block_id' => $blockId, 'text' => 'partial'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::RunCompleted->value,
                'runId' => $childRunId,
                'seq' => 43,
                'payload' => [],
            ], \JSON_THROW_ON_ERROR),
            // A refusal the runtime reports is a durable status update too: a run nobody observes does not keep it.
            json_encode([
                'type' => RuntimeEventTypeEnum::StatusUpdated->value,
                'runId' => $childRunId,
                'seq' => 44,
                'payload' => [
                    'debug.raw_type' => RunEventTypeEnum::AgentCommandRejected->value,
                    'debug.raw_payload' => ['kind' => CoreCommandKind::HumanResponse, 'reason' => 'The answer was rejected.'],
                ],
            ], \JSON_THROW_ON_ERROR),
        ]);

        iterator_to_array($client->events($parentRunId));

        $childDrain = iterator_to_array($client->events($childRunId));
        $seqZero = array_filter($childDrain, static fn (RuntimeEvent $e): bool => 0 === $e->seq);
        $this->assertSame([], array_values($seqZero), 'Stream checkpoints must prune replay-covered seq=0 tail');
        $this->assertSame([], $childDrain, 'Unobserved replayable durable events, a refused answer included, are not retained');
    }

    public function testCompletedChildDrainProjectsConcatenatedTextAfterParentPoll(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run';
        $client = $this->createIdleClient();
        $client->beginObservingChildRun($childRunId);
        $stepId = 'step-1';
        $textBlock = $childRunId.'_'.$stepId.'_text';
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextStarted->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => ['block_id' => $textBlock, 'step_id' => $stepId, 'text' => 'A'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextDelta->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => ['block_id' => $textBlock, 'step_id' => $stepId, 'text' => 'B'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextDelta->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => ['block_id' => $textBlock, 'step_id' => $stepId, 'text' => 'C'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantMessageCompleted->value,
                'runId' => $childRunId,
                'seq' => 50,
                'payload' => ['message_id' => $stepId, 'text' => 'ABC'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::RunCompleted->value,
                'runId' => $childRunId,
                'seq' => 51,
                'payload' => [],
            ], \JSON_THROW_ON_ERROR),
        ]);

        iterator_to_array($client->events($parentRunId));

        $childDrain = iterator_to_array($client->events($childRunId));
        $seqZero = array_filter($childDrain, static fn (RuntimeEvent $e): bool => 0 === $e->seq);
        $this->assertSame([], array_values($seqZero), 'Observed child drain must not replay stale seq=0 tail');

        $messageCompleted = array_values(array_filter(
            $childDrain,
            static fn (RuntimeEvent $e): bool => RuntimeEventTypeEnum::AssistantMessageCompleted->value === $e->type,
        ));
        $this->assertCount(1, $messageCompleted);
        $this->assertSame('ABC', $messageCompleted[0]->payload['text'] ?? '');

        $dispatcher = new EventDispatcher();
        $state = new TranscriptProjectionState();
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, $state);
        $projector->accept($messageCompleted[0]);

        $assistantText = '';
        foreach ($projector->blocks() as $block) {
            if (TranscriptBlockKindEnum::AssistantMessage === $block->kind) {
                $assistantText .= $block->text;
            }
        }
        $this->assertSame('ABC', $assistantText);
    }

    public function testUnobservedParallelChildrenDoNotRetainReplayableDurableBacklog(): void
    {
        $logger = new TestLogger();
        $parentRunId = 'parent-run';
        $children = ['child-a', 'child-b', 'child-c', 'child-d'];
        $client = $this->createIdleClient($logger);
        $ref = new \ReflectionClass($client);

        $lines = [$this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1)];
        $seq = 2;
        foreach ($children as $childRunId) {
            for ($i = 0; $i < 3000; ++$i) {
                $lines[] = $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $childRunId, $seq++);
                $lines[] = json_encode([
                    'type' => RuntimeEventTypeEnum::AssistantTextDelta->value,
                    'runId' => $childRunId,
                    'seq' => 0,
                    'payload' => ['block_id' => $childRunId.'_block', 'text' => 'x'],
                ], \JSON_THROW_ON_ERROR);
            }
        }
        $this->injectStdoutJsonlLines($client, $lines);

        iterator_to_array($client->events($parentRunId));

        $compact = $ref->getProperty('compactEventBuffer')->getValue($client);
        $this->assertLessThan(200, $compact->totalTailCount(), 'Unobserved children must not retain replayable durable backlog');

        $capacityWarnings = array_filter($logger->records, static fn (array $r): bool => 'jsonl_event_buffer.tail_at_capacity' === ($r['context']['event_type'] ?? ''));
        $this->assertCount(0, $capacityWarnings);
    }

    public function testPrimarySessionRunRetainsParentDurableBufferedDuringChildPoll(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run';
        $client = $this->createIdleClient();
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 11),
        ]);

        iterator_to_array($client->events($childRunId));

        $parentFirst = iterator_to_array($client->events($parentRunId));
        $this->assertCount(1, $parentFirst);
        $this->assertSame(RuntimeEventTypeEnum::TurnStarted->value, $parentFirst[0]->type);
        $this->assertSame(11, $parentFirst[0]->seq);
        $this->assertSame([], iterator_to_array($client->events($parentRunId)));
    }

    public function testAcknowledgedRunIdSetsPrimaryForChildFirstPollRetention(): void
    {
        $generatedRunId = 'generated-parent-'.bin2hex(random_bytes(4));
        $childRunId = 'child-agent-run';
        $client = $this->createStartBatchFakeControllerClient($generatedRunId);
        $handle = $client->start(new StartRunRequest(prompt: 'hello', runId: $generatedRunId));

        $this->assertSame($generatedRunId, $handle->runId);

        // Drain post-start buffered lifecycle events so the regression targets only the injected parent durable event.
        iterator_to_array($client->events($generatedRunId));

        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $generatedRunId, 11),
        ]);

        iterator_to_array($client->events($childRunId));

        $parentFirst = iterator_to_array($client->events($generatedRunId));
        $this->assertCount(1, $parentFirst);
        $this->assertSame(RuntimeEventTypeEnum::TurnStarted->value, $parentFirst[0]->type);
        $this->assertSame(11, $parentFirst[0]->seq);
        $this->assertSame([], iterator_to_array($client->events($generatedRunId)));
    }

    public function testUndecodableControllerLineIsLoggedWithoutItsContent(): void
    {
        $logger = new TestLogger();
        $client = $this->createIdleClient($logger);
        $this->injectStdoutJsonlLines($client, ['{"type":"private-content', $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, 'parent-run', 1)]);

        $this->assertCount(1, iterator_to_array($client->events('parent-run')));

        $records = array_values(array_filter($logger->records, static fn (array $record): bool => 'jsonl_client.malformed_stdout' === ($record['context']['event_type'] ?? null)));
        $this->assertCount(1, $records);
        $this->assertSame(24, $records[0]['context']['line_bytes']);
        $this->assertNotSame('', $records[0]['context']['error']);
        $this->assertStringNotContainsString('private-content', json_encode($records, \JSON_THROW_ON_ERROR));
    }

    public function testAttachClearsStaleObservedChildRunIds(): void
    {
        $client = $this->createIdleClient();
        $client->beginObservingChildRun('stale-child');
        $ref = new \ReflectionClass($client);
        $prop = $ref->getProperty('observedChildRunIds');

        $this->assertSame(['stale-child' => true], $prop->getValue($client));

        $client->attach('other-session');

        $this->assertSame([], $prop->getValue($client));
    }

    public function testObservedChildRetainsParentPollHalfRaceForLosslessChildDrain(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run';
        $client = $this->createIdleClient();
        $client->beginObservingChildRun($childRunId);
        $blockId = 'assistant-block';
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextDelta->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => ['block_id' => $blockId, 'text' => 'AB'],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::AssistantTextCompleted->value,
                'runId' => $childRunId,
                'seq' => 10,
                'payload' => ['block_id' => $blockId, 'text' => 'AB'],
            ], \JSON_THROW_ON_ERROR),
        ]);

        iterator_to_array($client->events($parentRunId));

        $childDrain = iterator_to_array($client->events($childRunId));
        $this->assertCount(1, $childDrain);
        $this->assertSame(RuntimeEventTypeEnum::AssistantTextCompleted->value, $childDrain[0]->type);
        $this->assertSame(10, $childDrain[0]->seq);
    }

    /**
     * Live half-race: parent drains shared JSONL first while a child is observed.
     * LLM bash tool_call.* events are seq=0; arguments_completed is a stream checkpoint that
     * prunes started/deltas. Observed runs must retain that completion so child projection still
     * gets one ToolCall with command args before tool_execution.completed (not orphan ToolResult).
     */
    public function testObservedChildParentFirstPollRetainsSeqZeroToolCallCompletionForBashCard(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run';
        $toolCallId = 'call_bash_live';
        $client = $this->createIdleClient();
        $client->beginObservingChildRun($childRunId);
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1),
            json_encode([
                'type' => RuntimeEventTypeEnum::ToolCallStarted->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => 'bash',
                    'block_id' => 'tool_call_'.$toolCallId,
                ],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::ToolCallArgumentsDelta->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => 'bash',
                    'partial_json' => '{"command":"ls -1"}',
                    'block_id' => 'tool_call_'.$toolCallId,
                ],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'ls -1'],
                    'block_id' => 'tool_call_'.$toolCallId,
                ],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::ToolExecutionCompleted->value,
                'runId' => $childRunId,
                'seq' => 20,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => 'bash',
                    'is_error' => false,
                    'result' => "README.md\n",
                    'order_index' => 0,
                ],
            ], \JSON_THROW_ON_ERROR),
        ]);

        iterator_to_array($client->events($parentRunId));

        $childDrain = iterator_to_array($client->events($childRunId));
        $types = array_map(static fn (RuntimeEvent $e): string => $e->type, $childDrain);
        $this->assertSame(
            [
                RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value,
                RuntimeEventTypeEnum::ToolExecutionCompleted->value,
            ],
            $types,
            'Observed parent-first demux must keep seq=0 tool_call.arguments_completed after pruning deltas',
        );
        $this->assertSame(['command' => 'ls -1'], $childDrain[0]->payload['arguments'] ?? null);

        $dispatcher = new EventDispatcher();
        $state = new TranscriptProjectionState();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(
            new SubagentProgressDisplayFormatter(),
            SubagentProgressSerializerTestSupport::denormalizer(),
        ));
        $projector = new TranscriptProjector($dispatcher, $state);
        foreach ($childDrain as $event) {
            $projector->accept($event);
        }

        $toolCalls = [];
        $toolResults = [];
        foreach ($projector->blocks() as $block) {
            if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $toolCalls[] = $block;
            }
            if (TranscriptBlockKindEnum::ToolResult === $block->kind) {
                $toolResults[] = $block;
            }
        }

        $this->assertCount(1, $toolCalls, 'Exactly one ToolCall after parent-first live demux');
        $this->assertCount(1, $toolResults, 'Matching ToolResult must still project');
        $this->assertSame('bash', $toolCalls[0]->meta['tool_name'] ?? null);
        $this->assertSame(['command' => 'ls -1'], $toolCalls[0]->meta['arguments'] ?? null);
        $this->assertStringContainsString('ls -1', $toolCalls[0]->text);
        $this->assertSame($toolCallId, $toolResults[0]->meta['tool_call_id'] ?? null);
    }

    public function testUnobservedSeqZeroToolCallArgumentsCompletedIsDiscardedAfterPrune(): void
    {
        $parentRunId = 'parent-run';
        $childRunId = 'child-agent-run';
        $toolCallId = 'call_bash_unobserved';
        $client = $this->createIdleClient();
        // deliberately not beginObservingChildRun
        $this->injectStdoutJsonlLines($client, [
            $this->jsonlEvent(RuntimeEventTypeEnum::TurnStarted->value, $parentRunId, 1),
            json_encode([
                'type' => RuntimeEventTypeEnum::ToolCallStarted->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => 'bash',
                ],
            ], \JSON_THROW_ON_ERROR),
            json_encode([
                'type' => RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value,
                'runId' => $childRunId,
                'seq' => 0,
                'payload' => [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'ls'],
                ],
            ], \JSON_THROW_ON_ERROR),
        ]);

        iterator_to_array($client->events($parentRunId));

        $childDrain = iterator_to_array($client->events($childRunId));
        $this->assertSame([], $childDrain, 'Unobserved seq=0 tool_call completion must not be retained after prune');
    }

    public function testEndObservingReleasesReplayableDurableBacklog(): void
    {
        $childRunId = 'child-agent-run';
        $client = $this->createIdleClient();
        $client->beginObservingChildRun($childRunId);
        $ref = new \ReflectionClass($client);
        $compact = $ref->getProperty('compactEventBuffer')->getValue($client);
        $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::TurnStarted->value, $childRunId, 5, []), true);
        $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::AssistantTextDelta->value, $childRunId, 0, [
            'block_id' => 'b',
            'text' => 'tail',
        ]), true);

        $client->endObservingChildRun($childRunId);

        $drain = iterator_to_array($client->events($childRunId));
        $this->assertCount(1, $drain);
        $this->assertSame(RuntimeEventTypeEnum::AssistantTextDelta->value, $drain[0]->type);
        $this->assertSame(0, $drain[0]->seq);
        $this->assertSame([], iterator_to_array($client->events($childRunId)));
    }

    public function testTailAtCapacityLogsAtMostOncePerInterval(): void
    {
        $logger = new TestLogger();
        $client = $this->createIdleClient($logger);
        $ref = new \ReflectionClass($client);
        $compact = $ref->getProperty('compactEventBuffer')->getValue($client);
        for ($i = 0; $i < 10001; ++$i) {
            $compact->ingest(new RuntimeEvent(RuntimeEventTypeEnum::HumanInputRequested->value, 'parent-run', 0, [
                'question_id' => 'q'.$i,
            ]));
        }
        $bufferEvent = $ref->getMethod('bufferEvent');
        $bufferEvent->invoke($client, new RuntimeEvent(RuntimeEventTypeEnum::TurnStarted->value, 'parent-run', 0, []), 'test');
        $bufferEvent->invoke($client, new RuntimeEvent(RuntimeEventTypeEnum::TurnStarted->value, 'parent-run', 0, []), 'test');

        $capacityWarnings = array_filter($logger->records, static fn (array $r): bool => 'jsonl_event_buffer.tail_at_capacity' === ($r['context']['event_type'] ?? ''));
        $this->assertCount(1, $capacityWarnings);
    }

    public function testSuffixAssemblyRejectsStaleTransferFramesAndResetsAtSessionBoundaries(): void
    {
        // No child process is needed to prove the decoder's identity boundary.
        $client = $this->createClientWithFakeScript(__FILE__);
        $reflection = new \ReflectionClass($client);
        $descriptor = new SessionBootstrapDescriptorDTO('parent-run', str_repeat('a', 32), 2, 50, 100, 1, 1, 1, str_repeat('0', 64));
        $reflection->getProperty('bootstrapDescriptor')->setValue($client, $descriptor);
        $reflection->getProperty('suffixCursor')->setValue($client, 50);
        $reflection->getProperty('bootstrapAcknowledged')->setValue($client, true);
        $decode = $reflection->getMethod('decodeSuffix');
        $event = new RuntimeEvent(RuntimeEventTypeEnum::TurnStarted->value, 'parent-run', 53, ['turn_no' => 3]);
        $encoded = JsonlCodec::encodeEvent($event);
        $payload = ['bootstrap_id' => $descriptor->bootstrapId, 'view_epoch' => 2, 'canonical_seq' => 53,
            'index' => 0, 'data' => base64_encode(substr($encoded, 0, 40)), 'last' => false];
        $this->assertNull($decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'parent-run', 0, $payload)));
        foreach (['bootstrap_id' => str_repeat('b', 32), 'view_epoch' => 1] as $key => $stale) {
            $wrong = $payload;
            $wrong[$key] = $stale;
            $this->assertNull($decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'parent-run', 0, $wrong)));
        }
        $this->assertNull($decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'other-run', 0, $payload)));
        $payload['index'] = 1;
        $payload['data'] = base64_encode(substr($encoded, 40));
        $payload['last'] = true;
        $decoded = $decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'parent-run', 0, $payload));
        $this->assertEquals($event, $decoded);
        $this->assertSame(53, $reflection->getProperty('suffixCursor')->getValue($client));

        $payload['index'] = 0;
        $payload['canonical_seq'] = 54;
        $payload['last'] = false;
        $payload['data'] = base64_encode(substr($encoded, 0, 40));
        $this->assertNull($decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'parent-run', 0, $payload)));
        $reflection->getMethod('resetSessionBoundaryState')->invoke($client);
        $this->assertSame('', $reflection->getProperty('suffixBuffer')->getValue($client));
        $this->assertSame(0, $reflection->getProperty('suffixIndex')->getValue($client));
        $this->assertNull($decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'parent-run', 0, $payload)));

        $reflection->getProperty('bootstrapDescriptor')->setValue($client, $descriptor);
        $reflection->getProperty('suffixCursor')->setValue($client, 50);
        $reflection->getProperty('bootstrapAcknowledged')->setValue($client, true);
        $payload['index'] = 2;
        $this->expectException(RuntimeTransportException::class);
        $decode->invoke($client, new RuntimeEvent('bootstrap.suffix', 'parent-run', 0, $payload));
    }

    /** @return iterable<string, array{string, string}> */
    public static function fatalControllerPolls(): iterable
    {
        foreach (['alive', 'exited', 'partial-exited'] as $lifecycle) {
            foreach (['parent-run', 'child-run', ''] as $runId) {
                yield $lifecycle.'-'.('' === $runId ? 'session-wide' : $runId) => [$lifecycle, $runId];
            }
        }
    }

    #[DataProvider('fatalControllerPolls')]
    public function testFatalControllerOutcomeFencesRecoveryAcrossEveryPoll(string $lifecycle, string $runId): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $dispatcher = new EventDispatcher();
        $recorder = new SessionEventRecorder();
        $dispatcher->addSubscriber($recorder);
        $publisher = new ExtensionSessionEventPublisher($dispatcher, new TestLogger());
        $client = $this->createClientWithFakeScript($fixture->script, extensionEvents: $publisher);
        try {
            $client->attach('parent-run');
            $fixture->connect();
            $fatal = $this->fatalControllerLine();
            if ('partial-exited' === $lifecycle) {
                $fixture->emit(substr($fatal, 0, 45));
                $this->assertSame([], iterator_to_array($client->events($runId)));
                $fatal = substr($fatal, 45);
            }
            // Terminal and foreign-run frames share the read. They must neither
            // hide a session-wide failure nor let compaction discard it.
            $fixture->emit($fatal.$this->jsonlEvent('run.completed', 'child-run', 3)."\n", 'alive' !== $lifecycle);
            if ('alive' !== $lifecycle) {
                $fixture->awaitExit($client);
            }
            foreach ([$runId, 'child-run', 'parent-run', ''] as $pollRunId) {
                $this->assertFatalControllerEvents($client, $pollRunId);
            }
            $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
            $this->assertEquals([new SessionSelectedEvent('parent-run', true), new SessionClosingEvent('parent-run', 'failure', 'Broker died; uncertain deliveries must not be replayed.')], $recorder->events);

            try {
                $client->shellExecute('pwd', 'parent-run', $this->tmpDir);
                $this->fail('Shell must not reselect a fatally failed session.');
            } catch (RuntimeTransportException $exception) {
                $this->assertSame('Broker died; uncertain deliveries must not be replayed.', $exception->getMessage());
            }
            $publisher->close();
            $this->assertCount(2, $recorder->events);

            $this->expectException(RuntimeTransportException::class);
            $this->expectExceptionMessage('Broker died; uncertain deliveries must not be replayed.');
            $client->cancel('child-run');
        } finally {
            try {
                $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
                $this->assertEquals([new SessionSelectedEvent('parent-run', true), new SessionClosingEvent('parent-run', 'failure', 'Broker died; uncertain deliveries must not be replayed.')], $recorder->events);
            } finally {
                $fixture->close();
                $client->shutdown();
            }
        }
    }

    public function testFatalStartBatchRetainsDiagnosticAfterStartupCleanup(): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $client = $this->createClientWithFakeScript($fixture->script);
        file_put_contents($this->tmpDir.'/start-tail.jsonl', $this->fatalControllerLine());
        try {
            $this->expectException(RuntimeTransportException::class);
            $this->expectExceptionMessage('Broker died; uncertain deliveries must not be replayed.');
            $client->start(new StartRunRequest(prompt: 'start', runId: 'parent-run'));
        } finally {
            try {
                $this->assertFatalControllerEvents($client, 'child-run');
                $this->assertSame(['spawn', 'start_run'], $fixture->commandTypes());
            } finally {
                $fixture->close();
                $client->shutdown();
            }
        }
    }

    public function testAbandoningEventsGeneratorCannotHideLaterFatalFrameFromSameRead(): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $client = $this->createClientWithFakeScript($fixture->script);
        try {
            $client->attach('parent-run');
            $fixture->connect();
            $fixture->emit($this->jsonlEvent('turn.started', 'parent-run', 1)."\n".$this->fatalControllerLine());
            foreach ($client->events('parent-run') as $event) {
                $this->assertTrue($event->isFatalProtocolError());
                break;
            }
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);
            $this->assertFatalControllerEvents($client, 'child-run');
            $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
        } finally {
            $fixture->close();
            $client->shutdown();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function fatalExitInspections(): iterable
    {
        yield 'broken-write retry' => ['writeCommandWithRetry'];
        yield 'exit after a readiness read' => ['assertProcessStillRunning'];
    }

    #[DataProvider('fatalExitInspections')]
    public function testExitAndCommandRetryDrainFatalUnreadPipeBeforeRecovery(string $inspection): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $client = $this->createClientWithFakeScript($fixture->script);
        try {
            $client->attach('parent-run');
            $fixture->connect();
            $fixture->emit($this->fatalControllerLine(), exit: true);
            $fixture->awaitExit($client);

            // Enter the real retry or final liveness check before events() or
            // a public command's ensureProcessRunning() has inspected stdout.
            $this->expectException(RuntimeTransportException::class);
            $this->expectExceptionMessage('Broker died; uncertain deliveries must not be replayed.');
            $argument = 'writeCommandWithRetry' === $inspection
                ? new RuntimeCommand('retry-command', 'cancel', 'parent-run')
                : 'waiting for runtime.ready';
            new \ReflectionMethod($client, $inspection)->invoke($client, $argument);
        } finally {
            try {
                $this->assertFatalControllerEvents($client, 'parent-run');
                $this->assertFatalControllerEvents($client, 'child-run');
                $this->assertSame(['spawn', 'resume'], $fixture->commandTypes());
            } finally {
                $fixture->close();
                $client->shutdown();
            }
        }
    }

    public function testOrdinaryControllerExitStillRecoversWithOneResumeAndReplacementIdentity(): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $client = $this->createClientWithFakeScript($fixture->script);
        try {
            $client->attach('parent-run');
            $fixture->connect();
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);

            $events = iterator_to_array($client->events('parent-run'));
            $fixture->connect();
            $this->assertSame([RuntimeEventTypeEnum::SessionRestoring->value], array_column($events, 'type'));
            $this->assertSame(['spawn', 'resume', 'spawn', 'resume'], $fixture->commandTypes());
            $this->assertSame([], iterator_to_array($client->events('parent-run')));
        } finally {
            $fixture->close();
            $client->shutdown();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function explicitFatalBoundaries(): iterable
    {
        yield 'attach' => ['attach'];
        yield 'start' => ['start'];
        yield 'shutdown then attach' => ['shutdown'];
    }

    #[DataProvider('explicitFatalBoundaries')]
    public function testExplicitLifecycleBoundaryClearsFatalOutcome(string $boundary): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $client = $this->createClientWithFakeScript($fixture->script);
        try {
            $client->attach('parent-run');
            $fixture->connect();
            $fixture->emit($this->fatalControllerLine());
            $this->assertFatalControllerEvents($client, 'child-run');

            if ('start' === $boundary) {
                $client->start(new StartRunRequest(prompt: 'new run', runId: 'next-run'));
            } else {
                if ('shutdown' === $boundary) {
                    $client->shutdown();
                }
                $client->attach('parent-run');
            }
            $fixture->connect();
            $this->assertSame(['spawn', 'resume', 'spawn', 'start' === $boundary ? 'start_run' : 'resume'], $fixture->commandTypes());
            $this->assertSame([], iterator_to_array($client->events('parent-run')));
        } finally {
            $fixture->close();
            $client->shutdown();
        }
    }

    public function testNonfatalProtocolErrorDoesNotFenceCommandsOrRecovery(): void
    {
        $fixture = new ControlledJsonlControllerFixture($this->tmpDir);
        $client = $this->createClientWithFakeScript($fixture->script);
        try {
            $client->attach('parent-run');
            $fixture->connect();
            $fixture->emit($this->jsonlEvent('protocol.error', 'parent-run', 0)."\n");
            $events = iterator_to_array($client->events('parent-run'));
            $this->assertCount(1, $events);
            $this->assertFalse($events[0]->isFatalProtocolError());
            $client->cancel('parent-run');
            $fixture->emit('', exit: true);
            $fixture->awaitExit($client);
            $events = iterator_to_array($client->events('parent-run'));
            $fixture->connect();
            $this->assertSame([RuntimeEventTypeEnum::SessionRestoring->value], array_column($events, 'type'));
        } finally {
            $fixture->close();
            $client->shutdown();
        }
    }

    public function testRecentDiagnosticsAreBoundedWithoutTruncatingValidProtocolPayloads(): void
    {
        $client = $this->createIdleClient();
        try {
            $this->injectStderrChunk($client, 'discarded-stderr'.str_repeat('界', 6000).'stderr-END');
            $diagnostics = new \ReflectionProperty($client, 'stderrBuffer');
            $this->assertLessThanOrEqual(16_384, \strlen($diagnostics->getValue($client)));
            $this->assertTrue(mb_check_encoding($diagnostics->getValue($client), 'UTF-8'));
            $this->assertStringEndsWith('stderr-END', $diagnostics->getValue($client));

            $lines = [];
            for ($i = 0; $i < 35; ++$i) {
                $lines[] = 'malformed-'.$i.str_repeat('界', 180).'TAIL-'.$i;
            }
            $text = str_repeat('界', 10_000);
            $lines[] = json_encode(new RuntimeEvent('assistant.text_delta', 'parent-run', 0, ['block_id' => 'large', 'text' => $text])->toArray(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            $this->injectStdoutJsonlLines($client, $lines);
            $events = iterator_to_array($client->events('parent-run'));
            $this->assertCount(1, $events);
            $this->assertSame($text, $events[0]->payload['text']);
            $tail = $diagnostics->getValue($client);
            $this->assertLessThanOrEqual(16_384, \strlen($tail));
            $this->assertTrue(mb_check_encoding($tail, 'UTF-8'));
            $this->assertStringNotContainsString('discarded-stderr', $tail);
            $this->assertStringEndsWith('TAIL-34', $tail);
            $this->assertStringContainsString($tail, new \ReflectionMethod($client, 'diagnosticOutput')->invoke($client));
        } finally {
            $client->shutdown();
        }
        $this->assertSame('', new \ReflectionProperty($client, 'stderrBuffer')->getValue($client));
    }

    public function testDiagnosticRolloverDoesNotEvictFatalOutcomeOrCommandRefusal(): void
    {
        $client = $this->createIdleClient();
        try {
            $this->injectStderrChunk($client, str_repeat('old stderr ', 3000));
            $this->injectStdoutJsonlLines($client, [str_repeat('malformed ', 4000), trim($this->fatalControllerLine())]);
            $this->assertFatalControllerEvents($client, 'parent-run');
            $tail = new \ReflectionProperty($client, 'stderrBuffer')->getValue($client);
            $this->assertLessThanOrEqual(16_384, \strlen($tail));
            $this->assertStringNotContainsString('old stderr', $tail);
            $this->assertFatalControllerEvents($client, 'child-run');
            $this->expectException(RuntimeTransportException::class);
            $this->expectExceptionMessage('Broker died; uncertain deliveries must not be replayed.');
            $client->cancel('parent-run');
        } finally {
            $client->shutdown();
        }
    }

    private function fatalControllerLine(): string
    {
        return json_encode(['type' => 'protocol.error', 'runId' => '', 'seq' => 0,
            'payload' => ['fatal' => true, 'error' => 'Broker died; uncertain deliveries must not be replayed.']], \JSON_THROW_ON_ERROR)."\n";
    }

    private function assertFatalControllerEvents(JsonlProcessAgentSessionClient $client, string $runId): void
    {
        $events = iterator_to_array($client->events($runId, afterSeq: 999));
        $this->assertCount(1, $events);
        $this->assertSame('', $events[0]->runId);
        $this->assertSame(0, $events[0]->seq);
        $this->assertTrue($events[0]->isFatalProtocolError());
        $this->assertSame('Broker died; uncertain deliveries must not be replayed.', $events[0]->payload['error']);
    }

    private function createStartBatchFakeControllerClient(?string $generatedRunId = null, ?ExtensionSessionEventPublisher $extensionEvents = null): JsonlProcessAgentSessionClient
    {
        $fakeScript = $this->tmpDir.'/start-batch-controller.php';
        $generatedLiteral = null === $generatedRunId ? 'null' : var_export($generatedRunId, true);
        file_put_contents($fakeScript, <<<PHP
<?php
fwrite(STDOUT, json_encode(['type' => 'runtime.ready', 'runId' => '', 'seq' => 0, 'payload' => []]) . "\n");
fflush(STDOUT);
\$line = fgets(STDIN);
if (false === \$line) {
    exit(0);
}
\$cmd = json_decode(trim(\$line), true);
\$requestedRunId = is_array(\$cmd) ? (string) (\$cmd['runId'] ?? '') : '';
\$generatedRunId = {$generatedLiteral};
if ('' !== \$requestedRunId) {
    \$runId = \$requestedRunId;
} elseif (null !== \$generatedRunId) {
    \$runId = \$generatedRunId;
} else {
    \$runId = 'batch-run';
}
\$events = [
    ['type' => 'run.started', 'runId' => \$runId, 'seq' => 1, 'payload' => []],
    ['type' => 'turn.started', 'runId' => \$runId, 'seq' => 2, 'payload' => []],
    ['type' => 'run.completed', 'runId' => \$runId, 'seq' => 3, 'payload' => []],
];
fwrite(STDOUT, implode("\n", array_map(static fn (array \$e): string => json_encode(\$e), \$events)) . "\n");
fflush(STDOUT);
while (fgets(STDIN) !== false) {
}
exit(0);
PHP);
        chmod($fakeScript, 0o755);

        return $this->createClientWithFakeScript($fakeScript, extensionEvents: $extensionEvents);
    }

    private function createRuntimeReadyBatchFakeControllerClient(string $runId): JsonlProcessAgentSessionClient
    {
        $fakeScript = $this->tmpDir.'/runtime-ready-batch-controller.php';
        $runIdLiteral = json_encode($runId, \JSON_THROW_ON_ERROR);
        file_put_contents($fakeScript, <<<PHP
<?php
\$runId = {$runIdLiteral};
\$boot = [
    ['type' => 'runtime.ready', 'runId' => '', 'seq' => 0, 'payload' => []],
    ['type' => 'command.ack', 'runId' => \$runId, 'seq' => 1, 'payload' => ['command_id' => 'boot']],
];
fwrite(STDOUT, implode("\n", array_map(static fn (array \$e): string => json_encode(\$e), \$boot)) . "\n");
fflush(STDOUT);
\$line = fgets(STDIN);
if (false === \$line) {
    exit(0);
}
\$cmd = json_decode(trim(\$line), true);
\$runId = is_array(\$cmd) ? (string) (\$cmd['runId'] ?? \$runId) : \$runId;
\$events = [
    ['type' => 'run.started', 'runId' => \$runId, 'seq' => 2, 'payload' => []],
    ['type' => 'turn.started', 'runId' => \$runId, 'seq' => 3, 'payload' => []],
    ['type' => 'run.completed', 'runId' => \$runId, 'seq' => 4, 'payload' => []],
];
fwrite(STDOUT, implode("\n", array_map(static fn (array \$e): string => json_encode(\$e), \$events)) . "\n");
fflush(STDOUT);
while (fgets(STDIN) !== false) {
}
exit(0);
PHP);
        chmod($fakeScript, 0o755);

        return $this->createClientWithFakeScript($fakeScript);
    }

    private function createClientWithFakeScript(string $fakeScript, ?TestLogger $logger = null, ?ExtensionSessionEventPublisher $extensionEvents = null): JsonlProcessAgentSessionClient
    {
        $locator = new class($fakeScript) implements AppExecutableLocator {
            public function __construct(private string $script)
            {
            }

            public function command(): array
            {
                // Strip the production marker before exec, so fixture teardown
                // never signals a HATFIELD_SESSION_ID-tagged process.
                return ['/usr/bin/env', '-u', 'HATFIELD_SESSION_ID', \PHP_BINARY, $this->script];
            }

            public function path(): string
            {
                return $this->script;
            }
        };

        return new JsonlProcessAgentSessionClient(
            backgroundProcesses: UnusedBackgroundProcessManagerFactory::create(
                $this->createStub(EntityManagerInterface::class),
                $this->createStub(ManagerRegistry::class),
            ),
            runtimeConfig: new RuntimeProcessConfig($locator, $this->tmpDir),
            promptTemplatesConfig: new PromptTemplatesRuntimeConfig(),
            toolFilterConfig: new ToolFilterRuntimeConfig(),
            logger: $logger ?? new TestLogger(),
            sessionStore: ExplicitSessionStoreFactory::create($this->createStub(EntityManagerInterface::class), $this->tmpDir),
            childBackground: self::getContainer()->get(ChildInvocationBackgroundService::class),
            backgroundWork: self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            extensionEvents: $extensionEvents ?? self::getContainer()->get(ExtensionSessionEventPublisher::class),
        );
    }

    private function injectStderrChunk(JsonlProcessAgentSessionClient $client, string $chunk): void
    {
        $property = new \ReflectionProperty($client, 'pipes');
        $original = $property->getValue($client);
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $chunk);
        rewind($stream);
        $property->setValue($client, array_replace($original, [2 => $stream]));
        try {
            new \ReflectionMethod($client, 'drainStderr')->invoke($client);
        } finally {
            $property->setValue($client, $original);
            fclose($stream);
        }
    }

    private function createIdleClient(?TestLogger $logger = null, ?ExtensionSessionEventPublisher $extensionEvents = null): JsonlProcessAgentSessionClient
    {
        $fakeScript = $this->tmpDir.'/idle.php';
        file_put_contents($fakeScript, '<?php fwrite(STDOUT, json_encode(["type"=>"runtime.ready","runId"=>"","seq"=>0,"payload"=>[]])."\n"); fflush(STDOUT); while(fgets(STDIN)!==false){} exit(0);');
        chmod($fakeScript, 0o755);
        $client = $this->createClientWithFakeScript($fakeScript, $logger, $extensionEvents);
        $client->attach('parent-run');

        return $client;
    }

    /**
     * @param list<string> $lines complete JSONL lines (with trailing newline in buffer)
     */
    private function injectStdoutJsonlLines(JsonlProcessAgentSessionClient $client, array $lines): void
    {
        $payload = implode("\n", $lines)."\n";
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $payload);
        rewind($stream);

        $ref = new \ReflectionClass($client);
        $pipesProp = $ref->getProperty('pipes');
        $pipes = $pipesProp->getValue($client);
        $pipes[1] = $stream;
        $pipesProp->setValue($client, $pipes);
        $ref->getProperty('stdoutBuffer')->setValue($client, '');
    }

    private function jsonlEvent(string $type, string $runId, int $seq): string
    {
        return json_encode([
            'type' => $type,
            'runId' => $runId,
            'seq' => $seq,
            'payload' => [],
        ], \JSON_THROW_ON_ERROR);
    }
}
