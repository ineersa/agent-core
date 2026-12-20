<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\History;

use Ineersa\AgentCore\Application\Handler\ExecuteCompactionStepWorker;
use Ineersa\AgentCore\Application\Handler\ExecuteLlmStepWorker;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Replay\LlmInputDigestCodec;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\SymfonyAiTestMessages;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionCatalog;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\CompactionConfig;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Messenger\ZstdEnvelopeSerializer;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\JsonlPhysicalReadObservation;
use Ineersa\CodingAgent\Session\JsonlRunEventLog;
use Ineersa\CodingAgent\Session\PendingTransitionWorkDTO;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ImageProcessing\RunVisionCheckService;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * #1160 proof: the live LLM input is exactly reproducible from the committed
 * canonical prefix ending at its turn_advanced record.
 *
 * The configured pipeline delivers references; the owner records the digest
 * of its live input and the provider receives the resolver's rebuild. An
 * independent oracle, startup recovery's history selection at the same cut
 * taken when the reference was resolved, must equal it. The warm replay here
 * is a test-only probe of cursor reuse across successive cuts.
 */
final class LlmInputReplayEquivalenceTest extends PerMethodIsolatedKernelTestCase
{
    /** @var list<PlatformInvocationResult> */
    private array $script = [];

    /** @var list<ExecuteLlmStep> */
    private array $live = [];

    /** @var list<ExecuteLlmStep|ExecuteLlmStepReference> messages as delivered on the llm transport */
    private array $delivered = [];

    /** @var list<AgentMessage>|null */
    private ?array $provided = null;

    /** @var list<list<AgentMessage>|null> */
    private array $coldAtDelivery = [];

    public function testLiveInputsMatchColdReplayAtTheirStartRecords(): void
    {
        $container = self::getContainer();
        $container->get(ToolFilterRuntimeConfig::class)->surface = ToolSurfaceModeEnum::Direct;
        $container->get(AppConfig::class)->compaction = new CompactionConfig(keepRecentTokens: 10, model: 'llama_cpp_test/test');
        $container->set(AgentDefinitionCatalog::class, new AgentDefinitionCatalog([new AgentDefinitionDTO('scout', 'Scout', ['read'], instructions: 'Inspect files.')]));
        $vision = $this->createStub(RunVisionCheckService::class);
        $vision->method('isModelVisionCapable')->willReturn(true);
        $container->set(RunVisionCheckService::class, $vision);
        $this->installScriptedPlatform();
        file_put_contents($this->isolatedCwd().'/first.txt', "alpha\nbeta\n");
        $this->registerProbeTool();

        $run = $container->get(HatfieldSessionStore::class)->createSession('replay equivalence');
        $client = $container->get(InProcessAgentSessionClient::class);
        $this->script = [
            // 1: signed thinking interleaved with signed text, then a read.
            new PlatformInvocationResult(new AssistantMessage(new Thinking('plan A', 'sig-think-1'), new Text('Reading.', 'sig-text-1'), new Thinking('plan B', 'sig-think-2'), new ToolCall('read-1', 'read', ['path' => './first.txt'])), usage: ['input_tokens' => 11], model: 'test/model-a'),
            // 2: nested, unsorted arguments with integral floats, negative zero and an empty list.
            new PlatformInvocationResult(new AssistantMessage(new ToolCall('probe-1', 'probe', ['id' => 'probe-1', 'b' => 1.0, 'a' => ['z' => [], 'u' => "\u{e9}\u{2028}", 'n' => -0.0, 'i' => 2, 'f' => 2.5]])), model: 'test/model-a'),
            // 3: question for the human.
            new PlatformInvocationResult(new AssistantMessage(new ToolCall('ask-1', 'ask_human', ['question' => 'Proceed?'])), model: 'test/model-b'),
            // 4: after the answer.
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Answer received.'), model: 'test/model-b'),
            // 5: after the follow-up.
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Follow-up answered.')),
        ];
        $client->start(new StartRunRequest('First task', $run));
        $this->pump();
        $question = $this->pendingQuestionId($run);
        $client->send($run, new UserCommand(UserCommandTypeEnum::AnswerHuman, null, ['question_id' => $question, 'answer' => ['choice' => 'yes', 'weight' => 1.0]]));
        $this->pump();
        $client->send($run, new UserCommand(UserCommandTypeEnum::FollowUp, 'Second task'));
        $this->pump();
        $branchTurn = $this->live[4]->turnNo();

        // Phase 2: steer while a tool runs, notifications, attach refresh,
        // selection of an older turn with a new branch, then compaction.
        $this->script = [
            new PlatformInvocationResult(new AssistantMessage(new Text('Two probes.'), new ToolCall('probe-2', 'probe', ['id' => 'probe-2', 'list' => [1, 1.5, true, null]]), new ToolCall('read-2', 'read', ['path' => './first.txt'])), model: 'test/model-a'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Steered.'), model: 'test/model-a'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Branched.'), model: 'test/model-a'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('SUMMARY OF EVERYTHING')),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('After compaction.'), model: 'test/model-a'),
        ];
        $client->send($run, new UserCommand(UserCommandTypeEnum::FollowUp, 'Third task'));
        $this->pump(stopBeforeTool: true);
        $client->send($run, new UserCommand(UserCommandTypeEnum::Steer, 'Change of plan'));
        $this->pump();
        $client->attach($run);
        $this->pump();
        $client->send($run, new UserCommand(UserCommandTypeEnum::SelectHistoryTurn, null, ['turn_no' => $branchTurn, 'role' => 'user']));
        $this->pump();
        $client->send($run, new UserCommand(UserCommandTypeEnum::Message, 'Branch task'));
        $this->pump();
        $client->compact($run);
        $this->pump();
        $client->send($run, new UserCommand(UserCommandTypeEnum::Message, 'Post compaction task'));
        $this->pump();

        // Phase 3: child run through the real subagent tool, an image attachment
        // and a terminal provider failure followed by a continuation.
        file_put_contents($this->isolatedCwd().'/pixel.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='));
        $this->script = [
            new PlatformInvocationResult(new AssistantMessage(new ToolCall('child-1', 'subagent', ['agent' => 'scout', 'task' => 'Inspect first.txt'])), model: 'test/model-a'),
            new PlatformInvocationResult(new AssistantMessage(new Thinking('child plan', 'child-sig'), new ToolCall('child-read', 'read', ['path' => './first.txt'])), model: 'test/child'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Child found alpha.'), model: 'test/child'),
            new PlatformInvocationResult(new AssistantMessage(new ToolCall('image-1', 'view_image', ['path' => './pixel.png'])), model: 'test/model-a'),
            new PlatformInvocationResult(null, error: ['type' => 'provider_error', 'message' => 'upstream 500', 'retryable' => false]),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Recovered.'), model: 'test/model-a'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('After failure answered.'), model: 'test/model-a'),
        ];
        $client->send($run, new UserCommand(UserCommandTypeEnum::Message, 'Delegate and look'));
        $this->pump();
        $client->send($run, new UserCommand(UserCommandTypeEnum::Message, 'Try again'));
        $this->pump();
        $client->send($run, new UserCommand(UserCommandTypeEnum::Message, 'After failure'));
        $this->pump();

        $this->assertSame([], $this->script, 'Every scripted response was used.');
        $this->assertCount(16, $this->live);
        $modes = $this->assertEquivalent($run);
        // Navigation replays cold; a single-slot cursor also loses the parent
        // to its foreground child, a per-run cursor does not.
        $this->assertEquals(['warm' => 13, 'cold:miss' => 2, 'cold:navigation' => 1], array_count_values($modes['per_run']));
        $this->assertEquals(['warm' => 12, 'cold:miss' => 3, 'cold:navigation' => 1], array_count_values($modes['single_slot']));

        // Float types survive the canonical round trip, including the sign of zero.
        $probed = $this->toolCallArguments($this->coldAtDelivery[2] ?? [], 'probe-1');
        $this->assertTypedFloat(1.0, $probed['b']);
        $this->assertTypedFloat(-0.0, $probed['a']['n']);
        $this->assertTypedFloat(2.5, $probed['a']['f']);

        foreach (array_unique(array_map(static fn (ExecuteLlmStep $live): string => $live->runId(), $this->live)) as $runId) {
            $this->assertSplitReplayMatchesUninterruptedReplay($runId);
        }
    }

    /**
     * Characterization, kept apart from the typed comparison: an empty JSON
     * object is not representable after the associative canonical decode.
     * Provider adapters decode tool arguments associatively, so this needs a
     * synthetic AssistantMessage; a future reference writer must keep such
     * input on the full envelope.
     */
    public function testEmptyObjectToolArgumentReplaysAsEmptyList(): void
    {
        $container = self::getContainer();
        $container->get(ToolFilterRuntimeConfig::class)->surface = ToolSurfaceModeEnum::Direct;
        $this->installScriptedPlatform();
        $this->registerProbeTool();
        $run = $container->get(HatfieldSessionStore::class)->createSession('empty object');
        $this->script = [
            new PlatformInvocationResult(new AssistantMessage(new ToolCall('probe-1', 'probe', ['id' => 'probe-1', 'y' => new \stdClass()])), model: 'test/model-a'),
            new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Done.'), model: 'test/model-a'),
        ];
        $container->get(InProcessAgentSessionClient::class)->start(new StartRunRequest('Object', $run));
        $this->pump();
        $this->assertCount(2, $this->live);

        $this->assertInstanceOf(\stdClass::class, $this->toolCallArguments($this->live[1]->messages, 'probe-1')['y']);
        $this->assertSame([], $this->toolCallArguments($this->coldReplay($run, $this->startRecordEnd($this->live[1]))[0], 'probe-1')['y']);
        // The producer recognises the input as not provably lossless at preparation.
        $this->assertSame(['version' => LlmInputDigestCodec::VERSION, 'ineligible' => 'non_array_object'], $this->startRecord($this->live[1])['payload']['llm_input']);
    }

    /**
     * Records written before float preservation stay as written. After a deploy
     * the owner rehydrates from those records, so its live input and the replay
     * agree on old integers and new floats alike.
     */
    public function testMixedOldAndNewRecordsReplayLikeTheRehydratedOwner(): void
    {
        $container = self::getContainer();
        $container->get(ToolFilterRuntimeConfig::class)->surface = ToolSurfaceModeEnum::Direct;
        $this->installScriptedPlatform();
        $this->registerProbeTool();
        $client = $container->get(InProcessAgentSessionClient::class);
        $run = $container->get(HatfieldSessionStore::class)->createSession('mixed records');
        $this->script = array_map(static fn (AssistantMessage $message): PlatformInvocationResult => new PlatformInvocationResult($message, model: 'test/model-a'), [
            new AssistantMessage(new ToolCall('probe-old', 'probe', ['id' => 'probe-old', 'b' => 1.0, 'n' => -0.0])),
            SymfonyAiTestMessages::assistantText('Old done.'),
            new AssistantMessage(new ToolCall('probe-new', 'probe', ['id' => 'probe-new', 'b' => 1.0, 'n' => -0.0])),
            SymfonyAiTestMessages::assistantText('New done.'),
        ]);
        $client->start(new StartRunRequest('Old turn', $run));
        $this->pump();

        // Re-encode every committed record as the previous binary wrote it.
        $source = $container->get(RunHistorySourceProviderInterface::class)->historySource($run);
        $this->assertStringStartsWith($this->isolatedCwd().'/', $source->path);
        $this->assertFileDoesNotExist($source->path.'.append.pending.json');
        $old = '';
        foreach (file($source->path) as $line) {
            $old .= json_encode(json_decode($line, true, flags: \JSON_THROW_ON_ERROR), \JSON_THROW_ON_ERROR)."\n";
        }
        $this->assertStringContainsString('"b":1,"n":-0}', $old);
        file_put_contents($source->path, $old);
        unlink(\dirname($source->path).'/history-index.sqlite');
        $container->get(ActiveRunContextInterface::class)->release($run);
        $rehydrated = \count($this->live);

        $client->send($run, new UserCommand(UserCommandTypeEnum::Message, 'New turn'));
        $this->pump();
        $this->assertSame([], $this->script);
        $this->assertCount($rehydrated + 2, $this->live);
        $cache = [];
        foreach (\array_slice($this->live, $rehydrated) as $live) {
            $end = $this->startRecordEnd($live);
            [$cold] = $this->coldReplay($run, $end);
            $this->assertSame($this->typed($live->messages), $this->typed($cold), 'turn '.$live->turnNo());
            $this->assertRecordedDigestMatches($live, $cold);
            $this->assertSame($this->typed($cold), $this->typed($this->warmReplay($cache, $run, $end, false)[0]));
        }
        $final = $this->live[array_key_last($this->live)]->messages;
        $this->assertSame(1, $this->toolCallArguments($final, 'probe-old')['b']);
        $this->assertSame(0, $this->toolCallArguments($final, 'probe-old')['n']);
        $this->assertTypedFloat(1.0, $this->toolCallArguments($final, 'probe-new')['b']);
        $this->assertTypedFloat(-0.0, $this->toolCallArguments($final, 'probe-new')['n']);
    }

    /**
     * The reference that replaces the full input carries no history: its
     * payload through the configured Zstd serializer and the owner's journaled
     * work stay the same size for a small and a large history.
     */
    public function testReferencePayloadDoesNotGrowWithHistory(): void
    {
        $container = self::getContainer();
        $this->installScriptedPlatform();
        $client = $container->get(InProcessAgentSessionClient::class);
        $serializer = $container->get(ZstdEnvelopeSerializer::class);
        $sizes = [];
        foreach (['16 KiB' => 16 * 1024, '512 KiB' => 512 * 1024] as $name => $bytes) {
            $this->live = [];
            $this->delivered = [];
            $this->coldAtDelivery = [];
            $run = $container->get(HatfieldSessionStore::class)->createSession('reference size '.$name);
            $this->script = array_map(static fn (int $turn): PlatformInvocationResult => new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('Reply '.$turn), model: 'test/model-a'), range(1, 3));
            $client->start(new StartRunRequest('Measure', $run));
            $this->pump();
            foreach ([1, 2] as $turn) {
                $client->send($run, new UserCommand(UserCommandTypeEnum::Message, $turn.' '.substr(str_repeat(hash('sha256', $name.$turn), intdiv($bytes, 128) + 1), 0, intdiv($bytes, 2))));
                $this->pump();
            }
            $reference = $this->delivered[array_key_last($this->delivered)];
            $this->assertInstanceOf(ExecuteLlmStepReference::class, $reference);
            $this->assertGreaterThan($bytes, $reference->endOffset);
            $encoded = $serializer->encode(new Envelope($reference));
            $sizes[$name] = [
                'queue' => \strlen($encoded['body']) + \strlen(json_encode($encoded['headers'] ?? [], \JSON_THROW_ON_ERROR)),
                'work' => \strlen(json_encode((new PhpSerializer())->encode(new Envelope(new PendingTransitionWorkDTO(['run_id' => $run, 'effects' => [$reference], 'actions' => []]))), \JSON_THROW_ON_ERROR)),
            ];
        }
        $this->assertLessThan(1024, $sizes['512 KiB']['queue']);
        foreach (['queue', 'work'] as $payload) {
            $this->assertLessThan(16, abs($sizes['512 KiB'][$payload] - $sizes['16 KiB'][$payload]), $payload.' grows only with the digits of the offset.');
        }
    }

    /**
     * Splits the selected committed history of a run at every event boundary,
     * which includes open tool batches, the steer inside one, a pending human
     * question and, for the parent, the sequence gaps left by a discarded branch.
     */
    private function assertSplitReplayMatchesUninterruptedReplay(string $runId): void
    {
        $source = self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($runId);
        $cut = $source->log->historyCut($source->path, $runId);
        $this->assertNotNull($cut);
        $events = iterator_to_array($source->log->selectedEvents($source->path, $runId, $cut['sequence'], $cut['anchor']), false);
        $reducer = self::getContainer()->get(RunStateReducer::class);
        $whole = serialize($reducer->replay(RunState::queued($runId), $events));
        $openBatch = 0;
        for ($split = 0; $split <= \count($events); ++$split) {
            $cursor = $reducer->startReplay(RunState::queued($runId));
            $reducer->advanceReplay($cursor, \array_slice($events, 0, $split));
            $partial = $reducer->finishReplay($cursor);
            $partialBytes = serialize($partial);
            $openBatch += \in_array(false, $partial->pendingToolCalls, true) ? 1 : 0;
            $reducer->advanceReplay($cursor, \array_slice($events, $split));
            $this->assertSame($whole, serialize($reducer->finishReplay($cursor)), $runId.' split at '.$split);
            $this->assertSame($partialBytes, serialize($partial), $runId.' state returned at split '.$split.' changed after advancing.');
        }
        if ($runId === $this->live[0]->runId()) {
            $this->assertGreaterThan(0, $openBatch, 'Some splits fall inside an open tool batch.');
            $this->assertNotSame(\count($events), $events[array_key_last($events)]->seq, 'Selected parent history has sequence gaps.');
        }
    }

    /**
     * @param list<AgentMessage> $messages
     *
     * @return array<string, mixed>
     */
    private function toolCallArguments(array $messages, string $id): array
    {
        foreach ($messages as $message) {
            foreach ($message->metadata['tool_calls'] ?? [] as $call) {
                if ($id === $call['id']) {
                    return $call['arguments'];
                }
            }
        }
        $this->fail('No tool call '.$id);
    }

    /** === alone treats 0.0 and -0.0 as equal; compare the formatted sign too. */
    private function assertTypedFloat(float $expected, mixed $actual): void
    {
        $this->assertIsFloat($actual);
        $this->assertSame(\sprintf('%.17g', $expected), \sprintf('%.17g', $actual));
    }

    /**
     * Live versus cold is the experiment's question; warm versus cold must hold
     * unconditionally because both apply the same reducer to the same records.
     */
    /** @return array{per_run: list<string>, single_slot: list<string>} */
    private function assertEquivalent(string $run): array
    {
        $failures = [];
        $perRun = [];
        $singleSlot = [];
        $modes = ['per_run' => [], 'single_slot' => []];
        foreach ($this->live as $index => $live) {
            $end = $this->startRecordEnd($live);
            // Proven input travels as a reference bound to its own start record.
            $delivered = $this->delivered[$index];
            $this->assertInstanceOf(ExecuteLlmStepReference::class, $delivered);
            $this->assertSame($end, $delivered->endOffset);
            $this->assertSame($this->startRecord($live)['seq'], $delivered->startSeq);
            $cold = $this->coldAtDelivery[$index];
            $this->assertNotNull($cold);
            $this->assertRecordedDigestMatches($live, $cold);
            $expected = $this->typed($live->messages);
            $actual = $this->typed($cold);
            [$warm, , $mode] = $this->warmReplay($perRun, $live->runId(), $end, false);
            $this->assertSame($actual, $this->typed($warm), 'Warm replay diverged from cold replay at turn '.$live->turnNo());
            $modes['per_run'][] = $mode;
            [$slot, , $slotMode] = $this->warmReplay($singleSlot, $live->runId(), $end, true);
            $this->assertSame($actual, $this->typed($slot));
            $modes['single_slot'][] = $slotMode;
            if ($expected !== $actual) {
                $failures[] = ($live->runId() === $run ? 'parent' : 'child').' turn '.$live->turnNo().":\n".implode("\n", $this->differences($expected, $actual, ''));
            }
        }
        $this->assertSame([], $failures);

        return $modes;
    }

    private function startRecordEnd(ExecuteLlmStep $live): int
    {
        return $this->startRecord($live)['end'];
    }

    /** @return array{end: int, seq: int, payload: array<string, mixed>} */
    private function startRecord(ExecuteLlmStep $live): array
    {
        $source = self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($live->runId());
        foreach ($this->records($source->log, $source->path, 0, null) as [$event, $offset, $length]) {
            if (RunEventTypeEnum::TurnAdvanced->value === $event->type && $live->idempotencyKey() === ($event->payload['operation_idempotency_key'] ?? null)) {
                return ['end' => $offset + $length, 'seq' => $event->seq, 'payload' => $event->payload];
            }
        }
        $this->fail('Live input has no canonical start record.');
    }

    /**
     * The producer's recorded digest of its live input equals the digest of the
     * cold replay under the same operation identity.
     *
     * @param list<AgentMessage> $cold
     */
    private function assertRecordedDigestMatches(ExecuteLlmStep $live, array $cold): void
    {
        $codec = new LlmInputDigestCodec();
        $recorded = $this->startRecord($live)['payload']['llm_input'] ?? null;
        $this->assertSame(['version' => LlmInputDigestCodec::VERSION, 'digest' => $codec->digest($live)->digest, 'tools_ref' => $live->toolsRef], $recorded);
        $replayed = new ExecuteLlmStep($live->runId(), $live->turnNo(), $live->stepId(), $live->attempt(), $live->idempotencyKey(), $live->toolsRef, $cold);
        $this->assertSame($recorded['digest'], $codec->digest($replayed)->digest);
    }

    /**
     * The startup-recovery selection of the committed prefix, through the reducer.
     *
     * @return array{list<AgentMessage>, int, array<string, mixed>}
     */
    private function coldReplay(string $runId, int $end): array
    {
        $source = self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($runId);
        $observation = new JsonlPhysicalReadObservation();
        // The selection startup recovery reads, pinned at the start record: its
        // turn anchor is the record's own sequence.
        $start = null;
        foreach ($this->records($source->log, $source->path, 0, $end, $observation) as [$event, $offset, $length]) {
            $start = $offset + $length === $end && RunEventTypeEnum::TurnAdvanced->value === $event->type ? $event->seq : null;
        }
        $this->assertNotNull($start, 'The cut ends at a start record.');
        $reducer = self::getContainer()->get(RunStateReducer::class);
        $cursor = ['end' => $end, 'identity' => $source->log->committedIdentity($source->path), 'replay' => $reducer->startReplay(RunState::queued($runId))];
        $reducer->advanceReplay($cursor['replay'], $source->log->selectedEvents($source->path, $runId, $start, $start));

        return [$reducer->finishReplay($cursor['replay'])->messages, $observation->archiveBytesRead(), $cursor];
    }

    /**
     * Process-local warm cursor: apply only the committed suffix when it is a
     * linear continuation of the cached cut; anything else replays cold.
     *
     * @param array<string, array<string, mixed>> $cache
     *
     * @return array{list<AgentMessage>, int, string}
     */
    private function warmReplay(array &$cache, string $runId, int $end, bool $singleSlot): array
    {
        $source = self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($runId);
        $cursor = $cache[$runId] ?? null;
        if (null !== $cursor && $cursor['end'] <= $end && array_intersect_key($cursor['identity'], ['device' => 0, 'inode' => 0]) === array_intersect_key($source->log->committedIdentity($source->path), ['device' => 0, 'inode' => 0])) {
            $observation = new JsonlPhysicalReadObservation();
            $suffix = iterator_to_array($this->events($source->log, $source->path, $cursor['end'], $end, $observation), false);
            $linear = [] === array_filter($suffix, static fn (RunEvent $event): bool => RunEventTypeEnum::HistoryTailDiscarded->value === $event->type
                || (RunEventTypeEnum::HistoryPositionSet->value === $event->type && 'history_select' === ($event->payload['reason'] ?? null)));
            if ($linear) {
                $reducer = self::getContainer()->get(RunStateReducer::class);
                $reducer->advanceReplay($cursor['replay'], $suffix);
                $cursor['end'] = $end;
                $cache = $singleSlot ? [$runId => $cursor] : [$runId => $cursor] + $cache;

                return [$reducer->finishReplay($cursor['replay'])->messages, $observation->archiveBytesRead(), 'warm'];
            }
            $reason = 'cold:navigation';
        }
        [$messages, $bytes, $cursor] = $this->coldReplay($runId, $end);
        $cache = $singleSlot ? [$runId => $cursor] : [$runId => $cursor] + $cache;

        return [$messages, $bytes, $reason ?? 'cold:miss'];
    }

    /** @return list<string> */
    private function differences(mixed $expected, mixed $actual, string $path): array
    {
        if ($expected === $actual) {
            return [];
        }
        if (\is_array($expected) && \is_array($actual)) {
            if (array_keys($expected) !== array_keys($actual) && [] === array_diff_key($expected, $actual) && [] === array_diff_key($actual, $expected)) {
                $order = [$path.': key order live='.implode(',', array_keys($expected)).' replay='.implode(',', array_keys($actual))];
            }
            $out = $order ?? [];
            foreach (array_keys($expected + $actual) as $key) {
                if (!\array_key_exists($key, $actual)) {
                    $out[] = $path.'/'.$key.': missing in replay, live='.json_encode($expected[$key]);
                } elseif (!\array_key_exists($key, $expected)) {
                    $out[] = $path.'/'.$key.': extra in replay='.json_encode($actual[$key]);
                } else {
                    array_push($out, ...$this->differences($expected[$key], $actual[$key], $path.'/'.$key));
                }
            }

            return $out;
        }

        return [$path.': live='.var_export($expected, true).' replay='.var_export($actual, true)];
    }

    /** A tool whose arguments and results carry realistic float positions. */
    private function registerProbeTool(): void
    {
        self::getContainer()->get(ToolRegistryInterface::class)->addDynamicTool(
            name: 'probe',
            description: 'Structured probe',
            handler: new class {
                /** @param array<string, mixed> $arguments */
                public function __invoke(array $arguments): ToolResult
                {
                    $id = $arguments['id'] ?? 'probe-1';
                    $notifications = [
                        ['id' => 'note-'.$id, 'source' => 'probe', 'kind' => 'info', 'severity' => 'info', 'delivery' => 'message', 'text' => 'Probe note '.$id, 'metadata' => ['weight' => 1.0]],
                    ];
                    if ('probe-2' === $id) {
                        $notifications[] = ['id' => 'replace-'.$id, 'source' => 'probe', 'kind' => 'info', 'severity' => 'info', 'delivery' => 'tool_result_replace', 'text' => 'Replaced output', 'tool_call_id' => $id, 'tool_name' => 'probe'];
                    }

                    return new ToolResult($id, 'probe', [['type' => 'text', 'text' => 'probe ok']], ['ratio' => 1.0, 'echo' => $arguments, 'model_notifications' => $notifications], structuredContent: ['ratio' => 1.0, 'nested' => ['z' => [], 'x' => [3, 2.5, -0.0]], 'id' => $id]);
                }
            },
            parametersJsonSchema: ['type' => 'object', 'properties' => ['b' => ['type' => 'number'], 'a' => ['type' => 'object']]],
        );
    }

    private function pendingQuestionId(string $run): string
    {
        $state = self::getContainer()->get(ActiveRunContextInterface::class)->requireLoaded($run);
        $this->assertCount(1, $state->pendingHumanInputRequests);

        return array_values($state->pendingHumanInputRequests)[0]->questionId;
    }

    private function installScriptedPlatform(): void
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(function (ModelInvocationRequest $request): PlatformInvocationResult {
            $this->assertNotSame([], $this->script, 'Unexpected provider call.');
            $this->provided = $request->input->messages;

            return array_shift($this->script);
        });
        $container = self::getContainer();
        $container->set(ExecuteLlmStepWorker::class, new ExecuteLlmStepWorker($container->get('agent.command.bus'), $platform, new RunTracer(new NullLogger()), new NullLogger()));
        $container->set(ExecuteCompactionStepWorker::class, new ExecuteCompactionStepWorker($container->get('agent.command.bus'), $platform, new RunTracer(new NullLogger()), new NullLogger()));
    }

    /** Consumes every in-memory transport in FIFO order until all are idle. */
    private function pump(bool $stopBeforeTool = false): void
    {
        $container = self::getContainer();
        $routes = ['run_control' => 'agent.command.bus', 'llm' => 'agent.execution.bus', 'tool' => 'agent.execution.bus', 'agent' => 'agent.execution.bus'];
        for ($guard = 0; $guard < 500; ++$guard) {
            $consumed = false;
            foreach ($routes as $name => $bus) {
                /** @var InMemoryTransport $transport */
                $transport = $container->get('messenger.transport.'.$name);
                foreach ($transport->get() as $envelope) {
                    if ($stopBeforeTool && 'tool' === $name) {
                        return;
                    }
                    $transport->ack($envelope);
                    $consumed = true;
                    $message = $envelope->getMessage();
                    $this->provided = null;
                    $handled = $container->get($bus)->dispatch($envelope->with(new ReceivedStamp($name)))->last(HandledStamp::class)?->getResult();
                    if ($handled instanceof RuntimeEvent && RuntimeEventTypeEnum::ProtocolError->value === $handled->type) {
                        $this->fail('Maintenance failed: '.json_encode($handled->payload));
                    }
                    // The live input is what the provider received for this delivery.
                    if ($message instanceof ExecuteLlmStep || $message instanceof ExecuteLlmStepReference) {
                        $this->assertNotNull($this->provided, 'The delivered LLM step reached the provider.');
                        $this->delivered[] = $message;
                        // Independent cold replay of the same cut, taken when it was resolved.
                        $this->coldAtDelivery[] = $message instanceof ExecuteLlmStepReference ? $this->coldReplay($message->runId(), (int) $message->endOffset)[0] : null;
                        $this->live[] = new ExecuteLlmStep($message->runId(), $message->turnNo(), $message->stepId(), $message->attempt(), $message->idempotencyKey(), $message->toolsRef, $this->provided);
                    }
                    continue 3;
                }
            }
            if (!$consumed) {
                return;
            }
        }
        $this->fail('Pipeline did not settle.');
    }

    /** @return \Generator<int, RunEvent> */
    private function events(JsonlRunEventLog $log, string $path, int $start, int $end, JsonlPhysicalReadObservation $observation): \Generator
    {
        foreach ($this->records($log, $path, $start, $end, $observation) as [$event]) {
            yield $event;
        }
    }

    /**
     * Strict decoding: an undecodable or incompatible committed record is an
     * error here, never a skipped line.
     *
     * @return \Generator<int, array{RunEvent, int, int}>
     */
    private function records(JsonlRunEventLog $log, string $path, int $start, ?int $end, ?JsonlPhysicalReadObservation $observation = null): \Generator
    {
        foreach ($log->locatedLines($path, $start, $observation ?? new JsonlPhysicalReadObservation(), $end) as $location) {
            $record = $log->decodeLine($location['line']);
            $this->assertIsArray($record);
            $this->assertFalse($log->isIncompatibleSchemaVersion($record));
            $event = $log->denormalizeRunEvent($record);
            $this->assertNotNull($event, 'Committed record must decode.');
            yield [$event, $location['offset'], $location['length']];
        }
    }

    /**
     * Type-tagged, order-preserving value tree. assertSame on the result catches
     * int/float, key order, null/absent and DateTime precision differences.
     */
    private function typed(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map($this->typed(...), $value),
            // === alone treats 0.0 and -0.0 as equal, and the tag keeps 1.0 apart from 1.
            \is_float($value) => ['@float' => \sprintf('%.17g', $value)],
            $value instanceof \DateTimeInterface => ['@datetime' => $value->format('Y-m-d\TH:i:s.uP')],
            $value instanceof \UnitEnum => ['@enum' => $value::class.'::'.$value->name],
            \is_object($value) => ['@class' => $value::class] + array_map($this->typed(...), get_object_vars($value)),
            default => $value,
        };
    }
}
