<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Hook\LlmStreamObserverInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Model\CostCalculatorInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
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
use Ineersa\CodingAgent\Agent\Execution\SessionAwareModelResolver;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiModelDefinition;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;
use Ineersa\CodingAgent\Config\SettingsOverrideWriter;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Entity\HatfieldSession;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\ProjectedSymfonyModelCatalog;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;
use Ineersa\CodingAgent\Session\Replay\SessionRunStateReplayService;
use Ineersa\CodingAgent\Session\RunHistoryIndex;
use Ineersa\CodingAgent\Session\SessionHistoryProvider;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\ChatGPTAuthFixture;
use Ineersa\CodingAgent\Tests\Support\ChatGPTNativeReplayFixture;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\HttpRequestBodyDecoder;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Auth\AuthStorageInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Factory;
use Symfony\AI\Platform\Bridge\OpenResponses\ResponsesModel;
use Symfony\AI\Platform\Platform;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class SessionHistoryProviderTest extends IsolatedKernelTestCase
{
    /** @param list<array<string, mixed>> $expected */
    #[DataProvider('nativeOutputProvider')]
    public function testColdCanonicalSessionReplayPreservesNativeItemsAndCacheIdentity(array $expected, bool $terminalMessages): void
    {
        $container = self::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        $entity = new HatfieldSession();
        $entity->cwd = (string) getcwd();
        $entity->model = 'openai-codex/gpt-5.5';
        $em->persist($entity);
        $em->flush();
        $runId = (string) $entity->id;
        $key = $entity->providerCacheKey;
        $bodies = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies, $expected, $terminalMessages): MockResponse {
            $bodies[] = HttpRequestBodyDecoder::decode($options);

            return ChatGPTNativeReplayFixture::response(1 === \count($bodies), $expected, $terminalMessages);
        });
        $store = $container->get(EventStoreInterface::class);
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'Read both fixtures']]);
        $result = $this->adapter($http, $container->get(HatfieldSessionStore::class))->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: $runId, messages: [$user])));
        $this->assertNull($result->error);
        $this->assertNotNull($result->assistantMessage);
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($runId, 0, 'run_started', ['payload' => ['messages' => [$user->toArray()]]]));
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($runId, 1, 'turn_advanced', ['turn_no' => 1, 'step_id' => 'read']));
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($runId, 1, 'llm_step_completed', ['step_id' => 'read', 'model' => 'openai-codex/gpt-5.5', 'assistant_message' => (new AgentMessageNormalizer())->assistantMessagePayload($result->assistantMessage)]));
        $codec = new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer());
        $calls = array_values(array_filter($expected, static fn (array $item): bool => 'function_call' === $item['type']));
        foreach ($calls as $index => $call) {
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($runId, 1, 'tool_execution_end', $codec->toEventPayload(new ToolCallResult(runId: $runId, turnNo: 1, stepId: 'read', attempt: 1, idempotencyKey: $call['call_id'], toolCallId: $call['call_id'].'|'.$call['id'], orderIndex: $index, result: new ToolResult($call['call_id'].'|'.$call['id'], 'read_file', [['type' => 'text', 'text' => 'contents']]), toolName: 'read_file'))));
        }
        if ([] !== $calls) {
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($runId, 1, 'tool_batch_committed', ['count' => \count($calls)]));
        }
        $this->assertFileExists(getcwd().'/.hatfield/sessions/'.$runId.'/events.jsonl');
        // Discard both the event-store instance and ORM identity map. Nothing from the streamed result feeds the next request.
        $em->clear();
        $sessions = new HatfieldSessionStore($container->get(AppConfig::class), $em, new EventDispatcher(), lockFactory: new LockFactory(new FlockStore()));
        $cold = new SessionRunEventStore($sessions, new EventPayloadNormalizer(), new LockFactory(new FlockStore()), new NullLogger(), new FileRunSequenceAllocator(), presentations: HistoryEventStoreFactory::presentationFactory());
        $history = (new SessionHistoryProvider($cold, $container->get(RunHistoryIndex::class)))->forSession($runId);
        $this->assertSame('Read both fixtures', $history->entries[0]->text);
        $coordinator = $container->get(SessionReplayCoordinator::class);
        $replay = new SessionRunStateReplayService($cold, $coordinator);
        $state = $replay->rebuildIfStale(RunState::queued($runId), $runId)->rebuiltState;
        $this->assertNotNull($state);
        $this->assertCount(2 + \count($calls), $state->messages);
        $next = $this->adapter($http, $sessions)->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: $runId, messages: $state->messages)));
        $this->assertNull($next->error);
        $this->assertSame($expected, ChatGPTNativeReplayFixture::replayedItems($bodies[1]));
        $this->assertSame($key, $bodies[0]['prompt_cache_key']);
        $this->assertSame($key, $bodies[1]['prompt_cache_key']);
        $this->assertSame(array_column($calls, 'call_id'), array_column(array_values(array_filter($bodies[1]['input'], static fn (array $item): bool => 'function_call_output' === ($item['type'] ?? null))), 'call_id'));
        $summaries = [];
        foreach ($expected as $item) {
            foreach ($item['summary'] ?? [] as $summary) {
                $summaries[] = $summary['text'];
            }
        }
        if ([] !== $summaries) {
            $this->assertSame(implode('', $summaries), $state->messages[1]->details['thinking']);
        }
    }

    public static function nativeOutputProvider(): array
    {
        $items = ChatGPTNativeReplayFixture::items();
        $reasoning = $items[0];
        $reasoning['summary'] = [['type' => 'summary_text', 'text' => 'A'], ['type' => 'summary_text', 'text' => 'B']];
        $second = $items[2];
        $second['summary'] = [['type' => 'summary_text', 'text' => 'C'], ['type' => 'summary_text', 'text' => 'D']];

        return ['empty summaries' => [$items, false], 'R M announced' => [[$reasoning, $items[4]], false], 'R C R M terminal message' => [[$reasoning, $items[1], $second, $items[5]], true]];
    }

    private function adapter(MockHttpClient $http, HatfieldSessionStore $sessions): LlmPlatformAdapter
    {
        $catalog = new HatfieldModelCatalog(new AiConfig(defaultModel: 'openai-codex/gpt-5.5', providers: ['openai-codex' => new AiProviderConfig('openai-codex', type: 'chatgpt', models: ['gpt-5.5' => new AiModelDefinition('gpt-5.5', toolCalling: true, reasoning: true)])]));
        $config = new AppConfig(new TuiConfig('default'), new LoggingConfig(), catalog: $catalog);
        $selection = new ModelSelectionService($config, new ModelResolver($config, $sessions, new NullLogger()), self::getContainer()->get(SettingsOverrideWriter::class), $sessions);
        $resolver = new SessionAwareModelResolver($selection, $catalog, $sessions, self::getContainer()->get(DeferredSubagentChildRepository::class));
        $record = ChatGPTAuthFixture::record();
        $storage = $this->createStub(AuthStorageInterface::class);
        $storage->method('update')->willReturnCallback(static fn (callable $update) => $update($record));
        $provider = Factory::createProvider(ChatGPTAuthFixture::service($storage, $http), $http, new ProjectedSymfonyModelCatalog(['gpt-5.5' => new AiModelDefinition('gpt-5.5')], ResponsesModel::class, 'openai-codex'), name: 'openai-codex');

        return new LlmPlatformAdapter(new NullRunOperationalStatusReader(), toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()), platform: new Platform([$provider]), transformContextHooks: [], convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())), streamObserver: $this->createStub(LlmStreamObserverInterface::class), costCalculator: $this->createStub(CostCalculatorInterface::class), logger: new NullLogger(), denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(), modelResolver: $resolver, providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()), errorClassifier: new LlmProviderErrorClassifier(), toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(), retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class), requestRetryPolicy: new LlmRequestRetryPolicy(), clock: new NativeClock());
    }
}
