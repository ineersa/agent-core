<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteCompactionStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Artifact\ChildAwareEventStore;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnMessage;
use Ineersa\CodingAgent\Application\Message\DeferredAfterTurnCoordinationDTO;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Stream\StreamingCommittedRuntimeEventStore;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Process\Process;

final class PreparedTransitionEventStoreTest extends IsolatedKernelTestCase
{
    public function testFailedChildObservationDoesNotStrandExecution(): void
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession('observation send failure');
        $state = RunState::queued($run);
        $c->get(ActiveRunContextInterface::class)->loadRecovered($state);
        $observation = new DeferredAfterTurnCoordinationDTO($run, 0, new ObserveDeferredSubagentBatchChildTurnMessage('batch', 1, $run, RunStatus::Running, 1, [new AfterTurnCommitEventSummary(0, 'turn_advanced', [])]));
        $effect = new ExecuteLlmStep($run, 1, 'step', 1, 'invocation', 'tools');
        $events = $c->get('event_dispatcher');
        $fail = static function (SendMessageToTransportsEvent $event): void {
            if ($event->getEnvelope()->getMessage() instanceof ObserveDeferredSubagentBatchChildTurnMessage) {
                throw new \RuntimeException('Observation transport unavailable.');
            }
        };
        $events->addListener(SendMessageToTransportsEvent::class, $fail);
        try {
            $c->get(RunLockManager::class)->synchronized($run, static fn () => $c->get(RunCommit::class)->commit($state, $state, [RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1])], [$effect], false, postCommitActions: [$observation]));
            $this->fail('The original coordination error must remain visible.');
        } catch (HandlerFailedException $failure) {
            $this->assertStringContainsString('Observation transport unavailable.', $failure->getMessage());
        } finally {
            $events->removeListener(SendMessageToTransportsEvent::class, $fail);
        }
        $this->assertSame(1, $c->get(PreparedTransitionEventStoreInterface::class)->latestSequenceFor($run));
        $this->assertContains($effect, array_map(static fn (Envelope $sent): object => $sent->getMessage(), $c->get('messenger.transport.llm')->getSent()));
    }

    public static function reuseModes(): iterable
    {
        yield 'hot commit' => ['commit'];
        yield 'hot recovery' => ['hot-recovery'];
        yield 'cold recovery' => ['cold-recovery'];
    }

    #[DataProvider('reuseModes')]
    public function testConfiguredPipelineKeepsPreparedInvocationsInMemory(string $mode): void
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('decode reuse');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $summary = new AfterTurnCommitEventSummary(0, 'run_started', []);
        $action = new DeferredAfterTurnCoordinationDTO($run, 0,
            new ObserveDeferredSubagentBatchChildTurnMessage(
                'decode-batch', 1, $run, RunStatus::Running, 1, [$summary],
            ),
        );
        $effect = new ExecuteLlmStep($run, 1, 'decode-step', 1, 'decode-key', 'tools', [
            new AgentMessage('user', [['type' => 'text', 'text' => 'context']], metadata: ['probe' => new Support\JournalWorkDecodeCounter()]),
        ]);
        $compaction = new ExecuteCompactionStep($run, 1, 'compact', 1, 'compact-key', 'model', [], $effect->messages, [], 1, 0, 1, 100, 'manual');
        $llm = $container->get('messenger.transport.llm');
        $alreadySent = \count($llm->getSent());
        $event = new RunEvent($run, 0, 0, 'run_started', []);
        Support\JournalWorkDecodeCounter::$decodes = 0;
        if ('commit' === $mode) {
            $state = RunState::queued($run);
            $container->get(ActiveRunContextInterface::class)->loadRecovered($state);
            $container->get(RunLockManager::class)->synchronized($run, function () use ($container, $state, $event, $effect, $compaction, $action, $store, $run, $llm, $alreadySent): void {
                $container->get(RunCommit::class)->commit(
                    $state, $state->with(['status' => RunStatus::Running]), [$event], [$effect], false, postCommitEffects: [new Envelope($compaction)], postCommitActions: [$action],
                );
                $this->assertNull($store->verifiedPendingTransition($run));
                $this->assertSame(1, $store->latestSequenceFor($run));
                $this->assertCount($alreadySent, $llm->getSent());
            });
        } else {
            // Appending through the durable inner store simulates loss of the hot stream batch.
            $writer = 'cold-recovery' === $mode ? $container->get(ChildAwareEventStore::class) : $store;
            $writer->appendTransition([$event], 0);
            $db = $container->get(ApplicationDbTransactionInterface::class);
            $db->transactional(static fn () => $db->recordTransition($run, $writer->verifiedPendingTransition($run)->identity));
            $this->assertNull($store->latestSequenceFor($run));
            $container->get(PendingTransitionRecovery::class)->recover($run);
        }
        $this->assertSame(0, Support\JournalWorkDecodeCounter::$decodes);
        $sent = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), \array_slice($llm->getSent(), $alreadySent));
        $this->assertSame('commit' === $mode ? [$effect, $compaction] : [], $sent);
        $this->assertNull($store->verifiedPendingTransition($run));
        $this->assertSame(1, $store->latestSequenceFor($run));
    }

    /**
     * Descriptive comparison, not a performance threshold: current-context size
     * versus canonical archive size for one configured RunCommit carrying an
     * ExecuteLlmStep. Assertions cover only deterministic bytes, decodes and
     * index reads. Phase timings come from the existing latency probes and are
     * written as JSON to the Castor QA report directory, never to test output.
     */
    public function testJournalBytesStayBoundedAcrossContextAndArchiveSizes(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $this->assertStringStartsWith(getcwd().'/', $sessions->resolveSessionsBasePath(), 'Fixtures stay inside the isolated test directory.');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        $runs = $container->get(ActiveRunContextInterface::class);
        $commit = $container->get(RunCommit::class);
        $llm = $container->get('messenger.transport.llm');
        /** @var SerializerInterface $transportSerializer */
        $transportSerializer = $container->get('messenger.transport.native_php_serializer');
        $logger = $container->get('monolog.logger');
        $records = new class extends TestHandler {
            public string $path;
            public ?array $sizes = null;

            public function handle(LogRecord $record): bool
            {
                $span = $record->context['span_name'] ?? '';

                if ('agent_loop.trace.start' === $record->message && 'latency_probe.finalize.canonical_finalize' === $span) {
                    clearstatcache();
                    $this->sizes = [
                        'archive_bytes' => filesize($this->path),
                        'work_bytes' => is_file($this->path.'.append.work') ? filesize($this->path.'.append.work') : 0,
                        'staged_bytes' => filesize($this->path.'.append.staged'),
                        'manifest_bytes' => filesize($this->path.'.append.pending.json'),
                    ];
                }

                return ('history_index.physical_read' === $record->message
                    || ('agent_loop.trace.finish' === $record->message && ('persistence.commit' === $span || str_starts_with($span, 'latency_probe.')))
                    || ('agent_loop.trace.start' === $record->message && 'latency_probe.finalize.canonical_finalize' === $span))
                    && parent::handle($record);
            }
        };
        // Keep the same synthetic tool output and transport bytes as the baseline.
        $text = substr(str_repeat("src/Example/Path.php:42: \$value = \"quoted\\\\path\"; // tool output\n", 64), 0, 4096);
        $scenarios = [
            'context 16 KiB, archive 64 KiB' => ['messages' => 4, 'archive_events' => 16],
            'context 1 MiB, archive 64 KiB' => ['messages' => 256, 'archive_events' => 16],
            'context 16 KiB, archive 8 MiB' => ['messages' => 4, 'archive_events' => 2048],
            'context 1 MiB, archive 8 MiB' => ['messages' => 256, 'archive_events' => 2048],
        ];
        $repetitions = 5;
        $state = [];
        $report = [];
        foreach ($scenarios as $name => $scenario) {
            // Seed and index outside the measured commits.
            $run = $sessions->createSession('context measurement');
            $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
            PreparedEventStoreSeeder::appendMany($store, [
                new RunEvent($run, 0, 0, 'run_started', []),
                ...array_map(static fn (int $turn): RunEvent => new RunEvent($run, 0, $turn, 'llm_step_completed', [
                    'step_id' => 'archive-'.$turn,
                    'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]],
                ]), range(1, $scenario['archive_events'])),
            ]);
            $messages = array_map(static fn (int $index): AgentMessage => 0 === $index % 2
                ? new AgentMessage('assistant', [['type' => 'text', 'text' => $text]])
                : new AgentMessage('tool', [['type' => 'text', 'text' => $text]], toolCallId: 'call-'.$index, toolName: 'bash'), range(1, $scenario['messages']));
            $messages[0] = new AgentMessage('user', [['type' => 'text', 'text' => $text]], metadata: ['probe' => new Support\JournalWorkDecodeCounter()]);
            // Keep the indexed predecessor short, as in the baseline. Otherwise
            // the first boundary check reads the last 4 KiB archive message.
            $turn = $scenario['archive_events'] + 1;
            PreparedEventStoreSeeder::append($store, new RunEvent($run, 0, $turn, 'turn_advanced', ['step_id' => 'probe', 'turn_no' => $turn]));
            $runs->loadRecovered(RunState::queued($run)->with(['lastSeq' => $store->latestSequenceFor($run), 'turnNo' => $turn]));
            $state[$name] = ['run' => $run, 'path' => $path, 'messages' => $messages];
            $report[$name] = ['observed' => ['context_text_bytes' => $scenario['messages'] * \strlen($text)], 'decodes' => 0, 'index_archive_bytes_read' => [], 'phases_ms' => [], 'finalize_marks_ms' => [], 'handoff_ms' => []];
        }

        // The class-scoped kernel keeps earlier methods' messages on this transport.
        $alreadySent = \count($llm->getSent());
        $logger->pushHandler($records);
        try {
            // Interleave scenarios so drift and cache warmth affect each equally.
            for ($repetition = 0; $repetition < $repetitions; ++$repetition) {
                foreach ($scenarios as $name => $scenario) {
                    $run = $state[$name]['run'];
                    $previous = $runs->requireLoaded($run);
                    $turn = $previous->turnNo + 1;
                    $effect = new ExecuteLlmStep($run, $turn, 'step-'.$turn, 1, 'key-'.$turn, 'tools', $state[$name]['messages']);
                    $records->clear();
                    $records->path = $state[$name]['path'];
                    $records->sizes = null;
                    Support\JournalWorkDecodeCounter::$decodes = 0;
                    $commit->commit($previous, $previous->with(['status' => RunStatus::Running, 'turnNo' => $turn]), [
                        new RunEvent($run, 0, $turn, 'turn_advanced', ['step_id' => 'probe', 'turn_no' => $turn]),
                    ], [$effect], false);
                    $this->assertNotNull($records->sizes);
                    $this->assertSame(0, $records->sizes['work_bytes']);
                    $this->assertLessThan(1024, $records->sizes['manifest_bytes']);
                    $this->assertLessThan(256, $records->sizes['staged_bytes']);
                    $report[$name]['observed'] += $records->sizes;
                    $report[$name]['decodes'] += Support\JournalWorkDecodeCounter::$decodes;
                    $indexBytes = 0;
                    $finalizeStarted = null;
                    foreach ($records->getRecords() as $record) {
                        if ('agent_loop.trace.start' === $record->message) {
                            $finalizeStarted = $record->datetime;
                        } elseif ('history_index.physical_read' === $record->message) {
                            $indexBytes += $record->context['archive_bytes_read'];
                            // Log-record clock marks inside canonical finalization; no span exists there.
                            $this->assertNotNull($finalizeStarted);
                            $report[$name]['finalize_marks_ms'][$record->context['read_reason']][] = round(((float) $record->datetime->format('U.u') - (float) $finalizeStarted->format('U.u')) * 1000, 3);
                        } elseif ($run === ($record->context['run_id'] ?? null)) {
                            $report[$name]['phases_ms'][$record->context['span_name']][] = $record->context['duration_ms'];
                        }
                    }
                    $report[$name]['index_archive_bytes_read'][] = $indexBytes;
                    $this->assertFileDoesNotExist($state[$name]['path'].'.append.pending.json');

                    // Simulated handoff: the llm transport's configured serializer
                    // without the broker, worker admission or a second process.
                    $envelope = new Envelope($effect);
                    $started = hrtime(true);
                    $encoded = $transportSerializer->encode($envelope);
                    $decoded = $transportSerializer->decode($encoded);
                    $report[$name]['handoff_ms'][] = round((hrtime(true) - $started) / 1_000_000, 3);
                    $report[$name]['handoff_bytes'] = \strlen($encoded['body']);
                    $this->assertCount(\count($state[$name]['messages']), $decoded->getMessage()->messages);
                }
            }
        } finally {
            $logger->popHandler();
            Support\JournalWorkDecodeCounter::$decodes = 0;
        }

        $sent = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), \array_slice($llm->getSent(), $alreadySent));
        $this->assertCount($repetitions * \count($scenarios), $sent);
        $summarize = static function (array $durations): array {
            sort($durations);

            return ['median' => $durations[intdiv(\count($durations), 2)], 'min' => $durations[0], 'max' => $durations[array_key_last($durations)]];
        };
        foreach ($report as $name => $measured) {
            $this->assertSame(0, $measured['decodes'], $name.': invocation never enters journal decoding.');
            $this->assertCount($repetitions, $measured['phases_ms']['latency_probe.finalize.canonical_finalize'] ?? [], $name.': existing probes observed every commit.');
            foreach (['index_boundary_validation', 'index_suffix_catch_up'] as $reason) {
                $this->assertCount($repetitions, $measured['finalize_marks_ms'][$reason] ?? [], $name.': every commit reported warm-index '.$reason.' reads.');
            }
            $this->assertCount(\count($state[$name]['messages']), $sent[array_key_last(array_filter($sent, static fn (object $message): bool => $message->runId() === $state[$name]['run']))]->messages);
            $report[$name]['phases_ms'] = array_map($summarize, $measured['phases_ms']);
            $report[$name]['finalize_marks_ms'] = array_map($summarize, $measured['finalize_marks_ms']);
            $report[$name]['handoff_ms'] = $summarize($measured['handoff_ms']);
        }
        $small = $report['context 16 KiB, archive 64 KiB'];
        $archive = $report['context 16 KiB, archive 8 MiB'];
        $this->assertGreaterThan(8 * 1024 * 1024, $archive['observed']['archive_bytes']);
        foreach ($report as $name => $measured) {
            foreach (['staged_bytes', 'manifest_bytes'] as $file) {
                $this->assertLessThan(64, abs($measured['observed'][$file] - $small['observed'][$file]), $name.': only sequence and offset widths can grow.');
            }
            // Boundary validation plus suffix catch-up: two short records, not the archive.
            $this->assertLessThan(1024, max($measured['index_archive_bytes_read']), $name.': a warm index reads only the commit boundary.');
        }

        $reports = getenv('HATFIELD_QA_REPORTS_DIR');
        if (\is_string($reports) && '' !== $reports) {
            $reports = str_starts_with($reports, '/') ? $reports : ProjectDir::get().'/'.$reports;
            (new Filesystem())->dumpFile($reports.'/context-size-commit-measurement.json', json_encode(['repetitions' => $repetitions, 'scenarios' => $report], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));
        }
    }

    public static function changedEvidence(): iterable
    {
        foreach (['manifest', 'stage', 'archive'] as $part) {
            yield $part.' before coordination' => [$part, true];
            yield $part.' before finalization' => [$part, false];
        }
    }

    #[DataProvider('changedEvidence')]
    public function testReusedEvidenceRefusesPhysicalChanges(string $part, bool $coordination): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('changed evidence');
        $inner = $container->get(SessionRunEventStore::class);
        $sink = new InMemoryRuntimeEventSink();
        $store = new StreamingCommittedRuntimeEventStore($inner, $container->get(RuntimeEventMapper::class), $sink, true, $container->get('event_dispatcher'));
        $store->appendTransition([new RunEvent($run, 0, 0, 'run_started', [])], 0);
        $verified = $store->verifiedPendingTransition($run);
        $this->assertNotNull($verified);
        $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
        if ('manifest' === $part) {
            $manifest = json_decode(file_get_contents($path.'.append.pending.json'), true, flags: \JSON_THROW_ON_ERROR);
            $manifest['boundary_hash'] = str_repeat('0', 64);
            file_put_contents($path.'.append.pending.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        } elseif ('archive' === $part) {
            $bytes = file_get_contents($path);
            rename($path, $path.'.replaced');
            file_put_contents($path, $bytes);
        } else {
            file_put_contents($path.'.append.staged', 'changed', \FILE_APPEND);
        }
        clearstatcache();
        try {
            if ($coordination) {
                $store->assertVerifiedTransition($run, $verified);
            } else {
                $store->finalizeVerifiedTransition($run, $verified, true);
            }
            $this->fail('Changed physical evidence cannot use an earlier verification.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString(match ($part) {
                'manifest' => 'identity changed',
                'stage' => 'bytes are missing or corrupt',
                'archive' => 'predecessor or tail is inconsistent',
            }, $exception->getMessage());
        }
        $this->assertFileExists($path.'.append.pending.json');
        $this->assertCount(0, iterator_to_array($sink->drain($run)));
    }

    public function testParentCutHidesUnfinalizedSuffixAndPreservesAllocatedSequenceHoles(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('prepared parent');
        $store = $container->get(SessionRunEventStore::class);
        $first = PreparedEventStoreSeeder::append($store, new RunEvent($run, 0, 0, 'run_started', []));
        $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
        $container->get(FileRunSequenceAllocator::class)->allocateBlock(FileRunSequenceAllocator::counterPathForEventsLog($path), 2);
        $persisted = $store->appendTransition([new RunEvent($run, 0, 0, 'agent_end', ['reason' => 'completed'])], $first->seq);
        $this->assertSame(4, $persisted[0]->seq);
        $this->assertSame(1, $store->latestSequenceFor($run));
        $this->assertCount(1, iterator_to_array($store->rangeFor($run, 1, \PHP_INT_MAX)));
        $this->assertCount(1, iterator_to_array($store->reverseFor($run)));
        $manifest = json_decode(file_get_contents($path.'.append.pending.json'), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('actions', $manifest, 'Pending manifest contains no work.');
        $this->assertArrayNotHasKey('messages', $manifest);
        $this->assertFileDoesNotExist($path.'.append.work');
        $pending = $store->verifiedPendingTransition($run);
        $this->assertNotNull($pending);
        $store->finalizeVerifiedTransition($run, $pending, true);
        $this->assertSame(4, $store->latestSequenceFor($run));
        $this->assertCount(2, iterator_to_array($store->rangeFor($run, 1, \PHP_INT_MAX)));
    }

    public function testChildTransitionUsesParentArtifactPathAndStreamingWaitsForFinalization(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $parent = $sessions->createSession('prepared child');
        $child = 'child-prepared';
        $store = $container->get(AgentChildRunEventStoreFactory::class)->create($parent, $child, 'artifact-prepared');
        $sink = new InMemoryRuntimeEventSink();
        $stream = new StreamingCommittedRuntimeEventStore($store, $container->get(RuntimeEventMapper::class), $sink, true, $container->get('event_dispatcher'));
        PreparedEventStoreSeeder::append($store, new RunEvent($child, 0, 0, 'run_started', []));
        $this->assertCount(0, iterator_to_array($sink->drain($child)), 'Seeding the inner store does not emit streaming events.');
        $stream->appendTransition([new RunEvent($child, 0, 0, 'agent_end', ['reason' => 'completed'])], 1);
        $this->assertSame(1, $stream->latestSequenceFor($child));
        $this->assertCount(0, iterator_to_array($sink->drain($child)));
        $this->assertFileExists($sessions->resolveSessionsBasePath().'/'.$parent.'/artifacts/agents/artifact-prepared/events.jsonl.append.pending.json');
        $this->assertDirectoryDoesNotExist($sessions->resolveSessionsBasePath().'/'.$child);
        $pending = $stream->verifiedPendingTransition($child);
        $this->assertNotNull($pending);
        $stream->finalizeVerifiedTransition($child, $pending, true);
        $this->assertSame(2, $stream->latestSequenceFor($child));
        $this->assertCount(1, iterator_to_array($sink->drain($child)));
    }

    public function testColdOwnerRefusesUnexpectedPhysicalSuffixWithoutSqlDecision(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('unfinished owner');
        $store = $container->get(SessionRunEventStore::class);
        PreparedEventStoreSeeder::append($store, new RunEvent($run, 0, 0, 'run_started', []));
        $store->appendTransition([new RunEvent($run, 0, 0, 'agent_end', ['reason' => 'completed'])], 1);
        $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
        $manifest = json_decode(file_get_contents($path.'.append.pending.json'), true, flags: \JSON_THROW_ON_ERROR);
        $handle = fopen($path, 'r+b');
        try {
            $this->assertTrue(ftruncate($handle, $manifest['offset'] + 7));
        } finally {
            fclose($handle);
        }
        $registry = $container->get(ActiveRunContextInterface::class);
        $registry->release($run);
        try {
            $container->get(OwnerRunInitializationMiddleware::class)->initializeForOwner($run, new AdvanceRun($run, 0, 'next', 1, 'next'));
            $this->fail('Unresolved coordination must block owner admission.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Cannot discard', $exception->getMessage());
        }
        clearstatcache(true, $path);
        $this->assertSame($manifest['offset'] + 7, filesize($path));
        $this->assertFileExists($path.'.append.pending.json');
        $this->assertSame(1, $store->latestSequenceFor($run));
        $this->expectException(RunContextNotLoadedException::class);
        $registry->requireLoaded($run);
    }

    public function testWrongPredecessorRefusesBeforeAllocatingOrWriting(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('wrong predecessor');
        $store = $container->get(SessionRunEventStore::class);
        PreparedEventStoreSeeder::append($store, new RunEvent($run, 0, 0, 'run_started', []));
        $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
        $counter = FileRunSequenceAllocator::counterPathForEventsLog($path);
        $before = file_get_contents($counter);
        try {
            $store->appendTransition([new RunEvent($run, 0, 0, 'agent_end', [])], 0);
            $this->fail('A stale owner must not append.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('predecessor sequence changed', $exception->getMessage());
        }
        $this->assertSame($before, file_get_contents($counter));
        $this->assertFileDoesNotExist($path.'.append.pending.json');
        $this->assertSame(1, $store->latestSequenceFor($run));
    }

    public function testSeparateProcessColdFinalizationPublishesOrdinaryEventBatchWithoutPublicCutBypass(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('cold ordinary publish');
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::append($store, new RunEvent($run, 0, 0, 'run_started', []));
        $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
        $container->get(FileRunSequenceAllocator::class)->allocateBlock(FileRunSequenceAllocator::counterPathForEventsLog($path), 1);
        $persisted = $store->appendTransition([
            new RunEvent($run, 0, 0, 'agent_end', ['reason' => 'completed']),
        ], 1);
        $this->assertSame([3], array_map(static fn (RunEvent $event): int => $event->seq, $persisted));
        $pending = $store->verifiedPendingTransition($run);
        $this->assertNotNull($pending);
        $this->assertSame([3], $pending->eventSequences);
        $this->assertSame(1, $store->latestSequenceFor($run));
        $this->assertSame([1], array_map(static fn (RunEvent $event): int => $event->seq, iterator_to_array($store->rangeFor($run, 1, \PHP_INT_MAX))));
        $beforeBytes = file_get_contents($path);
        $beforeManifest = file_get_contents($path.'.append.pending.json');
        $this->assertFileDoesNotExist($path.'.append.work');
        $beforeStage = file_get_contents($path.'.append.staged');

        $process = new Process([
            \PHP_BINARY,
            __DIR__.'/Support/FinalizeVerifiedStreamingTransition.php',
            getcwd(),
            $run,
            $pending->identity,
        ], env: ['HATFIELD_SESSION_ID' => false]);
        $process->setTimeout(8);
        $process->mustRun();
        $payload = json_decode(trim($process->getOutput()), true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(1, $payload['count']);
        $this->assertSame([3], $payload['seqs']);
        $this->assertSame(['run.completed'], $payload['types']);
        $this->assertSame(3, $payload['latest']);
        $this->assertSame([1, 3], $payload['range']);
        $this->assertNull($store->verifiedPendingTransition($run));
        $this->assertSame(3, $store->latestSequenceFor($run));
        $this->assertSame([1, 3], array_map(static fn (RunEvent $event): int => $event->seq, iterator_to_array($store->rangeFor($run, 1, \PHP_INT_MAX))));
        $this->assertSame($beforeBytes.$beforeStage, file_get_contents($path));
        $this->assertFileDoesNotExist($path.'.append.pending.json');
        $this->assertFileDoesNotExist($path.'.append.work');
        $this->assertFileDoesNotExist($path.'.append.staged');
        $this->assertNotFalse($beforeManifest);
        $this->assertNotFalse($beforeStage);
    }

    public function testSeparateProcessRecoveryFinishesCoordinationWithoutReissuingLlm(): void
    {
        $container = self::getContainer();
        $sessions = $container->get(HatfieldSessionStore::class);
        $run = $sessions->createSession('cold gated recovery');
        /** @var PreparedTransitionEventStoreInterface $store */
        $store = $container->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::append($store, new RunEvent($run, 0, 0, 'run_started', []));
        $path = $sessions->resolveSessionsBasePath().'/'.$run.'/events.jsonl';
        $container->get(FileRunSequenceAllocator::class)->allocateBlock(FileRunSequenceAllocator::counterPathForEventsLog($path), 2);
        PreparedEventStoreSeeder::commitBeforePublication($container, $run, 1, [new RunEvent($run, 0, 0, 'agent_end', ['reason' => 'completed'])]);
        $pending = $store->verifiedPendingTransition($run);
        $this->assertSame([4], $pending->eventSequences);
        $suffix = file_get_contents($path.'.append.staged');
        $prefix = file_get_contents($path);
        file_put_contents($path, substr($suffix, 0, 12), \FILE_APPEND);
        $this->assertSame(1, $store->latestSequenceFor($run));
        $container->get(PendingTransitionRecovery::class)->recover($run);
        $this->assertSame($prefix.$suffix, file_get_contents($path));
        $publishedBytes = file_get_contents($path);
        $process = new Process([
            \PHP_BINARY,
            __DIR__.'/Support/RecoverPendingTransition.php',
            getcwd(),
            $run,
        ], env: ['HATFIELD_SESSION_ID' => false]);
        $process->setTimeout(8);
        $process->mustRun();
        $this->assertSame("recovered\n", $process->getOutput());
        $this->assertNull($store->verifiedPendingTransition($run));
        $this->assertSame(4, $store->latestSequenceFor($run));
        $this->assertSame([1, 4], array_map(static fn (RunEvent $event): int => $event->seq, iterator_to_array($store->rangeFor($run, 1, \PHP_INT_MAX))));
        $this->assertSame($publishedBytes, file_get_contents($path));
    }
}
