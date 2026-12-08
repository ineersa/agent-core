<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\InProcess;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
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
        $this->assertSame([$this->hatfieldSystemPrompt()."\n\n".'Answer in French.'], self::systemTexts($messages));
    }

    public function testAStartOfASessionWithoutAClientSystemPromptKeepsHatfieldsMessageAsItIs(): void
    {
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession();

        $this->client()->start(new StartRunRequest(prompt: 'hi', runId: $sessionId));

        $this->assertSame([$this->hatfieldSystemPrompt()], self::systemTexts($this->startedMessages()));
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
        $this->assertSame([$this->hatfieldSystemPrompt()."\n\n".'The old text.'], self::systemTexts($refreshed[0]->payload['messages']));
        // Each refresh carries the whole context, and it holds one system message: the text the session then had.
        $this->assertSame([$this->hatfieldSystemPrompt()."\n\n".'The new text.'], self::systemTexts($refreshed[1]->payload['messages']));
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

        $container = self::getContainer();
        /** @var InMemoryTransport $runControl */
        $runControl = $container->get('messenger.transport.run_control');
        $sent = $runControl->getSent();
        $container->get('agent.command.bus')->dispatch($sent[array_key_last($sent)]->with(new ReceivedStamp('run_control')));
    }

    private function sessionWith(string $clientSystemPrompt): string
    {
        $store = self::getContainer()->get(HatfieldSessionStore::class);
        $sessionId = $store->createSession();
        $store->updateMetadata($sessionId, ['client_system_prompt' => $clientSystemPrompt]);

        return $sessionId;
    }

    private function hatfieldSystemPrompt(): string
    {
        return self::getContainer()->get(SystemPromptBuilder::class)->build();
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

/**
 * @internal a runner that records every start it is given and runs nothing
 */
final class StartCapturingNoopAgentRunner implements AgentRunnerInterface
{
    /** @var list<StartRunInput> */
    public array $starts = [];

    public function start(StartRunInput $input): string
    {
        $this->starts[] = $input;

        return $input->runId ?? 'run';
    }

    public function shell(string $runId, string $rawInput): void
    {
    }

    public function steer(string $runId, AgentMessage $message): void
    {
    }

    public function followUp(string $runId, AgentMessage $message): void
    {
    }

    public function appendMessage(string $runId, AgentMessage $message): void
    {
    }

    public function cancel(string $runId, ?string $reason = null): void
    {
    }

    public function answerHuman(string $runId, string $questionId, mixed $answer): void
    {
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
    }
}
