<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Schema\SchemaVersion;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;

final class SessionRunEventStoreTest extends TestCase
{
    private string $projectDir = '';
    private SessionRunEventStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectDir = TestDirectoryIsolation::createOsTempDir('hatfield-session-eventstore');
        if (is_dir($this->projectDir)) {
            $this->rmDir($this->projectDir);
        }
        mkdir($this->projectDir, 0777, true);
        mkdir($this->projectDir.'/.hatfield/sessions', 0777, true);

        $this->store = $this->createStore();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (is_dir($this->projectDir)) {
            $this->rmDir($this->projectDir);
        }
    }

    public function testAllForReturnsEmptyForMissingRun(): void
    {
        $events = $this->store->allFor('nonexistent');
        $this->assertCount(0, $events);
    }

    public function testAppendAndRetrieveSingleEvent(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        $persisted = PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(
            runId: $runId,
            turnNo: 0,
            type: 'run_started',
            payload: ['prompt' => 'hello'],
        ));

        $events = $this->store->allFor($runId);
        $this->assertCount(1, $events);
        $this->assertSame($runId, $events[0]->runId);
        $this->assertSame($persisted->seq, $events[0]->seq);
        $this->assertSame(1, $events[0]->seq);
        $this->assertSame('run_started', $events[0]->type);
        $this->assertSame('hello', $events[0]->payload['prompt']);

        // Verify events.jsonl exists on disk
        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        $this->assertFileExists($eventsPath);
    }

    public function testAppendManyAndRetrieveSorted(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        $persisted = PreparedEventStoreSeeder::appendMany($this->store, [
            RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'tool_execution_end'),
            RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'),
            RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'tool_execution_start'),
        ]);

        $events = $this->store->allFor($runId);
        $this->assertCount(3, $events);

        $this->assertSame([1, 2, 3], array_map(static fn (RunEvent $e): int => $e->seq, $events));
        $this->assertSame(
            ['tool_execution_end', 'run_started', 'tool_execution_start'],
            array_map(static fn (RunEvent $e): string => $e->type, $persisted),
        );
        $this->assertSame('tool_execution_end', $events[0]->type);
        $this->assertSame('run_started', $events[1]->type);
        $this->assertSame('tool_execution_start', $events[2]->type);
    }

    public function testRangeForStreamsInclusiveOrderedBoundsAcrossHolesWithoutMaterializingAllFor(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'turn_advanced'));
        $this->store->allFor($runId);

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        file_put_contents($eventsPath, json_encode([
            'schema_version' => SchemaVersion::CURRENT,
            'run_id' => $runId,
            'seq' => 5,
            'turn_no' => 2,
            'type' => 'agent_end',
            'payload' => [],
            'ts' => '2026-01-01T00:00:00+00:00',
        ], \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);

        $events = iterator_to_array($this->store->rangeFor($runId, 2, 5));

        $this->assertSame([2, 5], array_map(static fn (RunEvent $event): int => $event->seq, $events));
        $this->assertSame(['turn_advanced', 'agent_end'], array_map(static fn (RunEvent $event): string => $event->type, $events));
    }

    public function testRangeForDoesNotReadMalformedRecordAfterRequestedRange(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'turn_advanced'));
        file_put_contents(
            $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl',
            "{\"partial\":\n",
            \FILE_APPEND,
        );

        $events = iterator_to_array($this->store->rangeFor($runId, 1, 1));

        $this->assertSame([1], array_map(static fn (RunEvent $event): int => $event->seq, $events));
    }

    public function testRangeForReturnsEmptyForInvalidRangeAndMissingRun(): void
    {
        $this->assertSame([], iterator_to_array($this->store->rangeFor('missing', 1, 1)));
        $this->assertSame([], iterator_to_array($this->store->rangeFor('missing', 0, 1)));
        $this->assertSame([], iterator_to_array($this->store->rangeFor('missing', 2, 1)));
    }

    public function testReadAfterSeqReadsOnlyNewestTailAndPreservesChronologicalSequenceHoles(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));

        $normalizer = new EventPayloadNormalizer();
        $path = "{$this->projectDir}/.hatfield/sessions/{$runId}/events.jsonl";
        mkdir(\dirname($path), 0775, true);
        file_put_contents($path, "{malformed older prefix}\n", \FILE_APPEND);
        foreach ([
            $normalizer->normalize($runId, 1, 0, 'run_started', []),
            $normalizer->normalize($runId, 4, 1, 'turn_advanced', ['turn_no' => 1]),
            $normalizer->normalize($runId, 9, 2, 'agent_end', []),
        ] as $line) {
            file_put_contents($path, json_encode($line, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
        }

        $tail = $this->store->readAfterSeq($runId, 1);

        $this->assertSame([4, 9], array_map(static fn (RunEvent $event): int => $event->seq, $tail));
    }

    public function testReadAfterSeqReadsLargeFileFromSingleTailChunkWithoutDecodingOldMalformedPrefix(): void
    {
        $runId = 'run-large-tail';
        $normalizer = new EventPayloadNormalizer();
        $path = "{$this->projectDir}/.hatfield/sessions/{$runId}/events.jsonl";
        mkdir(\dirname($path), 0775, true);

        $content = '';
        $malformedOffset = 0;
        $boundaryOffset = 0;
        for ($seq = 1; $seq <= 2000; ++$seq) {
            if (1001 === $seq) {
                $malformedOffset = \strlen($content);
                $content .= "{malformed older prefix}\n";
            }
            if (1997 === $seq) {
                $boundaryOffset = \strlen($content);
            }
            $content .= json_encode(
                $normalizer->normalize($runId, $seq, 1, 'turn_advanced', ['padding' => str_repeat('x', 300)]),
                \JSON_THROW_ON_ERROR,
            )."\n";
        }
        file_put_contents($path, $content);

        $this->assertGreaterThan(256 * 1024, $malformedOffset);
        $this->assertLessThanOrEqual(8192, \strlen($content) - $boundaryOffset);

        $tail = $this->store->readAfterSeq($runId, 1997);

        $this->assertSame([1998, 1999, 2000], array_map(static fn (RunEvent $event): int => $event->seq, $tail));
    }

    public function testReadAfterSeqSkipsTrailingIncompatibleSchemaButRejectsMalformedUnseenTail(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        $normalizer = new EventPayloadNormalizer();
        $path = "{$this->projectDir}/.hatfield/sessions/{$runId}/events.jsonl";
        mkdir(\dirname($path), 0775, true);
        file_put_contents($path, json_encode($normalizer->normalize($runId, 1, 0, 'run_started', []), \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
        file_put_contents($path, json_encode([
            'schema_version' => '999.0',
            'run_id' => $runId,
            'seq' => 2,
            'turn_no' => 1,
            'type' => 'future_event',
            'payload' => [],
        ], \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
        file_put_contents($path, json_encode($normalizer->normalize($runId, 3, 1, 'turn_advanced', ['turn_no' => 1]), \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);

        $this->assertSame([3], array_map(static fn (RunEvent $event): int => $event->seq, $this->store->readAfterSeq($runId, 1)));

        file_put_contents($path, "{malformed unseen tail}\n", \FILE_APPEND);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corrupt event JSONL line');
        $this->store->readAfterSeq($runId, 1);
    }

    public function testReadAfterSeqRejectsRunIdMismatch(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));

        $normalizer = new EventPayloadNormalizer();
        $path = "{$this->projectDir}/.hatfield/sessions/{$runId}/events.jsonl";
        mkdir(\dirname($path), 0775, true);
        $bad = $normalizer->normalize('other-run', 2, 0, 'run_started', []);
        file_put_contents($path, json_encode($bad, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('integrity error');
        $this->store->readAfterSeq($runId, 0);
    }

    public function testFirstAndLatestReadCanonicalHeadAndTail(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        $first = PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'));
        $last = PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'turn_advanced'));

        $this->assertSame($first->seq, $this->store->firstFor($runId)?->seq);
        $this->assertSame($last->seq, $this->store->latestSequenceFor($runId));
    }

    public function testLatestSequenceSkipsTrailingIncompatibleRecord(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        $last = PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'));
        file_put_contents($this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl', json_encode([
            'schema_version' => '999.0',
            'run_id' => $runId,
            'seq' => $last->seq + 1,
            'turn_no' => 1,
            'type' => 'future_event',
            'payload' => [],
        ], \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);

        $this->assertSame($last->seq, $this->store->latestSequenceFor($runId));
    }

    public function testReverseForReadsNewestRelevantTailBeforeLargePrefix(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        $path = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        mkdir(\dirname($path), 0777, true);
        file_put_contents($path, str_repeat("{\"ignored\":true}\n", 20000));
        file_put_contents($path, json_encode([
            'schema_version' => SchemaVersion::CURRENT,
            'run_id' => $runId,
            'seq' => 7,
            'turn_no' => 1,
            'type' => 'turn_advanced',
            'payload' => [],
            'ts' => '2026-01-01T00:00:00+00:00',
        ], \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);

        foreach ($this->store->reverseFor($runId) as $event) {
            $this->assertSame(7, $event->seq);
            break;
        }
    }

    public function testLatestSequenceRejectsTrailingPartialRecordLikeAllFor(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'));
        file_put_contents($this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl', '{"partial":', \FILE_APPEND);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not parseable as JSON');
        $this->store->latestSequenceFor($runId);
    }

    public function testEventsSurviveStoreRecreation(): void
    {
        // Simulate process restart: write events, create new store, read back
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(
            runId: $runId,
            turnNo: 0,
            type: 'agent_end',
            payload: [],
        ));

        // New store instance (simulates recreating services after restart)
        $newStore = $this->createStore();

        $events = $newStore->allFor($runId);
        $this->assertCount(1, $events, 'Events must survive store recreation');
        $this->assertSame('agent_end', $events[0]->type);
    }

    public function testEmbeddedRunIdMustMatchDirectory(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started'));

        // Tamper with the JSONL to have wrong runId
        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        $tampered = '{"schema_version":"1.0","run_id":"wrong-id","seq":1,"turn_no":0,"type":"run_started","payload":[]}'."\n";
        file_put_contents($eventsPath, $tampered);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('integrity error');
        $this->store->allFor($runId);
    }

    public function testRunIsolation(): void
    {
        // Events for different runs must not leak across
        $runA = 'run-'.bin2hex(random_bytes(2));
        $runB = 'run-'.bin2hex(random_bytes(2));

        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runA, turnNo: 0, type: 'run_started'));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runB, turnNo: 0, type: 'agent_end'));

        $eventsA = $this->store->allFor($runA);
        $eventsB = $this->store->allFor($runB);

        $this->assertCount(1, $eventsA);
        $this->assertSame('run_started', $eventsA[0]->type);
        $this->assertSame($runA, $eventsA[0]->runId);

        $this->assertCount(1, $eventsB);
        $this->assertSame('agent_end', $eventsB[0]->type);
        $this->assertSame($runB, $eventsB[0]->runId);
    }

    public function testCorruptJsonLineWithMissingRequiredFieldsThrows(): void
    {
        // Write a valid event then inject a corrupt line with no schema_version
        // and missing required fields — should throw, not silently skip.
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        // Append a corrupt line (missing required fields, no schema_version)
        file_put_contents($eventsPath, '{"run_id":"'.$runId.'","seq":null}'."\n", \FILE_APPEND);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corrupt event JSONL for run');
        $this->store->allFor($runId);
    }

    public function testCorruptJsonLineWithCompatibleSchemaAndMissingRequiredFieldsThrows(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        file_put_contents($eventsPath, '{"schema_version":"'.SchemaVersion::CURRENT.'","run_id":"'.$runId.'","seq":null}'."\n", \FILE_APPEND);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corrupt event JSONL for run');
        $this->store->allFor($runId);
    }

    public function testIncompatibleSchemaVersionIsSkippedWithDiagnosticPolicy(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        // Append an old-format event with incompatible schema version.
        file_put_contents($eventsPath, '{"schema_version":"0.1","run_id":"'.$runId.'","seq":2,"turn_no":1,"type":"old_event","payload":[]}'."\n", \FILE_APPEND);

        // Should succeed — incompatible schema follows the documented
        // compatibility policy and the original event is returned.
        $events = $this->store->allFor($runId);
        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]->seq);
        $this->assertSame('run_started', $events[0]->type);
        $this->assertSame([1], array_map(static fn (RunEvent $event): int => $event->seq, iterator_to_array($this->store->rangeFor($runId, 1, 2))));
    }

    public function testAllForSkipsIncompatibleSchemaOnEachRead(): void
    {
        $logger = new TestLogger();
        $store = $this->createStore($logger);
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: ['marker' => 'once']));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        file_put_contents(
            $eventsPath,
            '{"schema_version":"0.1","run_id":"'.$runId.'","seq":2,"turn_no":1,"type":"old_event","payload":[]}'."\n",
            \FILE_APPEND,
        );

        $first = $store->allFor($runId);
        $second = $store->allFor($runId);

        $this->assertCount(1, $first);
        $this->assertCount(1, $second);
        $this->assertSame('run_started', $first[0]->type);
        $this->assertSame('once', $first[0]->payload['marker']);
        $this->assertSame('run_started', $second[0]->type);

        $skipped = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'session.incompatible_schema_skipped' === ($record['context']['event_type'] ?? null),
        ));
        $this->assertCount(
            2,
            $skipped,
            'allFor must re-read and re-decode from disk on every call',
        );
        $this->assertSame(['warning', 'warning'], array_column($skipped, 'level'));
    }

    public function testNonAssociativeLineIsSkippedWithoutLoggingLineContent(): void
    {
        $logger = new TestLogger();
        $store = $this->createStore($logger);
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        file_put_contents($eventsPath, '"secret-session-content"'."\n", \FILE_APPEND);

        $this->assertSame([1], array_map(static fn (RunEvent $event): int => $event->seq, $store->allFor($runId)));

        $skipped = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'session.event_store.non_associative_line' === ($record['context']['event_type'] ?? null),
        ));
        $this->assertCount(1, $skipped);
        $this->assertSame('warning', $skipped[0]['level']);
        $this->assertSame($runId, $skipped[0]['context']['run_id']);
        $this->assertSame('session.event_store', $skipped[0]['context']['component']);
        $this->assertStringNotContainsString('secret-session-content', json_encode($skipped[0], \JSON_THROW_ON_ERROR));
    }

    public function testCorruptLineExceptionDoesNotContainLineContent(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        file_put_contents($eventsPath, '{"run_id":"'.$runId.'","seq":null,"secret":"secret-session-content"}'."\n", \FILE_APPEND);

        try {
            $this->store->allFor($runId);
            $this->fail('Corrupt line must throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Corrupt event JSONL for run', $e->getMessage());
            $this->assertStringNotContainsString('secret-session-content', $e->getMessage());
        }
    }

    public function testExternalAppendIsVisibleOnNextAllForEvenWithSameMtime(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $first = $this->store->allFor($runId);
        $this->assertCount(1, $first);

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        clearstatcache(true, $eventsPath);
        $mtime = filemtime($eventsPath);
        $this->assertNotFalse($mtime);

        $external = [
            'schema_version' => SchemaVersion::CURRENT,
            'run_id' => $runId,
            'seq' => 2,
            'turn_no' => 1,
            'type' => 'agent_end',
            'payload' => ['source' => 'external'],
            'ts' => '2026-01-01T00:00:00+00:00',
        ];
        file_put_contents($eventsPath, json_encode($external, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
        // Size change must invalidate even when mtime is forced equal (same-second append).
        touch($eventsPath, $mtime);

        $second = $this->store->allFor($runId);
        $this->assertCount(2, $second);
        $this->assertSame(['run_started', 'agent_end'], array_map(static fn (RunEvent $e): string => $e->type, $second));
        $this->assertSame('external', $second[1]->payload['source']);
    }

    public function testStoreOwnedAppendIsVisibleOnNextAllFor(): void
    {
        $runId = 'run-'.bin2hex(random_bytes(4));
        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 0, type: 'run_started', payload: []));

        $first = $this->store->allFor($runId);
        $this->assertCount(1, $first);

        PreparedEventStoreSeeder::append($this->store, RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'agent_end', payload: ['via' => 'store']));

        $second = $this->store->allFor($runId);
        $this->assertCount(2, $second);
        $this->assertSame(['run_started', 'agent_end'], array_map(static fn (RunEvent $e): string => $e->type, $second));
        $this->assertSame('store', $second[1]->payload['via']);
    }

    public function testPhysicalReadDiagnosticsDistinguishFullScanFromEarlyExit(): void
    {
        $logger = new TestLogger();
        $store = $this->createStore($logger);
        $runId = 'run-'.bin2hex(random_bytes(4));

        PreparedEventStoreSeeder::append($store, RunEvent::forAppend(runId: $runId, turnNo: 1, type: 'run_started', payload: ['n' => 1]));
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend(runId: $runId, turnNo: 2, type: 'turn_advanced', payload: ['n' => 2]));
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend(runId: $runId, turnNo: 3, type: 'agent_end', payload: ['n' => 3]));

        $eventsPath = $this->projectDir.'/.hatfield/sessions/'.$runId.'/events.jsonl';
        $archiveBytes = filesize($eventsPath);
        $this->assertNotFalse($archiveBytes);

        $all = $store->allFor($runId);
        $this->assertSame([1, 2, 3], array_map(static fn (RunEvent $event): int => $event->seq, $all));

        $range = iterator_to_array($store->rangeFor($runId, 1, 1));
        $this->assertSame([1], array_map(static fn (RunEvent $event): int => $event->seq, $range));

        $first = $store->firstFor($runId);
        $this->assertSame(1, $first?->seq);

        foreach ($store->reverseFor($runId) as $event) {
            $this->assertSame(3, $event->seq);
            break;
        }

        $physical = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'session.event_store.physical_read' === ($record['context']['event_type'] ?? null),
        ));
        $byMethod = [];
        foreach ($physical as $record) {
            $byMethod[$record['context']['method']] = $record['context'];
        }

        $this->assertArrayHasKey('allFor', $byMethod);
        $this->assertTrue($byMethod['allFor']['full_scan']);
        $this->assertFalse($byMethod['allFor']['early_exit']);
        $this->assertTrue($byMethod['allFor']['reached_eof']);
        $this->assertSame($archiveBytes, $byMethod['allFor']['archive_bytes_read']);
        $this->assertSame(3, $byMethod['allFor']['decoded_event_count']);

        $indexed = array_values(array_filter($logger->records, static fn (array $record): bool => 'sequence_range' === ($record['context']['read_reason'] ?? null)));
        $this->assertCount(1, $indexed);
        $this->assertFalse($indexed[0]['context']['full_scan']);
        $this->assertLessThan($archiveBytes, $indexed[0]['context']['archive_bytes_read']);
        $this->assertSame(1, $indexed[0]['context']['lines_yielded']);

        $this->assertArrayHasKey('firstFor', $byMethod);
        $this->assertTrue($byMethod['firstFor']['early_exit']);
        $this->assertFalse($byMethod['firstFor']['full_scan']);
        $this->assertSame(1, $byMethod['firstFor']['decoded_event_count']);

        $this->assertArrayHasKey('reverseFor', $byMethod);
        $this->assertTrue($byMethod['reverseFor']['early_exit']);
        $this->assertFalse($byMethod['reverseFor']['full_scan']);
        // Reverse early-stop may still fetch the whole small file in one chunk.
        $this->assertSame($archiveBytes, $byMethod['reverseFor']['archive_bytes_read']);
        $this->assertSame(1, $byMethod['reverseFor']['decoded_event_count']);
    }

    public function testAllForAvoidsWholeFileTextDuplicationUnderStrict128M(): void
    {
        $script = __DIR__.'/Fixtures/session-run-event-store-physical-read-memory.php';
        $probeDir = TestDirectoryIsolation::createProjectTempDir('eventstore-physical-read');
        TestDirectoryIsolation::createHatfieldTree($probeDir, withSessions: true);

        try {
            $prepare = $this->runPhysicalReadProbe($script, $probeDir, 'prepare');
            $this->assertSame(1800, $prepare['event_count']);
            $this->assertSame(60, $prepare['turn_count']);
            $this->assertGreaterThan(2_000_000, $prepare['archive_bytes']);

            $production = $this->runPhysicalReadProbe($script, $probeDir, 'allfor-production');
            $wholeFile = $this->runPhysicalReadProbe($script, $probeDir, 'allfor-wholefile-dup');
            $stream = $this->runPhysicalReadProbe($script, $probeDir, 'range-stream');

            foreach ([$production, $wholeFile, $stream] as $payload) {
                $this->assertSame(1800, $payload['decoded_count']);
                $this->assertSame($prepare['archive_bytes'], $payload['archive_bytes']);
                $this->assertSame($prepare['archive_bytes'] * ('range-stream' === $payload['mode'] ? 2 : 1) + $payload['presentation_bytes_read'], $payload['archive_bytes_read']);
                $this->assertTrue($payload['full_scan']);
                $this->assertFalse($payload['early_exit']);
                $this->assertLessThan(134217728, $payload['peak_after_bytes']);
            }

            $this->assertSame(1, $production['retained_first_seq']);
            $this->assertSame(1800, $production['retained_last_seq']);
            $this->assertSame(1, $wholeFile['retained_first_seq']);
            $this->assertSame(1800, $wholeFile['retained_last_seq']);
            $this->assertNull($stream['retained_first_seq']);

            $this->assertLessThan(
                $wholeFile['peak_delta_bytes'],
                $production['peak_delta_bytes'],
                \sprintf(
                    'production allFor must peak below whole-file text duplication counterfactual; production=%d wholefile=%d',
                    $production['peak_delta_bytes'],
                    $wholeFile['peak_delta_bytes'],
                ),
            );
            // Streaming consumer that does not retain the RunEvent list stays at/below allFor.
            $this->assertLessThanOrEqual(
                $production['peak_delta_bytes'],
                $stream['peak_delta_bytes'],
                \sprintf(
                    'streaming rangeFor consumer must not exceed production allFor peak; stream=%d allFor=%d',
                    $stream['peak_delta_bytes'],
                    $production['peak_delta_bytes'],
                ),
            );
        } finally {
            TestDirectoryIsolation::removeDirectory($probeDir);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runPhysicalReadProbe(string $script, string $probeDir, string $mode): array
    {
        $process = new Process(
            [\PHP_BINARY, '-d', 'memory_limit=128M', $script, $mode],
            cwd: \dirname(__DIR__, 3),
            env: [
                'HATFIELD_EVENTSTORE_PROBE_DIR' => $probeDir,
            ],
            timeout: 8.0,
        );
        $process->run();
        $this->assertTrue(
            $process->isSuccessful(),
            'mode='.$mode.' stderr='.$process->getErrorOutput().' stdout='.$process->getOutput(),
        );

        $payload = json_decode(trim($process->getOutput()), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame($mode, $payload['mode']);

        return $payload;
    }

    private function createStore(?LoggerInterface $logger = null): SessionRunEventStore
    {
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            cwd: $this->projectDir,
        );
        $hatfieldSessionStore = new HatfieldSessionStore(
            appConfig: $appConfig,
            entityManager: $this->createStub(EntityManagerInterface::class),
            dispatcher: new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

        return HistoryEventStoreFactory::create($hatfieldSessionStore, logger: $logger);
    }

    private function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir((string) $item);
            } else {
                unlink((string) $item);
            }
        }
        rmdir($dir);
    }
}
