<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Live;

use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpLiveTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use PHPUnit\Framework\Attributes\Group;

/**
 * Scenarios 1-8 of the acceptance suite (#956): what every client of `hatfield acp` sees first. Initialize, a
 * turn, the turns after it, a turn at work, a cancel, a session loaded by a new process, two sessions at once and
 * a client that leaves.
 *
 * The model is live (llama_cpp/flash): the scenarios assert what the protocol reports and what the model was
 * asked, never what it answered. Timeouts are safety caps only.
 */
#[Group('acp-live')]
final class AcpLiveBaseTest extends AcpLiveTestCase
{
    /** A turn that only answers, said in so many words: what the model made of it is asserted on the recording. */
    private const string ANSWER_PROMPT = 'Do not call any tools. Reply with exactly the single word: pong';

    private const string FIRST_PROMPT = 'Do not call any tools. Reply with exactly the single word: one';

    private const string SECOND_PROMPT = 'Do not call any tools. Reply with exactly the single word: two';

    private const string THIRD_PROMPT = 'Do not call any tools. Reply with exactly the single word: three';

    /** Scenario 1. */
    public function testInitializeAnswersTheProtocolAndOffersNoElicitationToAClientThatOfferedNone(): void
    {
        $this->startAgent(function ($connection, AcpTestClient $client): void {
            // initialize() ran before the scenario; its answer is what a second negotiation must repeat.
            $answer = $connection->initialize(new InitializeRequest(1))->await();

            $this->assertSame(1, $answer->protocolVersion);
            $this->assertNotNull($answer->agentCapabilities);
            $this->assertTrue($answer->agentCapabilities->loadSession);
            // The client offered no form elicitation: the agent asks for none.
            $this->assertNull($answer->agentCapabilities->promptCapabilities);
            $this->assertNull($answer->authMethods);
            $this->assertNotNull($answer->agentInfo);
            $this->assertSame('hatfield', $answer->agentInfo->name);

            // Nor a notice: the client said it cannot show one.
            $sessionId = $this->newSession($connection);
            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $this->assertNotContains(Notice::class, array_map(get_class(...), $client->updatesFor($sessionId)));
        }, new ClientCapabilities());
    }

    /** Scenario 2. */
    public function testAPromptTurnStreamsWhatTheAgentSaysAndEndsWithEndTurn(): void
    {
        $this->startAgent(function ($connection, AcpTestClient $client): void {
            $sessionId = $this->newSession($connection);

            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ANSWER_PROMPT)]))->await();

            $this->assertSame('end_turn', $this->stopReason($response));
            $messages = self::agentMessages($client->updatesFor($sessionId));
            $this->assertNotEmpty($messages, 'The turn reported no agent message chunk.');
            $this->assertNotSame('', implode('', $messages), 'The agent message of the turn is empty.');
            // Every report of the turn went to the session it was prompted in.
            $this->assertSame([$sessionId], array_values(array_unique($client->reportedSessionIds())));
        });

        // The turn reached the model the agent was started with, and it asked what the client asked.
        $requests = $this->providerRequests();
        $this->assertNotEmpty($requests, 'The turn made no request to the model. '.$this->whatTheAgentReported());
        $this->assertSame(['flash'], array_values(array_unique(array_column($requests, 'model'))));
        $questions = self::userMessages($requests[0]);
        $this->assertSame(self::ANSWER_PROMPT, $questions[\count($questions) - 1]);
    }

    /** Scenario 3. */
    public function testFollowUpPromptsEndTheSameWayAndTheModelIsGivenTheConversationSoFar(): void
    {
        $prompts = [self::FIRST_PROMPT, self::SECOND_PROMPT, self::THIRD_PROMPT];

        $this->startAgent(function ($connection) use ($prompts): void {
            $sessionId = $this->newSession($connection);

            foreach ($prompts as $prompt) {
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text($prompt)]))->await();
                $this->assertSame('end_turn', $this->stopReason($response), 'Prompt: '.$prompt);
            }
        });

        // The request of the last turn carries the conversation of the two before it: what was asked, in order,
        // and what was answered in between.
        $requests = $this->providerRequests();
        $last = $requests[\count($requests) - 1];
        $this->assertSame($prompts, \array_slice(self::userMessages($last), -3));
        $answers = array_filter(
            $last['messages'] ?? [],
            static fn (mixed $message): bool => \is_array($message) && 'assistant' === ($message['role'] ?? null),
        );
        $this->assertGreaterThanOrEqual(2, \count($answers));
    }

    /** Scenario 4. ACP exposes no steering and no queued follow-up: the prompt is refused, not applied. */
    public function testAPromptForARunningTurnIsRefusedAndTheRunningTurnIsNotAffected(): void
    {
        $later = 'Do not call any tools. Reply with exactly the single word: later';

        $this->startAgent(function ($connection, AcpTestClient $client) use ($later): void {
            $sessionId = $this->newSession($connection);
            [$turn] = $this->promptACommandThatRuns($connection, $client, $sessionId);

            $this->assertRpcError(
                static fn () => $connection->prompt(new PromptRequest($sessionId, [new Text($later)]))->await(),
                ErrorCode::InvalidParams,
                'is running and cannot take a prompt now.',
            );

            // The running turn is not affected: its command runs to the end, and it ends as any turn does.
            $response = $turn->await();
            $this->assertSame('end_turn', $this->stopReason($response));
            $this->assertSame(ToolCallStatus::Completed, self::lastToolUpdate($client->updatesFor($sessionId))->status);
        });

        // The turn that ran asked the model; the refused prompt reached it in no request.
        $requests = $this->providerRequests();
        $this->assertNotEmpty($requests);
        foreach ($requests as $request) {
            $this->assertNotContains($later, self::userMessages($request));
        }
    }

    /** Scenario 5. */
    public function testCancelAfterTheFirstReportEndsTheTurnAsCancelledAndTheSessionTakesANewPrompt(): void
    {
        $this->startAgent(function ($connection, AcpTestClient $client): void {
            $sessionId = $this->newSession($connection);
            [$turn, $running] = $this->promptACommandThatRuns($connection, $client, $sessionId);

            // The tool call was announced before any update for its id.
            $ofTheCall = array_values(array_filter(
                $client->updatesFor($sessionId),
                static fn (object $update): bool => ($update instanceof ToolCall || $update instanceof ToolCallUpdate)
                    && $running->toolCallId === $update->toolCallId,
            ));
            $this->assertNotEmpty($ofTheCall);
            $this->assertInstanceOf(ToolCall::class, $ofTheCall[0]);

            $connection->cancel(new CancelNotification($sessionId));

            $this->assertSame('cancelled', $this->stopReason($turn->await()));
            // The command did not run to its end.
            $last = self::lastToolUpdate($client->updatesFor($sessionId));
            $this->assertInstanceOf(ToolCallUpdate::class, $last);
            $this->assertSame($running->toolCallId, $last->toolCallId);
            $this->assertNotSame(ToolCallStatus::Completed, $last->status);

            // A cancelled turn does not end the session.
            $client->forgetUpdates();
            $again = $connection->prompt(new PromptRequest($sessionId, [new Text(self::THIRD_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($again));
            $this->assertNotSame('', implode('', self::agentMessages($client->updatesFor($sessionId))));
        });
    }

    /** Scenario 6. */
    public function testSessionLoadInANewProcessReplaysTheConversationAndTheSessionTakesAPrompt(): void
    {
        $prompts = [self::FIRST_PROMPT, self::SECOND_PROMPT];
        $sessionId = $this->startAgent(function ($connection) use ($prompts): string {
            $sessionId = $this->newSession($connection);
            foreach ($prompts as $prompt) {
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text($prompt)]))->await();
                $this->assertSame('end_turn', $this->stopReason($response), 'Prompt: '.$prompt);
            }

            return $sessionId;
        });

        $beforeTheLoad = \count($this->providerRequests());

        // A new process, as a client that opens its editor again: it loads the session the first one left.
        $this->startAgent(function ($connection, AcpTestClient $client) use ($sessionId, $prompts): void {
            $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();
            $replayed = $client->updatesFor($sessionId);

            // The conversation, in order: what was asked and what was answered, twice.
            $this->assertSame(
                [UserMessageChunk::class, AgentMessageChunk::class, UserMessageChunk::class, AgentMessageChunk::class],
                array_map(get_class(...), $replayed),
            );
            $this->assertSame($prompts, self::userPrompts($replayed));
            $this->assertNotSame('', implode('', self::agentMessages($replayed)), 'The replayed answers are empty.');

            // The loaded session takes a prompt, which is a turn of its own.
            $client->forgetUpdates();
            $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::THIRD_PROMPT)]))->await();
            $this->assertSame('end_turn', $this->stopReason($response));
            $this->assertNotSame('', implode('', self::agentMessages($client->updatesFor($sessionId))));
        });

        // The replay asked the model nothing: every request made since the load is one of the turn that followed it.
        $sinceTheLoad = \array_slice($this->providerRequests(), $beforeTheLoad);
        $this->assertNotEmpty($sinceTheLoad, 'The turn after the load asked the model nothing. '.$this->whatTheAgentReported());
        foreach ($sinceTheLoad as $request) {
            $this->assertContains(self::THIRD_PROMPT, self::userMessages($request));
        }
    }

    /** Scenario 7. */
    public function testTwoSessionsRunAtOnceAndNoReportOfOneNamesTheOther(): void
    {
        // One harmless command per session, named in its prompt. The arguments of the call the model makes for it
        // are told apart on the protocol; what the model says about it is not read.
        $commands = ['echo seven-alpha', 'echo seven-omega'];
        $prompts = array_map(static fn (string $command): string => 'Call the bash tool with the command `'.$command.'` and wait for it to finish. Do not run any other command. When it has finished, reply with the single word: done.', $commands);

        $this->startAgent(function ($connection, AcpTestClient $client) use ($commands, $prompts): void {
            $sessions = [$this->newSession($connection), $this->newSession($connection)];

            $turns = [
                $connection->prompt(new PromptRequest($sessions[0], [new Text($prompts[0])])),
                $connection->prompt(new PromptRequest($sessions[1], [new Text($prompts[1])])),
            ];
            // Awaited one by one: await() answers in the order the turns end, which is the model's.
            $this->assertSame('end_turn', $this->stopReason($turns[0]->await()));
            $this->assertSame('end_turn', $this->stopReason($turns[1]->await()));

            // Every report named one of the two sessions.
            $ids = array_values(array_unique($client->reportedSessionIds()));
            sort($ids);
            $expected = $sessions;
            sort($expected);
            $this->assertSame($expected, $ids);

            // Each session was reported the call of its own prompt, by the arguments of that call, and never the
            // call of the other.
            foreach ($sessions as $i => $sessionId) {
                $updates = $client->updatesFor($sessionId);
                $called = self::commandsCalled($updates);
                $seen = json_encode($called, \JSON_UNESCAPED_SLASHES);
                $this->assertContains($commands[$i], $called, "The session {$sessionId} was reported no call with its own command; its commands were {$seen}.");
                $this->assertNotContains($commands[1 - $i], $called, "The session {$sessionId} was reported the call of the other session; its commands were {$seen}.");
            }
        });

        // What the two controllers asked the model is not read: each records into the one cassette of the scenario
        // and rewrites it whole, so what it holds depends on which wrote last. The reports above are the scenario.
    }

    /** Scenario 8. */
    public function testAClientThatLeavesWhileATurnRunsMakesTheProcessExitByItselfAndLeavesNothingRunning(): void
    {
        $this->startAgent(function ($connection, AcpTestClient $client): void {
            $sessionId = $this->newSession($connection);
            [$turn] = $this->promptACommandThatRuns($connection, $client, $sessionId);
            // The answer of the turn never comes: the client is gone.
            $turn->ignore();
            // Its runtime is at work until the client is.
            $this->assertCount(1, $this->controllerProcesses());

            $this->disconnect();
        });
        // startAgent() asserted the exit code 0: the process ended by itself, neither aborted (134) nor killed.

        // It left no controller, no consumer and no command of the turn.
        $this->assertSame([], $this->controllerProcesses());
        $this->assertSame([], $this->processesOfTheRun());
    }

    /**
     * @param list<SessionUpdate> $updates
     *
     * @return list<string> The texts of the user message chunks, in order
     */
    private static function userPrompts(array $updates): array
    {
        return array_values(array_map(
            static fn (UserMessageChunk $chunk): string => $chunk->content->text,
            array_filter($updates, static fn ($update): bool => $update instanceof UserMessageChunk),
        ));
    }
}
