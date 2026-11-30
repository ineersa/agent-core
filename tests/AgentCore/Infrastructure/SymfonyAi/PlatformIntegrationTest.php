<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\ConvertToLlmHookInterface;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Hook\LlmStreamObserverInterface;
use Ineersa\AgentCore\Contract\Hook\TransformContextHookInterface;
use Ineersa\AgentCore\Contract\Model\ImageCapabilityCheckerInterface;
use Ineersa\AgentCore\Contract\Model\ModelResolverInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Model\CostCalculatorInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationOptions;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\ModelResolutionOptions;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Domain\Model\ResolvedModel;
use Ineersa\AgentCore\Domain\Run\RunStatus;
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
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\AiCost;
use Ineersa\CodingAgent\Config\Ai\AiCostCalculator;
use Ineersa\CodingAgent\Config\Ai\AiModelDefinition;
use Ineersa\CodingAgent\Config\Ai\AiProviderConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\ProjectedSymfonyModelCatalog;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ImageProcessing\ImageGatingConvertHook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Bridge\Generic\Completions\ResultConverter as GenericCompletionsResultConverter;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\ResultConverter as ChatGptResultConverter;
use Symfony\AI\Platform\Bridge\OpenResponses\Contract\OpenResponsesContract;
use Symfony\AI\Platform\Bridge\OpenResponses\ResponsesModel;
use Symfony\AI\Platform\Bridge\OpenResponses\ResultConverter as OpenResponsesResultConverter;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface as SymfonyPlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\RawSseStream;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PlatformIntegrationTest extends TestCase
{
    public function testPlatformInvokerAppliesContextAndConversionHooksAndInjectsDynamicToolDescriptions(): void
    {
        $calls = [];

        $transformHook = new class($calls) implements TransformContextHookInterface {
            /** @param list<string> $calls */
            public function __construct(private array &$calls)
            {
            }

            public function transformContext(array $messages, ?CancellationTokenInterface $cancelToken = null, ?string $runId = null): array
            {
                $this->calls[] = 'transform_context';

                return $messages;
            }
        };

        $convertHook = new class($calls) implements ConvertToLlmHookInterface {
            /** @param list<string> $calls */
            public function __construct(private array &$calls)
            {
            }

            public function convertToLlm(array $messages, ?CancellationTokenInterface $cancelToken = null, string $modelName = ''): MessageBag
            {
                $this->calls[] = 'convert_to_llm';

                return new MessageBag(Message::ofUser('converted'));
            }
        };

        $modelResolver = new class implements ModelResolverInterface {
            public function resolve(
                string $defaultModel,
                bool $hasConversationMessages,
                ModelInvocationInput $input,
                ModelResolutionOptions $options,
            ): ResolvedModel {
                unset($hasConversationMessages, $input, $options);

                return new ResolvedModel(model: $defaultModel.'-resolved', providerOptions: ['max_tokens' => 64]);
            }
        };

        $toolbox = new class implements ToolboxInterface {
            public function getTools(): array
            {
                return [new Tool(
                    reference: new ExecutionReference(self::class),
                    name: 'web_search',
                    description: 'Search docs for turn 2',
                    parameters: [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string'],
                        ],
                        'required' => ['query'],
                    ],
                )];
            }

            public function execute(ToolCall $toolCall): SymfonyToolResult
            {
                throw new \LogicException('Not used in this test.');
            }
        };

        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage(promptTokens: 7, completionTokens: 3, totalTokens: 10));
        $platform = $this->createSymfonyPlatform(
            modelClient: $modelClient,
            streamFactory: static fn (): iterable => [
                new TextDelta('Hello'),
                new TextDelta(' world'),
            ],
        );

        $adapter = new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor($toolbox, toolSetResolver: PlatformCollaborators::toolSetResolver('web_search')),
            platform: $platform,
            transformContextHooks: [$transformHook],
            convertToLlmHook: $convertHook,
            streamObserver: $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: $modelResolver,
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(),
            clock: new NativeClock(),
        );

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-stage-05',
                turnNo: 2,
                toolsRef: 'tools:run-stage-05:2',
                stepId: 'turn-2-llm-1',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'ping']])],
            ),
            options: new ModelInvocationOptions(
                extraOptions: [
                    'thinking_level' => 'low',
                    'tool_descriptions' => [
                        'web_search' => 'Search docs for turn 2 (override)',
                    ],
                ],
            ),
        ));

        $this->assertSame(['transform_context', 'convert_to_llm'], $calls);
        $this->assertSame('gpt-test-resolved', $modelClient->capturedModel);
        $this->assertTrue($modelClient->capturedOptions['stream']);
        $this->assertSame(64, $modelClient->capturedOptions['max_tokens']);
        $this->assertSame('Search docs for turn 2 (override)', $modelClient->capturedOptions['tools'][0]['function']['description']);
        $this->assertArrayNotHasKey('_agent_core_invocation', $modelClient->capturedOptions);
        $this->assertArrayNotHasKey('thinking_level', $modelClient->capturedOptions);
        $this->assertArrayNotHasKey('run_id', $modelClient->capturedOptions);
        $this->assertArrayNotHasKey('turn_no', $modelClient->capturedOptions);
        $this->assertArrayNotHasKey('tools_ref', $modelClient->capturedOptions);

        $this->assertSame('Hello world', $response->assistantMessage?->asText());
        $this->assertNull($response->stopReason);
        $this->assertSame(7, $response->usage['input_tokens']);
        $this->assertSame(3, $response->usage['output_tokens']);
        $this->assertSame(10, $response->usage['total_tokens']);
        $this->assertSame(
            ['web_search'],
            $response->availableTools,
            'Final provider-visible tool names must be captured after description override',
        );
        $this->assertGreaterThan(
            0,
            $response->availableToolsSchemaTokensEstimate,
            'Aggregate schema token estimate must be positive for a non-empty final tool set',
        );
    }

    public function testProviderQualifiedModelRoutesThroughOwningCatalogWithoutMetadata(): void
    {
        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage());
        $model = new AiModelDefinition(
            id: 'flash',
            name: 'flash',
            contextWindow: 8000,
            input: ['text'],
            toolCalling: false,
            reasoning: false,
        );
        $provider = new Provider(
            name: 'llama_cpp',
            modelClients: [$modelClient],
            resultConverters: [new FakeStreamResultConverter(
                static fn (): iterable => [new TextDelta('response')],
            )],
            modelCatalog: new ProjectedSymfonyModelCatalog(
                ['flash' => $model],
                providerId: 'llama_cpp',
            ),
        );
        $otherProvider = new Provider(
            name: 'other',
            modelClients: [$modelClient],
            resultConverters: [new FakeStreamResultConverter(
                static fn (): iterable => [new TextDelta('wrong provider')],
            )],
            modelCatalog: new ProjectedSymfonyModelCatalog(
                ['flash' => $model],
                providerId: 'other',
            ),
        );
        $platform = new Platform(providers: [$otherProvider, $provider]);

        $result = $platform->invoke(
            'llama_cpp/flash',
            new MessageBag(Message::ofUser('Hello')),
        );

        $stream = $result->getResult();
        $this->assertInstanceOf(StreamResult::class, $stream);
        $this->assertSame(
            ['response'],
            array_map(
                static fn (TextDelta $delta): string => $delta->getText(),
                iterator_to_array($stream->getContent()),
            ),
        );
        $this->assertSame('flash', $modelClient->capturedModel);
    }

    /**
     * Regression test for GitHub issue #122 cost path.
     *
     * The bug: when ModelInvocationRequest->model is empty string (the
     * empty model string sentinel) and the real model
     * is resolved later via ModelResolverInterface, cost calculation
     * was skipped because extractUsage received the empty model name.
     *
     * After the fix (b86e4aba), LlmPlatformAdapter resolves the model
     * via ModelResolverInterface BEFORE consuming the stream, so
     * extractUsage receives the real model ref and computes cost.
     */
    public function testCostIsCalculatedWhenRequestModelIsEmptyButResolverReturnsPricedModel(): void
    {
        $costCalculator = new class implements CostCalculatorInterface {
            public ?string $capturedModel = null;

            /** @var array<string, mixed> */
            public array $capturedUsage = [];

            public function calculateCost(string $modelRef, array $usage): float
            {
                $this->capturedModel = $modelRef;
                $this->capturedUsage = $usage;

                return 42.0;
            }
        };

        $modelResolver = new class implements ModelResolverInterface {
            public function resolve(
                string $defaultModel,
                bool $hasConversationMessages,
                ModelInvocationInput $input,
                ModelResolutionOptions $options,
            ): ResolvedModel {
                unset($defaultModel, $hasConversationMessages, $input, $options);

                return new ResolvedModel(model: 'test/priced-model');
            }
        };

        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage(
            promptTokens: 1000,
            completionTokens: 500,
            totalTokens: 1500,
        ));

        $platform = $this->createSymfonyPlatform(
            modelClient: $modelClient,
            streamFactory: static fn (): iterable => [new TextDelta('response')],
        );

        $adapter = new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
            platform: $platform,
            transformContextHooks: [],
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())),
            streamObserver: $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $costCalculator,
            logger: new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: $modelResolver,
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(),
            clock: new NativeClock(),
        );

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: '', // empty model string
            input: new ModelInvocationInput(
                runId: 'run-cost-01',
                turnNo: 1,
                stepId: 'turn-1-llm-1',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'ping']])],
            ),
        ));

        // The cost calculator must have been called with the resolved model ref,
        // NOT the empty request model.  This was the root cause: empty model
        // skipped cost calculation at the '' !== $modelName guard.
        $this->assertSame('test/priced-model', $costCalculator->capturedModel, 'Cost calculator should receive the resolved model, not the empty request model.');
        $this->assertSame(1000, $costCalculator->capturedUsage['input_tokens'] ?? null);
        $this->assertSame(500, $costCalculator->capturedUsage['output_tokens'] ?? null);

        // The usage array must contain the computed cost.
        $this->assertArrayHasKey('cost', $response->usage, 'Usage should contain a cost key.');
        $this->assertSame(42.0, $response->usage['cost']);

        // Token counts still flow through independently.
        $this->assertSame(1000, $response->usage['input_tokens']);
        $this->assertSame(500, $response->usage['output_tokens']);
        $this->assertSame(1500, $response->usage['total_tokens']);
    }

    public function testImageRefSurvivesAdapterConvertWhenRequestCarriesActualVisionModel(): void
    {
        $tmpDir = TestDirectoryIsolation::createOsTempDir('platform-image-gate');
        try {
            $imagePath = $tmpDir.'/vision-gate.png';
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
            file_put_contents($imagePath, $png);

            $messages = [
                new AgentMessage('user', [['type' => 'text', 'text' => 'describe image']]),
                new AgentMessage(
                    role: 'assistant',
                    content: [['type' => 'text', 'text' => 'Calling view_image']],
                    metadata: ['tool_calls' => [[
                        'id' => 'call_view', 'name' => 'view_image', 'args' => ['path' => $imagePath], 'order_index' => 0,
                    ]]],
                ),
                new AgentMessage(role: 'tool', content: [], toolCallId: 'call_view', toolName: 'view_image', toolResponse: new ToolResult('call_view', 'view_image', [
                    ['type' => 'text', 'text' => '{"type":"view_image"}'],
                    ['type' => 'image_ref', 'path' => $imagePath, 'media_type' => 'image/png', 'bytes' => \strlen($png), 'width' => 1, 'height' => 1],
                ])),
            ];

            $checker = $this->createStub(ImageCapabilityCheckerInterface::class);
            $checker->method('supportsImages')->willReturn(true);

            $imageGatingHook = new ImageGatingConvertHook(
                $checker,
                new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer()),
            );

            $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage(
                promptTokens: 10,
                completionTokens: 5,
                totalTokens: 15,
            ));

            $platform = $this->createSymfonyPlatform(
                modelClient: $modelClient,
                streamFactory: static fn (): iterable => [new TextDelta('ok')],
            );

            $adapter = new LlmPlatformAdapter(
                statusReader: new NullRunOperationalStatusReader(),
                toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
                platform: $platform,
                transformContextHooks: [],
                convertToLlmHook: $imageGatingHook,
                streamObserver: $this->createStub(LlmStreamObserverInterface::class),
                costCalculator: $this->createStub(CostCalculatorInterface::class),
                logger: new NullLogger(),
                denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
                modelResolver: PlatformCollaborators::modelResolver(),
                providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
                errorClassifier: new LlmProviderErrorClassifier(),
                toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
                retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
                requestRetryPolicy: new LlmRequestRetryPolicy(),
                clock: new NativeClock(),
            );

            $adapter->invoke(new ModelInvocationRequest(
                model: 'llama_cpp/flash',
                input: new ModelInvocationInput(
                    runId: 'run-image-gate-01',
                    turnNo: 1,
                    stepId: 'turn-1-llm-1',
                    messages: $messages,
                ),
            ));

            $payload = $modelClient->capturedPayload;
            $this->assertIsArray($payload);
            $serialized = json_encode($payload);
            $this->assertIsString($serialized);
            $this->assertStringNotContainsString('does not support images', $serialized, 'Convert hooks must receive the actual request model, not an empty sentinel.');
        } finally {
            TestDirectoryIsolation::removeDirectory($tmpDir);
        }
    }

    public function testStreamingCancellationReturnsAbortedWithPartialOutput(): void
    {
        $resumedAfterCancellation = false;
        $platform = $this->createSymfonyPlatform(
            modelClient: new FakeSymfonyModelClient(new FakeTokenUsage(promptTokens: 11, completionTokens: 4, totalTokens: 15)),
            streamFactory: static function () use (&$resumedAfterCancellation): \Generator {
                yield new TextDelta('A');
                yield new TextDelta('B');
                $resumedAfterCancellation = true;
                yield new TextDelta('C');
            },
        );

        // Poll 1 = before-stream; poll 2 = first delta (keep Running, emit A);
        // poll 3 = second delta (Cancelling → abort with partial "A").
        $statusReader = new MutableRunOperationalStatusReader('run-cancel', cancelAfterReads: 2);
        $adapter = new LlmPlatformAdapter(
            statusReader: $statusReader,
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
            platform: $platform,
            transformContextHooks: [],
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())),
            streamObserver: $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: PlatformCollaborators::modelResolver(),
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(),
            clock: new NativeClock(),
        );

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-cancel',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'cancel me']])],
            ),
        ));

        $this->assertSame('aborted', $response->stopReason);
        $this->assertSame('A', $response->assistantMessage?->asText());
        $this->assertSame(15, $response->usage['total_tokens']);
        $this->assertTrue($response->receivedStreamDeltas);
        $this->assertFalse($resumedAfterCancellation, 'Partial reconstruction must not drain the cancelled provider stream.');
    }

    public function testStreamingCancellationAfterLastDeltaStillAborts(): void
    {
        $platform = $this->createSymfonyPlatform(
            modelClient: new FakeSymfonyModelClient(new FakeTokenUsage(promptTokens: 3, completionTokens: 1, totalTokens: 4)),
            streamFactory: static fn (): iterable => [
                new TextDelta('done'),
            ],
        );

        // Keep Running through before/during polls; cancel only on the end-of-stream check.
        $statusReader = new MutableRunOperationalStatusReader('run-cancel-end', cancelAfterReads: 2);
        $adapter = new LlmPlatformAdapter(
            statusReader: $statusReader,
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
            platform: $platform,
            transformContextHooks: [],
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())),
            streamObserver: $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: PlatformCollaborators::modelResolver(),
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(),
            clock: new NativeClock(),
        );

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-cancel-end',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'cancel after stream']])],
            ),
        ));

        $this->assertSame('aborted', $response->stopReason);
        $this->assertSame('done', $response->assistantMessage?->asText());
    }

    public function testThinkingOnlyStreamRecoversWithinApplicationBudget(): void
    {
        $calls = 0;
        $adapter = $this->createAdapterWithRetryPolicy(
            maxRetries: 2,
            streamFactory: static function () use (&$calls): iterable {
                ++$calls;
                if (1 === $calls) {
                    return [
                        new ThinkingStart(),
                        new ThinkingDelta('reasoning only'),
                        new ThinkingComplete('reasoning only'),
                    ];
                }

                return [new TextDelta('recovered')];
            },
        );

        $result = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-thinking-recover',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'reason']])],
            ),
        ));

        $this->assertNull($result->error);
        $this->assertSame('recovered', $result->assistantMessage?->asText());
        $this->assertSame(2, $calls);
    }

    public function testThinkingOnlyStreamExhaustsApplicationBudget(): void
    {
        $calls = 0;
        $adapter = $this->createAdapterWithRetryPolicy(
            maxRetries: 1,
            streamFactory: static function () use (&$calls): iterable {
                ++$calls;

                return [
                    new ThinkingStart(),
                    new ThinkingDelta('still thinking'),
                    new ThinkingComplete('still thinking'),
                ];
            },
        );

        $result = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-thinking-exhaust',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'reason']])],
            ),
        ));

        $this->assertSame(2, $calls);
        $this->assertSame('empty_assistant_content', $result->error['type'] ?? null);
        $this->assertFalse($result->error['retryable'] ?? true);
        $this->assertTrue($result->error['retry_exhausted'] ?? false);
        $this->assertSame(1, $result->error['retry_attempt_index'] ?? null);
        $this->assertTrue($result->receivedStreamDeltas);
    }

    public function testEmptyStreamExhaustsApplicationBudget(): void
    {
        $calls = 0;
        $adapter = $this->createAdapterWithRetryPolicy(
            maxRetries: 1,
            streamFactory: static function () use (&$calls): iterable {
                ++$calls;

                return [];
            },
        );

        $result = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-empty-stream',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'empty']])],
            ),
        ));

        $this->assertSame(2, $calls);
        $this->assertSame('empty_response', $result->error['type'] ?? null);
        $this->assertFalse($result->error['retryable'] ?? true);
        $this->assertTrue($result->error['retry_exhausted'] ?? false);
        $this->assertFalse($result->receivedStreamDeltas);
        $this->assertNull($result->assistantMessage);
    }

    public function testRepeatedThinkingSegmentsPreserveNativePartsAndCumulativeObserverText(): void
    {
        $observedCompletions = [];
        $observer = $this->createMock(LlmStreamObserverInterface::class);
        $observer->expects($this->exactly(7))->method('onDelta')->willReturnCallback(static function (string $runId, ?string $stepId, DeltaInterface $delta) use (&$observedCompletions): void {
            if ($delta instanceof ThinkingComplete) {
                $observedCompletions[] = $delta->getThinking();
            }
        });
        $adapter = $this->createAdapter(streamFactory: static fn (): iterable => [
            new ThinkingStart(),
            new ThinkingDelta("First reasoning summary.\n"),
            new ThinkingComplete("First reasoning summary.\n"),
            new ThinkingStart(),
            // Segment-local text may happen to repeat the prior segment's prefix.
            new ThinkingDelta("First reasoning summary.\nRefined independently."),
            new ThinkingComplete("First reasoning summary.\nRefined independently."),
            // Final text keeps this out of the thinking-only retry path while still
            // proving native reconstruction and cumulative observer completions.
            new TextDelta('done'),
        ], streamObserver: $observer);

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-reasoning-segments',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'reason']])],
            ),
        ));

        $this->assertTrue($response->receivedStreamDeltas);
        $expectedThinking = "First reasoning summary.\nFirst reasoning summary.\nRefined independently.";
        $this->assertSame(["First reasoning summary.\n", $expectedThinking], $observedCompletions);

        $thinking = $response->assistantMessage?->getThinking() ?? [];
        $this->assertCount(2, $thinking);
        $this->assertSame("First reasoning summary.\n", $thinking[0]->getContent());
        $this->assertSame("First reasoning summary.\nRefined independently.", $thinking[1]->getContent());
        $this->assertNotNull($response->assistantMessage);
        $normalized = (new AgentMessageNormalizer())->assistantMessage($response->assistantMessage);
        $this->assertSame($expectedThinking, $normalized->details['thinking'] ?? null);
    }

    public function testTwoFinalizedReasoningItemsReplayInFullHistory(): void
    {
        $first = ['type' => 'reasoning', 'id' => 'rs_first', 'encrypted_content' => 'enc_first'];
        $second = ['type' => 'reasoning', 'id' => 'rs_second', 'encrypted_content' => 'enc_second'];
        $adapter = $this->createAdapter(streamFactory: static fn (): iterable => [
            new ThinkingComplete('first', json_encode($first, \JSON_THROW_ON_ERROR)),
            new ThinkingComplete('second', json_encode($second, \JSON_THROW_ON_ERROR)),
            new ToolCallComplete([new ToolCall('call_one|fc_one', 'bash', ['command' => 'pwd'])]),
        ]);
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'first']]);
        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-5.6-luna',
            input: new ModelInvocationInput(runId: 'run-two-reasoning', messages: [$user]),
        ));
        $this->assertNull($response->error);
        $this->assertNotNull($response->assistantMessage);

        $assistant = (new AgentMessageNormalizer())->assistantMessage($response->assistantMessage, 'openai-codex/gpt-5.6-luna');
        $this->assertSame('firstsecond', $assistant->details['thinking'] ?? null);
        $this->assertSame([
            ['type' => 'thinking', 'text' => 'first', 'thinking_signature' => json_encode($first, \JSON_THROW_ON_ERROR)],
            ['type' => 'thinking', 'text' => 'second', 'thinking_signature' => json_encode($second, \JSON_THROW_ON_ERROR)],
            ['type' => 'tool_call', 'tool_call_index' => 0],
        ], $assistant->content);

        $assistant = AgentMessage::fromPayload($assistant->toArray());
        $this->assertNotNull($assistant);
        $tool = new AgentMessage('tool', [], toolCallId: 'call_one|fc_one', toolName: 'bash', toolResponse: new ToolResult('call_one|fc_one', 'bash', [['type' => 'text', 'text' => 'done']]));
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());
        $contract = OpenResponsesContract::create();
        $model = new ResponsesModel('gpt-5.6-luna');
        $initial = $contract->createRequestPayload($model, $converter->toMessageBagForTarget([$user], 'openai-codex/gpt-5.6-luna'), []);
        $followUp = $contract->createRequestPayload($model, $converter->toMessageBagForTarget([$user, $assistant, $tool], 'openai-codex/gpt-5.6-luna'), []);
        $this->assertSame([$first, $second], \array_slice($followUp['input'], 1, 2));
        $this->assertSame('function_call', $followUp['input'][3]['type']);
        $this->assertSame('function_call_output', $followUp['input'][4]['type']);
    }

    public function testZeroArgumentChatGPTToolCallReplaysObjectArgumentsAndToolOutput(): void
    {
        $providerCall = [
            'type' => 'function_call',
            'id' => 'fc_zero',
            'status' => 'completed',
            'call_id' => 'call_zero',
            'name' => 'task_list',
            'arguments' => '{}',
        ];
        $adapter = $this->createAdapter(streamFactory: static fn (): iterable => [
            new ToolCallComplete([new ToolCall('call_zero|fc_zero', 'task_list', [])]),
        ]);
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'list tasks']]);
        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-6-sol',
            input: new ModelInvocationInput(runId: 'run-zero-arguments', messages: [$user]),
        ));
        $this->assertNull($response->error);
        $this->assertNotNull($response->assistantMessage);

        $assistant = (new AgentMessageNormalizer())->assistantMessage($response->assistantMessage, 'openai-codex/gpt-6-sol');
        $assistant = AgentMessage::fromPayload($assistant->toArray());
        $this->assertNotNull($assistant);
        $this->assertSame([], $assistant->metadata['tool_calls'][0]['arguments'] ?? null);

        $tool = new AgentMessage('tool', [], toolCallId: 'call_zero|fc_zero', toolName: 'task_list', toolResponse: new ToolResult('call_zero|fc_zero', 'task_list', [['type' => 'text', 'text' => 'done']]));
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());
        $contract = OpenResponsesContract::create();
        $model = new ResponsesModel('gpt-6-sol');
        $target = 'openai-codex/gpt-6-sol';
        $initial = $contract->createRequestPayload($model, $converter->toMessageBagForTarget([$user], $target), []);
        $followUp = $contract->createRequestPayload($model, $converter->toMessageBagForTarget([$user, $assistant, $tool], $target), []);

        $this->assertSame('{}', $followUp['input'][1]['arguments'] ?? null);
    }

    public function testInterleavedReasoningCommentaryPreservesProviderOrderOnReplay(): void
    {
        $first = ['type' => 'reasoning', 'id' => 'rs_first', 'encrypted_content' => 'enc_first'];
        $second = ['type' => 'reasoning', 'id' => 'rs_second', 'encrypted_content' => 'enc_second'];
        $adapter = $this->createAdapter(streamFactory: static fn (): iterable => [
            new ThinkingComplete('first', json_encode($first, \JSON_THROW_ON_ERROR)),
            new TextDelta('commentary'),
            new ThinkingComplete('second', json_encode($second, \JSON_THROW_ON_ERROR)),
            new ToolCallComplete([new ToolCall('call_one|fc_one', 'bash', ['command' => 'pwd'])]),
        ]);
        $user = new AgentMessage('user', [['type' => 'text', 'text' => 'first']]);
        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'gpt-5.6-luna',
            input: new ModelInvocationInput(runId: 'run-interleaved-reasoning', messages: [$user]),
        ));
        $this->assertNull($response->error);
        $this->assertNotNull($response->assistantMessage);

        $assistant = (new AgentMessageNormalizer())->assistantMessage($response->assistantMessage, 'openai-codex/gpt-5.6-luna');
        $this->assertSame('firstsecond', $assistant->details['thinking'] ?? null);
        $this->assertSame([
            ['type' => 'thinking', 'text' => 'first', 'thinking_signature' => json_encode($first, \JSON_THROW_ON_ERROR)],
            ['type' => 'text', 'text' => 'commentary'],
            ['type' => 'thinking', 'text' => 'second', 'thinking_signature' => json_encode($second, \JSON_THROW_ON_ERROR)],
            ['type' => 'tool_call', 'tool_call_index' => 0],
        ], $assistant->content);

        $assistant = AgentMessage::fromPayload($assistant->toArray());
        $this->assertNotNull($assistant);
        $tool = new AgentMessage('tool', [], toolCallId: 'call_one|fc_one', toolName: 'bash', toolResponse: new ToolResult('call_one|fc_one', 'bash', [['type' => 'text', 'text' => 'done']]));
        $converter = new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer());
        $contract = OpenResponsesContract::create();
        $model = new ResponsesModel('gpt-5.6-luna');
        $initial = $contract->createRequestPayload($model, $converter->toMessageBagForTarget([$user], 'openai-codex/gpt-5.6-luna'), []);
        $followUp = $contract->createRequestPayload($model, $converter->toMessageBagForTarget([$user, $assistant, $tool], 'openai-codex/gpt-5.6-luna'), []);

        $this->assertSame($first, $followUp['input'][1]);
        $this->assertSame('message', $followUp['input'][2]['type']);
        $this->assertSame('commentary', $followUp['input'][2]['content'] ?? null);
        $this->assertSame($second, $followUp['input'][3]);
        $this->assertSame('function_call', $followUp['input'][4]['type']);
        $this->assertSame('function_call_output', $followUp['input'][5]['type']);
    }

    public function testTransformHookNotificationsFlowToPlatformInvocationResult(): void
    {
        $streamFactory = static function (): \Generator {
            yield new TextDelta('response');
        };

        $transformHook = new class implements TransformContextHookInterface {
            public function transformContext(array $messages, ?CancellationTokenInterface $cancelToken = null, ?string $runId = null): array
            {
                // Attach a model_notification to the last AgentMessage to
                // simulate a defense-in-depth output cap firing.
                $lastIndex = \count($messages) - 1;
                if (isset($messages[$lastIndex])) {
                    $msg = $messages[$lastIndex];
                    $notification = [
                        'id' => hash('sha256', 'defense-cap-'.$msg->toolCallId),
                        'source' => 'output_cap',
                        'kind' => 'output_capped',
                        'severity' => 'warning',
                        'delivery' => 'tool_result_replace',
                        'text' => '[Output capped by defense-in-depth]',
                        'tool_call_id' => $msg->toolCallId,
                        'tool_name' => $msg->toolName,
                    ];

                    $details = \is_array($msg->toolResponse->details) ? $msg->toolResponse->details : [];
                    $existing = \is_array($details['model_notifications'] ?? null)
                        ? $details['model_notifications']
                        : [];
                    $existing[] = $notification;
                    $details['model_notifications'] = $existing;

                    $messages[$lastIndex] = new AgentMessage(
                        role: $msg->role,
                        content: $msg->content,
                        toolCallId: $msg->toolCallId,
                        toolName: $msg->toolName,
                        toolResponse: new ToolResult($msg->toolCallId, $msg->toolName, $msg->toolResponse->content, $details, $msg->toolResponse->isError),
                    );
                }

                return $messages;
            }
        };

        $adapter = $this->createAdapter(streamFactory: $streamFactory, transformHooks: [$transformHook]);

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'fake',
            input: new ModelInvocationInput(
                runId: 'run-hook-notif',
                turnNo: 1,
                stepId: 'step-1',
                messages: [
                    new AgentMessage('user', [['type' => 'text', 'text' => 'hello']]),
                    new AgentMessage(
                        role: 'assistant',
                        content: [['type' => 'text', 'text' => 'Calling read tool']],
                        metadata: [
                            'tool_calls' => [[
                                'id' => 'call-def-1',
                                'name' => 'read',
                                'args' => ['path' => './file.txt'],
                                'order_index' => 0,
                            ]],
                        ],
                    ),
                    new AgentMessage('tool', [], toolCallId: 'call-def-1', toolName: 'read', toolResponse: new ToolResult('call-def-1', 'read', [['type' => 'text', 'text' => 'some output']])),
                ],
            ),
            options: new ModelInvocationOptions(),
        ));

        // The transform hook's notification must appear in the
        // PlatformInvocationResult.
        $this->assertCount(1, $response->modelNotifications);
        $this->assertSame('output_cap', $response->modelNotifications[0]->source);
        $this->assertSame('output_capped', $response->modelNotifications[0]->kind);
        $this->assertSame('tool_result_replace', $response->modelNotifications[0]->delivery);
        $this->assertSame('call-def-1', $response->modelNotifications[0]->toolCallId);

        // Normal (success) response.
        $this->assertNull($response->error);
        $this->assertNotNull($response->assistantMessage);
    }

    public function testTransformHookNotificationsFlowOnProviderError(): void
    {
        // Stream factory that throws after yielding one delta,
        // simulating a provider stream error.
        $streamFactory = static function (): \Generator {
            yield new TextDelta('partial');
            throw new \RuntimeException('Provider stream error');
        };

        $transformHook = new class implements TransformContextHookInterface {
            public function transformContext(array $messages, ?CancellationTokenInterface $cancelToken = null, ?string $runId = null): array
            {
                $notification = [
                    'id' => hash('sha256', 'err-cap'),
                    'source' => 'output_cap',
                    'kind' => 'output_capped',
                    'severity' => 'warning',
                    'delivery' => 'tool_result_replace',
                    'text' => '[Output capped]',
                    'tool_call_id' => 'call-err',
                ];

                if (isset($messages[0])) {
                    $msg = $messages[0];
                    $details = \is_array($msg->details) ? $msg->details : [];
                    $details['model_notifications'] = [$notification];
                    $messages[0] = new AgentMessage(
                        role: $msg->role,
                        content: $msg->content,
                        details: $details,
                    );
                }

                return $messages;
            }
        };

        $adapter = $this->createAdapter(streamFactory: $streamFactory, transformHooks: [$transformHook]);

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'fake',
            input: new ModelInvocationInput(
                runId: 'run-err-notif',
                turnNo: 1,
                stepId: 'step-err',
                messages: [
                    new AgentMessage('user', [['type' => 'text', 'text' => 'hello']]),
                ],
            ),
            options: new ModelInvocationOptions(),
        ));

        // Notifications must still be present even on error.
        $this->assertNotNull($response->error);
        $this->assertCount(1, $response->modelNotifications);
        $this->assertSame('call-err', $response->modelNotifications[0]->toolCallId);
    }

    public function testNotificationsPresentPreTransformAreNotReEmitted(): void
    {
        $streamFactory = static function (): \Generator {
            yield new TextDelta('response');
        };

        $existingNid = hash('sha256', 'existing-notif');

        // Pre-transform: an AgentMessage already has a model_notification.
        $preMsg = new AgentMessage(role: 'tool', content: [], toolCallId: 'call-exists', toolName: 'read', toolResponse: new ToolResult('call-exists', 'read', [['type' => 'text', 'text' => 'capped output']], details: [
            'model_notifications' => [[
                'id' => $existingNid,
                'source' => 'output_cap',
                'kind' => 'output_capped',
                'severity' => 'warning',
                'delivery' => 'tool_result_replace',
                'text' => '[Output capped to 100 chars]',
                'tool_call_id' => 'call-exists',
            ]],
        ]));

        // Transform hook that adds a NEW notification to the
        // last message (simulating defense-in-depth on a different tool).
        $transformHook = new class implements TransformContextHookInterface {
            public function transformContext(array $messages, ?CancellationTokenInterface $cancelToken = null, ?string $runId = null): array
            {
                $lastIndex = \count($messages) - 1;
                if (isset($messages[$lastIndex])) {
                    $msg = $messages[$lastIndex];
                    $newNid = hash('sha256', 'defense-new-notif');
                    $notification = [
                        'id' => $newNid,
                        'source' => 'output_cap',
                        'kind' => 'output_capped',
                        'severity' => 'warning',
                        'delivery' => 'tool_result_replace',
                        'text' => '[Output capped by defense]',
                        'tool_call_id' => $msg->toolCallId,
                    ];

                    $details = \is_array($msg->toolResponse->details) ? $msg->toolResponse->details : [];
                    $existing = \is_array($details['model_notifications'] ?? null)
                        ? $details['model_notifications']
                        : [];
                    $existing[] = $notification;
                    $details['model_notifications'] = $existing;

                    $messages[$lastIndex] = new AgentMessage(
                        role: $msg->role,
                        content: $msg->content,
                        toolCallId: $msg->toolCallId,
                        details: $details,
                    );
                }

                return $messages;
            }
        };

        $adapter = $this->createAdapter(streamFactory: $streamFactory, transformHooks: [$transformHook]);

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'fake',
            input: new ModelInvocationInput(
                runId: 'run-dedup',
                turnNo: 1,
                stepId: 'step-dedup',
                messages: [
                    new AgentMessage(
                        role: 'assistant',
                        content: [['type' => 'text', 'text' => 'Calling read tool']],
                        metadata: [
                            'tool_calls' => [[
                                'id' => 'call-exists',
                                'name' => 'read',
                                'args' => [],
                                'order_index' => 0,
                            ]],
                        ],
                    ),
                    $preMsg,
                ],
            ),
            options: new ModelInvocationOptions(),
        ));

        // Only the NEW notification must be in modelNotifications.
        $this->assertCount(1, $response->modelNotifications);
        $this->assertNotSame($existingNid, $response->modelNotifications[0]->id);
        $this->assertStringContainsString('defense', $response->modelNotifications[0]->text);
    }

    /**
     * Verify that cache-read and cache-creation tokens flow from
     * TokenUsageInterface through extractUsage into the response usage
     * payload.  This is the path from LlmPlatformAdapter → events →
     * UsageProjection → TUI footer.
     */
    public function testCacheReadTokensFlowToUsagePayload(): void
    {
        // Fake token usage with cache-read tokens but no explicit cache-creation.
        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage(
            promptTokens: 100,
            completionTokens: 50,
            cachedTokens: 78,
            cacheReadTokens: 78,
            totalTokens: 150,
        ));

        $platform = $this->createSymfonyPlatform(
            modelClient: $modelClient,
            streamFactory: static fn (): iterable => [new TextDelta('response')],
        );

        $adapter = new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
            platform: $platform,
            transformContextHooks: [],
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())),
            streamObserver: $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: PlatformCollaborators::modelResolver(),
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(),
            clock: new NativeClock(),
        );

        $response = $adapter->invoke(new ModelInvocationRequest(
            model: 'fake',
            input: new ModelInvocationInput(
                runId: 'run-cache-01',
                turnNo: 1,
                stepId: 'step-cache-01',
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'ping']])],
            ),
        ));

        // The usage payload must contain the cache fields.
        $this->assertArrayHasKey('cached_tokens', $response->usage, 'Usage must contain cached_tokens');
        $this->assertSame(78, $response->usage['cached_tokens']);

        $this->assertArrayHasKey('cache_read_tokens', $response->usage, 'Usage must contain cache_read_tokens');
        $this->assertSame(78, $response->usage['cache_read_tokens']);

        $this->assertArrayNotHasKey('cache_creation_tokens', $response->usage, 'cache_creation_tokens must be absent when not reported');

        // Standard fields still present.
        $this->assertSame(100, $response->usage['input_tokens']);
        $this->assertSame(50, $response->usage['output_tokens']);
        $this->assertSame(150, $response->usage['total_tokens']);
    }

    /**
     * Verify that cache-creation tokens flow from TokenUsageInterface through
     * extractUsage into the response usage payload for absent, zero, positive,
     * and mixed cache-write/read values.
     */
    #[DataProvider('provideCacheCreationTokenCases')]
    public function testCacheCreationTokensFlowToUsagePayload(
        ?int $cacheCreationTokens,
        ?int $cacheReadTokens,
        ?int $cachedTokens,
        bool $expectCacheCreationKey,
        ?int $expectedCacheCreation,
        ?int $expectedCacheRead,
    ): void {
        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage(
            promptTokens: 100,
            completionTokens: 20,
            cachedTokens: $cachedTokens,
            cacheReadTokens: $cacheReadTokens,
            cacheCreationTokens: $cacheCreationTokens,
            totalTokens: 120,
        ));

        $platform = $this->createSymfonyPlatform(
            modelClient: $modelClient,
            streamFactory: static fn (): iterable => [new TextDelta('response')],
        );

        $response = $this->invokeWithPlatform($platform, 'fake', 'run-cache-creation');

        if ($expectCacheCreationKey) {
            $this->assertArrayHasKey('cache_creation_tokens', $response->usage);
            $this->assertSame($expectedCacheCreation, $response->usage['cache_creation_tokens']);
        } else {
            $this->assertArrayNotHasKey('cache_creation_tokens', $response->usage);
        }

        if (null !== $expectedCacheRead) {
            $this->assertSame($expectedCacheRead, $response->usage['cache_read_tokens']);
        } else {
            $this->assertArrayNotHasKey('cache_read_tokens', $response->usage);
        }
    }

    /**
     * @return iterable<string, array{0: ?int, 1: ?int, 2: ?int, 3: bool, 4: ?int, 5: ?int}>
     */
    public static function provideCacheCreationTokenCases(): iterable
    {
        yield 'absent' => [null, null, null, false, null, null];
        yield 'zero' => [0, null, null, true, 0, null];
        yield 'positive' => [15, null, null, true, 15, null];
        yield 'mixed write and read' => [9, 40, 40, true, 9, 40];
    }

    /**
     * Prove OpenResponses/ChatGPT streamed wire usage maps cache_write_tokens
     * through public LlmPlatformAdapter invocation.
     */
    #[DataProvider('provideStreamedCacheWriteCases')]
    public function testStreamedCacheWriteTokensReachHostUsage(
        bool $chatGpt,
        string $model,
        string $messageId,
        int $inputTokens,
        int $outputTokens,
        int $totalTokens,
        int $cachedTokens,
        int $cacheWriteTokens,
        ?int $thinkingTokens,
    ): void {
        $message = $this->assistantMessage($messageId);
        $usage = [
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'total_tokens' => $totalTokens,
            'input_tokens_details' => [
                'cached_tokens' => $cachedTokens,
                'cache_write_tokens' => $cacheWriteTokens,
            ],
        ];
        if (null !== $thinkingTokens) {
            $usage['output_tokens_details'] = ['reasoning_tokens' => $thinkingTokens];
        }

        $deferred = $this->deferredOpenResponsesStream([
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => array_replace($message, ['content' => [], 'status' => 'in_progress'])],
            ['type' => 'response.output_text.delta', 'item_id' => $messageId, 'delta' => 'ok'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
            ['type' => 'response.completed', 'response' => [
                'output' => [$message],
                'usage' => $usage,
                'model' => $model,
            ]],
        ], chatGpt: $chatGpt);

        $response = $this->invokeWithDeferredResult($deferred, $model, 'run-stream-cache-write');

        $this->assertNull($response->error);
        $this->assertSame($inputTokens, $response->usage['input_tokens'] ?? null);
        $this->assertSame($outputTokens, $response->usage['output_tokens'] ?? null);
        $this->assertSame($totalTokens, $response->usage['total_tokens'] ?? null);
        $this->assertSame($cachedTokens, $response->usage['cached_tokens'] ?? null);
        $this->assertSame($cacheWriteTokens, $response->usage['cache_creation_tokens'] ?? null);
        if (null !== $thinkingTokens) {
            $this->assertSame($thinkingTokens, $response->usage['thinking_tokens'] ?? null);
        }
    }

    /**
     * @return iterable<string, array{0: bool, 1: string, 2: string, 3: int, 4: int, 5: int, 6: int, 7: int, 8: ?int}>
     */
    public static function provideStreamedCacheWriteCases(): iterable
    {
        yield 'openresponses' => [false, 'openai-codex/gpt-test', 'msg_cache', 100, 20, 120, 40, 15, 5];
        yield 'chatgpt' => [true, 'openai-codex/gpt-chatgpt', 'msg_chatgpt_cache', 80, 10, 90, 25, 7, null];
    }

    /**
     * Host invoke always streams. Prove the non-streaming OpenResponses extractor
     * still maps cache_write_tokens onto DeferredResult usage metadata.
     */
    public function testOpenResponsesNonStreamCacheWriteTokensReachDeferredResultMetadata(): void
    {
        $usagePayload = [
            'input_tokens' => 100,
            'output_tokens' => 20,
            'total_tokens' => 120,
            'input_tokens_details' => [
                'cached_tokens' => 40,
                'cache_write_tokens' => 15,
            ],
            'output_tokens_details' => [
                'reasoning_tokens' => 5,
            ],
        ];
        $message = $this->assistantMessage('msg_cache');
        $body = json_encode([
            'id' => 'resp_cache',
            'status' => 'completed',
            'output' => [$message],
            'usage' => $usagePayload,
            'model' => 'gpt-test',
        ], \JSON_THROW_ON_ERROR);
        $http = new MockHttpClient([
            new MockResponse($body, [
                'http_code' => 200,
                'response_headers' => ['content-type' => 'application/json'],
            ]),
        ]);
        $raw = new RawHttpResult($http->request('POST', 'https://example.test/v1/responses'));
        $deferred = new DeferredResult(
            new OpenResponsesResultConverter(),
            $raw,
            ['stream' => false],
        );
        $deferred->getResult();
        $tokenUsage = $deferred->getMetadata()->get('token_usage');
        $this->assertInstanceOf(TokenUsageInterface::class, $tokenUsage);
        $this->assertSame(15, $tokenUsage->getCacheCreationTokens());
    }

    /**
     * Prove streamed OpenResponses cache_write_tokens reach host usage and are
     * billed once by the real catalog calculator at the Standard write rate.
     */
    public function testStreamedCacheWriteCostUsesCatalogCalculator(): void
    {
        $message = $this->assistantMessage('msg_cost');
        $deferred = $this->deferredOpenResponsesStream([
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => array_replace($message, ['content' => [], 'status' => 'in_progress'])],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_cost', 'delta' => 'ok'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
            ['type' => 'response.completed', 'response' => [
                'output' => [$message],
                'usage' => [
                    'input_tokens' => 100_000,
                    'output_tokens' => 10_000,
                    'total_tokens' => 110_000,
                    'input_tokens_details' => [
                        'cached_tokens' => 20_000,
                        'cache_write_tokens' => 10_000,
                    ],
                ],
                'model' => 'gpt-5.6-sol',
            ]],
        ]);

        $calculator = $this->catalogCalculator(
            providerId: 'openai-codex',
            modelId: 'gpt-5.6-sol',
            cost: new AiCost(input: 4.0, output: 20.0, cacheRead: 0.40, cacheWrite: 5.0),
        );

        $response = $this->createAdapterForPlatform(
            $this->platformReturningDeferred($deferred),
            costCalculator: $calculator,
        )->invoke($this->simpleRequest('openai-codex/gpt-5.6-sol', 'run-cache-write-cost'));

        $this->assertNull($response->error);
        $this->assertSame(100_000, $response->usage['input_tokens'] ?? null);
        $this->assertSame(20_000, $response->usage['cached_tokens'] ?? null);
        $this->assertSame(20_000, $response->usage['cache_read_tokens'] ?? null);
        $this->assertSame(10_000, $response->usage['cache_creation_tokens'] ?? null);
        // Short-context tier only: uncached 70k × $4 + read 20k × $0.40 + write 10k × $5
        // + output 10k × $20 = 0.28 + 0.008 + 0.05 + 0.20 = 0.538
        $this->assertEqualsWithDelta(0.538, $response->usage['cost'] ?? 0.0, 0.0001);
    }

    /**
     * Prove supported converters keep reasoning as thinking telemetry while cost
     * bills inclusive output/completion totals once.
     */
    #[DataProvider('provideInclusiveReasoningCostCases')]
    public function testInclusiveReasoningDoesNotDoubleBillOutput(
        string $family,
        string $model,
        int $inputTokens,
        int $outputTokens,
        int $thinkingTokens,
        float $expectedCost,
    ): void {
        $deferred = match ($family) {
            'openresponses', 'chatgpt' => $this->deferredOpenResponsesStream([
                ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => array_replace($this->assistantMessage('msg_reason'), ['content' => [], 'status' => 'in_progress'])],
                ['type' => 'response.output_text.delta', 'item_id' => 'msg_reason', 'delta' => 'ok'],
                ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $this->assistantMessage('msg_reason')],
                ['type' => 'response.completed', 'response' => [
                    'output' => [$this->assistantMessage('msg_reason')],
                    'usage' => [
                        'input_tokens' => $inputTokens,
                        'output_tokens' => $outputTokens,
                        'total_tokens' => $inputTokens + $outputTokens,
                        'output_tokens_details' => ['reasoning_tokens' => $thinkingTokens],
                    ],
                    'model' => $model,
                ]],
            ], chatGpt: 'chatgpt' === $family),
            'generic' => $this->deferredGenericCompletionsStream([
                [
                    'id' => 'chatcmpl-reason',
                    'object' => 'chat.completion.chunk',
                    'model' => $model,
                    'choices' => [[
                        'index' => 0,
                        'delta' => ['role' => 'assistant', 'content' => 'ok'],
                        'finish_reason' => null,
                    ]],
                ],
                [
                    'id' => 'chatcmpl-reason',
                    'object' => 'chat.completion.chunk',
                    'model' => $model,
                    'choices' => [[
                        'index' => 0,
                        'delta' => [],
                        'finish_reason' => 'stop',
                    ]],
                    'usage' => [
                        'prompt_tokens' => $inputTokens,
                        'completion_tokens' => $outputTokens,
                        'total_tokens' => $inputTokens + $outputTokens,
                        'completion_tokens_details' => ['reasoning_tokens' => $thinkingTokens],
                    ],
                ],
            ]),
            default => throw new \InvalidArgumentException('Unknown family: '.$family),
        };

        $parts = explode('/', $model, 2);
        $calculator = $this->catalogCalculator(
            providerId: $parts[0],
            modelId: $parts[1] ?? $parts[0],
            cost: new AiCost(input: 4.0, output: 20.0, cacheRead: 0.40, cacheWrite: 5.0),
        );

        $response = $this->createAdapterForPlatform(
            $this->platformReturningDeferred($deferred),
            costCalculator: $calculator,
        )->invoke($this->simpleRequest($model, 'run-inclusive-reasoning-'.$family));

        $this->assertNull($response->error);
        $this->assertSame($inputTokens, $response->usage['input_tokens'] ?? null);
        $this->assertSame($outputTokens, $response->usage['output_tokens'] ?? null);
        $this->assertSame($thinkingTokens, $response->usage['thinking_tokens'] ?? null);
        $this->assertEqualsWithDelta($expectedCost, $response->usage['cost'] ?? 0.0, 0.0001);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: int, 4: int, 5: float}>
     */
    public static function provideInclusiveReasoningCostCases(): iterable
    {
        // input 1k × $4 + inclusive output 100 × $20 = 0.004 + 0.002 = 0.006
        // Double-billing thinking would be 0.0068.
        yield 'openresponses streamed' => ['openresponses', 'openai-codex/gpt-5.6-sol', 1_000, 100, 40, 0.006];
        yield 'chatgpt streamed' => ['chatgpt', 'openai-codex/gpt-5.6-sol', 1_000, 100, 40, 0.006];
        yield 'generic streamed' => ['generic', 'generic/test', 1_000, 100, 40, 0.006];
    }

    public function testOpenResponsesNonStreamReasoningStaysInclusiveForCost(): void
    {
        $usagePayload = [
            'input_tokens' => 1_000,
            'output_tokens' => 100,
            'total_tokens' => 1_100,
            'output_tokens_details' => [
                'reasoning_tokens' => 40,
            ],
        ];
        $message = $this->assistantMessage('msg_reason_ns');
        $body = json_encode([
            'id' => 'resp_reason_ns',
            'status' => 'completed',
            'output' => [$message],
            'usage' => $usagePayload,
            'model' => 'gpt-5.6-sol',
        ], \JSON_THROW_ON_ERROR);
        $http = new MockHttpClient([
            new MockResponse($body, [
                'http_code' => 200,
                'response_headers' => ['content-type' => 'application/json'],
            ]),
        ]);
        $raw = new RawHttpResult($http->request('POST', 'https://example.test/v1/responses'));
        $deferred = new DeferredResult(
            new OpenResponsesResultConverter(),
            $raw,
            ['stream' => false],
        );
        $deferred->getResult();
        $tokenUsage = $deferred->getMetadata()->get('token_usage');
        $this->assertInstanceOf(TokenUsageInterface::class, $tokenUsage);
        $this->assertSame(100, $tokenUsage->getCompletionTokens());
        $this->assertSame(40, $tokenUsage->getThinkingTokens());

        $calculator = $this->catalogCalculator(
            providerId: 'openai-codex',
            modelId: 'gpt-5.6-sol',
            cost: new AiCost(input: 4.0, output: 20.0, cacheRead: 0.40, cacheWrite: 5.0),
        );
        $response = $this->createAdapterForPlatform(
            $this->createSymfonyPlatform(
                new FakeSymfonyModelClient($tokenUsage),
                static fn (): iterable => [new TextDelta('ok')],
            ),
            costCalculator: $calculator,
        )->invoke($this->simpleRequest('openai-codex/gpt-5.6-sol', 'run-inclusive-reasoning-nonstream'));

        $this->assertSame(100, $response->usage['output_tokens'] ?? null);
        $this->assertSame(40, $response->usage['thinking_tokens'] ?? null);
        $this->assertEqualsWithDelta(0.006, $response->usage['cost'] ?? 0.0, 0.0001);
    }

    /**
     * Prove Generic Completions 0.15 counts a repeated stream usage snapshot once.
     */
    public function testGenericStreamUsageSnapshotIsCountedOnce(): void
    {
        $chunks = [
            [
                'id' => 'chatcmpl-1',
                'object' => 'chat.completion.chunk',
                'model' => 'generic-test',
                'choices' => [[
                    'index' => 0,
                    'delta' => ['role' => 'assistant', 'content' => 'hi'],
                    'finish_reason' => null,
                ]],
            ],
            [
                'id' => 'chatcmpl-1',
                'object' => 'chat.completion.chunk',
                'model' => 'generic-test',
                'choices' => [[
                    'index' => 0,
                    'delta' => [],
                    'finish_reason' => 'stop',
                ]],
                'usage' => [
                    'prompt_tokens' => 11,
                    'completion_tokens' => 2,
                    'total_tokens' => 13,
                    'prompt_tokens_details' => ['cached_tokens' => 4],
                ],
            ],
            [
                'id' => 'chatcmpl-1',
                'object' => 'chat.completion.chunk',
                'model' => 'generic-test',
                'choices' => [[
                    'index' => 0,
                    'delta' => [],
                    'finish_reason' => null,
                ]],
                // Trailing duplicate usage snapshot must not double-count.
                'usage' => [
                    'prompt_tokens' => 11,
                    'completion_tokens' => 2,
                    'total_tokens' => 13,
                    'prompt_tokens_details' => ['cached_tokens' => 4],
                ],
            ],
        ];

        $response = $this->invokeWithDeferredResult(
            $this->deferredGenericCompletionsStream($chunks),
            'generic/test',
            'run-generic-usage-once',
        );

        $this->assertNull($response->error);
        $this->assertSame(11, $response->usage['input_tokens'] ?? null);
        $this->assertSame(2, $response->usage['output_tokens'] ?? null);
        $this->assertSame(13, $response->usage['total_tokens'] ?? null);
        $this->assertSame(4, $response->usage['cache_read_tokens'] ?? null);
    }

    /**
     * Prove OpenResponses truncated tool calls surface as MaxOutputTokensException
     * through the host adapter error path.
     */
    public function testOpenResponsesTruncatedToolCallSurfacesMaxOutputTokens(): void
    {
        $events = [
            [
                'type' => 'response.incomplete',
                'response' => [
                    'status' => 'incomplete',
                    'incomplete_details' => ['reason' => 'max_output_tokens'],
                    'output' => [[
                        'type' => 'function_call',
                        'id' => 'fc_cut',
                        'call_id' => 'call_cut',
                        'name' => 'bash',
                        'arguments' => '{"command":"ec',
                        'status' => 'incomplete',
                    ]],
                ],
            ],
        ];

        $platform = $this->platformReturningDeferred(
            fn (): DeferredResult => $this->deferredOpenResponsesStream($events),
        );
        $response = $this->createAdapterForPlatform($platform, maxRetries: 0)->invoke(
            $this->simpleRequest('openai-codex/gpt-test', 'run-openresponses-max-output'),
        );

        $this->assertSame('error', $response->stopReason);
        $this->assertIsArray($response->error);
        $this->assertSame(MaxOutputTokensException::class, $response->error['type'] ?? null);
        $this->assertSame(LlmProviderErrorClassifier::CATEGORY_BAD_REQUEST, $response->error['error_category'] ?? null);
        $this->assertTrue($response->error['retry_exhausted'] ?? false);
    }

    /**
     * Verify that cache-read falls back to getCachedTokens() when
     * getCacheReadTokens() returns null — the incremental provider
     * compatibility fallback.
     */
    public function testCacheReadTokensFallbackToCachedTokensInUsagePayload(): void
    {
        // Only aggregate cached_tokens; no explicit cache_read_tokens.
        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage(
            promptTokens: 200,
            completionTokens: 80,
            cachedTokens: 120,
            cacheReadTokens: null,
            totalTokens: 280,
        ));

        $platform = $this->createSymfonyPlatform(
            modelClient: $modelClient,
            streamFactory: static fn (): iterable => [new TextDelta('response')],
        );

        $response = $this->invokeWithPlatform($platform, 'fake', 'run-cache-02');

        // cache_read_tokens must fall back to cached_tokens when explicit
        // cache-read is absent.
        $this->assertArrayHasKey('cache_read_tokens', $response->usage);
        $this->assertSame(120, $response->usage['cache_read_tokens'], 'cache_read_tokens must fall back to cached_tokens');
        $this->assertSame(120, $response->usage['cached_tokens']);
    }

    /**
     * Create an LlmPlatformAdapter with a fake Symfony AI backend,
     * a simple text-delta stream, and the given transform hooks.
     *
     * @param \Closure(): iterable<mixed> $streamFactory
     */
    private function createAdapterWithRetryPolicy(int $maxRetries, ?\Closure $streamFactory = null): LlmPlatformAdapter
    {
        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage());
        $platform = $this->createSymfonyPlatform($modelClient, $streamFactory ?? static function (): \Generator {
            yield new TextDelta('response');
        });

        return $this->createAdapterForPlatform($platform, maxRetries: $maxRetries);
    }

    private function createAdapter(
        ?\Closure $streamFactory = null,
        iterable $transformHooks = [],
        ?LlmStreamObserverInterface $streamObserver = null,
    ): LlmPlatformAdapter {
        $modelClient = new FakeSymfonyModelClient(new FakeTokenUsage());
        $platform = $this->createSymfonyPlatform($modelClient, $streamFactory ?? static function (): \Generator {
            yield new TextDelta('response');
        });

        return $this->createAdapterForPlatform(
            $platform,
            transformHooks: $transformHooks,
            streamObserver: $streamObserver,
        );
    }

    private function createAdapterForPlatform(
        SymfonyPlatformInterface $platform,
        iterable $transformHooks = [],
        ?LlmStreamObserverInterface $streamObserver = null,
        ?int $maxRetries = null,
        ?CostCalculatorInterface $costCalculator = null,
    ): LlmPlatformAdapter {
        return new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(
                new class implements ToolboxInterface {
                    public function execute(ToolCall $toolCall): SymfonyToolResult
                    {
                        return new SymfonyToolResult($toolCall, new Text(''));
                    }

                    public function getToolIterator(): \Traversable
                    {
                        return new \ArrayIterator([]);
                    }

                    public function getTools(): array
                    {
                        return [];
                    }
                }, toolSetResolver: PlatformCollaborators::toolSetResolver(),
            ),
            platform: $platform,
            transformContextHooks: $transformHooks,
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer())),
            streamObserver: $streamObserver ?? $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $costCalculator ?? $this->createStub(CostCalculatorInterface::class),
            logger: new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: PlatformCollaborators::modelResolver(),
            providerRequestPreparer: new ProviderRequestPreparer(new ProviderCompatibilityRequestShaper(), new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(
                // Keep retries for provider-error coverage, but avoid real wall backoff.
                maxRetries: $maxRetries,
                baseDelayMs: 0,
            ),
            clock: new MockClock(),
        );
    }

    private function catalogCalculator(string $providerId, string $modelId, AiCost $cost): AiCostCalculator
    {
        return new AiCostCalculator(new HatfieldModelCatalog(new AiConfig(
            providers: [
                $providerId => new AiProviderConfig(
                    id: $providerId,
                    enabled: true,
                    models: [
                        $modelId => new AiModelDefinition(
                            id: $modelId,
                            cost: $cost,
                        ),
                    ],
                ),
            ],
        )));
    }

    private function invokeWithPlatform(
        SymfonyPlatformInterface $platform,
        string $model,
        string $runId,
    ): PlatformInvocationResult {
        return $this->createAdapterForPlatform($platform)->invoke($this->simpleRequest($model, $runId));
    }

    private function invokeWithDeferredResult(
        DeferredResult $deferred,
        string $model,
        string $runId,
    ): PlatformInvocationResult {
        return $this->invokeWithPlatform($this->platformReturningDeferred($deferred), $model, $runId);
    }

    private function platformReturningDeferred(DeferredResult|\Closure $deferred): SymfonyPlatformInterface
    {
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        if ($deferred instanceof \Closure) {
            $platform->method('invoke')->willReturnCallback($deferred);
        } else {
            $platform->method('invoke')->willReturn($deferred);
        }

        return $platform;
    }

    private function simpleRequest(string $model, string $runId): ModelInvocationRequest
    {
        return new ModelInvocationRequest(
            model: $model,
            input: new ModelInvocationInput(
                runId: $runId,
                turnNo: 1,
                stepId: 'step-'.$runId,
                messages: [new AgentMessage('user', [['type' => 'text', 'text' => 'ping']])],
            ),
        );
    }

    /**
     * @return array{type: string, id: string, role: string, status: string, content: list<array{type: string, text: string}>}
     */
    private function assistantMessage(string $id): array
    {
        return [
            'type' => 'message',
            'id' => $id,
            'role' => 'assistant',
            'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => 'ok']],
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function deferredOpenResponsesStream(array $events, bool $chatGpt = false): DeferredResult
    {
        $body = implode('', array_map(
            static fn (array $event): string => 'data: '.json_encode($event, \JSON_THROW_ON_ERROR)."\n\n",
            $events,
        ));
        $client = new EventSourceHttpClient(new MockHttpClient(new MockResponse($body)));
        $raw = new RawHttpResult(
            $client->request('POST', 'https://example.test/v1/responses'),
            new RawSseStream(),
        );

        return new DeferredResult(
            $chatGpt
                ? new ChatGptResultConverter()
                : new OpenResponsesResultConverter(),
            $raw,
            ['stream' => true],
        );
    }

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private function deferredGenericCompletionsStream(array $chunks): DeferredResult
    {
        $body = implode('', array_map(
            static fn (array $chunk): string => 'data: '.json_encode($chunk, \JSON_THROW_ON_ERROR)."\n\n",
            $chunks,
        ))."data: [DONE]\n\n";
        $client = new EventSourceHttpClient(new MockHttpClient(new MockResponse($body)));
        $raw = new RawHttpResult(
            $client->request('POST', 'https://example.test/v1/chat/completions'),
            new RawSseStream(),
        );

        return new DeferredResult(
            new GenericCompletionsResultConverter(),
            $raw,
            ['stream' => true],
        );
    }

    private function createSymfonyPlatform(
        FakeSymfonyModelClient $modelClient,
        \Closure $streamFactory,
    ): SymfonyPlatformInterface {
        $eventDispatcher = new EventDispatcher();

        return new Platform(
            providers: [new Provider(
                name: 'fake',
                modelClients: [$modelClient],
                resultConverters: [new FakeStreamResultConverter($streamFactory)],
                modelCatalog: new FallbackModelCatalog(),
                eventDispatcher: $eventDispatcher,
            )],
            eventDispatcher: $eventDispatcher,
        );
    }
}

final class FakeSymfonyModelClient implements ModelClientInterface
{
    public ?string $capturedModel = null;

    /** @var array<string, mixed> */
    public array $capturedOptions = [];

    /** @var array<string, mixed>|string|null */
    public array|string|null $capturedPayload = null;

    public function __construct(
        private readonly TokenUsageInterface $tokenUsage,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        $this->capturedModel = $model->getName();
        $this->capturedPayload = $payload;
        $this->capturedOptions = $options;

        return new InMemoryRawResult(['token_usage' => $this->tokenUsage]);
    }
}

final readonly class FakeStreamResultConverter implements ResultConverterInterface
{
    /**
     * @param \Closure(): iterable<mixed> $streamFactory
     */
    public function __construct(
        private \Closure $streamFactory,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        unset($result, $options);

        $streamFactory = $this->streamFactory;

        return new StreamResult((static function () use ($streamFactory): \Generator {
            foreach ($streamFactory() as $delta) {
                if ($delta instanceof DeltaInterface) {
                    yield $delta;
                }
            }
        })());
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return new class implements TokenUsageExtractorInterface {
            public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
            {
                unset($options);

                $data = $rawResult->getData();
                $tokenUsage = $data['token_usage'] ?? null;

                return $tokenUsage instanceof TokenUsageInterface ? $tokenUsage : null;
            }
        };
    }
}

final readonly class FakeTokenUsage implements TokenUsageInterface
{
    public function __construct(
        private ?int $promptTokens = null,
        private ?int $completionTokens = null,
        private ?int $cachedTokens = null,
        private ?int $cacheReadTokens = null,
        private ?int $cacheCreationTokens = null,
        private ?int $totalTokens = null,
    ) {
    }

    public function getPromptTokens(): ?int
    {
        return $this->promptTokens;
    }

    public function getCompletionTokens(): ?int
    {
        return $this->completionTokens;
    }

    public function getThinkingTokens(): ?int
    {
        return null;
    }

    public function getToolTokens(): ?int
    {
        return null;
    }

    public function getCachedTokens(): ?int
    {
        return $this->cachedTokens;
    }

    public function getCacheCreationTokens(): ?int
    {
        return $this->cacheCreationTokens;
    }

    public function getCacheReadTokens(): ?int
    {
        return $this->cacheReadTokens;
    }

    public function getRemainingTokens(): ?int
    {
        return null;
    }

    public function getRemainingTokensMinute(): ?int
    {
        return null;
    }

    public function getRemainingTokensMonth(): ?int
    {
        return null;
    }

    public function getTotalTokens(): ?int
    {
        return $this->totalTokens;
    }

    public function getModel(): ?string
    {
        return null;
    }
}

final class MutableRunOperationalStatusReader implements RunOperationalStatusReaderInterface
{
    private int $reads = 0;

    public function __construct(
        private readonly string $runId,
        private readonly int $cancelAfterReads = 1,
    ) {
    }

    public function findOperationalStatus(string $runId): ?RunOperationalStatusDTO
    {
        ++$this->reads;
        if ($runId !== $this->runId || $this->reads <= $this->cancelAfterReads) {
            return null;
        }

        return new RunOperationalStatusDTO(RunStatus::Cancelling, 1);
    }
}

final class ToggleCancellationToken implements CancellationTokenInterface
{
    private int $checks = 0;

    public function isCancellationRequested(): bool
    {
        ++$this->checks;

        return $this->checks > 1;
    }
}
