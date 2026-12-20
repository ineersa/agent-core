<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Domain\Message;

use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExecuteLlmStepReferenceTest extends TestCase
{
    public function testBindsOnceToTheRecordItMatches(): void
    {
        $reference = self::reference();
        $this->assertFalse($reference->isBoundToCanonicalStartRecord());
        $this->assertTrue($reference->isCanonicalStartRecord(self::record()));

        $bound = $reference->bindCanonicalStartRecord(7, 4096);
        $this->assertTrue($bound->isBoundToCanonicalStartRecord());
        $this->assertSame([7, 4096], [$bound->startSeq, $bound->endOffset]);
        $this->assertSame([$reference->runId(), $reference->idempotencyKey(), $reference->toolsRef, $reference->digest], [$bound->runId(), $bound->idempotencyKey(), $bound->toolsRef, $bound->digest]);
        $this->assertNull($reference->startSeq, 'Binding returns a new message.');
        $this->assertTrue($bound->isCanonicalStartRecord(self::record()));
        $this->assertFalse($bound->isCanonicalStartRecord(['seq' => 8] + self::record()), 'A bound reference matches only its own sequence.');

        $this->expectException(\LogicException::class);
        $bound->bindCanonicalStartRecord(8, 5000);
    }

    /** @param array<string, mixed> $record */
    #[DataProvider('otherRecords')]
    public function testMatchesNeverOnPositionAlone(array $record): void
    {
        $this->assertFalse(self::reference()->isCanonicalStartRecord($record));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherRecords(): iterable
    {
        $record = self::record();
        yield 'other type' => [['type' => 'history_position_set'] + $record];
        yield 'other run' => [['run_id' => 'run-2'] + $record];
        foreach (['operation_idempotency_key' => 'other', 'turn_no' => 4, 'step_id' => 'other', 'operation_attempt' => 2] as $field => $value) {
            yield 'other '.$field => [['payload' => [$field => $value] + $record['payload']] + $record];
        }
        yield 'other digest' => [['payload' => ['llm_input' => ['version' => 1, 'digest' => 'other', 'tools_ref' => 'toolset:run:run-1:turn:3']] + $record['payload']] + $record];
        yield 'other digest version' => [['payload' => ['llm_input' => ['version' => 2, 'digest' => 'abc', 'tools_ref' => 'toolset:run:run-1:turn:3']] + $record['payload']] + $record];
        yield 'other tools reference' => [['payload' => ['llm_input' => ['version' => 1, 'digest' => 'abc', 'tools_ref' => 'other']] + $record['payload']] + $record];
        yield 'no tools reference' => [['payload' => ['llm_input' => ['version' => 1, 'digest' => 'abc']] + $record['payload']] + $record];
        yield 'ineligible input' => [['payload' => ['llm_input' => ['version' => 1, 'ineligible' => 'non_array_object']] + $record['payload']] + $record];
        yield 'no recorded input' => [['payload' => array_diff_key($record['payload'], ['llm_input' => true])] + $record];
    }

    private static function reference(): ExecuteLlmStepReference
    {
        return new ExecuteLlmStepReference('run-1', 3, 'step-3', 1, 'key-3', 'toolset:run:run-1:turn:3', 1, 'abc');
    }

    /** @return array{type: string, run_id: string, seq: int, payload: array<string, mixed>} */
    private static function record(): array
    {
        return ['type' => 'turn_advanced', 'run_id' => 'run-1', 'seq' => 7, 'payload' => [
            'turn_no' => 3, 'step_id' => 'step-3', 'operation_attempt' => 1, 'operation_idempotency_key' => 'key-3', 'llm_input' => ['version' => 1, 'digest' => 'abc', 'tools_ref' => 'toolset:run:run-1:turn:3'],
        ]];
    }
}
