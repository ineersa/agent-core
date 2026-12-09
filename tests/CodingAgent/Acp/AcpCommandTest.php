<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp;

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Image;
use Ineersa\AcpSdk\Schema\ContentBlock\ResourceLink;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\Boolean;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SessionSystemPromptCapabilities;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ConfigOptionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolKind;
use Ineersa\CodingAgent\Runtime\Controller\ControllerSessionOwnerLockStore;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpConfigOptions;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpProcessTestCase;
use Ineersa\CodingAgent\Tests\Acp\Support\AcpTestClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Lock\Lock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Yaml\Yaml;

use function Amp\Future\await;

/**
 * `hatfield acp` driven the way an ACP client drives it: the command, the process and its sessions,
 * over the real pipes, with a controller tree per session and a cassette as the provider.
 *
 * No lower layer can prove the process, its protocol stream and the runtime it starts; the provider
 * is an HTTP fixture answering from a cassette. Timeouts are safety caps only.
 */
#[Group('controller-replay')]
final class AcpCommandTest extends AcpProcessTestCase
{
    private const string READ_PROMPT = 'Read notes.txt and tell me what it says.';
    private const string READ_PROMPT_AGAIN = 'Read notes.txt once more and tell me what it says.';
    private const string HELD_PROMPT = 'Take your time.';
    private const string CLIENT_SYSTEM_PROMPT = 'Answer in French, briefly.';
    private const string CLIENT_SYSTEM_PROMPT_AGAIN = 'Answer in German, briefly.';

    protected function setUp(): void
    {
        parent::setUp();

        file_put_contents($this->tempDir.'/notes.txt', 'hello from notes');
        mkdir($this->tempDir.'/scratch');
    }

    public function testInitializeAnswersTheNegotiatedProtocolAndTheAgentCapabilities(): void
    {
        $this->startAgent(static function ($connection, AcpTestClient $client): void {
            // initialize() ran before the scenario; its answer is what a second negotiation must repeat.
            $answer = $connection->initialize(new InitializeRequest(1))->await();

            self::assertSame(1, $answer->protocolVersion);
            self::assertNotNull($answer->agentCapabilities);
            self::assertTrue($answer->agentCapabilities->loadSession);
            // The client system prompt is offered in append mode alone: an empty object names no other mode.
            self::assertEquals(new SessionSystemPromptCapabilities(), $answer->agentCapabilities->sessionCapabilities?->systemPrompt);
            self::assertNull($answer->agentCapabilities->promptCapabilities);
            self::assertNull($answer->authMethods);
            self::assertNotNull($answer->agentInfo);
            self::assertSame('hatfield', $answer->agentInfo->name);
            self::assertNotSame('', $answer->agentInfo->version);
            self::assertSame(0, $client->notificationCount());
        });
    }

    public function testSessionNewRefusesAWorkingDirectoryThatIsNotTheProject(): void
    {
        $other = $this->tempDir.'/elsewhere';
        mkdir($other);

        $this->startAgent(function ($connection) use ($other): void {
            self::assertRpcError(
                static fn () => $connection->newSession(new NewSessionRequest(cwd: $other, mcpServers: []))->await(),
                ErrorCode::InvalidParams,
                'session/new cwd "'.$other.'" is not the project directory of this agent "'.$this->tempDir.'"; every session runs there.',
            );
        });
    }

    public function testASystemPromptTheAgentDoesNotTakeIsRefusedAndLeavesNoSessionBehind(): void
    {
        $sessions = $this->tempDir.'/.hatfield/sessions';
        $before = scandir($sessions) ?: [];
        $cwd = $this->tempDir;

        $this->startAgent(static function ($connection) use ($sessions, $before, $cwd): void {
            self::assertRpcError(
                static fn () => $connection->newSession(new NewSessionRequest(
                    cwd: $cwd,
                    mcpServers: [],
                    systemPrompt: new SystemPrompt(SystemPromptMode::Override, [new Text('Replace everything.')]),
                ))->await(),
                ErrorCode::InvalidParams,
                'systemPrompt.mode must be "append"',
            );
            // Refused before the session is looked up: an unknown session stays unknown to a load that is refused.
            self::assertRpcError(
                static fn () => $connection->loadSession(new LoadSessionRequest(
                    mcpServers: [],
                    cwd: $cwd,
                    sessionId: '1',
                    systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text('Answer briefly.'), new Image('aW1hZ2U=', 'image/png')]),
                ))->await(),
                ErrorCode::InvalidParams,
                'Unsupported systemPrompt block type "image" at position 1',
            );
            self::assertSame($before, scandir($sessions) ?: [], 'A refused system prompt left a session behind.');
        });
    }

    public function testPromptStreamsTheTurnAndEndsItWithEndTurn(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $sessionId = $this->newSession($connection);

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                $updates = $client->updatesFor($sessionId);

                $call = $updates[0];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame('call_acp_read', $call->toolCallId);
                self::assertSame('read', $call->title);
                self::assertSame(ToolKind::Read, $call->kind);
                self::assertSame(ToolCallStatus::Pending, $call->status);

                $toolUpdates = self::toolUpdates($updates);
                self::assertCount(3, $toolUpdates);
                self::assertSame(['path' => 'notes.txt'], $toolUpdates[0]->rawInput);
                self::assertSame('read: notes.txt', $toolUpdates[0]->title);
                self::assertSame(ToolCallStatus::InProgress, $toolUpdates[1]->status);
                self::assertSame(ToolCallStatus::Completed, $toolUpdates[2]->status);
                self::assertStringContainsString('hello from notes', self::toolContent($toolUpdates[2]));
                self::assertSame(self::toolContent($toolUpdates[2]), $toolUpdates[2]->rawOutput);

                self::assertSame(['The note says: ', 'hello from notes.'], self::agentMessages($updates));
                // The first prompt turned the draft into a stored session.
                self::assertFileExists($this->tempDir.'/.hatfield/sessions/'.$sessionId.'/events.jsonl');
            });
        });

        $requests = $this->completionRequests();
        $this->assertSame(['user', 'tool'], array_column($requests, 'role'));
        $this->assertSame(self::READ_PROMPT, $requests[0]['content']);
        $this->assertContains('ask_human', $requests[0]['tools']);
    }

    public function testALaterPromptContinuesTheSameSession(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $sessionId = $this->newSession($connection);
                $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();
                $client->forgetUpdates();

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                // The cassette repeats the tool call id: every turn announces its calls anew.
                $updates = $client->updatesFor($sessionId);
                self::assertInstanceOf(ToolCall::class, $updates[0]);
                self::assertSame(
                    [null, ToolCallStatus::InProgress, ToolCallStatus::Completed],
                    array_map(static fn (ToolCallUpdate $update): ?ToolCallStatus => $update->status, self::toolUpdates($updates)),
                );
                self::assertSame(['The note says: ', 'hello from notes.'], self::agentMessages($updates));
            });
        });

        $this->assertSame(['user', 'tool', 'user', 'tool'], array_column($this->completionRequests(), 'role'));
    }

    public function testFiveTurnsThatEachCallAToolUnderTheSameCallIdAllEnd(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $sessionId = $this->newSession($connection);

                for ($turn = 1; 5 >= $turn; ++$turn) {
                    $client->forgetUpdates();
                    $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                    // A turn whose tool result was dropped never ends and reaches the safety cap of the scenario. Whether two turns
                    // of this test get byte-identical results depends on the tool's duration, so the handler test is the
                    // deterministic proof and this is the proof that the whole path ends turn after turn.
                    $label = 'turn '.$turn;
                    self::assertSame('end_turn', self::stopReason($response), $label);
                    $updates = $client->updatesFor($sessionId);
                    self::assertInstanceOf(ToolCall::class, $updates[0], $label);
                    self::assertSame('call_acp_read', $updates[0]->toolCallId, $label);
                    self::assertSame(ToolCallStatus::Completed, self::toolUpdates($updates)[2]->status, $label);
                    self::assertSame(['The note says: ', 'hello from notes.'], self::agentMessages($updates), $label);
                }
            });
        });

        $this->assertSame(['user', 'tool', 'user', 'tool', 'user', 'tool', 'user', 'tool', 'user', 'tool'], array_column($this->completionRequests(), 'role'));
    }

    public function testLoadSessionReplaysTheStoredConversationAndContinuesIt(): void
    {
        $sessionId = $this->withCompletions('acp-read-then-answer.json', fn (): string => $this->startAgent(
            function ($connection): string {
                $sessionId = $this->newSession($connection);
                $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                return $sessionId;
            },
        ));
        // A second process attaches to the stored session the first one left.
        $this->withCompletions('acp-read-then-answer-again.json', function () use ($sessionId): void {
            $this->startAgent(function ($connection, AcpTestClient $client) use ($sessionId): void {
                $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();
                $replayed = $client->updatesFor($sessionId);

                self::assertInstanceOf(UserMessageChunk::class, $replayed[0]);
                self::assertSame(self::READ_PROMPT, $replayed[0]->content->text);
                $call = $replayed[1];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame('call_acp_read', $call->toolCallId);
                self::assertSame(ToolCallStatus::Completed, $call->status);
                self::assertSame(['path' => 'notes.txt'], $call->rawInput);
                $result = $replayed[2];
                self::assertInstanceOf(ToolCallUpdate::class, $result);
                self::assertSame(ToolCallStatus::Completed, $result->status);
                self::assertStringContainsString('hello from notes', self::toolContent($result));
                // A stored assistant message is one block: replayed as a single chunk.
                self::assertSame(['The note says: hello from notes.'], self::agentMessages($replayed));

                // The turn that continues the session is the model's own: another tool call, another answer.
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT_AGAIN)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                $live = \array_slice($client->updatesFor($sessionId), \count($replayed));
                $call = $live[0];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame('call_acp_read_again', $call->toolCallId);
                self::assertSame(ToolCallStatus::Pending, $call->status);
                $toolUpdates = self::toolUpdates($live);
                self::assertCount(3, $toolUpdates);
                self::assertSame(ToolCallStatus::Completed, $toolUpdates[2]->status);
                self::assertSame(['Once more, the note says: ', 'hello from notes.'], self::agentMessages($live));
            });
        });

        $this->assertSame(['user', 'tool', 'user', 'tool'], array_column($this->completionRequests(), 'role'));
    }

    public function testTheClientsSystemPromptEndsTheOneSystemMessageOfEveryTurnAtNewAndAtLoad(): void
    {
        // The agent process stores the text at session/new; the controller that runs the turn is another process,
        // which reads it there. What the provider is given is the proof.
        $sessionId = $this->withCompletions('acp-read-then-answer.json', fn (): string => $this->startAgent(
            function ($connection): string {
                $sessionId = $connection->newSession(new NewSessionRequest(
                    cwd: $this->tempDir,
                    mcpServers: [],
                    systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text(self::CLIENT_SYSTEM_PROMPT)]),
                ))->await()->sessionId;
                $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                return $sessionId;
            },
        ));
        $newRequests = $this->completionRequests();

        // Another live process holds the session while a second agent process loads it with another text. A
        // controller that finds the lock of the session taken fails before it reports its runtime, so the load is
        // refused: the text it carried is not stored over the one the session ran with.
        $this->withCompletions('acp-read-then-answer-again.json', function () use ($sessionId): void {
            $lock = $this->holdTheControllersLockOf($sessionId);
            try {
                $cwd = $this->tempDir;
                $this->startAgent(static function ($connection) use ($sessionId, $cwd): void {
                    self::assertRpcError(
                        static fn () => $connection->loadSession(new LoadSessionRequest(
                            mcpServers: [],
                            cwd: $cwd,
                            sessionId: $sessionId,
                            systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text(self::CLIENT_SYSTEM_PROMPT_AGAIN)]),
                        ))->await(),
                        ErrorCode::InternalError,
                        'Controller process exited while waiting for runtime.ready',
                    );
                });
            } finally {
                $lock->release();
            }
        });
        $this->assertSame(self::CLIENT_SYSTEM_PROMPT, $this->storedSessions([$sessionId])[$sessionId]->clientSystemPrompt);

        // A third process loads the session with another text: it replaces the first, before the turn runs.
        $this->withCompletions('acp-read-then-answer-again.json', function () use ($sessionId): void {
            $this->startAgent(function ($connection) use ($sessionId): void {
                $connection->loadSession(new LoadSessionRequest(
                    mcpServers: [],
                    cwd: $this->tempDir,
                    sessionId: $sessionId,
                    systemPrompt: new SystemPrompt(SystemPromptMode::Append, [new Text(self::CLIENT_SYSTEM_PROMPT_AGAIN)]),
                ))->await();
                $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT_AGAIN)]))->await();
            });
        });
        $loadedRequests = \array_slice($this->completionRequests(), \count($newRequests));

        $this->assertSame(['user', 'tool'], array_column($newRequests, 'role'));
        $this->assertSame(['user', 'tool'], array_column($loadedRequests, 'role'));
        // Every request of a turn carries the same system prompt: Hatfield's text, then the client's after a blank line.
        foreach ($newRequests as $request) {
            $this->assertCount(1, $request['system']);
            $this->assertStringEndsWith("\n\n".self::CLIENT_SYSTEM_PROMPT, $request['system'][0]);
        }
        $hatfieldText = substr($newRequests[0]['system'][0], 0, -\strlen("\n\n".self::CLIENT_SYSTEM_PROMPT));
        foreach ($loadedRequests as $request) {
            $this->assertSame([$hatfieldText."\n\n".self::CLIENT_SYSTEM_PROMPT_AGAIN], $request['system']);
        }
        $this->assertNotSame('', $hatfieldText);
        // The text the session was created with is gone: a load with a system prompt replaces it.
        $this->assertStringNotContainsString(self::CLIENT_SYSTEM_PROMPT, $loadedRequests[0]['system'][0]);
    }

    public function testAResourceLinkInThePromptReachesTheRuntimeAsAProjectPath(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection): void {
                $sessionId = $this->newSession($connection);

                $connection->prompt(new PromptRequest($sessionId, [
                    new ResourceLink(name: 'notes.txt', uri: 'file://'.$this->tempDir.'/notes.txt'),
                    new Text(self::READ_PROMPT),
                ]))->await();
            });
        });

        $this->assertSame('notes.txt'."\n".self::READ_PROMPT, $this->completionRequests()[0]['content']);
    }

    public function testAPromptBlockTheAgentDoesNotAdvertiseIsRefused(): void
    {
        $this->startAgent(function ($connection): void {
            $sessionId = $this->newSession($connection);

            self::assertRpcError(
                static fn () => $connection->prompt(new PromptRequest($sessionId, [
                    new Image(data: base64_encode('not an image'), mimeType: 'image/png'),
                ]))->await(),
                ErrorCode::InvalidParams,
                'Unsupported prompt block type "image" at position 0.',
            );
        });

        $this->assertSame([], $this->completionRequests());
    }

    public function testAToolApprovalIsAskedAsAPermissionRequestAndTheChosenOptionIsTheAnswer(): void
    {
        $this->extraSettings['extensions']['settings']['safe_guard']['dangerous_command_patterns'] = ['rm -rf'];

        $this->withCompletions('acp-bash-approval.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $client->permissionAnswers[] = '❌ Deny';
                $sessionId = $this->newSession($connection);

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text('Remove the scratch directory.')]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                self::assertCount(1, $client->permissionRequests);
                $request = $client->permissionRequests[0];
                self::assertSame($sessionId, $request->sessionId);
                self::assertSame('call_acp_bash', $request->toolCall->toolCallId);
                self::assertSame(
                    ['✅ Allow', '❌ Deny'],
                    array_map(static fn (PermissionOption $option): string => $option->optionId, $request->options),
                );
                self::assertSame(
                    [PermissionOptionKind::AllowOnce, PermissionOptionKind::RejectOnce],
                    array_map(static fn (PermissionOption $option): PermissionOptionKind => $option->kind, $request->options),
                );

                $updates = $client->updatesFor($sessionId);
                $call = $updates[0];
                self::assertInstanceOf(ToolCall::class, $call);
                self::assertSame(ToolKind::Execute, $call->kind);
                // The refusal is the tool call's result, and the command did not run.
                self::assertStringContainsString('was denied by SafeGuard: the human denied the operation.', self::toolContent(self::lastToolUpdate($updates)));
                self::assertSame(ToolCallStatus::Failed, self::lastToolUpdate($updates)->status);
                self::assertDirectoryExists($this->tempDir.'/scratch');
                self::assertSame(['Understood, ', 'the directory stays.'], self::agentMessages($updates));
            });
        });

        $this->assertSame(['user', 'tool'], array_column($this->completionRequests(), 'role'));
    }

    public function testAskHumanIsAskedAsAFormAndItsBooleanAnswerReachesTheModel(): void
    {
        $this->withCompletions('acp-ask-human.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $client->elicitationAnswers[] = new CreateElicitationResponse\Accept(content: ['answer' => true]);
                $sessionId = $this->newSession($connection);

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text('Ask me whether to continue.')]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                self::assertCount(1, $client->elicitationRequests);
                $request = $client->elicitationRequests[0];
                self::assertInstanceOf(Form::class, $request);
                self::assertSame($sessionId, $request->sessionId);
                self::assertSame('call_acp_ask', $request->toolCallId);
                self::assertSame('Continue?', $request->message);
                self::assertSame(['answer'], $request->requestedSchema->required);
                $property = $request->requestedSchema->properties['answer'];
                self::assertInstanceOf(Boolean::class, $property);
                self::assertSame('Continue?', $property->title);
                self::assertSame([], $client->permissionRequests);

                $updates = $client->updatesFor($sessionId);
                self::assertSame('true', self::toolContent(self::lastToolUpdate($updates)));
                self::assertSame(['Continuing ', 'as told.'], self::agentMessages($updates));
            });
        });

        // The answer reaches the model as the user's message, not as a tool result.
        $this->assertSame(['user', 'user'], array_column($this->completionRequests(), 'role'));
    }

    public function testAClientWithoutFormElicitationIsNotShownAskHuman(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection): void {
                $connection->prompt(new PromptRequest($this->newSession($connection), [new Text(self::READ_PROMPT)]))->await();
            }, new ClientCapabilities());
        });

        $tools = array_values(array_unique(array_merge(...array_column($this->completionRequests(), 'tools'))));
        $this->assertNotContains('ask_human', $tools);
        $this->assertContains('read', $tools);
    }

    public function testCancelEndsTheRunningTurnAndABusySessionRefusesAnotherPrompt(): void
    {
        $this->withCompletions('acp-blocked-tool.json', function (): void {
            // The cassette answers with a shell command that waits on the pipe of the project: the turn
            // runs until the pipe is opened or the turn is cancelled.
            self::assertTrue(posix_mkfifo($this->tempDir.'/release.fifo', 0600));
            try {
                $this->startAgent(function ($connection, AcpTestClient $client): void {
                    $sessionId = $this->newSession($connection);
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
                    $updates = $client->updatesFor($sessionId);
                    $call = $updates[0];
                    self::assertInstanceOf(ToolCall::class, $call);
                    self::assertSame('bash', $call->title);
                    self::assertSame(ToolKind::Execute, $call->kind);
                    // The command is known once the arguments are: it titles their update.
                    self::assertSame('bash: read -r release < release.fifo', self::toolUpdates($updates)[0]->title);
                    self::assertSame(ToolCallStatus::Failed, self::lastToolUpdate($updates)->status);
                    self::assertSame([], self::agentMessages($updates));

                    // A cancelled turn does not end the session.
                    $client->forgetUpdates();
                    $again = $connection->prompt(new PromptRequest($sessionId, [new Text('Once more.')]))->await();

                    self::assertSame('end_turn', self::stopReason($again));
                    self::assertSame(['Back ', 'again.'], self::agentMessages($client->updatesFor($sessionId)));
                });
            } finally {
                // Whatever became of the command, nothing may stay blocked on the pipe.
                $this->releaseBlockedToolCall();
            }
        });

        $this->assertSame(['user', 'user'], array_column($this->completionRequests(), 'role'));
    }

    public function testAFailedRunAnswersThePromptWithTheOriginalErrorUntilTheClientLoadsTheSessionAgain(): void
    {
        $sessionId = $this->withCompletions(
            'acp-read-then-answer.json',
            fn (): string => $this->startAgent(function ($connection): string {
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

                return $sessionId;
            }),
        );

        // Loaded again by another client, the session has a runtime again: its next prompt starts a turn that reaches
        // the provider and is cancelled like any other. The cassette answers with a shell command that waits on the
        // pipe of the project: the turn runs until the pipe is opened or the turn is cancelled, so how long a retry
        // waits is no part of it.
        $this->withCompletions('acp-blocked-tool.json', function () use ($sessionId): void {
            self::assertTrue(posix_mkfifo($this->tempDir.'/release.fifo', 0600));
            try {
                $this->startAgent(function ($connection, AcpTestClient $client) use ($sessionId): void {
                    $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();
                    $client->forgetUpdates();
                    $turn = $connection->prompt(new PromptRequest($sessionId, [new Text(self::HELD_PROMPT)]));
                    // The command of the cassette is running: nothing but the pipe or a cancel ends it.
                    $started = $client->awaitUpdate(
                        $sessionId,
                        static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate
                            && ToolCallStatus::InProgress === $update->status,
                    );
                    self::assertSame('call_acp_wait', $started->toolCallId);
                    $connection->cancel(new CancelNotification($sessionId));
                    self::assertSame('cancelled', self::stopReason($turn->await()));
                });
            } finally {
                // Whatever became of the command, nothing may stay blocked on the pipe.
                $this->releaseBlockedToolCall();
            }
        });

        // The six attempts of the failed turn and the first one of the cancelled turn reached the provider; the
        // prompt the failed session refused itself did not.
        $this->assertSame(array_fill(0, 7, 'user'), array_column($this->completionRequests(), 'role'));
    }

    public function testTwoSessionsRunAtOnceEachOnItsOwnControllerWhichEndsWithTheConnection(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $first = $this->newSession($connection);
                $second = $this->newSession($connection);
                // A session that was never prompted owns no controller.
                self::assertSame([], $this->controllerProcesses());

                $turns = [
                    $connection->prompt(new PromptRequest($first, [new Text(self::READ_PROMPT)])),
                    $connection->prompt(new PromptRequest($second, [new Text(self::READ_PROMPT)])),
                ];

                self::assertSame(['end_turn', 'end_turn'], array_map(self::stopReason(...), await($turns)));
                foreach ([$first, $second] as $sessionId) {
                    $updates = $client->updatesFor($sessionId);
                    self::assertSame(['The note says: ', 'hello from notes.'], self::agentMessages($updates));
                    self::assertSame(ToolCallStatus::Completed, self::lastToolUpdate($updates)->status);
                    self::assertFileExists($this->tempDir.'/.hatfield/sessions/'.$sessionId.'/events.jsonl');
                }
                // One controller per session, and both keep serving theirs.
                self::assertCount(2, $this->controllerProcesses());
            });
        });

        // The client closed its connection: the controllers of the process stopped with it.
        $this->assertSame([], $this->controllerProcesses());
        $roles = array_count_values(array_column($this->completionRequests(), 'role'));
        ksort($roles);
        $this->assertSame(['tool' => 2, 'user' => 2], $roles);
    }

    public function testADisconnectRemovesASessionThatWasNeverPrompted(): void
    {
        $sessionId = $this->startAgent(fn ($connection): string => $this->newSession($connection));

        // The agent exited on the disconnect: the draft it created must not stay behind.
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.hatfield/sessions/'.$sessionId);

        $this->startAgent(function ($connection) use ($sessionId): void {
            self::assertRpcError(
                fn () => $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await(),
                ErrorCode::ResourceNotFound,
                'No resumable session "'.$sessionId.'".',
            );
        });
    }

    public function testAPromptForAnUnknownSessionIsRefused(): void
    {
        $this->startAgent(static function ($connection): void {
            self::assertRpcError(
                static fn () => $connection->prompt(new PromptRequest('acp-no-such-session', [new Text('Hello.')]))->await(),
                ErrorCode::ResourceNotFound,
                'Session not found: "acp-no-such-session".',
            );
        });
    }

    public function testTemporarySessionsAreNeverKeptAndAreGoneOnceTheClientDisconnected(): void
    {
        [$prompted, $neverPrompted] = $this->withCompletions('acp-read-then-answer.json', fn (): array => $this->startAgent(
            function ($connection) use (&$prompted, &$neverPrompted): array {
                $prompted = $this->newSession($connection);
                $neverPrompted = $this->newSession($connection);

                // Temporary from their creation on: kept by nothing that lists or resumes a session.
                $rows = $this->storedSessions([$prompted, $neverPrompted]);
                self::assertNotNull($rows[$prompted]);
                self::assertTrue($rows[$prompted]->temporary);
                self::assertNotNull($rows[$neverPrompted]);
                self::assertTrue($rows[$neverPrompted]->temporary);
                self::assertSame([], $this->storedListing());
                self::assertFileExists($this->tempDir.'/.hatfield/sessions/'.$prompted);

                $response = $connection->prompt(new PromptRequest($prompted, [new Text(self::READ_PROMPT)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
                // The turn was stored as in any session, while the agent serves it.
                self::assertFileExists($this->tempDir.'/.hatfield/sessions/'.$prompted.'/events.jsonl');
                // Prompted, it is a session like any other, and still kept by nothing that lists one.
                self::assertFalse($this->storedSessions([$prompted])[$prompted]->draft);
                self::assertSame([], $this->storedListing());

                return [$prompted, $neverPrompted];
            },
            null,
            ['--temporary'],
        ));

        // The client disconnected: the session it ran a turn in and the draft it never prompted are both gone.
        $this->assertSame([null, null], array_values($this->storedSessions([$prompted, $neverPrompted])));
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.hatfield/sessions/'.$prompted);
        $this->assertDirectoryDoesNotExist($this->tempDir.'/.hatfield/sessions/'.$neverPrompted);
        $this->assertSame([], $this->controllerProcesses());
    }

    public function testATemporarySessionIsGoneWhenTheClientDisconnectsWhileItsTurnRuns(): void
    {
        $this->withCompletions('acp-blocked-tool.json', function (): void {
            // The cassette answers with a shell command that waits on the pipe of the project: the turn
            // runs until the pipe is opened or the agent stops it.
            self::assertTrue(posix_mkfifo($this->tempDir.'/release.fifo', 0600));
            try {
                $sessionId = $this->startAgent(function ($connection, AcpTestClient $client): string {
                    $sessionId = $this->newSession($connection);
                    // The client leaves before the turn ends: its answer never comes.
                    $connection->prompt(new PromptRequest($sessionId, [new Text(self::HELD_PROMPT)]))->ignore();
                    $started = $client->awaitUpdate(
                        $sessionId,
                        static fn (SessionUpdate $update): bool => $update instanceof ToolCallUpdate
                            && ToolCallStatus::InProgress === $update->status,
                    );
                    self::assertSame('call_acp_wait', $started->toolCallId);
                    // Its runtime is at work until the client is gone.
                    self::assertCount(1, $this->controllerProcesses());

                    return $sessionId;
                }, null, ['--temporary']);
            } finally {
                // Whatever became of the command, nothing may stay blocked on the pipe.
                $this->releaseBlockedToolCall();
            }

            // The runtime was stopped before the session was deleted, turn or no turn.
            $this->assertNull($this->storedSessions([$sessionId])[$sessionId]);
            $this->assertDirectoryDoesNotExist($this->tempDir.'/.hatfield/sessions/'.$sessionId);
            $this->assertSame([], $this->controllerProcesses());
        });
    }

    public function testSessionLoadIsRefusedWhileTheAgentServesTemporarySessions(): void
    {
        $sessionId = $this->withCompletions('acp-read-then-answer.json', fn (): string => $this->startAgent(
            function ($connection): string {
                $sessionId = $this->newSession($connection);
                $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                return $sessionId;
            },
        ));
        $directories = $this->sessionDirectories();

        $this->startAgent(function ($connection) use ($sessionId): void {
            // A client that goes by the capabilities offers no session to load: the agent says it cannot load one.
            self::assertFalse($connection->initialize(new InitializeRequest(1))->await()->agentCapabilities->loadSession);

            self::assertRpcError(
                fn () => $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await(),
                ErrorCode::InvalidParams,
                'session/load cannot be used with --temporary: a temporary session is deleted when it ends and cannot be resumed.',
            );
            // Nothing was attached: no runtime was started, and no session was created.
            self::assertSame([], $this->controllerProcesses());
        }, null, ['--temporary']);

        $this->assertSame($directories, $this->sessionDirectories());
        // The stored session is as it was: kept, and what the next agent can load.
        $this->assertTrue(false === $this->storedSessions([$sessionId])[$sessionId]->draft);
        $this->assertFileExists($this->tempDir.'/.hatfield/sessions/'.$sessionId.'/events.jsonl');
    }

    #[TestWith([['--model=nope'], 'Invalid --model value "nope".'])]
    #[TestWith([['--model=llama_cpp_test/missing'], 'Model "llama_cpp_test/missing" is not available.'])]
    #[TestWith([['--reasoning=sideways'], 'Invalid reasoning level "sideways".'])]
    public function testAnInvalidModelOrReasoningValueFailsTheAgentBeforeItSpeaksTheProtocol(array $arguments, string $message): void
    {
        $refused = $this->startAgentWithoutAClient($arguments);

        $this->assertNotSame(0, $refused['exitCode'], 'The agent served a client although an option value is invalid.');
        $this->assertSame('', $refused['output'], 'The agent wrote to the protocol stream although an option value is invalid.');
        $this->assertStringContainsString($message, implode("\n", $this->agentStderr));
    }

    public function testTheModelAndReasoningOptionsAreWhatTheFirstTurnRunsOn(): void
    {
        $this->offerModelsWithThinkingLevels();

        // One agent started with the given options, whose first session runs one turn.
        $firstTurn = function (array $arguments): void {
            $this->startAgent(
                function ($connection) use ($arguments): void {
                    $sessionId = $this->newSession($connection);

                    $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                    self::assertSame('end_turn', self::stopReason($response), 'Options: '.implode(' ', $arguments));
                },
                null,
                $arguments,
            );
        };

        $this->withCompletions('acp-read-then-answer.json', static function () use ($firstTurn): void {
            // Without the options: the default model, and no reasoning option.
            $firstTurn([]);
            // With them: that model, and that level.
            $firstTurn(['--model=llama_cpp_test/thinking', '--reasoning=low']);
            // A level the model does not have takes the nearest one it has, as on `hatfield`.
            $firstTurn(['--model=llama_cpp_test/thinking', '--reasoning=xhigh']);
        });

        $requests = $this->completionRequests();
        $this->assertSame(
            ['test', 'test', 'thinking', 'thinking', 'thinking', 'thinking'],
            array_column($requests, 'model'),
        );
        $this->assertSame(
            [null, null, 'low', 'low', 'high', 'high'],
            array_column($requests, 'reasoning_effort'),
        );

        // What a session started with is not what the user starts every session with: the agents wrote no
        // default. The home of the agents is their project, so the user's settings are this file.
        $settings = Yaml::parseFile($this->tempDir.'/.hatfield/settings.yaml');
        $this->assertSame('llama_cpp_test/test', $settings['ai']['default_model']);
        $this->assertSame('off', $settings['ai']['default_reasoning']);
    }

    public function testASessionAnswersItsModelAndEffortAndASetIsWhatTheTurnRunsOn(): void
    {
        $this->offerModelsWithThinkingLevels();
        $models = ['llama_cpp_test/test', 'llama_cpp_test/thinking', 'llama_cpp_test/small'];
        $thinkingEfforts = ['off', 'low', 'high'];
        $effort = static fn (string $current, array $values): array => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => $current, 'values' => $values];

        // One agent whose session is changed as $change says, then one turn of that session; with $otherToo, one turn
        // of a second session of the agent as well.
        $turnAfter = function (callable $change, bool $otherToo = false) use ($models): void {
            $this->startAgent(function ($connection, AcpTestClient $client) use ($change, $otherToo, $models): void {
                $created = $connection->newSession(new NewSessionRequest(cwd: $this->tempDir, mcpServers: []))->await();
                // Every model the picker offers, and the levels of the one the session starts with.
                self::assertSame([
                    'model' => ['category' => SessionConfigOptionCategory::Model, 'current' => 'llama_cpp_test/test', 'values' => $models],
                    'effort' => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'off', 'values' => ['off']],
                ], AcpConfigOptions::of($created->configOptions));
                $other = $otherToo ? $this->newSession($connection) : null;

                $change($connection, $created->sessionId);
                // A set is answered, and the client is told nothing beside the answer.
                self::assertSame([], array_values(array_filter(
                    $client->updatesFor($created->sessionId),
                    static fn (SessionUpdate $update): bool => $update instanceof ConfigOptionUpdate,
                )), 'A set sent a config_option_update.');

                $response = $connection->prompt(new PromptRequest($created->sessionId, [new Text(self::READ_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));
                if (null !== $other) {
                    // The other session of the same agent runs on what it has.
                    $otherTurn = $connection->prompt(new PromptRequest($other, [new Text(self::READ_PROMPT)]))->await();
                    self::assertSame('end_turn', self::stopReason($otherTurn));
                }
            });
        };

        $this->withCompletions('acp-read-then-answer.json', function () use ($turnAfter, $effort, $thinkingEfforts): void {
            // A model with thinking levels: the answer says the effort has them from now on.
            $turnAfter(function ($connection, string $sessionId) use ($effort, $thinkingEfforts): void {
                self::assertSame($effort('off', $thinkingEfforts), $this->set($connection, $sessionId, 'model', 'llama_cpp_test/thinking')['effort']);
            }, otherToo: true);
            // Then an effort of that model.
            $turnAfter(function ($connection, string $sessionId) use ($effort, $thinkingEfforts): void {
                $this->set($connection, $sessionId, 'model', 'llama_cpp_test/thinking');
                self::assertSame($effort('high', $thinkingEfforts), $this->set($connection, $sessionId, 'effort', 'high')['effort']);
            });
            // A model with low alone: the effort is clamped to the nearest level it has, and the answer says so.
            $turnAfter(function ($connection, string $sessionId) use ($effort): void {
                $this->set($connection, $sessionId, 'model', 'llama_cpp_test/thinking');
                $this->set($connection, $sessionId, 'effort', 'high');
                self::assertSame($effort('low', ['off', 'low']), $this->set($connection, $sessionId, 'model', 'llama_cpp_test/small')['effort']);
            });
        });

        // Each turn asked the model twice: for the user's message, then for the tool's result.
        $requests = $this->completionRequests();
        $this->assertSame(
            ['thinking', 'thinking', 'test', 'test', 'thinking', 'thinking', 'small', 'small'],
            array_column($requests, 'model'),
        );
        $this->assertSame(
            [null, null, null, null, 'high', 'high', 'low', 'low'],
            array_column($requests, 'reasoning_effort'),
        );

        // A set is for that session: the defaults of the user are as they were. The home of the agent is its
        // project, so those settings are this file.
        $settings = Yaml::parseFile($this->tempDir.'/.hatfield/settings.yaml');
        $this->assertSame('llama_cpp_test/test', $settings['ai']['default_model']);
        $this->assertSame('off', $settings['ai']['default_reasoning']);
    }

    public function testASessionIsLoadedOnWhatItWasSetTo(): void
    {
        $this->offerModelsWithThinkingLevels();

        $sessionId = $this->withCompletions('acp-read-then-answer.json', fn (): string => $this->startAgent(
            function ($connection): string {
                $sessionId = $this->newSession($connection);
                $this->set($connection, $sessionId, 'model', 'llama_cpp_test/thinking');
                $this->set($connection, $sessionId, 'effort', 'high');
                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();
                self::assertSame('end_turn', self::stopReason($response));

                return $sessionId;
            },
        ));

        // A second process answers the options of the session as it was left.
        $this->withCompletions('acp-read-then-answer-again.json', function () use ($sessionId): void {
            $this->startAgent(function ($connection) use ($sessionId): void {
                $loaded = $connection->loadSession(new LoadSessionRequest(mcpServers: [], cwd: $this->tempDir, sessionId: $sessionId))->await();

                self::assertSame([
                    'model' => ['category' => SessionConfigOptionCategory::Model, 'current' => 'llama_cpp_test/thinking', 'values' => ['llama_cpp_test/test', 'llama_cpp_test/thinking', 'llama_cpp_test/small']],
                    'effort' => ['category' => SessionConfigOptionCategory::ThoughtLevel, 'current' => 'high', 'values' => ['off', 'low', 'high']],
                ], AcpConfigOptions::of($loaded->configOptions));
            });
        });
    }

    public function testASetWhileATurnWaitsForAnApprovalIsWhatTheRequestAfterTheToolResultRunsOn(): void
    {
        $this->extraSettings['extensions']['settings']['safe_guard']['dangerous_command_patterns'] = ['rm -rf'];
        $this->offerModelsWithThinkingLevels();

        $this->withCompletions('acp-bash-approval.json', function (): void {
            $this->startAgent(function ($connection, AcpTestClient $client): void {
                $client->holdPermissionRequests = true;
                $sessionId = $this->newSession($connection);

                $turn = $connection->prompt(new PromptRequest($sessionId, [new Text('Remove the scratch directory.')]));
                // The turn waits for the approval: the session is changed meanwhile.
                $request = $client->awaitHeldPermission();
                self::assertSame('call_acp_bash', $request->toolCall->toolCallId);
                $this->set($connection, $sessionId, 'model', 'llama_cpp_test/thinking');
                $answered = $this->set($connection, $sessionId, 'effort', 'high');
                $client->answerHeldPermission('❌ Deny');

                self::assertSame('llama_cpp_test/thinking', $answered['model']['current']);
                self::assertSame('high', $answered['effort']['current']);
                self::assertSame('end_turn', self::stopReason($turn->await()));
            });
        });

        // The request that asked for the tool was made with what the session had; the one after the tool's result
        // with what it was given while the tool waited.
        $requests = $this->completionRequests();
        $this->assertSame(['test', 'thinking'], array_column($requests, 'model'));
        $this->assertSame([null, 'high'], array_column($requests, 'reasoning_effort'));
    }

    public function testASetThatIsRefusedChangesNothingAndTheTurnRunsOnWhatTheSessionHad(): void
    {
        $this->withCompletions('acp-read-then-answer.json', function (): void {
            $this->startAgent(function ($connection): void {
                $sessionId = $this->newSession($connection);
                $refused = [
                    // An effort the model of the session does not offer.
                    ['effort', 'high', 'Value "high" is not one the option "effort" offers for the model of session'],
                    // A level there is none of.
                    ['effort', 'sideways', 'Invalid reasoning level "sideways". Valid levels: off, minimal, low, medium, high, xhigh, max.'],
                    // A model the selection does not offer, and one that is not "provider/model".
                    ['model', 'llama_cpp_test/missing', 'Model "llama_cpp_test/missing" is not available.'],
                    ['model', 'nope', 'Invalid value "nope" for the option "model": a model is "provider/model".'],
                    // An option there is none of.
                    ['temperature', '1', 'Unknown session config option "temperature": this agent has "model" and "effort".'],
                ];

                foreach ($refused as [$configId, $value, $message]) {
                    self::assertRpcError(
                        static fn () => $connection->setSessionConfigOption(new ValueId(sessionId: $sessionId, configId: $configId, value: $value))->await(),
                        ErrorCode::InvalidParams,
                        $message,
                    );
                }

                $response = $connection->prompt(new PromptRequest($sessionId, [new Text(self::READ_PROMPT)]))->await();

                self::assertSame('end_turn', self::stopReason($response));
            });
        });

        $requests = $this->completionRequests();
        $this->assertSame(['test', 'test'], array_column($requests, 'model'));
        $this->assertSame([null, null], array_column($requests, 'reasoning_effort'));
    }

    public function testASetForAnUnknownSessionIsNotFound(): void
    {
        $this->startAgent(static function ($connection): void {
            self::assertRpcError(
                static fn () => $connection->setSessionConfigOption(new ValueId(sessionId: '424242', configId: 'model', value: 'llama_cpp_test/test'))->await(),
                ErrorCode::ResourceNotFound,
                'Session not found: "424242".',
            );
        });
    }

    /**
     * Takes, for the test process, the lock a controller takes for a session of this project, and holds it as a
     * live controller does: until it is released.
     */
    private function holdTheControllersLockOf(string $sessionId): Lock
    {
        $cwd = (string) realpath($this->tempDir);
        $resource = 'hatfield.controller.session.'.hash('sha256', $cwd."\0".$sessionId);
        $lock = (new LockFactory(new ControllerSessionOwnerLockStore($cwd.'/.hatfield/tmp/controller-locks')))->createLock($resource, ttl: null, autoRelease: true);
        $this->assertTrue($lock->acquire(blocking: false), 'The test process must hold the lock of the session.');

        return $lock;
    }

    /**
     * Two more models of the test provider, one with the thinking levels low and high and one with low alone.
     */
    private function offerModelsWithThinkingLevels(): void
    {
        $definition = static fn (array $levels): array => [
            'context_window' => 32768,
            'max_tokens' => 256,
            'input' => ['text'],
            'tool_calling' => true,
            'reasoning' => true,
            'thinking_level_map' => $levels,
            'cost' => ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0],
        ];
        // Into what the test may have set before: the provider is the test's, the rest of the settings are not touched.
        $this->extraSettings['ai']['providers']['llama_cpp_test'] = [
            'supports_thinking_levels' => true,
            'models' => [
                'thinking' => ['name' => 'thinking', ...$definition(['low' => 'low', 'high' => 'high'])],
                'small' => ['name' => 'small', ...$definition(['low' => 'low'])],
            ],
        ];
    }

    /**
     * @return array<string, array{category: SessionConfigOptionCategory|string|null, current: string, values: list<string>}> The options as the set left them
     */
    private function set(ClientConnection $connection, string $sessionId, string $configId, string $value): array
    {
        return AcpConfigOptions::of($connection->setSessionConfigOption(new ValueId(sessionId: $sessionId, configId: $configId, value: $value))->await()->configOptions);
    }
}
