<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Yaml\Yaml;

/**
 * The system prompt a client sent for a session is part of the one generated system message the in-process
 * client builds: after Hatfield's own text, at a start, and read from the session's row again at every attach.
 * The runner is replaced by one that only records what it is given, so no model turn runs.
 *
 * @covers \Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient::start
 * @covers \Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient::attach
 */
final class ClientSystemPromptInProcessTest extends IsolatedKernelTestCase
{
    private StartCapturingNoopAgentRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        /* @var StartCapturingNoopAgentRunner $runner */
        $this->runner = self::getContainer()->get(AgentRunnerInterface::class);
        $this->runner->starts = [];
    }

    public function testAStartEndsTheOneSystemMessageWithTheClientsText(): void
    {
        $sessionId = $this->sessionWith('Answer in French.');

        $this->client()->start(new StartRunRequest(prompt: 'hi', runId: $sessionId));

        $messages = $this->startedMessages();
        $this->assertSame('system', $messages[0]['role']);
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'Answer in French.'], self::systemTexts($messages));
    }

    public function testAStartOfAnIsolatedSessionHandsTheRunnerTheClientsTextAndThePromptAloneAndInitializesNoMcp(): void
    {
        $sessionId = $this->sessionWith('Alone.');
        self::getContainer()->get(HatfieldSessionStore::class)->updateMetadata($sessionId, ['client_system_prompt_override' => true]);
        /** @var InMemoryTransport $mcp */
        $mcp = self::getContainer()->get('messenger.transport.mcp');
        $mcp->reset();

        $this->client()->start(new StartRunRequest(prompt: 'Brief me.', runId: $sessionId));

        $this->assertSame([
            ['role' => 'system', 'content' => [['type' => 'text', 'text' => 'Alone.']]],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Brief me.']]],
        ], array_map(static fn (array $message): array => ['role' => $message['role'], 'content' => $message['content']], $this->startedMessages()));
        $this->assertSame([], $mcp->getSent(), 'The MCP of an isolated session was initialized.');
    }

    public function testAStartOfASessionWithoutAClientSystemPromptKeepsHatfieldsMessageAsItIs(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();

        $this->client()->start(new StartRunRequest(prompt: 'hi', runId: $sessionId));

        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)], self::systemTexts($this->startedMessages()));
    }

    public function testAnAttachRebuildsTheSystemMessageFromTheRowSoANewTextReplacesTheOldOne(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $events = self::getContainer()->get(SessionRunEventStore::class);
        $sessionId = $this->sessionWith('The old text.');
        // The session was started before, so attaching to it recovers a run that has a history.
        PreparedEventStoreSeeder::append(
            self::getContainer()->get(PreparedTransitionEventStoreInterface::class),
            RunEvent::forAppend($sessionId, 0, 'run_started', ['payload' => [
                'metadata' => ['model' => 'test/model', 'session' => []],
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Earlier question.']]]],
            ]]),
        );

        $this->attach($sessionId);
        // The text changed while the runtime was away, as it does when a client loads the session with a new one.
        $store->updateMetadata($sessionId, ['client_system_prompt' => 'The new text.']);
        $this->attach($sessionId);

        $refreshed = array_values(array_filter(
            $events->allFor($sessionId),
            static fn ($event): bool => 'context_refreshed' === $event->type,
        ));
        $this->assertCount(2, $refreshed);
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'The old text.'], self::systemTexts($refreshed[0]->payload['messages']));
        // Each refresh carries the whole context, and it holds one system message: the text the session then had.
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'The new text.'], self::systemTexts($refreshed[1]->payload['messages']));
    }

    public function testAHistorySelectionKeepsTheSystemMessageTheSessionRunsWithNow(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $events = self::getContainer()->get(SessionRunEventStore::class);
        $sessionId = $this->sessionWith('The old text.');
        $context = $this->contextHoldingNothingOf($sessionId);
        // The session started on the old text and was continued once: its history holds two prompts, and the one
        // the session ran with when the second was given is in the first turn.
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($sessionId, 0, 'run_started', ['payload' => [
                'metadata' => ['model' => 'test/model', 'session' => []],
                'messages' => [
                    ['role' => 'system', 'content' => [['type' => 'text', 'text' => $this->hatfieldSystemPrompt($sessionId)."\n\n".'The old text.']]],
                    ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'First prompt.']]],
                ],
            ]]),
            RunEvent::forAppend($sessionId, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'follow_up-1']),
            RunEvent::forAppend($sessionId, 1, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Second prompt.']),
        ]);

        // A client loaded the session with another text, which the runtime applied as it attached.
        $store->updateMetadata($sessionId, ['client_system_prompt' => 'The new text.']);
        $this->attach($sessionId);
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'The new text.'], self::systemTexts(self::messagesOf($context->requireLoaded($sessionId)->messages)));

        // The client rewinds the session to its first prompt.
        $this->selectHistoryTurn($sessionId, 1);

        // The conversation is the one of the first turn, under the system message the session runs with now: the
        // text of an earlier turn is history, not an instruction to run with. The context generated at the load is
        // kept too: the first turn's history held none of it.
        $state = $context->requireLoaded($sessionId);
        $messages = self::messagesOf($state->messages);
        $conversation = array_values(array_filter($messages, static fn (array $message): bool => 'user-context' !== $message['role']));
        $this->assertSame(['system', 'user'], array_column($conversation, 'role'));
        $this->assertSame('First prompt.', $conversation[1]['content'][0]['text']);
        $this->assertContains('user-context', array_column($messages, 'role'), 'The context generated at the load is kept.');
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'The new text.'], self::systemTexts($messages));
        $canonical = $events->allFor($sessionId);
        $this->assertSame(['history_position_set', 'context_refreshed'], \array_slice(array_column($canonical, 'type'), -2));
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'The new text.'], self::systemTexts($canonical[array_key_last($canonical)]->payload['messages']));
    }

    public function testASelectionOfALaterPromptIsWhatARuntimeThatRecoversTheSessionFindsWithTheSystemMessageItRunsNow(): void
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $this->sessionWith('The old text.');
        $context = $this->contextHoldingNothingOf($sessionId);
        // Three prompts, the first with the text the session started on.
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend($sessionId, 0, 'run_started', ['payload' => [
                'metadata' => ['model' => 'test/model', 'session' => []],
                'messages' => [
                    ['role' => 'system', 'content' => [['type' => 'text', 'text' => $this->hatfieldSystemPrompt($sessionId)."\n\n".'The old text.']]],
                    ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'First prompt.']]],
                ],
            ]]),
            RunEvent::forAppend($sessionId, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'follow_up-1']),
            RunEvent::forAppend($sessionId, 1, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Second prompt.']),
            RunEvent::forAppend($sessionId, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'follow_up-2']),
            RunEvent::forAppend($sessionId, 2, 'agent_command_applied', ['kind' => 'follow_up', 'text' => 'Third prompt.']),
        ]);
        $store->updateMetadata($sessionId, ['client_system_prompt' => 'The new text.']);
        $this->attach($sessionId);

        // The client rewinds the session to its second prompt: the position is the first turn, inside the history.
        $this->selectHistoryTurn($sessionId, 2);

        // The conversation is the first turn's, under the system message the session runs with now.
        $selected = self::messagesOf($context->requireLoaded($sessionId)->messages);
        $this->assertSame(['First prompt.'], self::textsOfUserMessages($selected));
        $this->assertSame([$this->hatfieldSystemPrompt($sessionId)."\n\n".'The new text.'], self::systemTexts($selected));

        // A runtime that then recovers the session from its history, where the selection left it, finds the same.
        $context->release($sessionId);
        $recovered = self::getContainer()->get(RunStateRebuilderInterface::class)->rebuildIfStale(RunState::queued($sessionId), $sessionId)->rebuiltState;
        $this->assertNotNull($recovered);
        $this->assertSame($selected, self::messagesOf($recovered->messages));
    }

    protected static function configureBootedClassContainer(): void
    {
        // The spy replaces the runner before any service resolves it: the container is shared by the methods.
        self::getContainer()->set(AgentRunnerInterface::class, new StartCapturingNoopAgentRunner());
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        // One model, so a start resolves its model without depending on anyone's personal settings.
        file_put_contents($classCwd.'/.hatfield/settings.yaml', Yaml::dump([
            'ai' => [
                'default_model' => 'test/model',
                'default_reasoning' => 'off',
                'providers' => [
                    'test' => [
                        'type' => 'generic',
                        'enabled' => true,
                        'base_url' => 'https://model.invalid/v1',
                        'api_key' => 'dummy',
                        'models' => [
                            'model' => ['name' => 'model', 'context_window' => 32768, 'max_tokens' => 256, 'input' => ['text']],
                        ],
                    ],
                ],
            ],
        ], 4, 2));
    }

    private function client(): InProcessAgentSessionClient
    {
        /* @var InProcessAgentSessionClient */
        return self::getContainer()->get(InProcessAgentSessionClient::class);
    }

    /** Attaches the runtime, then lets the owner handle what the attach queued, as its run-control consumer does. */
    private function attach(string $sessionId): void
    {
        $this->client()->attach($sessionId);
        $this->letTheOwnerHandleWhatWasQueued();
    }

    /** Rewinds the session to one of its earlier prompts, and lets the owner handle what that queued. */
    private function selectHistoryTurn(string $sessionId, int $turnNo): void
    {
        // As the controller's SelectHistoryTurnHandler does.
        self::getContainer()->get('agent.command.bus')->dispatch(new SelectHistoryEntry($sessionId, $turnNo, Uuid::v4()->toRfc4122(), 'user'));
        $this->letTheOwnerHandleWhatWasQueued();
    }

    private function letTheOwnerHandleWhatWasQueued(): void
    {
        $container = self::getContainer();
        /** @var InMemoryTransport $runControl */
        $runControl = $container->get('messenger.transport.run_control');
        $sent = $runControl->getSent();
        $container->get('agent.command.bus')->dispatch($sent[array_key_last($sent)]->with(new ReceivedStamp('run_control')));
    }

    /**
     * The run context of the runtime, holding nothing under the id of the session. The kernel is shared by the
     * methods of the class while each method has its own database, so a session of an earlier method can still be
     * loaded under the id this one was given.
     */
    private function contextHoldingNothingOf(string $sessionId): ActiveRunContextInterface
    {
        $context = self::getContainer()->get(ActiveRunContextInterface::class);
        $context->release($sessionId);

        return $context;
    }

    private function sessionWith(string $clientSystemPrompt): string
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession();
        $store->updateMetadata($sessionId, ['client_system_prompt' => $clientSystemPrompt]);

        return $sessionId;
    }

    private function hatfieldSystemPrompt(string $sessionId): string
    {
        // The tool lines are those of the top-level set a new session's first request sends.
        $container = self::getContainer();
        $tools = $container->get(ToolSurfaceToolSetResolver::class)->narrow($container->get(SubagentToolSetResolver::class)->resolveForLaunch('registered', null, null));

        return $container->get(SystemPromptBuilder::class)->build($tools->toolNames, [
            'hatfield_cli' => $container->get(HatfieldToolsContextBuilder::class)->build($tools->allowListNames),
            'mcp_servers' => $container->get(McpContextBuilder::class)->build(),
            'scratch_directory' => $container->get(SessionScratchDirectory::class)->context($sessionId),
        ]);
    }

    /** @return list<array<string, mixed>> The messages the last start handed the runner */
    private function startedMessages(): array
    {
        $input = $this->runner->starts[0] ?? $this->fail('No start reached the runner.');

        return self::messagesOf($input->messages);
    }

    /**
     * @param list<AgentMessage> $messages
     *
     * @return list<array<string, mixed>>
     */
    private static function messagesOf(array $messages): array
    {
        return array_map(static fn (AgentMessage $message): array => $message->toArray(), $messages);
    }

    /**
     * @param list<array<string, mixed>> $messages
     *
     * @return list<string> The text of every system message, in order
     */
    /**
     * @param list<array<string, mixed>> $messages
     *
     * @return list<string> The text of every message of the conversation, in order
     */
    private static function textsOfUserMessages(array $messages): array
    {
        $texts = [];
        foreach ($messages as $message) {
            if ('user' === $message['role']) {
                $texts[] = implode('', array_column($message['content'], 'text'));
            }
        }

        return $texts;
    }

    private static function systemTexts(array $messages): array
    {
        $texts = [];
        foreach ($messages as $message) {
            if ('system' === $message['role']) {
                $texts[] = implode('', array_column($message['content'], 'text'));
            }
        }

        return $texts;
    }
}
