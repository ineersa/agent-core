<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\EnvVariable;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\McpCapabilities;
use Ineersa\AcpSdk\Schema\McpServer\Stdio;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionSystemPromptCapabilities;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UsageUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpProcessTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use Ineersa\CodingAgent\Tests\Support\ProcessEnvironmentProbe;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\Attributes\Group;

/**
 * `hatfield acp` driven the way an ACP client drives it: the command, the process and its sessions,
 * over the real pipes, with a controller tree per session and a cassette as the provider.
 *
 * Three scenario tests walk what only a process can prove. The main one: a session streams the tool
 * call of its prompt, calls the tool of a stdio MCP server its client gave, a cancel ends its turn,
 * and another process loads the stored session and continues it. The failure one: a provider error
 * the cassette refuses fails the run, the failed session refuses work with the original error until
 * the client loads it again, and the loaded session takes a prompt again. The one of an open session:
 * it is loaded while it is idle and during a turn, a close leaves none of its processes, and a
 * delete none of its files.
 *
 * No lower layer can prove the process, its protocol stream and the runtime it starts; the provider
 * is an HTTP fixture answering from a cassette. Timeouts are safety caps only. Everything this class
 * no longer walks is covered at the agent or kernel level, or by the live suite (`castor
 * test:acp-live`), which walks the same paths against a real model.
 */
#[Group('controller-replay')]
final class AcpCommandTest extends AcpProcessTestCase
{
    private const string READ_PROMPT = 'Read notes.txt and tell me what it says.';
    private const string READ_PROMPT_AGAIN = 'Read notes.txt once more and tell me what it says.';
    private const string HELD_PROMPT = 'Take your time.';
    private const string ECHO_PROMPT = 'Call the echo tool of the client server with the text "from the client", then tell me what it answered.';
    private const string CLIENT_SERVER = 'client-echo';

    protected function setUp(): void
    {
        parent::setUp();

        file_put_contents($this->tempDir.'/notes.txt', 'hello from notes');
        // A project may still have the setting of the removed code-mode runtime: it loads, and offers no such tool.
        $this->extraSettings['tools']['code_mode']['enabled'] = true;
    }

    public function testASessionStreamsItsToolCallItsTurnIsCancelledAndAnotherProcessLoadsAndContinuesIt(): void
    {
        // Tells the server the agent starts for the session from every other: nothing else carries it.
        $token = 'client-mcp-'.bin2hex(random_bytes(8));
        // The server holds the write end for its whole life, so the pipe ends when the server does.
        $serverPipe = $this->tempDir.'/server.fifo';
        $this->assertTrue(posix_mkfifo($serverPipe, 0600));
        $serverEnd = fopen($serverPipe, 'rn');
        $this->assertIsResource($serverEnd);
        $sessionId = $this->withCompletions('acp-main-path.json', fn (): string => $this->startAgent(
            function ($connection, AcpTestClient $client) use ($token, $serverPipe): string {
                // The negotiation a client repeats is what the agent advertises; a second initialize answers it again.
                $answer = $connection->initialize(new InitializeRequest(1))->await();
                self::assertSame(1, $answer->protocolVersion);
                self::assertNotNull($answer->agentCapabilities);
                self::assertTrue($answer->agentCapabilities->loadSession);
                // The two transports its MCP client has, for the servers a client gives a session.
                self::assertEquals(new McpCapabilities(http: true, sse: false), $answer->agentCapabilities->mcpCapabilities);
                // The client system prompt is offered in append mode alone: an empty object names no other mode.
                self::assertEquals(new SessionSystemPromptCapabilities(), $answer->agentCapabilities->sessionCapabilities?->systemPrompt);
                self::assertNull($answer->agentCapabilities->promptCapabilities);
                self::assertNull($answer->authMethods);
                self::assertNotNull($answer->agentInfo);
                self::assertSame('hatfield', $answer->agentInfo->name);
                self::assertNotSame('', $answer->agentInfo->version);
                self::assertSame(0, $client->notificationCount());

                // Every session runs in the project of the agent: a cwd outside it is refused before anything is created.
                $other = $this->tempDir.'/elsewhere';
                mkdir($other);
                self::assertRpcError(
                    static fn () => $connection->newSession(new NewSessionRequest(cwd: $other, mcpServers: []))->await(),
                    ErrorCode::InvalidParams,
                    'is not the project directory of this agent',
                );

                // The client gives the session a stdio server: a command Hatfield starts for it on the client's word.
                $sessionId = $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: [
                    new Stdio(
                        name: self::CLIENT_SERVER,
                        command: 'sh',
                        args: ['-c', 'exec 9>"$0"; exec "$@"', $serverPipe, \PHP_BINARY, ProjectDir::get().'/tests/CodingAgent/Mcp/Fixtures/stdio-echo-server.php'],
                        env: [new EnvVariable('CLIENT_ECHO_TOKEN', $token)],
                    ),
                ]))->await()->sessionId;

                // The turn streams: the call is announced, runs, completes with what it read, and the answer follows.
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                $updates = self::withoutContextUse($client->updatesFor($sessionId));

                $call = $updates[0];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame('call_acp_read', $call->toolCallId);
                self::assertSame('read', $call->title);
                self::assertSame(ToolKind::Read, $call->kind);
                self::assertSame(ToolCallStatus::Pending, $call->status);

                [$input, $completed] = self::ranToCompletion(self::toolUpdates($updates));
                self::assertSame(['path' => 'notes.txt'], $input->rawInput);
                self::assertSame('read: notes.txt', $input->title);
                self::assertStringContainsString('hello from notes', self::toolContent($completed));
                self::assertSame(self::toolContent($completed), $completed->rawOutput);

                self::assertSame('The note says: hello from notes.', self::agentText($updates));
                // The first prompt turned the draft into a stored session.
                self::assertFileExists($this->tempDir.'/.hatfield/sessions/'.$sessionId.'/events.jsonl');

                $client->forgetUpdates();
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::ECHO_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                $updates = self::withoutContextUse($client->updatesFor($sessionId));
                $call = self::lastToolUpdate($updates);
                self::assertSame('call_client_echo', $call->toolCallId);
                self::assertSame(ToolCallStatus::Completed, $call->status);
                self::assertSame('echo: from the client', self::toolContent($call));
                self::assertSame('The server echoed it.', self::agentText($updates));

                // The cassette repeats the tool call id: the next turn of the same session announces its calls anew.
                $client->forgetUpdates();
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                $updates = self::withoutContextUse($client->updatesFor($sessionId));
                self::assertInstanceOf(ToolCall::class, $updates[0]);
                self::assertSame('call_acp_read', $updates[0]->toolCallId);
                self::ranToCompletion(self::toolUpdates($updates));
                self::assertSame('The note says: hello from notes.', self::agentText($updates));

                // The cassette answers with a shell command that waits on the pipe of the project: the turn runs
                // until the pipe is opened or the turn is cancelled. A busy session refuses another prompt.
                $client->forgetUpdates();
                self::assertTrue(posix_mkfifo($this->tempDir.'/release.fifo', 0600));
                try {
                    $turn = $connection->prompt(new PromptRequest($sessionId, [new Text(self::HELD_PROMPT)]));
                    // The command of the cassette is running: nothing but the pipe or a cancel ends it.
                    $started = $client->awaitUpdate(
                        $sessionId,
                        static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate
                            && ToolCallStatus::InProgress === $update->status,
                    );
                    self::assertSame('call_acp_wait', $started->toolCallId);

                    self::assertRpcError(
                        static fn () => $connection->prompt(new PromptRequest($sessionId, [new Text('Once more.')]))->await(),
                        ErrorCode::InvalidParams,
                        'is running and cannot take a prompt now.',
                    );
                    $connection->cancel(new CancelNotification($sessionId));

                    self::assertSame('cancelled', self::stopReason($turn->await()));
                    $updates = self::withoutContextUse($client->updatesFor($sessionId));
                    $call = $updates[0];
                    self::assertInstanceOf(ToolCall::class, $call);
                    self::assertSame('bash', $call->title);
                    self::assertSame(ToolKind::Execute, $call->kind);
                    // The command is known once the arguments are: it titles their update.
                    self::assertContains(
                        'bash: read -r release < release.fifo',
                        array_map(static fn (ToolCallUpdate $update): mixed => $update->title, self::toolUpdates($updates)),
                    );
                    self::assertSame(ToolCallStatus::Failed, self::lastToolUpdate($updates)->status);
                    self::assertSame([], self::agentMessages($updates));
                } finally {
                    // Whatever became of the command, nothing may stay blocked on the pipe.
                    $this->releaseBlockedToolCall();
                }

                return $sessionId;
            },
        ));

        // The server the client gave ended with the agent that started it, and nothing the session wrote keeps
        // the value the client gave it: not its history, its catalog, a log, a setting or a database. The queue of
        // the session is left out: the servers cross to the process that connects them on it, as every command does.
        $this->awaitNoProcessCarrying($token, $serverEnd);
        $this->assertNoFileKeepsTheToken($token);

        // A second process attaches to the stored session the first one left: the load replays the conversation,
        // and the session takes the prompt that continues it.
        $this->withCompletions('acp-read-then-answer-again.json', function () use ($sessionId): void {
            $this->startAgent(function ($connection, AcpTestClient $client) use ($sessionId): void {
                $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();
                $replayed = $client->updatesFor($sessionId);

                self::assertInstanceOf(UserMessageChunk::class, $replayed[0]);
                self::assertSame(self::READ_PROMPT, $replayed[0]->content->text);
                // What the first process ran is replayed from the store: the read call completed, and a stored
                // assistant message is one block.
                $calls = array_values(array_filter($replayed, static fn (SessionUpdate $update): bool => $update instanceof ToolCall));
                self::assertNotEmpty($calls);
                self::assertSame('call_acp_read', $calls[0]->toolCallId);
                self::assertSame(['path' => 'notes.txt'], $calls[0]->rawInput);
                self::assertSame(ToolCallStatus::Completed, $calls[0]->status);
                self::assertContains('The note says: hello from notes.', self::agentMessages($replayed));

                // The turn that continues the session is the model's own: another tool call, another answer.
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT_AGAIN)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                $live = self::withoutContextUse(\array_slice($client->updatesFor($sessionId), \count($replayed)));
                $call = $live[0];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame('call_acp_read_again', $call->toolCallId);
                self::assertSame(ToolCallStatus::Pending, $call->status);
                self::ranToCompletion(self::toolUpdates($live));
                self::assertSame('Once more, the note says: hello from notes.', self::agentText($live));
            });
        });

        // Three turns of the first process and the turn of the second: each asked the model for the user's message,
        // then for the tool's result; the cancelled turn asked once and no more. The turn that called the server the
        // client gave was offered its tool, and that server answered.
        $requests = $this->completionRequests();
        $this->assertSame(
            ['user', 'tool', 'user', 'tool', 'user', 'tool', 'user', 'user', 'tool'],
            array_column($requests, 'role'),
        );
        $this->assertContains('client-echo_echo', $requests[0]['tools'], 'Discovery must finish before the first provider request');
        $this->assertNotContains('client-echo_echo', $requests[7]['tools'], 'The next client did not supply this server');
        $this->assertContains('client-echo_echo', $requests[2]['tools'], 'The session was offered the tool of its server');
        $this->assertStringContainsString('echo: from the client', $requests[3]['content'], 'The tool was called on the server the client gave');

        // The project still has the setting of the removed code mode. No request of either process was offered such
        // a tool: the session the first process started and the one the second process loaded have their tools
        // directly.
        foreach ($requests as $request) {
            $this->assertNotContains('code_mode', $request['tools'], 'A session was offered the tool of code mode.');
        }
        $this->assertContains('edit', $requests[0]['tools'], 'The session that was started was not offered the edit tool directly.');
        $this->assertContains('edit', $requests[7]['tools'], 'The session that was loaded was not offered the edit tool directly.');
    }

    public function testAnOpenSessionIsLoadedAgainIdleAndDuringATurnAndAClosedOneLeavesNoRuntimeAndIsLoadedAgainAndDeleted(): void
    {
        $this->withCompletions('acp-main-path.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $sessionId = $this->newSession($connection);
                $load = fn () => $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();
                $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();
                $controllers = $this->controllerProcesses();
                self::assertCount(1, $controllers);

                // Idle: the whole conversation again, on the runtime that runs.
                $client->forgetUpdates();
                $load();
                $conversation = $client->updatesFor($sessionId);
                self::assertInstanceOf(UserMessageChunk::class, $conversation[0]);
                // The context use of the last answer ends the replay, before the load is answered.
                self::assertEquals(new UsageUpdate(48, 32768), array_pop($conversation));
                self::assertSame(['The note says: hello from notes.'], self::agentMessages($conversation));

                // During a turn: what is stored, with the call that runs in progress, and the turn goes on.
                self::assertTrue(posix_mkfifo($this->tempDir.'/release.fifo', 0600));
                try {
                    $turn = $connection->prompt(new PromptRequest($sessionId, [new Text(self::HELD_PROMPT)]));
                    // Awaited last: a scenario that fails before it reports its own failure.
                    $turn->ignore();
                    $running = static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate && ToolCallStatus::InProgress === $update->status;
                    $client->awaitUpdate($sessionId, $running);
                    // The arguments come from another worker than the start, in either order.
                    $client->awaitUpdate($sessionId, static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate
                        && 'call_acp_wait' === $update->toolCallId && null !== $update->title);
                    $client->forgetUpdates();
                    $load();
                    $replayed = self::withoutContextUse($client->updatesFor($sessionId));
                    self::assertEquals($conversation, \array_slice($replayed, 0, \count($conversation)));
                    $call = $replayed[\count($replayed) - 1];
                    self::assertInstanceOf(ToolCall::class, $call);
                    self::assertSame('call_acp_wait', $call->toolCallId);
                    self::assertSame(ToolCallStatus::InProgress, $call->status);
                    self::assertSame($controllers, $this->controllerProcesses());

                    // Closed during the turn: its prompt is cancelled, and nothing of the session runs once it is answered.
                    $connection->closeSession(new CloseSessionRequest($sessionId))->await();
                    self::assertSame([], $this->controllerProcesses());
                    self::assertSame('cancelled', self::stopReason($turn->await()));
                } finally {
                    $this->releaseBlockedToolCall();
                }
                $connection->closeSession(new CloseSessionRequest($sessionId))->await();

                $load();
                $client->forgetUpdates();
                self::assertSame('end_turn', self::stopReason($connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await()));
                self::assertSame('The note says: hello from notes.', self::agentText($client->updatesFor($sessionId)));

                // Deleted while it is open: neither a process nor a file of it is left, and it is not found anymore.
                self::assertDirectoryExists($this->tempDir.'/.hatfield/sessions/'.$sessionId);
                $connection->deleteSession(new DeleteSessionRequest($sessionId))->await();
                self::assertSame([], $this->controllerProcesses());
                self::assertDirectoryDoesNotExist($this->tempDir.'/.hatfield/sessions/'.$sessionId);
                self::assertRpcError($load, ErrorCode::ResourceNotFound, \sprintf('No resumable session "%s".', $sessionId));
            });
        });
    }

    public function testAProviderErrorFailsTheRunAndTheSessionIsLoadedAgainInTheSameProcessAndTakesAPrompt(): void
    {
        $this->withCompletions('acp-main-path.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                // A session that is not there is refused before anything of it is created.
                self::assertRpcError(
                    static fn () => $connection->prompt(new PromptRequest('acp-no-such-session', [new Text('Hello.')]))->await(),
                    ErrorCode::ResourceNotFound,
                    'Session not found: "acp-no-such-session".',
                );

                $sessionId = $this->newSession($connection);
                $prompt = static fn (): PromptRequest => new PromptRequest($sessionId, [new Text('A prompt no cassette interaction covers.')]);

                // The fixture refuses the request of the provider it cannot answer.
                // The runtime retries it five times before the run fails.
                $refusal = 'HTTP 410: Unexpected response code 410: [invalid_request_error]: No cassette interaction ends with a user message containing: A prompt no cassette interaction covers.';
                self::assertRpcError(static fn () => $connection->prompt($prompt())->await(), ErrorCode::InternalError, $refusal);
                // The session failed: it refuses the prompt itself, and the runtime is not asked.
                self::assertRpcError(static fn () => $connection->prompt($prompt())->await(), ErrorCode::InternalError, $refusal);
                // A change of its options too, with the same error.
                self::assertRpcError(
                    static fn () => $connection->setSessionConfigOption(new ValueId(sessionId: $sessionId, configId: 'model', value: 'llama_cpp_test/test'))->await(),
                    ErrorCode::InternalError,
                    $refusal,
                );

                // The client loads the failed session again — in this same process: the failed session is replaced,
                // and the prompt that follows starts a turn that reaches the provider and is answered.
                $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();
                $client->forgetUpdates();

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                $updates = self::withoutContextUse($client->updatesFor($sessionId));
                $call = $updates[0];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame('call_acp_read', $call->toolCallId);
                self::assertSame(ToolCallStatus::Completed, self::lastToolUpdate($updates)->status);
                self::assertSame('The note says: hello from notes.', self::agentText($updates));
            });
        });

        // The six attempts of the failed turn and the one of the turn after the load reached the provider; the
        // prompt the failed session refused itself did not.
        $this->assertSame(
            ['user', 'user', 'user', 'user', 'user', 'user', 'user', 'tool'],
            array_column($this->completionRequests(), 'role'),
        );
    }

    /**
     * A tool call that ran sends its arguments once, and in_progress before completed.
     *
     * The arguments come from the LLM worker and the start from the tool worker, so either may arrive first.
     *
     * @param list<ToolCallUpdate> $updates
     *
     * @return array{ToolCallUpdate, ToolCallUpdate} the update with the arguments, and the completed one
     */
    private static function ranToCompletion(array $updates): array
    {
        $input = array_values(array_filter($updates, static fn (ToolCallUpdate $update): bool => null === $update->status));
        $states = array_values(array_filter($updates, static fn (ToolCallUpdate $update): bool => null !== $update->status));
        self::assertCount(1, $input);
        self::assertSame(
            [ToolCallStatus::InProgress, ToolCallStatus::Completed],
            array_map(static fn (ToolCallUpdate $update): ?ToolCallStatus => $update->status, $states),
        );

        return [$input[0], $states[1]];
    }

    /**
     * Waits for the server to be gone once the agent is. The SDK stops the shell it started a stdio server
     * through; the server under it ends once it reads the end of its input, which is not synchronous with that.
     *
     * @param resource $serverEnd
     */
    private function awaitNoProcessCarrying(string $token, $serverEnd): void
    {
        $read = [$serverEnd];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 5), 'The server the client gave outlived the agent');
        fclose($serverEnd);
        $this->assertSame([], ProcessEnvironmentProbe::pidsCarrying('CLIENT_ECHO_TOKEN', $token), 'The server the client gave outlived the agent');
    }

    private function assertNoFileKeepsTheToken(string $token): void
    {
        $keeping = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if (!$file->isFile() || str_starts_with($file->getFilename(), 'messenger-queue.sqlite')) {
                continue;
            }
            if (str_contains((string) @file_get_contents($file->getPathname()), $token)) {
                $keeping[] = substr($file->getPathname(), \strlen($this->tempDir));
            }
        }

        $this->assertSame([], $keeping, 'A value the client gave its server was kept');
    }
}
