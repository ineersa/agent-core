<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Infrastructure\SymfonyAi\ChatGPT;

use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Hook\LlmStreamObserverInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Model\CostCalculatorInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationOptions;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageToolCallSequenceValidator;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\DynamicToolDescriptionProcessor;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmPlatformAdapter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmProviderErrorClassifier;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderCompatibilityRequestShaper;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderRequestPreparer;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryPolicy;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Config\Ai\AiCatalog;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelDefinition;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ReasoningOptionsResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\ChatGPT\ChatGPTSymfonyAiProviderBuilder;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\SymfonyAiProviderFactory;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\ChatGPTAuthFixture;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\HttpRequestBodyDecoder;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Auth\AuthStorageInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Exception\SubscriptionLimitException;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Exception\SubscriptionPolicyException;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Platform;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ChatGPTSymfonyAiProviderBuilderTest extends TestCase
{
    public function testBundledGpt6ModelsSerializeSupportedEffortsAndFunctionTools(): void
    {
        $home = TestDirectoryIsolation::createProjectTempDir('gpt62-chatgpt');
        try {
            $settings = (new AiCatalog(\dirname(__DIR__, 5).'/config/ai-catalog.yaml', $home))->loadProviders()['ai'];
            $settings['providers']['openai-codex']['enabled'] = true;
            $ai = AiConfig::fromArray($settings);
            $resolver = new ReasoningOptionsResolver(new HatfieldModelCatalog($ai));
            $astra = $ai->providers['openai-codex']->models['gpt-6.3-astra'];
            $this->assertSame('GPT-6.3 Astra', $astra->name);
            $this->assertSame(128000, $settings['providers']['openai-codex']['models']['gpt-6.3-astra']['max_tokens']);
            $this->assertSame(['text', 'image'], $astra->input);
            $this->assertTrue($astra->toolCalling);
            foreach (['gpt-6.3-astra', 'gpt-6.2-astra', 'gpt-6.2-sol'] as $id) {
                foreach (['off', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'] as $level) {
                    // Exercise raw resolver options here. Production clamps minimal to low
                    // upstream; ModelResolverTest proves that composed path for every level.
                    $reasoning = $resolver->resolve(new AiModelReference('openai-codex', $id), $level);
                    $expected = \in_array($level, ['off', 'minimal'], true) ? [] : ['reasoning' => ['effort' => $level, 'summary' => 'auto']];
                    if ('gpt-6.3-astra' === $id && 'off' === $level) {
                        $expected = ['reasoning' => ['effort' => 'low', 'summary' => 'auto']];
                    }
                    $this->assertSame($expected, $reasoning);
                    $client = new MockHttpClient(static function (string $method, string $url, array $options) use ($id, $expected): MockResponse {
                        self::assertSame('POST', $method);
                        self::assertSame('https://api.openai.com/v1/responses', $url);
                        $body = HttpRequestBodyDecoder::decode($options);
                        self::assertSame($id, $body['model']);
                        if ([] === $expected) {
                            self::assertArrayNotHasKey('effort', $body['reasoning'] ?? []);
                        } else {
                            self::assertSame($expected['reasoning']['effort'], $body['reasoning']['effort']);
                        }
                        foreach (['temperature', 'top_p', 'presence_penalty', 'frequency_penalty', 'tools'] as $key) {
                            self::assertArrayNotHasKey($key, $body);
                        }
                        self::assertSame('additional_tools', $body['input'][0]['type']);
                        self::assertSame('function', $body['input'][0]['tools'][0]['type']);
                        self::assertSame('read_file', $body['input'][0]['tools'][0]['name']);

                        return self::response([['type' => 'response.output_text.delta', 'delta' => 'done'], ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => []]]]);
                    });
                    $adapter = $this->adapter($client, config: $ai->providers['openai-codex']);
                    $result = $adapter->invoke(new ModelInvocationRequest('openai-codex/'.$id, new ModelInvocationInput(messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'Read fixture']])]), new ModelInvocationOptions(extraOptions: $reasoning + [
                        'tools' => [['type' => 'function', 'name' => 'read_file', 'description' => 'Read fixture', 'parameters' => ['type' => 'object', 'properties' => []]]],
                        'temperature' => 0.5, 'top_p' => 0.9, 'presence_penalty' => 1, 'frequency_penalty' => 1, 'prompt_cache_key' => 'gpt62-fixture',
                    ])));
                    $this->assertNull($result->error);
                    $this->assertSame('done', $result->assistantMessage?->asText());
                }
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($home);
        }
    }

    public function testFreshProviderBuildDoesNotRequireOrReadSavedGrant(): void
    {
        $storage = $this->createMock(AuthStorageInterface::class);
        $storage->expects($this->never())->method('load');
        $storage->expects($this->never())->method('update');
        $client = new MockHttpClient(static function (): never { self::fail('Boot must not authenticate.'); });
        $builder = new ChatGPTSymfonyAiProviderBuilder(ChatGPTAuthFixture::service($storage, $client), $this->createStub(EventDispatcherInterface::class));
        $config = $this->config();
        $this->assertTrue($builder->supports($config));
        $this->assertFalse($builder->supports(new AiProviderConfig('old', type: 'codex')));
        $this->assertSame('gpt-6.1-sol', $builder->build($config, $client)->getModelCatalog()->getModel('openai-codex/gpt-6.1-sol')->getName());
    }

    public function testToolAndEncryptedReasoningRoundTripUsesFullHistoryAndKeepsIdentities(): void
    {
        $bodies = [];
        $first = [
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'reasoning', 'id' => 'rs_one', 'summary' => []]],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => ['type' => 'reasoning', 'id' => 'rs_one', 'encrypted_content' => 'opaque-reasoning', 'summary' => []]],
            ['type' => 'response.output_item.added', 'output_index' => 1, 'item' => ['type' => 'function_call', 'id' => 'fc_one', 'call_id' => 'call_one', 'name' => 'read_file', 'arguments' => '']],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_one', 'output_index' => 1, 'delta' => '{"path":"fixture.txt"}'],
            ['type' => 'response.output_item.done', 'output_index' => 1, 'item' => ['type' => 'function_call', 'id' => 'fc_one', 'call_id' => 'call_one', 'name' => 'read_file', 'arguments' => '{"path":"fixture.txt"}']],
            ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => []]],
        ];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies, $first): MockResponse {
            self::assertSame('https://api.openai.com/v1/responses', $url);
            self::assertSame(0.0, $options['max_duration']);
            self::assertSame(300.0, $options['timeout']);
            $bodies[] = HttpRequestBodyDecoder::decode($options);
            $events = 1 === \count($bodies) ? $first : [['type' => 'response.output_text.delta', 'delta' => 'done'], ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => []]]];

            return self::response($events);
        });
        $client = $client->withOptions(['max_duration' => 120]);
        $adapter = $this->adapter($client);
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'Read fixture.txt']]);
        $options = new ModelInvocationOptions(extraOptions: [
            'tools' => [['type' => 'function', 'name' => 'read_file', 'description' => 'Read a local fixture', 'parameters' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string']], 'required' => ['path']]]],
            'reasoning' => ['effort' => 'high'], 'previous_response_id' => 'forbidden', 'temperature' => 0.5,
            'max_output_tokens' => 10, 'hatfield_run_id' => 'internal', 'prompt_cache_key' => 'stable-cache-key',
        ]);
        $result = $adapter->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(runId: 'synthetic-run', messages: [$user]), $options));
        $this->assertNull($result->error);
        $this->assertNotNull($result->assistantMessage);
        $this->assertSame('call_one|fc_one', $result->assistantMessage->getToolCalls()[0]->getId());
        $assistant = (new AgentMessageNormalizer())->assistantMessage($result->assistantMessage, 'openai-codex/gpt-6.1-sol');
        $assistant = AgentMessage::fromPayload($assistant->toArray());
        $tool = new AgentMessage('tool', [['type' => 'text', 'text' => 'fixture contents']], toolCallId: 'call_one|fc_one', toolName: 'read_file');
        $next = $adapter->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(runId: 'synthetic-run', messages: [$user, $assistant, $tool]), $options));
        $this->assertNull($next->error);
        $this->assertSame('done', $next->assistantMessage?->asText());
        foreach ($bodies as $body) {
            $this->assertFalse($body['store']);
            $this->assertTrue($body['stream']);
            foreach (['previous_response_id', 'temperature', 'max_output_tokens', 'hatfield_run_id', 'tools'] as $key) {
                $this->assertArrayNotHasKey($key, $body);
            }
            $this->assertSame('stable-cache-key', $body['prompt_cache_key']);
            $this->assertSame('additional_tools', $body['input'][0]['type']);
            $this->assertSame('read_file', $body['input'][0]['tools'][0]['name']);
            $this->assertFalse($body['input'][0]['tools'][0]['strict']);
        }
        $items = array_column($bodies[1]['input'], null, 'type');
        $this->assertSame('opaque-reasoning', $items['reasoning']['encrypted_content']);
        $this->assertSame('fc_one', $items['function_call']['id']);
        $this->assertSame('call_one', $items['function_call']['call_id']);
        $this->assertSame('call_one', $items['function_call_output']['call_id']);
        $this->assertSame('fixture contents', $items['function_call_output']['output']);
    }

    public function testInterruptedUnfinishedToolStreamCannotDispatchOrPersistCompleteTool(): void
    {
        $client = new MockHttpClient(self::response([
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'function_call', 'id' => 'fc_partial', 'call_id' => 'call_partial', 'name' => 'read_file', 'arguments' => '']],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_partial', 'output_index' => 0, 'delta' => '{"path":'],
        ]));
        $result = $this->adapter($client)->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'read']])]), new ModelInvocationOptions(extraOptions: ['prompt_cache_key' => 'stable-cache-key'])));
        $this->assertNotNull($result->error);
        $this->assertSame([], $result->assistantMessage?->getToolCalls() ?? []);
    }

    #[DataProvider('subscriptionFailureProvider')]
    public function testSubscriptionFailureIsTerminalWithoutReplay(string $code, string $exceptionClass, bool $stream): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls, $code, $stream): MockResponse {
            ++$calls;

            $error = ['code' => $code, 'message' => 'Provider rejected subscription request'];

            return $stream
                ? self::response([['type' => 'response.failed', 'response' => ['status' => 'failed', 'error' => $error]]])
                : new MockResponse(json_encode(['error' => $error], \JSON_THROW_ON_ERROR), ['http_code' => 403]);
        });
        $result = $this->adapter($client, maxRetries: 2)->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'hello']])]), new ModelInvocationOptions(extraOptions: ['prompt_cache_key' => 'stable-cache-key'])));
        $this->assertSame(1, $calls);
        $this->assertNotNull($result->error);
        $this->assertSame($exceptionClass, $result->error['type']);
        $this->assertFalse($result->error['retryable']);
        $this->assertStringContainsString('Provider rejected subscription request', $result->error['message']);
        $this->assertStringContainsString($code, $result->error['message']);
        $this->assertStringContainsString('Provider rejected subscription request', $result->error['user_message']);
    }

    public static function subscriptionFailureProvider(): array
    {
        $cases = [];
        foreach (['insufficient_quota', 'subscription_sharing_usage_limit_exceeded', 'subscription_sharing_user_not_eligible', 'subscription_sharing_unsupported_capability', 'subscription_sharing_route_not_supported', 'chatpass_v2_scope_not_authorized', 'chatpass_v2_invalid_authorization_context', 'subscription_sharing_invalid_user'] as $code) {
            $exceptionClass = \in_array($code, ['insufficient_quota', 'subscription_sharing_usage_limit_exceeded'], true) ? SubscriptionLimitException::class : SubscriptionPolicyException::class;
            foreach ([false, true] as $stream) {
                $cases[$code.($stream ? '-sse' : '-http')] = [$code, $exceptionClass, $stream];
            }
        }

        return $cases;
    }

    public function testCancelBeforeFirstDeltaAbortsWithoutPersistingTools(): void
    {
        $token = new class implements CancellationTokenInterface {
            public function isCancellationRequested(): bool
            {
                return true;
            }
        };
        $client = new MockHttpClient(static function (): never { self::fail('A pre-cancelled stream must not open HTTP.'); });
        $result = $this->adapter($client)->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'hello']])]), new ModelInvocationOptions(cancelToken: $token, extraOptions: ['prompt_cache_key' => 'stable-cache-key'])));
        $this->assertSame('aborted', $result->stopReason);
        $this->assertNull($result->error);
        $this->assertNull($result->assistantMessage);
    }

    public function testCancellationDuringSilentTransportWaitDropsUnconsumedText(): void
    {
        $token = new class implements CancellationTokenInterface {
            public bool $requested = false;

            public function isCancellationRequested(): bool
            {
                return $this->requested;
            }
        };
        // The transport generator is the barrier: cancellation is requested only
        // after a buffered body chunk, then an empty chunk represents a silent wait.
        $body = (static function () use ($token): \Generator {
            yield 'data: {"type":"response.output_text.delta","delta":"visible"}'."\n\n";
            $token->requested = true;
            yield '';
            self::fail('No body may be consumed after cancellation.');
        })();
        $response = new MockResponse($body, ['response_headers' => ['content-type: text/event-stream']]);
        $result = $this->adapter(new MockHttpClient($response))->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'hello']])]), new ModelInvocationOptions(cancelToken: $token, extraOptions: ['prompt_cache_key' => 'stable-cache-key'])));
        $this->assertSame('aborted', $result->stopReason);
        $this->assertNull($result->error);
        $this->assertNull($result->assistantMessage, 'Unconsumed buffered text must not become a canonical response.');
        $this->assertSame([], $result->assistantMessage?->getToolCalls() ?? []);
        $this->assertTrue($token->requested, 'The transport-wait barrier must request cancellation.');
    }

    #[DataProvider('nativeMessageBoundaryProvider')]
    public function testNativeItemsSurviveCanonicalEventSaveAndColdReplay(bool $terminalMessages): void
    {
        $reasoning = static fn (string $id): array => ['type' => 'reasoning', 'id' => $id, 'encrypted_content' => 'encrypted-'.$id, 'summary' => []];
        $call = static fn (string $id): array => ['arguments' => '{}', 'call_id' => $id, 'name' => 'read_file', 'type' => 'function_call', 'id' => 'fc_'.$id];
        $message = static fn (string $id, string $phase, string $text): array => ['type' => 'message', 'id' => $id, 'role' => 'assistant', 'phase' => $phase, 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []], ['type' => 'output_text', 'text' => '', 'annotations' => []]]];
        $expected = [$message('msg_prefix', 'commentary', 'same'), $reasoning('rs_one'), $call('call_one'), $reasoning('rs_two'), $call('call_two'), $message('msg_one', 'commentary', 'same'), $message('msg_two', 'commentary', 'same'), $message('msg_final', 'final_answer', 'same'), $message('msg_empty', 'final_answer', '')];
        $events = [];
        foreach ($expected as $index => $item) {
            if ($terminalMessages && 'message' === $item['type']) {
                continue;
            }
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => $item];
            if ('message' === $item['type'] && 'msg_empty' !== $item['id']) {
                $events[] = ['type' => 'response.output_text.delta', 'delta' => 'same'];
            }
            $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
        }
        $events[] = ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => $terminalMessages ? $expected : []]];
        $bodies = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies, $events): MockResponse {
            $bodies[] = HttpRequestBodyDecoder::decode($options);

            return self::response(1 === \count($bodies) ? $events : [['type' => 'response.output_text.delta', 'delta' => 'done'], ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => []]]]);
        });
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'Read local fixtures']]);
        $result = $this->adapter($client)->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(messages: [$user]), new ModelInvocationOptions(extraOptions: ['prompt_cache_key' => 'stable-cache-key'])));
        $this->assertNull($result->error);
        $this->assertNotNull($result->assistantMessage);
        $directory = TestDirectoryIsolation::createProjectTempDir('chatgpt-cold-replay');
        try {
            $createStore = function () use ($directory): SessionRunEventStore {
                $sessions = new HatfieldSessionStore(
                    new AppConfig(new TuiConfig('default'), new LoggingConfig(), cwd: $directory),
                    $this->createStub(EntityManagerInterface::class),
                    new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));

                return new SessionRunEventStore($sessions, new EventPayloadNormalizer(), new LockFactory(new FlockStore()), new NullLogger(), new FileRunSequenceAllocator(), presentations: HistoryEventStoreFactory::presentationFactory());
            };
            $payload = (new AgentMessageNormalizer())->assistantMessagePayload($result->assistantMessage);
            PreparedEventStoreSeeder::append($createStore(), RunEvent::forAppend(runId: 'fixture', turnNo: 1, type: 'llm_step_completed', payload: ['assistant_message' => $payload, 'model' => 'openai-codex/gpt-6.1-sol']));
            $this->assertFileExists($directory.'/.hatfield/sessions/fixture/events.jsonl');
            $event = $createStore()->allFor('fixture')[0];
            $assistant = (new ReplayAssistantMessageFactory())->create($event->payload['assistant_message'] + ['model' => $event->payload['model']]);
            $this->assertNotNull($assistant);
            $tools = [];
            foreach (['call_one', 'call_two'] as $id) {
                $tools[] = new AgentMessage('tool', [['type' => 'text', 'text' => 'contents']], toolCallId: $id.'|fc_'.$id, toolName: 'read_file');
            }
            $next = $this->adapter($client)->invoke(new ModelInvocationRequest('openai-codex/gpt-6.1-sol', new ModelInvocationInput(messages: [$user, $assistant, ...$tools]), new ModelInvocationOptions(extraOptions: ['prompt_cache_key' => 'stable-cache-key'])));
            $this->assertNull($next->error);
            $native = array_values(array_filter($bodies[1]['input'], static fn (array $item): bool => \in_array($item['type'] ?? null, ['reasoning', 'function_call', 'message'], true) && 'user' !== ($item['role'] ?? null)));
            $this->assertSame($expected, $native);
            $foreign = (new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock()))->toMessageBagForTarget([$assistant], 'foreign/model')->getMessages()[0];
            $this->assertInstanceOf(AssistantMessage::class, $foreign);
            foreach ($foreign->getContent() as $part) {
                if ($part instanceof Text) {
                    $this->assertNull($part->getSignature());
                }
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public static function nativeMessageBoundaryProvider(): array
    {
        return ['streamed' => [false], 'terminal-only' => [true]];
    }

    private function config(): AiProviderConfig
    {
        return new AiProviderConfig('openai-codex', type: 'chatgpt', models: ['gpt-6.1-sol' => new AiModelDefinition('gpt-6.1-sol', toolCalling: true, reasoning: true)]);
    }

    private function adapter(MockHttpClient $client, int $maxRetries = 0, ?AiProviderConfig $config = null): LlmPlatformAdapter
    {
        $record = ChatGPTAuthFixture::record();
        $storage = $this->createStub(AuthStorageInterface::class);
        $storage->method('update')->willReturnCallback(static fn (callable $update) => $update($record));
        $builder = new ChatGPTSymfonyAiProviderBuilder(ChatGPTAuthFixture::service($storage, $client), $this->createStub(EventDispatcherInterface::class));

        return new LlmPlatformAdapter(new NullRunOperationalStatusReader(), toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()), platform: new Platform((new SymfonyAiProviderFactory(
            new AppConfig(new TuiConfig('default'), new LoggingConfig(), catalog: new HatfieldModelCatalog(new AiConfig(providers: ['openai-codex' => $config ?? $this->config()]))),
            $this->createStub(EventDispatcherInterface::class), [$builder], httpClient: $client,
        ))->createProviders()), transformContextHooks: [], convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock())), streamObserver: $this->createStub(LlmStreamObserverInterface::class), costCalculator: $this->createStub(CostCalculatorInterface::class), logger: new NullLogger(), denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(), modelResolver: PlatformCollaborators::modelResolver(), providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()), errorClassifier: new LlmProviderErrorClassifier(), toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(), retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class), requestRetryPolicy: new LlmRequestRetryPolicy(maxRetries: $maxRetries, baseDelayMs: 0), clock: new NativeClock());
    }

    /** @param list<array<string, mixed>> $events */
    private static function response(array $events): MockResponse
    {
        $body = '';
        foreach ($events as $event) {
            $body .= 'data: '.json_encode($event, \JSON_THROW_ON_ERROR)."\n\n";
        }

        return new MockResponse($body, ['response_headers' => ['content-type: text/event-stream']]);
    }
}
