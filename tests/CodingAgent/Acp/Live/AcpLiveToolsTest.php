<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Live;

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\Boolean;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpLiveTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use Ineersa\CodingAgent\Tests\Support\CommandApprovalTestExtension;
use PHPUnit\Framework\Attributes\Group;

/**
 * Scenarios 9-15 and 17 of the acceptance suite (#956): a turn that needs the client or runs a command. An
 * approval, a question, more output than a tool may return, and a command that finishes in the background.
 *
 * The model is live (llama_cpp/flash): every prompt names the tool and its exact arguments. What the model then
 * made of it is asserted on the protocol and on the recording of what it was asked, never on what it answered.
 */
#[Group('acp-live')]
final class AcpLiveToolsTest extends AcpLiveTestCase
{
    private const string REMOVE_PROMPT = 'Call the bash tool with the command `rm -f probe.txt` and wait for it to finish. Do not run any other command. When it has finished, reply with the single word: removed.';

    private const string ASK_PROMPT = 'Call the ask_human tool with the question `Continue?` and kind `confirm`. When you have the answer, reply with the single word: done.';

    private const string CAP_PROMPT = 'Call the bash tool with the command `yes | head -c 30000` and wait for it to finish. Do not run any other command. When it has finished, reply with the single word: done.';

    /** The first command is backgrounded and ends while the second, which the turn waits for, still runs. */
    private const string BACKGROUND_PROMPT = 'Call the bash tool with the command `sleep 8` and backgrounded set to true. Then call the bash tool with the command `sleep 20` and wait for it to finish. Do not run any other command. When it has finished, reply with the single word: done.';

    protected function setUp(): void
    {
        $this->extraSettings['extensions']['enabled'] = [CommandApprovalTestExtension::class];

        parent::setUp();
    }

    /** Scenario 9. */
    public function testADestructiveCommandIsAskedAsAPermissionRequestAndRunsOnceAllowed(): void
    {
        $probe = $this->startAgent(function (ClientConnection $connection, AcpTestClient $client): string {
            $client->permissionAnswers[] = '✅ Allow';
            $probe = $this->tempDir.'/probe.txt';
            file_put_contents($probe, 'to be removed');
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::REMOVE_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $updates = $client->updatesFor($sessionId);

            // Asked before it ran, and asked about the first call of the turn.
            $this->assertNotEmpty($client->permissionRequests, 'The command was not asked for.');
            $request = $client->permissionRequests[0];
            $call = $this->theCall($updates, $request->toolCall->toolCallId);
            $calls = self::announcedCalls($updates);
            $this->assertSame($calls[0]->toolCallId, $call->toolCallId, 'The approval was not about the first call of the turn.');
            $this->assertSame(ToolKind::Execute, $call->kind);
            $this->assertSame($sessionId, $request->sessionId);
            $this->assertNotSame('', $request->toolCall->title);
            $this->assertSame(['✅ Allow', '❌ Deny'], array_map(static fn (PermissionOption $option): string => $option->optionId, $request->options));
            $this->assertSame([PermissionOptionKind::AllowOnce, PermissionOptionKind::RejectOnce], array_map(static fn (PermissionOption $option): PermissionOptionKind => $option->kind, $request->options));

            // Allowed: it ran to its end, and what it was asked to do is done.
            $this->assertSame(ToolCallStatus::Completed, self::lastUpdateOf($updates, $call->toolCallId)->status);
            $this->assertFileDoesNotExist($probe);

            return $probe;
        });

        $this->assertFileDoesNotExist($probe);
        // What was asked of it is what the prompt named.
        $requests = $this->providerRequests();
        $this->assertNotNull(
            self::callMade($requests[\count($requests) - 1], 'bash', ['command' => 'rm -f probe.txt']),
            'The model did not ask for the command the prompt named. '.$this->whatTheAgentReported(),
        );
    }

    /** Scenario 10. */
    public function testADestructiveCommandDoesNotRunOnceDeniedAndTheTurnEnds(): void
    {
        $this->assertTheCommandIsRefused(CommandApprovalTestExtension::DENY, CommandApprovalTestExtension::REASON_DENIED, 'was denied by the user.');
    }

    /** Scenario 11. */
    public function testADestructiveCommandIsRefusedWhenTheClientCancelsThePermissionRequestAndTheTurnEnds(): void
    {
        // No answer is scripted: the client cancels the request.
        $this->assertTheCommandIsRefused(null, CommandApprovalTestExtension::REASON_CANCELLED, 'was cancelled by the user.');
    }

    /** Scenario 12. */
    public function testAskHumanIsAskedAsAFormAndAnAcceptedAnswerEndsTheTurn(): void
    {
        $this->startAgent(function (ClientConnection $connection, AcpTestClient $client): void {
            $client->elicitationAnswers[] = new CreateElicitationResponse\Accept(content: ['answer' => true]);
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ASK_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $updates = $client->updatesFor($sessionId);
            $request = $this->theForm($client, $updates);

            // The answer is accepted: it is what the call that asked got.
            $this->assertSame('true', self::toolContent(self::lastUpdateOf($updates, $request->toolCallId)));
        });
    }

    /** Scenario 13. */
    public function testADeclinedQuestionEndsTheTurn(): void
    {
        $this->startAgent(function (ClientConnection $connection, AcpTestClient $client): void {
            $client->elicitationAnswers[] = new CreateElicitationResponse\Decline();
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ASK_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $updates = $client->updatesFor($sessionId);
            $request = $this->theForm($client, $updates);

            // Declined: the model got the cancellation, not an answer.
            $this->assertStringContainsString('Cancelled by user', self::toolContent(self::lastUpdateOf($updates, $request->toolCallId)));
        });
    }

    /** Scenario 14. */
    public function testAClientWithoutFormElicitationIsNotOfferedAskHuman(): void
    {
        $this->startAgent(function (ClientConnection $connection): void {
            $sessionId = $this->newSession($connection);
            $response = $connection->prompt(new PromptRequest($sessionId, [new Text('Do not call any tools. Reply with exactly the single word: pong')]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));
        }, new ClientCapabilities());

        $tools = self::offeredTools($this->providerRequests()[0]);
        $this->assertNotContains('ask_human', $tools);
        $this->assertContains('read', $tools);
        $this->assertContains('bash', $tools);
    }

    /** Scenario 15. */
    public function testOutputOverTheCapIsCappedForTheClientAndForAProcessThatLoadsTheSession(): void
    {
        $sessionId = $this->startAgent(function (ClientConnection $connection, AcpTestClient $client) use (&$capped): string {
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::CAP_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $updates = $client->updatesFor($sessionId);
            $calls = self::announcedCalls($updates);
            $this->assertNotEmpty($calls, 'The turn announced no tool call.');
            $capped = self::toolContent(self::lastUpdateOf($updates, $calls[0]->toolCallId));
            // The command printed 30000 characters; the client got the bound and where the whole output is.
            $this->assertStringContainsString('[Bash output truncated: 300', $capped);
            $this->assertStringContainsString('bytes > 20000-byte read bound]', $capped);
            $this->assertLessThan(25000, \strlen($capped));

            return $sessionId;
        });

        $this->startAgent(function (ClientConnection $connection, AcpTestClient $client) use ($sessionId, $capped): void {
            $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();

            $this->assertSame($capped, self::toolContent(self::lastToolUpdate($client->updatesFor($sessionId))));
        });
    }

    /** Scenario 17. */
    public function testABackgroundCommandEndsWhileTheTurnRunsAndTheTurnEnds(): void
    {
        $this->startAgent(function (ClientConnection $connection, AcpTestClient $client): void {
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::BACKGROUND_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $updates = $client->updatesFor($sessionId);

            // Every call of the turn, the one told to go to the background and the one the turn waited for, ended.
            $calls = self::announcedCalls($updates);
            $this->assertGreaterThanOrEqual(2, \count($calls), 'The turn announced fewer than two calls.');
            foreach ($calls as $call) {
                $this->assertSame(ToolCallStatus::Completed, self::lastUpdateOf($updates, $call->toolCallId)->status, "The call {$call->toolCallId} did not end as completed.");
            }
        });

        // The turn was still at work when the background command ended: its completion is in what the model was
        // asked next, inside this turn, before the answer that ended it. The first request has nothing of it.
        $requests = $this->providerRequests();
        $this->assertGreaterThan(1, \count($requests), 'The turn made one request only: the model called nothing. '.$this->whatTheAgentReported());
        $last = $requests[\count($requests) - 1];
        $this->assertNotNull(self::callMade($last, 'bash', ['command' => 'sleep 8', 'backgrounded' => true]), 'The model did not background the first command. '.$this->whatTheAgentReported());
        $this->assertNotNull(self::callMade($last, 'bash', ['command' => 'sleep 20']), 'The model did not run the second command in the foreground. '.$this->whatTheAgentReported());
        $this->assertSame([], self::userMessagesStartingWith($requests[0], '[BG_PROCESS_DONE]'));
        $notices = self::userMessagesStartingWith($last, '[BG_PROCESS_DONE]');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('Command: sleep 8', $notices[0]);
        $this->assertStringContainsString('finished (exit 0)', $notices[0]);
    }

    /**
     * Scenarios 10 and 11. The client answers every approval of the turn one way, or cancels it; what the model
     * makes of a refusal is its own, and a model that asks again after one is answered the same way: every call it
     * was asked about is refused for that one reason, and the turn ends.
     */
    private function assertTheCommandIsRefused(?string $answer, string $reason, string $message): void
    {
        $this->startAgent(function (ClientConnection $connection, AcpTestClient $client) use ($answer, $reason, $message): void {
            if (null !== $answer) {
                $client->standingPermissionAnswer = $answer;
            }
            $probe = $this->tempDir.'/probe.txt';
            file_put_contents($probe, 'to be removed');
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::REMOVE_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $this->assertNotEmpty($client->permissionRequests, 'The command was not asked for.');
            $updates = $client->updatesFor($sessionId);

            // Refused, not completed; what it says is the refusal itself, and the file is where it was.
            foreach ($client->permissionRequests as $request) {
                $last = self::lastUpdateOf($updates, $request->toolCall->toolCallId);
                $this->assertSame(ToolCallStatus::Failed, $last->status, "The refused call {$request->toolCall->toolCallId} was reported as completed.");
                $this->assertStringContainsString('reason: '.$reason, self::toolContent($last));
                $this->assertStringContainsString($message, self::toolContent($last));
            }
            $this->assertFileExists($probe);
        });
    }

    /**
     * The first question of the turn, asked as a form about a call the session announced: a confirmation, so a
     * single boolean answer.
     */
    private function theForm(AcpTestClient $client, array $updates): Form
    {
        $this->assertNotEmpty($client->elicitationRequests, 'The model asked nothing.');
        $request = $client->elicitationRequests[0];
        $this->assertInstanceOf(Form::class, $request);
        $this->theCall($updates, $request->toolCallId);
        $this->assertSame('Continue?', $request->message);
        $this->assertSame(['answer'], $request->requestedSchema->required);
        $this->assertInstanceOf(Boolean::class, $request->requestedSchema->properties['answer']);
        $this->assertSame([], $client->permissionRequests);

        return $request;
    }

    /**
     * The call as it was announced, which is the first report about its id: no update of a call comes before
     * the call itself.
     */
    private function theCall(array $updates, string $callId): ToolCall
    {
        foreach ($updates as $update) {
            if ($update instanceof ToolCallUpdate && $update->toolCallId === $callId) {
                $this->fail("An update of the call {$callId} came before the call was announced.");
            }
            if ($update instanceof ToolCall && $update->toolCallId === $callId) {
                return $update;
            }
        }

        $this->fail("No call {$callId} was announced.");
    }
}
