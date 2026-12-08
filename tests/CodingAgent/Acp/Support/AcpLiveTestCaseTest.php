<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolCallUpdate as PermissionToolCall;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * What the live base reads and what it reports when one of its assertions fails, which needs no model to prove: a
 * call is found by the keys a scenario names, whatever order the model wrote them in, and a failure says how the
 * turn ended and what the agent reported.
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

    protected function setUp(): void
    {
        // How the turns ended is kept from one scenario to the next, and these are not scenarios.
        AcpLiveBaseWithoutScenario::forgetTheTurnEnds();
    }

    /** The call is found by its keys and their values; it is returned as the model wrote it. */
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => true], ['bash', ['backgrounded' => true, 'command' => 'sleep 8']]])]
    #[TestWith([['backgrounded' => true, 'command' => 'sleep 8'], ['bash', ['backgrounded' => true, 'command' => 'sleep 8']]])]
    #[TestWith([['command' => 'sleep 8'], ['bash', ['backgrounded' => true, 'command' => 'sleep 8']]])]
    #[TestWith([['command' => 'sleep 20'], ['bash', ['command' => 'sleep 20', 'backgrounded' => false]]])]
    public function testACallIsFoundByTheKeysNamedWhateverOrderTheyWereWrittenIn(array $named, array $found): void
    {
        $this->assertSame($found, AcpLiveBaseWithoutScenario::callOf(self::REQUEST, 'bash', $named));
    }

    /** Strictly: a value of another type, another value, a key the call lacks, or another tool finds nothing. */
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => 'true']])]
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => 1]])]
    #[TestWith([['command' => 'sleep 80', 'backgrounded' => true]])]
    #[TestWith([['command' => 'sleep 8', 'backgrounded' => true, 'timeout' => 30]])]
    public function testACallIsNotFoundByArgumentsThatDifferInAnyNamedKey(array $named): void
    {
        $this->assertNull(AcpLiveBaseWithoutScenario::callOf(self::REQUEST, 'bash', $named));
    }

    public function testACallIsNotFoundUnderAnotherTool(): void
    {
        $this->assertNull(AcpLiveBaseWithoutScenario::callOf(self::REQUEST, 'read', ['command' => 'sleep 8']));
    }

    /**
     * The report says how the turns ended, what each session reported call by call, what it asked of the client and
     * what the assistant said: a failure about what the model did can then be read without a recording.
     */
    public function testTheReportSaysHowTheTurnsEndedAndWhatTheAgentReported(): void
    {
        $this->assertSame('end_turn', AcpLiveBaseWithoutScenario::howTheTurnEnded(new PromptResponse(StopReason::EndTurn)));
        $this->assertSame('cancelled', AcpLiveBaseWithoutScenario::howTheTurnEnded(new PromptResponse('cancelled')));

        $report = (new AcpLiveBaseWithoutScenario('helper'))->reportOf(self::clientThatReportedACall());

        $this->assertSame(
            "How the turns ended: end_turn, cancelled.\n"
            ."Session 1, the session reported ToolCall, ToolCallUpdate, AgentMessageChunk.\n"
            ."    call a1 announced: \"bash: rm -f probe.txt\"\n"
            ."    call a1 failed: \"denied: true reason: safeguard_denied\"\n"
            ."    the assistant said: \"The file is still there.\"\n"
            .'Approvals asked: bash: rm -f probe.txt; questions asked: none',
            $report,
        );
    }

    /** Before any turn ended, or with nothing reported, the report says that and invents nothing. */
    public function testTheReportSaysWhenNoTurnHadEndedAndNothingWasReported(): void
    {
        $base = new AcpLiveBaseWithoutScenario('helper');

        // An agent that was started and said nothing.
        $expected = "How the turns ended: no turn was read to its end.\nApprovals asked: none; questions asked: none";
        $this->assertSame($expected, $base->reportOf(new AcpTestClient()));
        // No agent was started.
        $this->assertSame('How the turns ended: no turn was read to its end.', $base->reportOf(null));
    }

    /** A long text is quoted in part, on one line: enough to know what it says. */
    public function testALongTextIsQuotedInPartOnOneLine(): void
    {
        $client = new AcpTestClient();
        $client->sessionUpdate(new SessionNotification(sessionId: '1', update: new AgentMessageChunk(content: new Text("I cannot\nremove the file.\n".str_repeat('x', 400)))));

        $report = (new AcpLiveBaseWithoutScenario('helper'))->reportOf($client);

        // 300 characters of it, on one line, then three dots.
        $said = 'I cannot remove the file. ';
        $this->assertStringContainsString("\n    the assistant said: \"".$said.str_repeat('x', 300 - \strlen($said))."...\"\n", $report);
    }

    /** The failure of an assertion made while the agent was started carries the report after its own message. */
    public function testAFailureCarriesTheReportAfterItsMessage(): void
    {
        $client = self::clientThatReportedACall();
        $failure = new AssertionFailedError('The command was not asked for.');
        AcpLiveBaseWithoutScenario::howTheTurnEnded(new PromptResponse(StopReason::EndTurn));
        $base = new AcpLiveBaseWithoutScenario('helper');

        $reported = $base->failureWithReport($failure, $client);

        $this->assertSame('The command was not asked for.'."\n".$base->reportOf($client), $reported->getMessage());
        $this->assertSame($failure, $reported->getPrevious());
    }

    /** What an agent reported: a call that was refused, an approval asked for it, and what the assistant said. */
    private static function clientThatReportedACall(): AcpTestClient
    {
        $client = new AcpTestClient();
        $client->permissionRequests[] = new RequestPermissionRequest(
            sessionId: '1',
            toolCall: new PermissionToolCall(toolCallId: 'a1', title: 'bash: rm -f probe.txt'),
            options: [],
        );
        foreach ([
            new ToolCall(toolCallId: 'a1', title: 'bash: rm -f probe.txt'),
            new ToolCallUpdate(toolCallId: 'a1', status: ToolCallStatus::Failed, content: [new Content(content: new Text("denied: true\nreason: safeguard_denied"))]),
            new AgentMessageChunk(content: new Text('The file is still there.')),
        ] as $update) {
            $client->sessionUpdate(new SessionNotification(sessionId: '1', update: $update));
        }

        return $client;
    }
}
