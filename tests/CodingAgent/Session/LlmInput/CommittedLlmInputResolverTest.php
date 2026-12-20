<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\LlmInput;

use Ineersa\AgentCore\Application\Handler\ExecuteCompactionStepWorker;
use Ineersa\AgentCore\Application\Handler\ExecuteLlmStepWorker;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Application\Replay\LlmInputDigestCodec;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Exception\LlmInputReferenceRefusedException;
use Ineersa\AgentCore\Contract\LlmInputReferenceResolverInterface;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Schema\SchemaVersion;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\SymfonyAiTestMessages;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Application\Message\RepairSession;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Runtime\Contract\SessionRepairRefusalReasonEnum;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\LlmInput\CommittedLlmInputResolver;
use Ineersa\CodingAgent\Session\LlmInput\DTO\LlmInputReplayCacheEntryDTO;
use Ineersa\CodingAgent\Session\LlmInput\Exception\CanonicalHistoryReadException;
use Ineersa\CodingAgent\Session\LlmInput\LlmInputReplayCache;
use Ineersa\CodingAgent\Session\RunHistorySourceDTO;
use Ineersa\CodingAgent\Tests\Support\ScriptedArchiveStream;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function Amp\async;

/**
 * Rebuilding referenced LLM input from the committed archive, through the
 * configured pipeline: the owner records the digest of its live input, and
 * every rebuild must equal that input at the original cut.
 */
final class CommittedLlmInputResolverTest extends PerMethodIsolatedKernelTestCase
{
    private int $replies = 0;

    /** @var list<array{ExecuteLlmStepReference, list<AgentMessage>}> delivered references and the input the provider received */
    private array $delivered = [];

    /** @var list<AgentMessage>|null */
    private ?array $provided = null;

    protected function tearDown(): void
    {
        ScriptedArchiveStream::stop();
        parent::tearDown();
    }

    /**
     * Legacy archives repeat or reorder turn numbers. An issued reference keeps
     * rebuilding its own branch after later selections discard it, with or
     * without the derived history index.
     */
    #[DataProvider('branchedArchives')]
    public function testIssuedReferenceRebuildsItsOwnBranchAfterLaterBranches(string $fixture, bool $deleteIndex): void
    {
        $this->installScriptedPlatform();
        $run = self::getContainer()->get(HatfieldSessionStore::class)->createSession('branched '.$fixture);
        [$firstTurn, $secondTurn, $stale] = $this->seedLegacyBranches($run, $fixture);

        [$first, $firstLive] = $this->editAfterSelecting($run, $firstTurn, 'U_FIRST_EDIT');
        $this->pump();
        [$second, $secondLive] = $this->editAfterSelecting($run, $secondTurn, 'U_SECOND_EDIT');
        $this->pump();
        $types = array_column(self::getContainer()->get(EventStoreInterface::class)->allFor($run), 'type');
        $this->assertGreaterThanOrEqual(2, array_count_values($types)['history_tail_discarded'] ?? 0, 'The first reference belongs to a discarded branch.');
        if ($deleteIndex) {
            $index = \dirname($this->archive($run)).'/history-index.sqlite';
            $this->assertStringStartsWith($this->isolatedCwd().'/', $index);
            $this->assertFileExists($index);
            unlink($index);
        }

        $replayed = $this->resolver()->resolve($first)->messages;
        $this->assertSame($this->typed($firstLive), $this->typed($replayed));
        $body = $this->text($replayed);
        $this->assertStringContainsString('U_FIRST_EDIT', $body);
        $this->assertStringNotContainsString('U_SECOND_EDIT', $body);
        foreach ($stale as $text) {
            $this->assertStringNotContainsString($text, $body);
        }
        // The configured resolver caches the later cut, so it replays the earlier one cold.
        $this->assertSame($this->typed($firstLive), $this->typed(self::getContainer()->get(LlmInputReferenceResolverInterface::class)->resolve($first)->messages));

        // Navigation between two cuts replays the second one cold.
        $logger = new TestLogger();
        $resolver = $this->resolver(logger: $logger);
        $resolver->resolve($first);
        $this->assertSame($this->typed($secondLive), $this->typed($resolver->resolve($second)->messages));
        $this->assertSame(['cold', 'cold_after_warm'], $this->modes($logger));
        $this->assertSame(['navigation'], array_column(array_column(array_filter($logger->records, static fn (array $record): bool => 'llm_input.warm_replay_skipped' === $record['message']), 'context'), 'reason'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function branchedArchives(): iterable
    {
        foreach (['turn 100 then turn 80' => 'reordered', 'turn 2 reused after a discard' => 'reused'] as $name => $fixture) {
            yield $name.', index present' => [$fixture, false];
            yield $name.', index deleted' => [$fixture, true];
        }
    }

    /**
     * Selecting an answer abandons a launch recorded after it completed. The
     * live owner continues exactly as a restarted owner would, so the issued
     * reference rebuilds its input on both paths.
     */
    public function testLaunchAbandonedBySelectionStaysOutWithOrWithoutRestart(): void
    {
        $this->installScriptedPlatform();
        $inputs = [];
        foreach (['without restart' => false, 'with restart' => true] as $name => $restart) {
            [$reference, $live] = $this->continueAfterAbandonedLaunch($restart);
            $replayed = $this->resolver()->resolve($reference)->messages;
            $this->assertSame($this->typed($live), $this->typed($replayed), $name);
            $this->assertStringNotContainsString('ABANDONED_LAUNCH', $this->text($replayed), $name);
            $this->assertSame(1, substr_count($this->text($replayed), 'NEXT_PROMPT'), $name);
            $inputs[$name] = array_map(static fn (AgentMessage $message): array => [$message->role, $message->content], $replayed);
        }
        $this->assertSame($inputs['with restart'], $inputs['without restart']);
    }

    public function testWarmReplayContinuesFromTheVerifiedCutAndNeverPassesTheReference(): void
    {
        [$run, $first, $second, $third] = $this->threeTurns();
        $logger = new TestLogger();
        $cache = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
        $resolver = $this->resolver(cache: $cache, logger: $logger);

        foreach ([$first, $second, $second, $third, $first] as $index => [$reference, $live]) {
            $this->assertSame($this->typed($live), $this->typed($resolver->resolve($reference)->messages), 'resolution '.$index);
        }
        $this->assertSame(['cold', 'warm', 'cold', 'warm', 'cold'], $this->modes($logger));
        $read = array_column(array_column($logger->records, 'context'), 'read_bytes');
        $this->assertSame($second[0]->endOffset - $this->lineStartingBefore($run, $first[0]->endOffset), $read[1], 'Warm replay reads only the appended suffix and the cached start record.');
        $this->assertSame(2 * $second[0]->endOffset, $read[2], 'Redelivery at the cached cut reads the whole prefix again.');
        $this->assertSame($third[0]->endOffset - $this->lineStartingBefore($run, $second[0]->endOffset), $read[3], 'Warm replay reads from the cached start record to the new cut.');
        $identity = $this->identity($run);
        $this->assertSame($third[0]->endOffset, $cache->checkout($run, $identity['device'], $identity['inode'], \PHP_INT_MAX)?->endOffset, 'A stale cut does not replace a later one.');
    }

    public function testOverlappingFibersReplayPrivateCursorsWithoutRegressingTheCache(): void
    {
        [$run, $first, $second, $third] = $this->threeTurns();
        $identity = $this->identity($run);

        foreach (['cold' => false, 'warm' => true] as $mode => $primed) {
            $cache = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
            $logger = new TestLogger();
            // Yield after every record and message, so both Fibers interleave.
            $resolver = $this->resolver(1, $cache, $logger);
            if ($primed) {
                $resolver->resolve($first[0]);
            }
            $order = [];
            $resolve = static function (string $label, ExecuteLlmStepReference $reference) use ($resolver, &$order): array {
                $order[] = $label.':start';
                $messages = $resolver->resolve($reference)->messages;
                $order[] = $label.':end';

                return $messages;
            };
            $later = async(static fn (): array => $resolve('third', $third[0]));
            $earlier = async(static fn (): array => $resolve('second', $second[0]));
            $this->assertSame($this->typed($third[1]), $this->typed($later->await()), $mode);
            $this->assertSame($this->typed($second[1]), $this->typed($earlier->await()), $mode);
            $this->assertSame(['third:start', 'second:start'], \array_slice($order, 0, 2), $mode.': the second Fiber starts before the first one finishes.');
            $this->assertSame($primed ? ['cold', 'warm', 'warm'] : ['cold', 'cold'], $this->modes($logger), $mode);
            $this->assertSame($third[0]->endOffset, $cache->checkout($run, $identity['device'], $identity['inode'], \PHP_INT_MAX)?->endOffset, $mode);
        }
    }

    public function testInputThatCannotBeRebuiltExactlyIsRefused(): void
    {
        [$run, $first, $second] = $this->threeTurns();
        $archive = $this->archive($run);
        $original = (string) file_get_contents($archive);
        $reference = $second[0];
        $rebind = static fn (int $seq, int $end, int $version = LlmInputDigestCodec::VERSION): ExecuteLlmStepReference => (new ExecuteLlmStepReference($reference->runId(), $reference->turnNo(), $reference->stepId(), $reference->attempt(), $reference->idempotencyKey(), $reference->toolsRef, $version, $reference->digest))->bindCanonicalStartRecord($seq, $end);
        $cases = [
            'unbound' => [new ExecuteLlmStepReference($reference->runId(), $reference->turnNo(), $reference->stepId(), $reference->attempt(), $reference->idempotencyKey(), $reference->toolsRef, 1, $reference->digest), null, 'not bound'],
            'unsupported version' => [$rebind((int) $reference->startSeq, (int) $reference->endOffset, 2), null, 'version 2 is not supported'],
            'beyond the published cut' => [$rebind((int) $reference->startSeq, \strlen($original) + 1), null, 'ends before the referenced start record'],
            'another record at the offset' => [$rebind((int) $reference->startSeq, (int) $first[0]->endOffset), null, null],
            'another sequence' => [$rebind((int) $reference->startSeq + 1, (int) $reference->endOffset), null, null],
            'altered history' => [$reference, static fn (string $bytes): string => str_replace('Q1_PROMPT', 'Q1_PROMPX', $bytes), 'does not match the digest'],
            'malformed record' => [$reference, static fn (string $bytes): string => preg_replace('/"seq":2,/', '"seq"?2,', $bytes, 1) ?? '', 'cannot be decoded'],
            'record that is not an object' => [$reference, static fn (string $bytes): string => self::replaceLine($bytes, 1, static fn (string $line): string => str_pad('1', \strlen($line))), 'not a compatible event'],
            'record of another run' => [$reference, static fn (string $bytes): string => self::replaceLine($bytes, 1, static fn (string $line): string => str_replace('"run_id":"'.$run.'"', '"run_id":"'.substr_replace($run, '9' === $run[-1] ? '8' : (string) ((int) $run[-1] + 1), -1).'"', $line)), 'not a compatible event'],
            'record the reducer cannot apply' => [$reference, static fn (string $bytes): string => preg_replace('/"is_error":false/', '"timestamp":"xx"', $bytes, 1) ?? '', 'Invalid timestamp in AgentMessage payload: "xx"'],
            'another digest at the start record' => [(new ExecuteLlmStepReference($reference->runId(), $reference->turnNo(), $reference->stepId(), $reference->attempt(), $reference->idempotencyKey(), $reference->toolsRef, 1, str_repeat('0', 64)))->bindCanonicalStartRecord((int) $reference->startSeq, (int) $reference->endOffset), null, 'not the LLM input start record'],
        ];
        foreach ($cases as $name => [$candidate, $tamper, $message]) {
            if (null !== $tamper) {
                $altered = $tamper($original);
                $this->assertSame(\strlen($original), \strlen($altered), $name);
                $this->assertNotSame($original, $altered, $name);
                file_put_contents($archive, $altered);
            }
            try {
                $this->resolver()->resolve($candidate);
                $this->fail($name.': input was rebuilt.');
            } catch (LlmInputReferenceRefusedException $exception) {
                if (null !== $message) {
                    $this->assertStringContainsString($message, $exception->getMessage(), $name);
                }
            } finally {
                file_put_contents($archive, $original);
            }
        }

        rename($archive, $archive.'.moved');
        try {
            $this->resolver()->resolve($reference);
            $this->fail('A missing archive cannot rebuild input.');
        } catch (LlmInputReferenceRefusedException $exception) {
            $this->assertStringContainsString('is missing', $exception->getMessage());
        } finally {
            rename($archive.'.moved', $archive);
        }
    }

    /** A cached cursor that no longer continues to the reference is replaced by a verified cold replay. */
    public function testUnusableCachedCursorFallsBackToColdReplay(): void
    {
        [$run, $first, $second] = $this->threeTurns();
        $identity = $this->identity($run);
        $primed = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
        $this->resolver(cache: $primed)->resolve($first[0]);
        $entry = $primed->checkout($run, $identity['device'], $identity['inode'], \PHP_INT_MAX);
        $this->assertNotNull($entry);
        $extra = clone $entry->cursor;
        $extra->messages[] = new AgentMessage('user', [['type' => 'text', 'text' => 'NOT_IN_HISTORY']]);
        $variants = [
            'cached_cut_changed' => new LlmInputReplayCacheEntryDTO($entry->device, $entry->inode, $entry->endOffset, $entry->lastRecordOffset, $entry->startSeq + 1, $entry->cursor, $entry->estimatedBytes),
            'digest_mismatch' => new LlmInputReplayCacheEntryDTO($entry->device, $entry->inode, $entry->endOffset, $entry->lastRecordOffset, $entry->startSeq, $extra, $entry->estimatedBytes),
        ];
        foreach ($variants as $reason => $cached) {
            $cache = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
            $cache->publish($run, $cached);
            $logger = new TestLogger();
            $this->assertSame($this->typed($second[1]), $this->typed($this->resolver(cache: $cache, logger: $logger)->resolve($second[0])->messages), $reason);
            $this->assertSame(['cold_after_warm'], $this->modes($logger), $reason);
            $this->assertContains($reason, array_column(array_column($logger->records, 'context'), 'reason'));
        }

        // A suffix the warm cursor cannot read leaves the verdict to cold replay, which refuses.
        $archive = $this->archive($run);
        $original = (string) file_get_contents($archive);
        $suffixLine = substr_count(substr($original, 0, (int) $first[0]->endOffset), "\n");
        file_put_contents($archive, self::replaceLine($original, $suffixLine, static fn (string $line): string => '?'.substr($line, 1)));
        $logger = new TestLogger();
        try {
            $this->resolver(cache: $primed, logger: $logger)->resolve($second[0]);
            $this->fail('A corrupt suffix cannot rebuild input.');
        } catch (LlmInputReferenceRefusedException $exception) {
            $this->assertStringContainsString('cannot be decoded', $exception->getMessage());
        } finally {
            file_put_contents($archive, $original);
        }
        $this->assertContains('invalid_suffix', array_column(array_column($logger->records, 'context'), 'reason'));
    }

    /**
     * A read that fails or stops early says nothing about the history: every
     * pass reports it as transient, and the same reference resolves afterwards.
     *
     * @param int<1, max> $open the interrupted open; 1, 3 and 5 only check the archive identity
     */
    #[DataProvider('interruptedReads')]
    public function testInterruptedReadIsRetriedNotRefused(bool $primed, int $open, string $fault): void
    {
        [$run, $first, $second] = $this->threeTurns();
        $archive = $this->archive($run);
        $boundary = $this->lineStartingBefore($run, (int) $second[0]->endOffset);
        $readable = match ($fault) {
            'failed open' => false,
            'stop between records' => $boundary,
            'stop inside a record' => $boundary + 20,
            default => (int) $second[0]->endOffset - 1,
        };
        $cache = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
        if ($primed) {
            // Primed through the same path the interrupted read uses.
            $this->resolver(cache: $cache, sources: $this->scripted(ScriptedArchiveStream::serve($archive, []), $run))->resolve($first[0]);
        }
        $sources = $this->scripted(ScriptedArchiveStream::serve($archive, [$open => $readable]), $run);
        $logger = new TestLogger();
        try {
            $this->resolver(cache: $cache, logger: $logger, sources: $sources)->resolve($second[0]);
            $this->fail('An interrupted read cannot rebuild input.');
        } catch (CanonicalHistoryReadException $exception) {
            $this->assertStringContainsString(\sprintf('of %d bytes', $second[0]->endOffset - ($primed ? $this->lineStartingBefore($run, (int) $first[0]->endOffset) : 0)), $exception->getMessage());
            $this->assertStringContainsString('failed open' === $fault ? 'Failed to open stream' : 'read', $exception->getMessage());
        }
        $this->assertSame($open, ScriptedArchiveStream::opens(), 'The interrupted pass ends the replay.');
        $this->assertSame([], $logger->records, 'A failed read is neither resolved nor replayed cold.');

        $retried = $this->resolver(cache: $cache, logger: $logger, sources: $sources)->resolve($second[0]);
        $this->assertSame($this->typed($second[1]), $this->typed($retried->messages));
        $this->assertSame([$primed ? 'warm' : 'cold'], $this->modes($logger));
    }

    /** @return iterable<string, array{bool, int, string}> */
    public static function interruptedReads(): iterable
    {
        foreach (['cold planning pass' => [false, 2], 'cold reducer pass' => [false, 4], 'warm scan' => [true, 2]] as $pass => [$primed, $open]) {
            foreach (['failed open', 'stop between records', 'stop inside a record', 'stop before the final newline'] as $fault) {
                yield $pass.', '.$fault => [$primed, $open, $fault];
            }
        }
    }

    /** The reader's own exception keeps its message and stays transient in either cold pass. */
    public function testReaderExceptionDuringAPassIsRetried(): void
    {
        [$run, $first] = $this->threeTurns();
        foreach ([2, 4] as $open) {
            $sources = $this->scripted(ScriptedArchiveStream::serve($this->archive($run), [$open => true]), $run);
            try {
                $this->resolver(sources: $sources)->resolve($first[0]);
                $this->fail('An interrupted read cannot rebuild input.');
            } catch (CanonicalHistoryReadException $exception) {
                $this->assertStringContainsString('Cannot inspect canonical reader cut.', $exception->getMessage());
            }
            $this->assertSame($open, ScriptedArchiveStream::opens());
            $this->assertSame($this->typed($first[1]), $this->typed($this->resolver(sources: $sources)->resolve($first[0])->messages));
        }
    }

    /** The referenced end must be the newline that ends the start record itself. */
    public function testReferenceMustEndExactlyAfterItsStartRecord(): void
    {
        [$run, $first, $second] = $this->threeTurns();
        $archive = $this->archive($run);
        $original = (string) file_get_contents($archive);
        $end = (int) $second[0]->endOffset;
        $major = explode('.', SchemaVersion::CURRENT, 2)[0];
        $skipped = '{"schema_version":"'.((int) $major + 1).'.0","seq":999}'."\n";
        $ends = ['before the newline' => [$end - 1, $original], 'after a skipped record' => [$end + \strlen($skipped), substr($original, 0, $end).$skipped.substr($original, $end)]];
        foreach ($ends as $name => [$offset, $bytes]) {
            foreach ([false, true] as $primed) {
                $cache = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
                $logger = new TestLogger();
                $resolver = $this->resolver(cache: $cache, logger: $logger);
                if ($primed) {
                    $resolver->resolve($first[0]);
                }
                file_put_contents($archive, $bytes);
                try {
                    $resolver->resolve(new ExecuteLlmStepReference($run, $second[0]->turnNo(), $second[0]->stepId(), 1, $second[0]->idempotencyKey(), $second[0]->toolsRef, 1, $second[0]->digest, $second[0]->startSeq, $offset));
                    $this->fail($name.': input was rebuilt.');
                } catch (LlmInputReferenceRefusedException $exception) {
                    $this->assertStringContainsString('start record', $exception->getMessage(), $name);
                } finally {
                    file_put_contents($archive, $original);
                }
                $this->assertSame($primed, \in_array('invalid_suffix', array_column(array_column($logger->records, 'context'), 'reason'), true), $name);
            }
        }
    }

    /**
     * The archive keeps its inode and size when an earlier prompt is edited in
     * place. Redelivery at the cached cut reads the prefix again and refuses.
     * A later cut reads only the appended suffix: the edit stays unnoticed, and
     * the digest proves the input is still the one the owner prepared.
     */
    public function testEditedPrefixIsRefusedAtTheCachedCut(): void
    {
        [$run, , $second, $third] = $this->threeTurns();
        $archive = $this->archive($run);
        $original = (string) file_get_contents($archive);
        $before = $this->identity($run);
        $cache = new LlmInputReplayCache(1 << 24, 8, 1 << 23);
        $logger = new TestLogger();
        $resolver = $this->resolver(cache: $cache, logger: $logger);
        $resolver->resolve($second[0]);

        file_put_contents($archive, str_replace('Q1_PROMPT', 'Q1_PROMPX', $original));
        $this->assertSame($before, $this->identity($run));
        try {
            $resolver->resolve($second[0]);
            $this->fail('An edited prefix cannot rebuild input.');
        } catch (LlmInputReferenceRefusedException $exception) {
            $this->assertStringContainsString('does not match the digest', $exception->getMessage());
        }
        $this->assertSame($this->typed($third[1]), $this->typed($resolver->resolve($third[0])->messages));
        $this->assertSame(['cold', 'warm'], $this->modes($logger));

        file_put_contents($archive, substr($original, 0, (int) $second[0]->endOffset - 1));
        $this->assertSame($before['inode'], $this->identity($run)['inode']);
        foreach ([$second[0], $third[0]] as $reference) {
            try {
                $resolver->resolve($reference);
                $this->fail('A truncated archive cannot rebuild input.');
            } catch (LlmInputReferenceRefusedException $exception) {
                $this->assertStringContainsString('ends before the referenced start record', $exception->getMessage());
            }
        }
    }

    /**
     * Messenger owns the retries. Only when they run out does the user learn
     * the read error, once, and the interrupted step stays open for /repair.
     */
    public function testExhaustedRetriesShowTheReadErrorAndLeaveTheStepToRepair(): void
    {
        $this->installScriptedPlatform();
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('unreadable history');
        $container->get(InProcessAgentSessionClient::class)->start(new StartRunRequest('Q1_PROMPT', $run));
        $this->pump(dropLlm: true);
        /** @var InMemoryTransport $llm */
        $llm = $container->get('messenger.transport.llm');
        $envelope = $llm->getSent()[0];
        $reference = $envelope->getMessage();
        $this->assertInstanceOf(ExecuteLlmStepReference::class, $reference);
        $before = $container->get(EventStoreInterface::class)->allFor($run);
        $sink = $container->get(InMemoryRuntimeEventSink::class);
        iterator_to_array($sink->drain($run));
        $manifest = $this->archive($run).'.append.pending.json';
        $this->assertStringStartsWith($this->isolatedCwd().'/', $manifest);
        file_put_contents($manifest, '{}');

        $attempts = 0;
        do {
            $llm->reset();
            ++$attempts;
            try {
                $container->get('agent.execution.bus')->dispatch($envelope->with(new ReceivedStamp('llm')));
                $this->fail('An unreadable archive cannot rebuild input.');
            } catch (HandlerFailedException $exception) {
                $container->get('event_dispatcher')->dispatch(new WorkerMessageFailedEvent($exception->getEnvelope(), 'llm', $exception));
            }
            $retry = $llm->getSent()[0] ?? null;
            $notifications = iterator_to_array($sink->drain($run), false);
            $this->assertCount(null === $retry ? 1 : 0, $notifications, 'attempt '.$attempts);
            $envelope = $retry ?? $envelope;
            $this->assertEquals($reference, $envelope->getMessage(), 'The same reference is retried.');
        } while (null !== $retry);
        $this->assertSame(4, $attempts);
        $payload = $notifications[0]->payload;
        $this->assertSame([RuntimeEventTypeEnum::ModelNotification->value, 0, 'error', 'transcript'], [$notifications[0]->type, $notifications[0]->seq, $payload['severity'], $payload['delivery']]);
        $this->assertStringContainsString('Canonical history cannot be read for the LLM input: Invalid canonical append manifest.', $payload['text']);
        $this->assertStringContainsString('/repair', $payload['text']);
        $this->assertNull($this->provided, 'No provider was called.');
        $this->assertSame([], iterator_to_array($container->get('messenger.transport.run_control')->get(), false), 'No result ends the step.');

        unlink($manifest);
        $this->assertEquals($before, $container->get(EventStoreInterface::class)->allFor($run));
        $container->get(ActiveRunContextInterface::class)->release($run);
        $bus = $container->get('agent.command.bus');
        $result = $bus->dispatch($bus->dispatch(new RepairSession($run, true, 'repair-unreadable'))->with(new ReceivedStamp('run_control')))->last(HandledStamp::class)?->getResult();
        $this->assertSame(1, $result?->activeOperationsRedriven);
        $this->assertEquals([$reference], array_map(static fn (Envelope $sent): object => $sent->getMessage(), $llm->getSent()));
    }

    public function testArchiveReplacedDuringReplayIsRetriedNotRefused(): void
    {
        [$run, , $second] = $this->threeTurns();
        $archive = $this->archive($run);
        $this->assertStringStartsWith($this->isolatedCwd().'/', $archive);
        $resolver = $this->resolver(1);
        $main = EventLoop::getSuspension();
        // Registered before the Fiber starts, so it runs while the Fiber is suspended mid-replay.
        EventLoop::defer(static fn () => $main->resume());
        $replay = async(static fn () => $resolver->resolve($second[0]));
        $main->suspend();
        copy($archive, $archive.'.copy');
        rename($archive.'.copy', $archive);

        try {
            $replay->await();
            $this->fail('Replay must notice the replaced archive.');
        } catch (LlmInputReferenceRefusedException $exception) {
            $this->fail('A replaced archive is transient: '.$exception->getMessage());
        } catch (CanonicalHistoryReadException $exception) {
            $this->assertSame('Canonical history was replaced while the LLM input was replayed.', $exception->getMessage());
        }
        $this->assertSame($this->typed($second[1]), $this->typed($this->resolver()->resolve($second[0])->messages), 'The retry resolves against the new archive.');
    }

    /**
     * Startup replay skips a record of an incompatible schema major version, so
     * the owner's input never holds it; the reference replay skips it too.
     */
    public function testRecordOfAnIncompatibleSchemaIsSkippedAsStartupSkipsIt(): void
    {
        [$run] = $this->threeTurns();
        $container = self::getContainer();
        $archive = $this->archive($run);
        $original = (string) file_get_contents($archive);
        $lines = explode("\n", $original);
        $index = array_key_first(array_filter($lines, static fn (string $line): bool => str_contains($line, '"type":"agent_command_applied"') && str_contains($line, 'Q2_PROMPT')));
        $this->assertIsInt($index);
        $major = explode('.', SchemaVersion::CURRENT, 2)[0];
        $lines[$index] = str_replace('"schema_version":"'.$major.'.', '"schema_version":"'.((int) $major + 1).'.', $lines[$index], $count);
        $this->assertSame(1, $count);
        file_put_contents($archive, implode("\n", $lines));
        $container->get(ActiveRunContextInterface::class)->release($run);
        $container->get(InProcessAgentSessionClient::class)->send($run, new UserCommand(UserCommandTypeEnum::Message, 'Q4_PROMPT'));
        $this->pump(dropLlm: true);
        $sent = $container->get('messenger.transport.llm')->getSent();
        $reference = $sent[array_key_last($sent)]->getMessage();
        $this->assertInstanceOf(ExecuteLlmStepReference::class, $reference);
        $live = $container->get(ActiveRunContextInterface::class)->requireLoaded($run)->messages;
        $this->assertStringNotContainsString('Q2_PROMPT', $this->text($live));

        $this->assertSame($this->typed($live), $this->typed($this->resolver()->resolve($reference)->messages));
    }

    /** A failed archive read is retried, never refused. */
    public function testUnreadableArchiveIsRetriedNotRefused(): void
    {
        [$run, , $second] = $this->threeTurns();
        $archive = $this->archive($run);
        $this->assertStringStartsWith($this->isolatedCwd().'/', $archive);
        file_put_contents($archive.'.append.pending.json', '{}');

        try {
            $this->resolver()->resolve($second[0]);
            $this->fail('An unreadable archive cannot rebuild input.');
        } catch (LlmInputReferenceRefusedException $exception) {
            $this->fail('A failed read is transient: '.$exception->getMessage());
        } catch (CanonicalHistoryReadException $exception) {
            $this->assertSame('Canonical history cannot be read for the LLM input: Invalid canonical append manifest.', $exception->getMessage());
        } finally {
            unlink($archive.'.append.pending.json');
        }
        $this->assertSame($this->typed($second[1]), $this->typed($this->resolver()->resolve($second[0])->messages), 'The retry resolves once the archive is readable.');
    }

    public function testRepairRedrivesTheOriginalReferenceWithoutANewStartRecord(): void
    {
        $this->installScriptedPlatform();
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('lost reference');
        $container->get(InProcessAgentSessionClient::class)->start(new StartRunRequest('Q1_PROMPT', $run));
        $this->pump(dropLlm: true);
        /** @var InMemoryTransport $llm */
        $llm = $container->get('messenger.transport.llm');
        $lost = $llm->getSent()[0]->getMessage();
        $this->assertInstanceOf(ExecuteLlmStepReference::class, $lost);
        $events = $container->get(EventStoreInterface::class)->allFor($run);
        $llm->reset();
        $container->get(ActiveRunContextInterface::class)->release($run);

        $bus = $container->get('agent.command.bus');
        $result = $bus->dispatch($bus->dispatch(new RepairSession($run, true, 'repair-lost'))->with(new ReceivedStamp('run_control')))->last(HandledStamp::class)?->getResult();
        $this->assertNotNull($result);
        $this->assertSame(1, $result->activeOperationsRedriven);
        $sent = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $llm->getSent());
        $this->assertEquals([$lost], $sent, 'Repair sends the bound reference that was issued, not latest context.');
        $after = array_column($container->get(EventStoreInterface::class)->allFor($run), 'type');
        $this->assertSame(array_count_values(array_column($events, 'type'))['turn_advanced'], array_count_values($after)['turn_advanced']);
    }

    public function testRepairRefusesAStepWithMoreThanOneStartRecord(): void
    {
        $this->installScriptedPlatform();
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('duplicated start');
        $container->get(InProcessAgentSessionClient::class)->start(new StartRunRequest('Q1_PROMPT', $run));
        $this->pump(dropLlm: true);
        $container->get('messenger.transport.llm')->reset();
        $container->get(ActiveRunContextInterface::class)->release($run);
        $archive = $this->archive($run);
        $this->assertStringStartsWith($this->isolatedCwd().'/', $archive);
        $lines = explode("\n", rtrim((string) file_get_contents($archive), "\n"));
        $start = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, '"type":"turn_advanced"')))[0];
        $record = json_decode($start, true, flags: \JSON_THROW_ON_ERROR);
        $record['seq'] = json_decode($lines[array_key_last($lines)], true, flags: \JSON_THROW_ON_ERROR)['seq'] + 1;
        file_put_contents($archive, json_encode($record, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES)."\n", \FILE_APPEND);

        $bus = $container->get('agent.command.bus');
        $result = $bus->dispatch($bus->dispatch(new RepairSession($run, true, 'repair-duplicated'))->with(new ReceivedStamp('run_control')))->last(HandledStamp::class)?->getResult();
        $this->assertNotNull($result);
        $this->assertSame(SessionRepairRefusalReasonEnum::AmbiguousPendingWork, $result->refusalReason, (string) $result->message);
        $this->assertSame('Session repair refused: the current LLM step has more than one start record.', $result->message);
        $this->assertSame([], $container->get('messenger.transport.llm')->getSent());
    }

    /** @return array{ExecuteLlmStepReference, list<AgentMessage>} the issued reference and the owner's live input */
    private function continueAfterAbandonedLaunch(bool $restart): array
    {
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('abandoned launch');
        PreparedEventStoreSeeder::appendMany($container->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [self::message('user', 'U1')]]]),
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'one']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['step_id' => 'one', 'assistant_message' => self::message('assistant', 'A1')]),
            RunEvent::forAppend($run, 1, 'agent_end', ['reason' => 'completed']),
            RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'idempotency_key' => 'abandoned', 'message' => self::message('user', 'ABANDONED_LAUNCH')]),
        ]);
        $this->select($run, 1, 'select-answer');
        $this->assertContains('history_select', array_column(array_column($container->get(EventStoreInterface::class)->allFor($run), 'payload'), 'reason'));
        if ($restart) {
            $container->get(ActiveRunContextInterface::class)->release($run);
        }
        $container->get(InProcessAgentSessionClient::class)->send($run, new UserCommand(UserCommandTypeEnum::Message, 'NEXT_PROMPT'));
        $this->pump(dropLlm: true);
        $sent = $container->get('messenger.transport.llm')->getSent();
        $reference = $sent[array_key_last($sent)]->getMessage();
        $this->assertInstanceOf(ExecuteLlmStepReference::class, $reference);
        $this->assertSame($run, $reference->runId());

        return [$reference, $container->get(ActiveRunContextInterface::class)->requireLoaded($run)->messages];
    }

    /**
     * @return array{int, int, list<string>} the turns to select for the first and second edit, and text no edit may contain
     */
    private function seedLegacyBranches(string $run, string $fixture): array
    {
        $store = self::getContainer()->get(PreparedTransitionEventStoreInterface::class);
        $start = RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'llama_cpp_test/test', 'session' => []], 'messages' => [self::message('user', 'U1')]]]);
        if ('reordered' === $fixture) {
            PreparedEventStoreSeeder::appendMany($store, [
                $start,
                RunEvent::forAppend($run, 100, 'turn_advanced', ['turn_no' => 100, 'step_id' => 'one']),
                RunEvent::forAppend($run, 100, 'llm_step_completed', ['step_id' => 'one', 'assistant_message' => self::message('assistant', 'A1')]),
                RunEvent::forAppend($run, 100, 'agent_end', ['reason' => 'completed']),
                RunEvent::forAppend($run, 100, 'agent_command_applied', ['kind' => 'follow_up', 'message' => self::message('user', 'U2_STALE')]),
                RunEvent::forAppend($run, 80, 'turn_advanced', ['turn_no' => 80, 'step_id' => 'two']),
                RunEvent::forAppend($run, 80, 'llm_step_completed', ['step_id' => 'two', 'assistant_message' => self::message('assistant', 'A2_STALE')]),
                RunEvent::forAppend($run, 80, 'agent_end', ['reason' => 'completed']),
            ]);

            return [100, 100, ['U2_STALE', 'A2_STALE']];
        }
        PreparedEventStoreSeeder::appendMany($store, [
            $start,
            RunEvent::forAppend($run, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'one']),
            RunEvent::forAppend($run, 1, 'llm_step_completed', ['step_id' => 'one', 'assistant_message' => self::message('assistant', 'A1')]),
            RunEvent::forAppend($run, 1, 'agent_end', ['reason' => 'completed']),
            RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => self::message('user', 'U2_STALE')]),
            RunEvent::forAppend($run, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'two']),
            RunEvent::forAppend($run, 2, 'llm_step_completed', ['step_id' => 'two', 'assistant_message' => self::message('assistant', 'A2_STALE')]),
            RunEvent::forAppend($run, 2, 'agent_end', ['reason' => 'completed']),
            RunEvent::forAppend($run, 1, 'history_position_set', ['position_turn_no' => 1, 'reason' => 'history_select']),
            RunEvent::forAppend($run, 1, 'history_tail_discarded', ['after_turn_no' => 1, 'reason' => 'mutate_behind_tip']),
            RunEvent::forAppend($run, 1, 'agent_command_applied', ['kind' => 'follow_up', 'message' => self::message('user', 'U2_KEPT')]),
            RunEvent::forAppend($run, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'two-again']),
            RunEvent::forAppend($run, 2, 'llm_step_completed', ['step_id' => 'two-again', 'assistant_message' => self::message('assistant', 'A2_KEPT')]),
            RunEvent::forAppend($run, 2, 'agent_end', ['reason' => 'completed']),
        ]);

        return [2, 1, ['U2_STALE', 'A2_STALE']];
    }

    /** @return array{ExecuteLlmStepReference, list<AgentMessage>} */
    private function editAfterSelecting(string $run, int $turn, string $text): array
    {
        $this->select($run, $turn, 'select-'.$text);

        return $this->edit($run, $turn, $text);
    }

    private function select(string $run, int $turn, string $commandId): void
    {
        $bus = self::getContainer()->get('agent.command.bus');
        $reply = $bus->dispatch(new Envelope(new SelectHistoryEntry($run, $turn, $commandId, 'assistant'), [new ReceivedStamp('run_control')]))->last(HandledStamp::class)?->getResult();
        $this->assertInstanceOf(RuntimeEvent::class, $reply);
        $this->assertSame('run.history_position_changed', $reply->type, json_encode($reply->payload, \JSON_THROW_ON_ERROR));
    }

    /** @return array{ExecuteLlmStepReference, list<AgentMessage>} the issued reference and the owner's live input */
    private function edit(string $run, int $turn, string $text): array
    {
        $container = self::getContainer();
        $processor = $container->get(RunMessageProcessor::class);
        $processor->process('test', new ApplyCommand($run, $turn, 'edit-'.$text, 1, 'edit-'.$text, 'follow_up', ['message' => self::message('user', $text)]));
        $processor->process('test', new AdvanceRun($run, $turn, 'advance-'.$text, 1, 'advance-'.$text));
        $pending = iterator_to_array($container->get('messenger.transport.llm')->get(), false);
        $this->assertCount(1, $pending);
        $reference = $pending[0]->getMessage();
        $this->assertInstanceOf(ExecuteLlmStepReference::class, $reference);
        $this->assertTrue($reference->isBoundToCanonicalStartRecord());

        return [$reference, $container->get(ActiveRunContextInterface::class)->requireLoaded($run)->messages];
    }

    /** @return array{string, array{ExecuteLlmStepReference, list<AgentMessage>}, array{ExecuteLlmStepReference, list<AgentMessage>}, array{ExecuteLlmStepReference, list<AgentMessage>}} */
    private function threeTurns(): array
    {
        $this->installScriptedPlatform();
        $container = self::getContainer();
        $run = $container->get(HatfieldSessionStore::class)->createSession('three turns');
        $client = $container->get(InProcessAgentSessionClient::class);
        $client->start(new StartRunRequest('Q1_PROMPT', $run));
        $this->pump();
        foreach (['Q2_PROMPT', 'Q3_PROMPT'] as $prompt) {
            $client->send($run, new UserCommand(UserCommandTypeEnum::Message, $prompt));
            $this->pump();
        }
        $this->assertCount(3, $this->delivered);

        return [$run, ...$this->delivered];
    }

    private function resolver(int $yieldBytes = 262144, ?LlmInputReplayCache $cache = null, ?TestLogger $logger = null, ?RunHistorySourceProviderInterface $sources = null): CommittedLlmInputResolver
    {
        $container = self::getContainer();

        return new CommittedLlmInputResolver(
            $sources ?? $container->get(RunHistorySourceProviderInterface::class),
            $container->get(RunStateReducer::class),
            new LlmInputDigestCodec(),
            $cache ?? new LlmInputReplayCache(1 << 24, 8, 1 << 23),
            $logger ?? new TestLogger(),
            $yieldBytes,
        );
    }

    /** The run's own reader over another path. */
    private function scripted(string $path, string $run): RunHistorySourceProviderInterface
    {
        $source = new RunHistorySourceDTO(self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($run)->log, $path);
        $sources = $this->createStub(RunHistorySourceProviderInterface::class);
        $sources->method('historySource')->willReturn($source);

        return $sources;
    }

    /** @return list<string> */
    private function modes(TestLogger $logger): array
    {
        return array_column(array_column(array_values(array_filter($logger->records, static fn (array $record): bool => 'llm_input.reference_resolved' === $record['message'])), 'context'), 'mode');
    }

    private function installScriptedPlatform(): void
    {
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(function (ModelInvocationRequest $request): PlatformInvocationResult {
            $this->provided = $request->input->messages;

            return new PlatformInvocationResult(SymfonyAiTestMessages::assistantText('REPLY_'.++$this->replies), model: 'test/model-a');
        });
        $container = self::getContainer();
        $container->set(ExecuteLlmStepWorker::class, new ExecuteLlmStepWorker($container->get('agent.command.bus'), $platform, new RunTracer(new NullLogger()), new NullLogger()));
        $container->set(ExecuteCompactionStepWorker::class, new ExecuteCompactionStepWorker($container->get('agent.command.bus'), $platform, new RunTracer(new NullLogger()), new NullLogger()));
    }

    /** Consumes every in-memory transport in FIFO order until all are idle. */
    private function pump(bool $dropLlm = false): void
    {
        $container = self::getContainer();
        $routes = ['run_control' => 'agent.command.bus', 'llm' => 'agent.execution.bus', 'tool' => 'agent.execution.bus', 'agent' => 'agent.execution.bus'];
        for ($guard = 0; $guard < 200; ++$guard) {
            foreach ($routes as $name => $bus) {
                /** @var InMemoryTransport $transport */
                $transport = $container->get('messenger.transport.'.$name);
                foreach ($transport->get() as $envelope) {
                    $transport->ack($envelope);
                    if ($dropLlm && 'llm' === $name) {
                        continue 3;
                    }
                    $this->provided = null;
                    $handled = $container->get($bus)->dispatch($envelope->with(new ReceivedStamp($name)))->last(HandledStamp::class)?->getResult();
                    if ($handled instanceof RuntimeEvent && RuntimeEventTypeEnum::ProtocolError->value === $handled->type) {
                        $this->fail('Pipeline failed: '.json_encode($handled->payload));
                    }
                    $message = $envelope->getMessage();
                    if ($message instanceof ExecuteLlmStepReference) {
                        $this->assertNotNull($this->provided, 'The reference reached the provider.');
                        $this->delivered[] = [$message, $this->provided];
                    }
                    continue 3;
                }
            }

            return;
        }
        $this->fail('Pipeline did not settle.');
    }

    private function archive(string $run): string
    {
        return self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($run)->path;
    }

    /** @return array{device: int, inode: int, end_offset: int} */
    private function identity(string $run): array
    {
        $source = self::getContainer()->get(RunHistorySourceProviderInterface::class)->historySource($run);

        return $source->log->committedIdentity($source->path);
    }

    /** First byte of the line that ends at the given offset. */
    private function lineStartingBefore(string $run, int $end): int
    {
        $prefix = substr((string) file_get_contents($this->archive($run)), 0, $end - 1);
        $newline = strrpos($prefix, "\n");

        return false === $newline ? 0 : $newline + 1;
    }

    /** @param \Closure(string): string $change */
    private static function replaceLine(string $bytes, int $index, \Closure $change): string
    {
        $lines = explode("\n", $bytes);
        $lines[$index] = $change($lines[$index]);

        return implode("\n", $lines);
    }

    /** @param list<AgentMessage> $messages */
    private function text(array $messages): string
    {
        return json_encode(array_map(static fn (AgentMessage $message): array => $message->toArray(), $messages), \JSON_THROW_ON_ERROR);
    }

    /** @return array{role: string, content: list<array{type: string, text: string}>} */
    private static function message(string $role, string $text): array
    {
        return ['role' => $role, 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * Type-tagged, order-preserving value tree, so int/float, key order and
     * DateTime precision differences fail the comparison.
     */
    private function typed(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map($this->typed(...), $value),
            \is_float($value) => ['@float' => \sprintf('%.17g', $value)],
            $value instanceof \DateTimeInterface => ['@datetime' => $value->format('Y-m-d\TH:i:s.uP')],
            $value instanceof \UnitEnum => ['@enum' => $value::class.'::'.$value->name],
            \is_object($value) => ['@class' => $value::class] + array_map($this->typed(...), get_object_vars($value)),
            default => $value,
        };
    }
}
