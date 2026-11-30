<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Application\Handler\ExecuteToolCallWorker;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Pipeline\StartRunHandler;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolLaunchInputStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Coordination\FinalizeToolBatchDTO;
use Ineersa\AgentCore\Domain\Coordination\RegisterToolBatchDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Message\StartRunPayload;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolBatchStateDTO;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\AgentCore\Domain\Tool\ToolCallHumanInputAnswerDTO;
use Ineersa\AgentCore\Domain\Tool\ToolLaunchInputReferenceDTO;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactKindEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Lifecycle\ChildRunArtifactLifecycleService;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Session\ToolBatchRunStoragePathsInterface;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\Serializer as MessengerSerializer;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;

final class SessionToolLaunchInputStoreTest extends IsolatedKernelTestCase
{
    public function testConfiguredSerializerUsesCanonicalStructuredContent(): void
    {
        $container = self::getContainer();
        $serializer = $container->get(SerializerInterface::class);
        $normalizer = $container->get(NormalizerInterface::class);
        $maps = [null, [], ['value' => [1, false]]];
        $messages = [];
        foreach ($maps as $map) {
            $message = new AgentMessage('tool', [], structuredContent: $map);
            $messages[] = $message;
            $normalized = $normalizer->normalize($message);
            $this->assertIsArray($normalized);
            $hydrated = AgentMessage::fromPayload($normalized);
            $this->assertNotNull($hydrated);
            $this->assertSame($map, $hydrated->structuredContent);
            $json = $serializer->serialize($message, 'json');
            $payload = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('structured_content', $payload);
            $this->assertSame($map, $payload['structuredContent'] ?? null);
            $this->assertSame($map, $serializer->deserialize($json, AgentMessage::class, 'json')->structuredContent);
        }
        $this->assertNull($serializer->deserialize('{"role":"tool","content":[]}', AgentMessage::class, 'json')->structuredContent);

        $messages[] = new AgentMessage('tool', [], explicitNullStructuredContent: true);
        $messages[] = new AgentMessage('tool', [], structuredContent: [1.0, false]);

        $runId = $container->get(HatfieldSessionStore::class)->createSession('structured-input');
        $store = $container->get(ToolLaunchInputStoreInterface::class);
        $reference = $store->publish('fork', $runId, 1, 'step', 'structured-call', 'model', '', $messages);
        $restored = $store->read($reference)->forkMessages;
        $this->assertSame(array_map(static fn (AgentMessage $message): array => $message->toArray(), $messages), array_map(static fn (AgentMessage $message): array => $message->toArray(), $restored));

        $state = RunState::queued('seeded-structure');
        $handler = new StartRunHandler(new EventFactory(), $normalizer);
        $result = $handler->handle(new StartRun($state->runId, 0, 'start', 1, 'start-key', new StartRunPayload(
            messages: $messages,
            metadata: new RunMetadata(model: 'test/model'),
        )), $state);
        $this->assertCount(1, $result->events);
        $seeded = $result->events[0]->payload['payload']['messages'];
        $this->assertArrayNotHasKey('structuredContent', $seeded[0]);
        $this->assertSame([], $seeded[1]['structuredContent']);
        $this->assertSame($maps[2], $seeded[2]['structuredContent']);
        $replayed = $container->get(RunStateReducer::class)->replay($state, $result->events);
        $this->assertArrayHasKey('structuredContent', $seeded[3]);
        $this->assertNull($seeded[3]['structuredContent']);
        $this->assertSame([...$maps, null, [1.0, false]], array_column($replayed->messages, 'structuredContent'));
        $this->assertArrayNotHasKey('structuredContent', $replayed->messages[0]->toArray());
        $this->assertArrayHasKey('structuredContent', $replayed->messages[3]->toArray());
    }

    public function testLargeHistoryDoesNotGrowTransportOrBatchAndSiblingMutationDoesNotReadInput(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('input-size');
        $store = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $serializer = new MessengerSerializer(self::getContainer()->get(SerializerInterface::class), 'json');
        $batchStore = self::getContainer()->get(ToolBatchStoreInterface::class);
        $paths = self::getContainer()->get(ToolBatchRunStoragePathsInterface::class);
        $sizes = [];
        foreach ([1, 600] as $count) {
            $callId = 'fork-'.$count;
            $messages = (static function () use ($count): \Generator {
                for ($i = 0; $i < $count; ++$i) {
                    yield new AgentMessage('user', [['type' => 'text', 'text' => 'PRIVATE_LAUNCH_BODY'.str_repeat('x', 2048)]]);
                }
            })();
            $reference = $store->publish('fork', $runId, 1, 'step-'.$count, $callId, 'model', '', $messages);
            $call = $this->call($reference);
            $body = $serializer->encode(new Envelope($call))['body'];
            $this->assertStringNotContainsString('PRIVATE_LAUNCH_BODY', $body);
            $readCall = new ExecuteToolCall($runId, 1, 'step-'.$count, 1, 'read-key', 'read', 'read', ['path' => 'x'], 1);
            $batch = new ToolBatchStateDTO(expectedOrder: [$callId => 0, 'read' => 1], calls: [$callId => $call, 'read' => $readCall], pendingQueue: [$callId], inFlight: [], results: [], finalized: false);
            $register = new RegisterToolBatchDTO($runId, 1, 'step-'.$count, [$call, $readCall], $batch->expectedOrder, $batch->pendingQueue, $batch->inFlight);
            $verified = new VerifiedTransitionDTO(Uuid::v7()->toRfc4122(), ['run_id' => $runId, 'actions' => [$register]]);
            $batchStore->prepareChanges([$register], $verified)();
            $schedule = self::getContainer()->get(Connection::class)->fetchAssociative(
                'SELECT expected_order_json, pending_queue_json, in_flight_json, awaiting_human_input_json FROM tool_batch WHERE run_id = ? AND turn_no = ? AND step_id = ?',
                [$runId, 1, 'step-'.$count],
            );
            $this->assertIsArray($schedule);
            $callRows = self::getContainer()->get(Connection::class)->fetchAllAssociative(
                'SELECT body_reference_json, mode FROM tool_batch_call WHERE run_id = ? AND turn_no = ? AND step_id = ? ORDER BY order_index',
                [$runId, 1, 'step-'.$count],
            );
            $this->assertCount(2, $callRows);
            $batchMetadata = json_encode([$schedule, $callRows], \JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('PRIVATE_LAUNCH_BODY', $batchMetadata);
            $sizes[] = [\strlen($body), \strlen($batchMetadata), $reference->bytes];
            $payloadPath = $this->payloadPath($runId, $callId);
            $this->assertStringContainsString('PRIVATE_LAUNCH_BODY', file_get_contents($payloadPath));
            $original = hash_file('sha256', $payloadPath);
            // Schedule writes keep sealed launch input untouched.
            $batchStore->prepareChanges([new FinalizeToolBatchDTO($runId, 1, 'step-'.$count, pendingQueue: [$callId], inFlight: [], awaitingHumanInput: [], finalized: false)], new VerifiedTransitionDTO(Uuid::v7()->toRfc4122(), [
                'run_id' => $runId,
                'actions' => [new FinalizeToolBatchDTO($runId, 1, 'step-'.$count, pendingQueue: [$callId], inFlight: [], awaitingHumanInput: [], finalized: false)],
            ]))();
            $this->assertSame($original, hash_file('sha256', $payloadPath));
            file_put_contents($payloadPath, 'unreadable-as-input');
            $batchStore->prepareChanges([new FinalizeToolBatchDTO($runId, 1, 'step-'.$count, pendingQueue: [$callId], inFlight: [], awaitingHumanInput: [], finalized: false)], new VerifiedTransitionDTO(Uuid::v7()->toRfc4122(), [
                'run_id' => $runId,
                'actions' => [new FinalizeToolBatchDTO($runId, 1, 'step-'.$count, pendingQueue: [$callId], inFlight: [], awaitingHumanInput: [], finalized: false)],
            ]))();
            $this->assertSame('unreadable-as-input', file_get_contents($payloadPath));
            $this->assertNotSame($original, hash_file('sha256', $payloadPath));
            $this->assertNotNull($batchStore->load($runId, 1, 'step-'.$count));
        }
        $this->assertLessThan(32, abs($sizes[1][0] - $sizes[0][0]));
        $this->assertLessThan(32, abs($sizes[1][1] - $sizes[0][1]));
        $this->assertGreaterThan(1000000, $sizes[1][2]);
        $this->assertLessThan(2000, $sizes[1][0]);
        $this->assertLessThan(4000, $sizes[1][1]);
        fwrite(\STDERR, json_encode(['launch_input_sizes' => $sizes], \JSON_THROW_ON_ERROR)."\n");
    }

    public function testRichInputReachesWorkerThroughConfiguredReferenceAndSurvivesApprovalCopy(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('rich-input');
        $store = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $messages = [
            new AgentMessage('assistant', [
                ['type' => 'thinking', 'thinking' => 'reasoning', 'signature' => 'signature-value'],
                ['type' => 'encrypted_thinking', 'data' => 'encrypted-value'],
                ['type' => 'attachment', 'reference' => 'private-attachment-ref'],
            ], new \DateTimeImmutable('2026-10-02T10:00:00+00:00'), name: 'assistant-name', details: ['custom' => 42], metadata: ['tool_calls' => [['id' => 'read-1', 'name' => 'read', 'arguments' => ['path' => 'x']]], 'provider' => 'custom-provider']),
            new AgentMessage('tool', [['type' => 'text', 'text' => 'read-result']], toolCallId: 'read-1', toolName: 'read', details: ['exit_code' => 0], metadata: ['nondefault' => true], structuredContent: ['answer' => 42]),
        ];
        $reference = $store->publish('fork', $runId, 1, 'step', 'fork-call', 'model', 'AGENTS BODY', $messages);
        $serializer = new MessengerSerializer(self::getContainer()->get(SerializerInterface::class), 'json');
        $this->assertStringContainsString('"structuredContent":{"answer":42}', file_get_contents($this->payloadPath($runId, 'fork-call')));
        $call = $serializer->decode($serializer->encode(new Envelope($this->call($reference))))->getMessage();
        $call = $call->withHumanInputAnswer(new ToolCallHumanInputAnswerDTO('question', ['approved' => true], [], []));
        $this->assertSame($reference->sha256, $call->launchContext->sha256);
        $executor = $this->createMock(ToolExecutorInterface::class);
        $executor->expects($this->once())->method('execute')->willReturnCallback(function ($toolCall) use ($messages): ToolResult {
            $input = $toolCall->context['launch_context'];
            $this->assertInstanceOf(ToolLaunchContextDTO::class, $input);
            $this->assertEquals($messages, $input->forkMessages);
            $this->assertSame('AGENTS BODY', $input->agentsContext);
            $this->assertSame('signature-value', $input->forkMessages[0]->content[0]['signature']);
            $this->assertSame('encrypted-value', $input->forkMessages[0]->content[1]['data']);
            $this->assertSame('private-attachment-ref', $input->forkMessages[0]->content[2]['reference']);
            $this->assertSame('read-1', $input->forkMessages[1]->toolCallId);

            return new ToolResult('fork-call', 'fork', [['type' => 'text', 'text' => 'launch failed']], isError: true);
        });
        $bus = new TestMessageBus();
        $worker = new ExecuteToolCallWorker(new TestMessageBus(), new TestLogger(), $executor, $this->createStub(DeferredToolCompletionRepositoryInterface::class), new ToolExecutionResultStore(), $this->createStub(RunOperationalStatusReaderInterface::class), tracer: new RunTracer(new NullLogger()), eventDispatcher: new EventDispatcher(), launchInputStore: $store);
        $result = $worker($call);
        $this->assertInstanceOf(ToolCallResult::class, $result);
        $this->assertTrue($result->isError);
        $this->assertFileExists($this->payloadPath($runId, 'fork-call'));
    }

    public function testImmutableRetryAndIdempotentDeletion(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('immutable-input');
        $store = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $reference = $store->publish('fork', $runId, 1, 'step', 'call', 'model', '', [new AgentMessage('user', [['type' => 'text', 'text' => 'original']])]);
        $retry = $store->publish('fork', $runId, 1, 'step', 'call', 'model', '', [new AgentMessage('user', [['type' => 'text', 'text' => 'original']])]);
        $this->assertEquals($reference, $retry);
        try {
            $store->publish('fork', $runId, 2, 'other-step', 'call', 'model', '', []);
            $this->fail('Conflicting retry must not overwrite input.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Conflicting immutable tool launch input.', $exception->getMessage());
        }
        $this->assertSame('original', $store->read($reference)->forkMessages[0]->content[0]['text']);
        $store->delete($runId, 'call');
        $store->delete($runId, 'call');
        $this->assertFileDoesNotExist($this->payloadPath($runId, 'call'));
        $this->expectException(\RuntimeException::class);
        $store->read($reference);
    }

    public function testForgedIdentityAndCorruptionFailClosed(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('input-tamper');
        $store = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $reference = $store->publish('fork', $runId, 1, 'step', 'call', 'model', '', []);
        $forged = new ToolLaunchInputReferenceDTO('fork', $runId, 2, 'step', 'call', 'model', $reference->sha256, $reference->bytes);
        try {
            $store->read($forged);
            $this->fail('Forged producing identity must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Tool launch input ownership mismatch.', $exception->getMessage());
        }
        file_put_contents($this->payloadPath($runId, 'call'), 'corrupt');
        $this->expectException(\RuntimeException::class);
        $store->read($reference);
    }

    public function testPublicationHasBoundedWorkingMemoryAndDoesNotRetainOwnerMessages(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('launch-input-memory');
        try {
            $process = new Process([\PHP_BINARY, '-d', 'memory_limit=128M', __DIR__.'/Fixtures/tool-launch-input-memory.php', $directory]);
            $process->setTimeout(8);
            $process->mustRun();
            $metrics = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
            fwrite(\STDERR, json_encode(['launch_input_memory' => $metrics], \JSON_THROW_ON_ERROR)."\n");
            $this->assertGreaterThan(32000000, $metrics['input_bytes']);
            $this->assertLessThan(8 * 1024 * 1024, $metrics['peak_bytes'] - $metrics['owner_allocated_bytes']);
            $this->assertTrue($metrics['source_released']);
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testReferencePathTraversalIsRejected(): void
    {
        $store = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $this->expectException(\InvalidArgumentException::class);
        $store->read(new ToolLaunchInputReferenceDTO('fork', '../other-session', 1, 'step', 'call', 'model', str_repeat('a', 64), 1));
    }

    public function testChildInputUsesArtifactRuntimeDirectoryNotChildTopLevelSession(): void
    {
        $hatfield = self::getContainer()->get(HatfieldSessionStore::class);
        $parent = $hatfield->createSession('child-input-location');
        $child = 'launch-input-child';
        $artifact = 'agent_launch_input_child';
        $lifecycle = self::getContainer()->get(ChildRunArtifactLifecycleService::class);
        $lifecycle->ensureReservedPending(new ChildRunIdentityDTO($parent, $child, $artifact, 'worker', 'task', AgentArtifactKindEnum::Subagent));
        $store = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $reference = $store->publish('subagent', $child, 1, 'step', 'call', 'model', 'agents-text', []);
        $resolver = self::getContainer()->get(SessionAgentArtifactPathResolver::class);
        $this->assertFileExists($resolver->resolveArtifactDir($parent, $artifact).'/runtime/tool-launch-inputs/'.hash('sha256', 'call').'.jsonl');
        $this->assertDirectoryDoesNotExist($hatfield->resolveSessionsBasePath().'/'.$child);
        $this->assertSame('agents-text', $store->read($reference)->agentsContext);
        $this->assertSame([], $store->read($reference)->forkMessages);
    }

    public function testWrongEnvelopeIdentityFailsBeforeInputReadOrExternalWork(): void
    {
        $executor = $this->createMock(ToolExecutorInterface::class);
        $executor->expects($this->never())->method('execute');
        $inputStore = $this->createMock(ToolLaunchInputStoreInterface::class);
        $inputStore->expects($this->never())->method('read');
        $reference = new ToolLaunchInputReferenceDTO('fork', 'owner', 2, 'step', 'call', 'model', str_repeat('a', 64), 1);
        $call = new ExecuteToolCall('owner', 1, 'step', 1, 'key', 'call', 'fork', [], 0, parentModel: 'model', launchContext: $reference);
        $worker = new ExecuteToolCallWorker(new TestMessageBus(), new TestLogger(), $executor, $this->createStub(DeferredToolCompletionRepositoryInterface::class), new ToolExecutionResultStore(), $this->createStub(RunOperationalStatusReaderInterface::class), tracer: new RunTracer(new NullLogger()), eventDispatcher: new EventDispatcher(), launchInputStore: $inputStore);
        $this->assertOwnerVisibleInputFailure($worker($call), 'Tool launch input reference does not match execution envelope.');
    }

    public function testMissingInputFailsBeforeExternalWork(): void
    {
        $executor = $this->createMock(ToolExecutorInterface::class);
        $executor->expects($this->never())->method('execute');
        $inputStore = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $reference = new ToolLaunchInputReferenceDTO('fork', 'missing-owner', 1, 'step', 'call', 'model', str_repeat('a', 64), 1);
        $worker = new ExecuteToolCallWorker(new TestMessageBus(), new TestLogger(), $executor, $this->createStub(DeferredToolCompletionRepositoryInterface::class), new ToolExecutionResultStore(), $this->createStub(RunOperationalStatusReaderInterface::class), tracer: new RunTracer(new NullLogger()), eventDispatcher: new EventDispatcher(), launchInputStore: $inputStore);
        $this->assertOwnerVisibleInputFailure($worker($this->call($reference)), 'Missing or corrupt tool launch input.');
    }

    public function testCorruptInputProducesErrorResultWithoutExternalExecution(): void
    {
        $runId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('corrupt-input-disposition');
        $inputStore = self::getContainer()->get(ToolLaunchInputStoreInterface::class);
        $reference = $inputStore->publish('fork', $runId, 1, 'step', 'call', 'model', '', []);
        file_put_contents($this->payloadPath($runId, 'call'), 'corrupt');
        $executor = $this->createMock(ToolExecutorInterface::class);
        $executor->expects($this->never())->method('execute');
        $worker = new ExecuteToolCallWorker(new TestMessageBus(), new TestLogger(), $executor, $this->createStub(DeferredToolCompletionRepositoryInterface::class), new ToolExecutionResultStore(), $this->createStub(RunOperationalStatusReaderInterface::class), tracer: new RunTracer(new NullLogger()), eventDispatcher: new EventDispatcher(), launchInputStore: $inputStore);
        $this->assertOwnerVisibleInputFailure($worker($this->call($reference)), 'Missing or corrupt tool launch input.');
    }

    public function testUnreadableInputProducesErrorResultWithoutExternalExecution(): void
    {
        $inputStore = $this->createMock(ToolLaunchInputStoreInterface::class);
        $inputStore->expects($this->once())->method('read')->willThrowException(new \RuntimeException('Cannot open tool launch input.'));
        $executor = $this->createMock(ToolExecutorInterface::class);
        $executor->expects($this->never())->method('execute');
        $reference = new ToolLaunchInputReferenceDTO('fork', 'owner', 1, 'step', 'call', 'model', str_repeat('a', 64), 1);
        $worker = new ExecuteToolCallWorker(new TestMessageBus(), new TestLogger(), $executor, $this->createStub(DeferredToolCompletionRepositoryInterface::class), new ToolExecutionResultStore(), $this->createStub(RunOperationalStatusReaderInterface::class), tracer: new RunTracer(new NullLogger()), eventDispatcher: new EventDispatcher(), launchInputStore: $inputStore);
        $this->assertOwnerVisibleInputFailure($worker($this->call($reference)), 'Cannot open tool launch input.');
    }

    private function assertOwnerVisibleInputFailure(?ToolCallResult $result, string $message): void
    {
        $this->assertInstanceOf(ToolCallResult::class, $result);
        $this->assertTrue($result->isError);
        $this->assertSame('call', $result->toolCallId);
        $this->assertSame($message, $result->error['message']);
    }

    private function call(ToolLaunchInputReferenceDTO $reference): ExecuteToolCall
    {
        return new ExecuteToolCall($reference->producingRunId, $reference->producingTurnNo, $reference->producingStepId, 1, 'key', $reference->toolCallId, $reference->kind, [], 0, parentModel: $reference->producingModel, launchContext: $reference);
    }

    private function payloadPath(string $runId, string $callId): string
    {
        $paths = self::getContainer()->get(ToolBatchRunStoragePathsInterface::class);

        return \dirname($paths->resolveToolBatchesDirectory($runId)).'/tool-launch-inputs/'.hash('sha256', $callId).'.jsonl';
    }
}
