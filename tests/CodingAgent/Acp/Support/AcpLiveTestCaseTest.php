<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * What the live scenarios read from the recording of a provider request, which needs no model to prove: the call the
 * model made is found by the keys a scenario names, whatever order the model wrote them in.
 */
final class AcpLiveTestCaseTest extends TestCase
{
    /** Two calls of a turn, as the model wrote their arguments: the first with its keys the other way round. */
    private const array REQUEST = ['messages' => [
        ['role' => 'assistant', 'tool_calls' => [[
            'function' => ['name' => 'bash', 'arguments' => '{"backgrounded":true,"command":"sleep 8"}'],
        ]]],
        ['role' => 'assistant', 'tool_calls' => [[
            'function' => ['name' => 'bash', 'arguments' => '{"command":"sleep 20","backgrounded":false}'],
        ]]],
    ]];

    /** The call is found by its keys and their values; it is returned as the model wrote it. */
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => true], ['bash', ['backgrounded' => true, 'command' => 'sleep 8']]])]
    #[TestWith([['backgrounded' => true, 'command' => 'sleep 8'], ['bash', ['backgrounded' => true, 'command' => 'sleep 8']]])]
    #[TestWith([['command' => 'sleep 8'], ['bash', ['backgrounded' => true, 'command' => 'sleep 8']]])]
    #[TestWith([['command' => 'sleep 20'], ['bash', ['command' => 'sleep 20', 'backgrounded' => false]]])]
    public function testACallIsFoundByTheKeysNamedWhateverOrderTheyWereWrittenIn(array $named, array $found): void
    {
        $this->assertSame($found, self::callMade(self::REQUEST, 'bash', $named));
    }

    /** Strictly: a value of another type, another value, a key the call lacks, or another tool finds nothing. */
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => 'true']])]
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => 1]])]
    #[TestWith([['command' => 'sleep 80', 'backgrounded' => true]])]
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => true, 'timeout' => 30]])]
    public function testACallIsNotFoundByArgumentsThatDifferInAnyNamedKey(array $named): void
    {
        $this->assertNull(self::callMade(self::REQUEST, 'bash', $named));
    }

    public function testACallIsNotFoundUnderAnotherTool(): void
    {
        $this->assertNull(self::callMade(self::REQUEST, 'read', ['command' => 'sleep 8']));
    }

    /**
     * The helpers of the live base are for its scenarios, which run under `castor test:acp-live` only. This reaches
     * one without a scenario.
     */
    private static function callMade(array $request, string $tool, array $named): ?array
    {
        $base = new class('helper') extends AcpLiveTestCase {
            public static function find(array $request, string $tool, array $named): ?array
            {
                return self::callMade($request, $tool, $named);
            }
        };

        return $base::find($request, $tool, $named);
    }
}
