<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\HatfieldExt\Hatfield360\EventSchema;
use PHPUnit\Framework\TestCase;

final class EventSchemaTest extends TestCase
{
    public function testContextAndModelBounds(): void
    {
        $snapshot = ['provider' => 'hatfield', 'turn' => null, 'attention' => null, 'activeSubagents' => null, 'backgroundScripts' => null, 'tool' => null];
        foreach ([null, ['usedTokens' => 0, 'windowTokens' => null], ['usedTokens' => 9_007_199_254_740_991, 'windowTokens' => 9_007_199_254_740_991]] as $context) {
            $this->assertTrue(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['context' => $context]));
        }
        foreach ([[], ['usedTokens' => 0], ['usedTokens' => 0, 'windowTokens' => null, 'extra' => true], ['usedTokens' => -1, 'windowTokens' => null], ['usedTokens' => 9_007_199_254_740_992, 'windowTokens' => null], ['usedTokens' => 0.5, 'windowTokens' => null], ['usedTokens' => '0', 'windowTokens' => null], ['usedTokens' => 1, 'windowTokens' => 0], ['usedTokens' => 1, 'windowTokens' => 9_007_199_254_740_992]] as $context) {
            $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['context' => $context]));
        }
        foreach ([null, '', str_repeat('🦊', 200)] as $model) {
            $this->assertTrue(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['model' => $model]));
        }
        foreach ([1, str_repeat('🦊', 201), "\xED\xA0\x80"] as $model) {
            $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['model' => $model]));
        }
        foreach ([null, 'x', 'high', str_repeat('🦊', 64)] as $reasoning) {
            $this->assertTrue(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['reasoning' => $reasoning]));
        }
        foreach (['', 1, str_repeat('🦊', 65), "\xED\xA0\x80"] as $reasoning) {
            $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['reasoning' => $reasoning]));
        }
    }

    public function testWorkerFramesValidateBoundedTextAndUnavailableFields(): void
    {
        $text = ['text' => str_repeat('😀', 4000), 'totalLength' => 4001, 'truncated' => true];
        $turn = ['turnId' => 'turn', 'reason' => 'failed', 'pendingWork' => null, 'response' => $text, 'cancelledBy' => null, 'error' => null];
        $this->assertTrue(EventSchema::accepts('turn.ended', 's', 2, 1, $turn));
        foreach ([['truncated' => false], ['totalLength' => 3999], ['text' => str_repeat('😀', 4001)], ['extra' => true]] as $invalid) {
            $this->assertFalse(EventSchema::accepts('turn.ended', 's', 2, 1, ['response' => array_replace($text, $invalid)] + $turn));
        }
        $this->assertTrue(EventSchema::accepts('worker.capabilities', 's', 2, 1, ['events' => ['turn.ended', 'input.requested']]));
        foreach ([['unknown'], ['turn.ended', 'turn.ended'], [new \stdClass()]] as $events) {
            $this->assertFalse(EventSchema::accepts('worker.capabilities', 's', 2, 1, ['events' => $events]));
        }
        $this->assertTrue(EventSchema::accepts('session.ended', 's', 2, 1, ['reason' => null, 'error' => $text]));
        $this->assertTrue(EventSchema::accepts('input.requested', 's', 2, 1, ['requestId' => 'r', 'inputType' => 'question', 'tool' => null, 'prompt' => null]));
        $this->assertTrue(EventSchema::accepts('input.resolved', 's', 3, 1, ['requestId' => 'r']));
    }

    public function testScheduleAndTriggerBounds(): void
    {
        $snapshot = ['provider' => 'hatfield', 'turn' => ['id' => 't', 'status' => 'completed', 'trigger' => 'schedule'], 'attention' => null, 'activeSubagents' => 0, 'backgroundScripts' => 0, 'tool' => null];
        $entry = ['id' => 'abc', 'label' => str_repeat('🙂', 64), 'recurring' => true, 'nextRunAt' => null];
        $entries = array_map(static fn (int $i): array => ['id' => (string) $i] + $entry, range(1, 16));
        foreach ([null, [], $entries, [['nextRunAt' => 0] + $entry]] as $schedules) {
            $this->assertTrue(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['schedules' => $schedules]));
        }
        $missingTime = $entry;
        unset($missingTime['nextRunAt']);
        foreach ([
            [$entry, ...$entries], [$entry, $entry], [$missingTime], ['abc' => $entry],
            [['id' => 'a/b'] + $entry], [['label' => str_repeat('🙂', 65)] + $entry],
            [['label' => "\xED\xA0\x80"] + $entry], [['recurring' => 1] + $entry],
            [['nextRunAt' => -1] + $entry], [['nextRunAt' => 0.5] + $entry],
            [['nextRunAt' => 9_007_199_254_740_992] + $entry], [$entry + ['arguments' => []]],
        ] as $schedules) {
            $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, $snapshot + ['schedules' => $schedules]));
        }
        foreach ([null, 'child'] as $trigger) {
            $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, ['turn' => ['trigger' => $trigger] + $snapshot['turn']] + $snapshot));
        }
        $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, ['turn' => $snapshot['turn'] + ['identity' => 'abc']] + $snapshot));
        $this->assertTrue(EventSchema::accepts('session.snapshot', 's', 1, 1, ['turn' => $snapshot['turn'] + ['response' => str_repeat('🦊', 2000)]] + $snapshot));
        foreach ([str_repeat('a', 2001), 1, null] as $response) {
            $this->assertFalse(EventSchema::accepts('session.snapshot', 's', 1, 1, ['turn' => $snapshot['turn'] + ['response' => $response]] + $snapshot));
        }
    }
}
