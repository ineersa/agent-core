<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Application\Handler\ExecuteLlmStepWorker;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Hook\LlmStreamObserverInterface;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Model\CostCalculatorInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationOptions;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageToolCallSequenceValidator;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\DynamicToolDescriptionProcessor;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Exception\LlmStreamCancelledException;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmInvocationCancelScope;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmPlatformAdapter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmProviderErrorClassifier;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderRequestPreparer;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryPolicy;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\ProviderErrorMapper;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\ResultConverter;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface as SymfonyPlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @covers \Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmPlatformAdapter
 */
final class LlmPlatformAdapterTest extends TestCase
{
    public function testToolProjectionPreservesSystemPrefixAndContextHistory(): void
    {
        $resolver = $this->createStub(ToolSetResolverInterface::class);
        $resolver->method('resolve')->willReturn(new ActiveToolSet(
            toolNames: ['bash'],
            allowListNames: ['bash', 'hidden_mcp_tool'],
        ));
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([
            new Tool(new ExecutionReference('bash_handler'), 'bash', 'Run a shell command', ['type' => 'object']),
            new Tool(new ExecutionReference('hidden_handler'), 'hidden_mcp_tool', 'Hidden schema', ['type' => 'object']),
        ]);
        $platform = $this->createMock(SymfonyPlatformInterface::class);
        $platform->expects($this->once())->method('invoke')->willReturnCallback(static function (string|Model $model, MessageBag $input, array $options): DeferredResult {
            self::assertSame('Stable system prefix', $input->getSystemMessage()?->getContent());
            self::assertCount(3, $input->getMessages());
            self::assertSame(['bash'], array_map(static fn (Tool $tool): string => $tool->getName(), $options['tools']));

            return self::deferredStream(static function (): \Generator {
                yield new TextDelta('Done');
            });
        });
        $adapter = $this->createAdapter($platform, processor: new DynamicToolDescriptionProcessor($toolbox, $resolver));
        $adapter->invoke(new ModelInvocationRequest(model: 'gpt-test', input: new ModelInvocationInput(toolsRef: 'registered', messages: [
            new AgentMessage('system', [['type' => 'text', 'text' => 'Stable system prefix']]),
            new AgentMessage('user', [['type' => 'text', 'text' => 'Find something']]),
            new AgentMessage('user-context', [['type' => 'text', 'text' => 'Fixture server summary']]),
        ])));
    }

    #[DataProvider('providerErrorPaths')]
    public function testUnmappedProviderMetadataReachesLogsRetriesAndWorkerFailure(bool $stream): void
    {
        $logger = new TestLogger();
        $platform = $this->createMock(SymfonyPlatformInterface::class);
        $throw = static function (): never {
            ProviderErrorMapper::throwError([
                'code' => 'string_above_max_length',
                'type' => 'invalid_request_error',
                'param' => 'input[3].call_id',
                'message' => 'input[3].call_id exceeds maximum length',
            ], 400);
        };
        $platform->expects($this->exactly(2))->method('invoke')->willReturnCallback(static function () use ($stream, $throw): DeferredResult {
            if (!$stream) {
                $throw();
            }

            return self::deferredStream(static function () use ($throw): \Generator {
                yield new TextDelta('');
                $throw();
            });
        });
        $adapter = $this->createAdapter($platform, maxRetries: 1, logger: $logger);
        $worker = new ExecuteLlmStepWorker(
            new TestMessageBus(), $adapter, tracer: new RunTracer(new NullLogger()), logger: $logger,
        );
        $result = $worker(new ExecuteLlmStep(
            runId: 'provider-metadata-run', turnNo: 1, stepId: 'provider-metadata-step',
            attempt: 0, idempotencyKey: 'provider-metadata-call',
            toolsRef: 'provider-metadata-tools',
        ));

        $this->assertNotNull($result->error);
        $this->assertSame('bad_request', $result->error['error_category']);
        $this->assertFalse($result->error['retryable']);
        $this->assertTrue($result->error['retry_exhausted']);
        foreach (['code' => 'string_above_max_length', 'type' => 'invalid_request_error', 'param' => 'input[3].call_id'] as $field => $value) {
            $this->assertSame($value, $result->error['response_error_'.$field]);
            $this->assertStringContainsString($field.'='.$value, $result->error['user_message']);
        }
        $failed = array_values(array_filter($logger->records, static fn (array $record): bool => 'llm.request.failed' === $record['message']));
        $this->assertCount(1, $failed);
        $this->assertSame('input[3].call_id', $failed[0]['context']['response_error_param']);
        $retry = array_values(array_filter($logger->records, static fn (array $record): bool => 'llm.request.retrying' === $record['message']));
        $this->assertCount(1, $retry);
        $this->assertStringContainsString('code=string_above_max_length', $retry[0]['context']['reason']);
        $streamErrors = array_values(array_filter($logger->records, static fn (array $record): bool => 'llm.provider.stream_error' === $record['message']));
        $this->assertCount($stream ? 2 : 0, $streamErrors);
        if ($stream) {
            $this->assertSame('string_above_max_length', $streamErrors[0]['context']['response_error_code']);
            $this->assertSame('invalid_request_error', $streamErrors[0]['context']['response_error_type']);
            $this->assertSame('input[3].call_id', $streamErrors[0]['context']['response_error_param']);
        }
        $cause = 'input[3].call_id exceeds maximum length';
        $this->assertStringContainsString($cause, $result->error['message']);
        $this->assertStringContainsString($cause, $result->error['user_message']);
        $this->assertStringContainsString($cause, $retry[0]['context']['reason']);
        $this->assertStringContainsString($cause, $failed[0]['context']['error_message']);
    }

    /** @return iterable<string, array{bool}> */
    public static function providerErrorPaths(): iterable
    {
        yield 'synchronous failure' => [false];
        yield 'stream failure without raw HTTP response' => [true];
    }

    public function testSynchronousUnknownExceptionUsesDefaultRetryWithoutMessageMatching(): void
    {
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function (): never {
            self::assertSame('run-sync-ws-send-failure', LlmInvocationCancelScope::currentRunId());

            throw new \RuntimeException('Codex WebSocket request frame could not be sent.');
        });

        $adapter = $this->createAdapter($platform, maxRetries: 0);

        $result = $adapter->invoke(new ModelInvocationRequest(
            model: 'openai-codex/gpt-5.6-sol',
            input: new ModelInvocationInput(
                runId: 'run-sync-ws-send-failure',
                turnNo: 1,
                stepId: 'advance-after-tools-sync',
                messages: [],
            ),
        ));

        $this->assertSame('error', $result->stopReason);
        $this->assertNull($result->assistantMessage);
        $this->assertFalse($result->receivedStreamDeltas);
        $this->assertSame([], $result->usage);
        $this->assertIsArray($result->error);
        // Application budget owns retries; invoke() returns terminal after exhaustion.
        $this->assertFalse($result->error['retryable'] ?? true);
        $this->assertTrue($result->error['retry_exhausted'] ?? false);
        $this->assertSame(LlmProviderErrorClassifier::CATEGORY_PROVIDER, $result->error['error_category'] ?? null);
        $this->assertSame(\RuntimeException::class, $result->error['type'] ?? null);
        $this->assertSame(
            'Codex WebSocket request frame could not be sent.',
            $result->error['message'] ?? null,
        );
        $this->assertSame('openai-codex/gpt-5.6-sol', $result->error['request_model'] ?? null);
        $this->assertNull(LlmInvocationCancelScope::currentRunId());
    }

    public function testTypedStreamServerFailureExhaustsApplicationRetryBudget(): void
    {
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willThrowException(new ServerException());

        $result = $this->createAdapter($platform, maxRetries: 2)->invoke(new ModelInvocationRequest(
            model: 'openai-codex/gpt-5.6-sol',
            input: new ModelInvocationInput(runId: 'run-provider-default-retry', turnNo: 1, stepId: 'step-provider-error'),
        ));

        $this->assertSame('error', $result->stopReason);
        $this->assertIsArray($result->error);
        $this->assertFalse($result->error['retryable'] ?? true);
        $this->assertTrue($result->error['retry_exhausted'] ?? false);
        $this->assertSame(LlmProviderErrorClassifier::CATEGORY_SERVER, $result->error['error_category'] ?? null);
    }

    public function testTypedHttpServerFailureExhaustsApplicationRetryBudget(): void
    {
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willThrowException(new ServerException(503));

        $result = $this->createAdapter($platform, maxRetries: 1)->invoke(new ModelInvocationRequest(
            model: 'openai-codex/gpt-5.6-sol',
            input: new ModelInvocationInput(runId: 'run-http-retries-exhausted', turnNo: 1, stepId: 'step-http-error'),
        ));

        $this->assertIsArray($result->error);
        $this->assertFalse($result->error['retryable'] ?? true);
        $this->assertTrue($result->error['retry_exhausted'] ?? false);
        $this->assertSame(503, $result->error['http_status_code'] ?? null);
        $this->assertSame(LlmProviderErrorClassifier::CATEGORY_SERVER, $result->error['error_category'] ?? null);
    }

    public function testProgressHookCancelDuringStreamReturnsAborted(): void
    {
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->expects($this->once())->method('cancel');
        $raw = new RawHttpResult($httpResponse);
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use ($raw): DeferredResult {
            return self::deferredStream(static function (): \Generator {
                yield new TextDelta('partial');
                throw new TransportException('LLM stream cancelled.', previous: new LlmStreamCancelledException('LLM stream cancelled.'));
            }, $raw);
        });

        $result = $this->createAdapter($platform, maxRetries: 0)->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-progress-cancel',
                messages: [],
            ),
        ));

        $this->assertSame('aborted', $result->stopReason);
        $this->assertNull($result->error);
        $this->assertSame('partial', $result->assistantMessage?->asText());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testProviderErrorDuringRequestedCancelIsLoggedAndStaysAborted(bool $duringStream): void
    {
        $logger = new TestLogger();
        $result = $this->invokeWithCancelBeforeFailure($duringStream, new \RuntimeException('Provider quota exhausted.'), $logger);

        $this->assertSame('aborted', $result->stopReason);
        $this->assertNull($result->error);
        $records = array_values(array_filter($logger->records, static fn (array $record): bool => 'llm.provider.error_during_cancel' === $record['message']));
        $this->assertCount(1, $records);
        $this->assertSame('warning', $records[0]['level']);
        $this->assertSame('run-cancel-error', $records[0]['context']['run_id']);
        $this->assertSame(\RuntimeException::class, $records[0]['context']['error_type']);
        $this->assertSame('Provider quota exhausted.', $records[0]['context']['error_message']);
    }

    public function testCancellationWithoutItsPreviousExceptionIsNotLoggedAsProviderError(): void
    {
        $logger = new TestLogger();
        $result = $this->invokeWithCancelBeforeFailure(true, new TransportException(LlmStreamCancelledException::MESSAGE), $logger);

        $this->assertSame('aborted', $result->stopReason);
        $this->assertSame([], array_filter($logger->records, static fn (array $record): bool => 'llm.provider.error_during_cancel' === $record['message']));
    }

    public function testStreamFailureKeepsPartialContentWithoutRetainingDeltaObjects(): void
    {
        $reference = null;
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use (&$reference): DeferredResult {
            return self::deferredStream(static function () use (&$reference): \Generator {
                $delta = new TextDelta('partial');
                $reference = \WeakReference::create($delta);
                yield $delta;
                unset($delta);
                throw new TimeoutException('Synthetic stream timeout');
            });
        });
        $result = $this->createAdapter($platform)->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(runId: 'synthetic-partial-error', messages: []),
        ));
        $this->assertSame('error', $result->stopReason);
        $this->assertSame('partial', $result->assistantMessage?->asText());
        $this->assertTrue($result->receivedStreamDeltas);
        $this->assertInstanceOf(\WeakReference::class, $reference);
        $this->assertNull($reference->get());
    }

    public function testIdleTimeoutDuringStreamIsRetryableTimeout(): void
    {
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function (): DeferredResult {
            return self::deferredStream(static function (): \Generator {
                throw new TimeoutException('Idle timeout reached for "https://example.test/v1/chat/completions".');
            });
        });

        $result = $this->createAdapter($platform, maxRetries: 0)->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-idle-timeout',
                messages: [],
            ),
        ));

        $this->assertSame('error', $result->stopReason);
        $this->assertIsArray($result->error);
        $this->assertFalse($result->error['retryable'] ?? true, 'maxRetries=0 must exhaust immediately');
        $this->assertTrue($result->error['retry_exhausted'] ?? false);
        $this->assertSame(LlmProviderErrorClassifier::CATEGORY_TIMEOUT, $result->error['error_category'] ?? null);
        $this->assertSame(TimeoutException::class, $result->error['type'] ?? null);
    }

    public function testIdleTimeoutRetriesThroughApplicationBudget(): void
    {
        $attempts = 0;
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use (&$attempts): DeferredResult {
            ++$attempts;
            if (1 === $attempts) {
                return self::deferredStream(static function (): \Generator {
                    throw new TimeoutException('Idle timeout reached for "https://example.test/v1/chat/completions".');
                });
            }

            return self::deferredStream(static function (): \Generator {
                yield new TextDelta('recovered');
            });
        });

        $result = $this->createAdapter($platform, maxRetries: 1)->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(
                runId: 'run-idle-retry',
                messages: [],
            ),
        ));

        $this->assertSame(2, $attempts);
        $this->assertNull($result->error);
        $this->assertSame('recovered', $result->assistantMessage?->asText());
    }

    public function testLocalProgrammingFailureAtProviderBoundaryRemainsNonRetryable(): void
    {
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willThrowException(new \TypeError('invalid local value'));

        $result = $this->createAdapter($platform)->invoke(new ModelInvocationRequest(
            model: 'openai-codex/gpt-5.6-sol',
            input: new ModelInvocationInput(runId: 'run-local-failure', turnNo: 1, stepId: 'step-local-failure'),
        ));

        $this->assertSame('error', $result->stopReason);
        $this->assertIsArray($result->error);
        $this->assertFalse($result->error['retryable'] ?? true);
        $this->assertSame(LlmProviderErrorClassifier::CATEGORY_UNKNOWN, $result->error['error_category'] ?? null);
    }

    public function testNonJsonErrorPreviewIsRedactedAndByteBounded(): void
    {
        $adapter = $this->createAdapter($this->createStub(SymfonyPlatformInterface::class));
        $method = new \ReflectionMethod(LlmPlatformAdapter::class, 'extractResponseDiagnostics');
        foreach ([400, 502, 503, 200] as $status) {
            $body = '<h1>Bad Request</h1> token=private-token '.str_repeat('é', 503 === $status ? 1 : 1500);
            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn($status);
            $response->method('getContent')->willReturn($body);
            $response->method('getHeaders')->willReturn(['content-type' => ['text/html'], 'x-request-id' => ['req-123']]);
            $deferred = new DeferredResult(new ResultConverter(), new RawHttpResult($response), ['stream' => true]);
            $diag = $method->invoke($adapter, $deferred);
            if (200 === $status) {
                $this->assertArrayNotHasKey('response_body_preview', $diag);
                continue;
            }
            $this->assertStringStartsWith('<h1>Bad Request</h1> token=<redacted>', $diag['response_body_preview']);
            $this->assertStringNotContainsString('private-token', $diag['response_body_preview']);
            $this->assertLessThanOrEqual(2048, \strlen($diag['response_body_preview']));
            $this->assertTrue(mb_check_encoding($diag['response_body_preview'], 'UTF-8'));
            $this->assertSame(503 !== $status, $diag['response_body_truncated']);
            $this->assertSame('req-123', $diag['response_request_id']);
        }
    }

    public function testExtractResponseDiagnosticsOmitsProviderControlledFreeText(): void
    {
        $secret = 'LEAKED_PROVIDER_SECRET_MARKER_adapter_7e4d';
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(404);
        $httpResponse->method('getContent')->willReturn(json_encode([
            'error' => [
                'code' => 'not_found',
                'type' => 'missing',
                'param' => "input[3].\033[31mcall_id",
                'message' => $secret,
            ],
            'error_description' => $secret,
            'detail' => $secret,
        ]));
        $httpResponse->method('getHeaders')->willReturn(['content-type' => ['application/json']]);

        $raw = new RawHttpResult($httpResponse);
        $deferred = new DeferredResult(
            new ResultConverter(),
            $raw,
            ['stream' => true],
        );

        $reflection = new \ReflectionClass(LlmPlatformAdapter::class);
        $adapter = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('extractResponseDiagnostics');
        $diag = $method->invoke($adapter, $deferred);

        $this->assertSame(404, $diag['http_status_code']);
        $this->assertSame('not_found', $diag['response_error_code']);
        $this->assertSame('missing', $diag['response_error_type']);
        $this->assertNull($diag['response_error_param']);
        $this->assertArrayNotHasKey('response_error_message', $diag);
        $this->assertTrue($diag['response_body_is_json']);
        $encoded = json_encode($diag);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString($secret, $encoded);
    }

    /**
     * Each notify wrapper forwards to the injected observer, and a throwing
     * callback never propagates into model invocation. Invocation order is
     * owned by the streaming consume path — this test exercises the private
     * wrappers in its own order, so it asserts reachability, not order.
     */
    public function testStreamObserverCallbacksAreForwardedAndIsolated(): void
    {
        $observer = new class implements LlmStreamObserverInterface {
            /** @var array<string, true> */
            public array $reached = [];

            public function onStreamStart(string $runId, ?string $stepId, string $model, string $reasoning): void
            {
                $this->reached['start'] = true;
            }

            public function onDelta(string $runId, ?string $stepId, DeltaInterface $delta): void
            {
                $this->reached['delta'] = true;
                throw new \RuntimeException('observer-delta-failure');
            }

            public function onStreamEnd(string $runId, ?string $stepId): void
            {
                $this->reached['end'] = true;
            }

            public function onStreamError(string $runId, ?string $stepId, \Throwable $error): void
            {
                $this->reached['error'] = true;
                throw new \RuntimeException('observer-error-failure');
            }
        };

        $logger = new TestLogger();
        $adapter = new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
            platform: $this->createStub(SymfonyPlatformInterface::class),
            transformContextHooks: [],
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock())),
            streamObserver: $observer,
            costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: $logger,
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: PlatformCollaborators::modelResolver(),
            providerRequestPreparer: new ProviderRequestPreparer(new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(),
            clock: new NativeClock(),
        );

        $reflection = new \ReflectionClass(LlmPlatformAdapter::class);
        $invoke = static fn (string $method, mixed ...$args): mixed => $reflection->getMethod($method)->invoke($adapter, ...$args);

        // Throwing observers must not propagate out of the wrappers — if they
        // did, the test would error here before reaching the assertions.
        $invoke('notifyStreamStart', 'run-obs', 'step-1', 'provider/model', 'high');
        $invoke('notifyDelta', 'run-obs', 'step-1', new TextDelta('x'));
        $invoke('notifyStreamEnd', 'run-obs', 'step-1');
        $invoke('notifyStreamError', 'run-obs', 'step-1', new \RuntimeException('original-stream-error'));

        // Order-insensitive reachability: every callback was reached.
        foreach (['start', 'delta', 'end', 'error'] as $callback) {
            $this->assertArrayHasKey($callback, $observer->reached, \sprintf('Observer callback %s must be reached.', $callback));
        }

        $warnings = [];
        foreach ($logger->records as $record) {
            $warnings[$record['message']] = $record['context'];
        }

        $this->assertArrayHasKey('LlmStreamObserver::onDelta threw', $warnings);
        $this->assertSame(TextDelta::class, $warnings['LlmStreamObserver::onDelta threw']['delta_class'] ?? null);
        $deltaException = $warnings['LlmStreamObserver::onDelta threw']['exception'] ?? null;
        $this->assertInstanceOf(\RuntimeException::class, $deltaException);
        $this->assertSame('observer-delta-failure', $deltaException->getMessage());
        $this->assertSame('run-obs', $warnings['LlmStreamObserver::onDelta threw']['run_id'] ?? null);

        $this->assertArrayHasKey('LlmStreamObserver::onStreamError threw', $warnings);
        $observerException = $warnings['LlmStreamObserver::onStreamError threw']['observer_exception'] ?? null;
        $this->assertInstanceOf(\RuntimeException::class, $observerException);
        $this->assertSame('observer-error-failure', $observerException->getMessage());
        $originalError = $warnings['LlmStreamObserver::onStreamError threw']['original_error'] ?? null;
        $this->assertInstanceOf(\RuntimeException::class, $originalError);
        $this->assertSame('original-stream-error', $originalError->getMessage());

        // Empty run ids are suppressed: no callback, no log record.
        $reachedCount = \count($observer->reached);
        $recordCount = \count($logger->records);
        $invoke('notifyStreamStart', '', 'step-1', 'provider/model', 'high');
        $this->assertCount($reachedCount, $observer->reached, 'Empty run id must not forward to the observer.');
        $this->assertCount($recordCount, $logger->records, 'Empty run id must not produce log records.');
    }

    /**
     * Swallowed diagnostic failures are logged as intentional local
     * degradation with their redacted message.
     */
    public function testDiagnosticFailuresAreLoggedSafelyWithoutSensitiveContent(): void
    {
        $secret = 'DIAGNOSTIC_LEAK_MARKER_adapter_77aa';
        $logger = new TestLogger();

        $reflection = new \ReflectionClass(LlmPlatformAdapter::class);
        $adapter = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('logger')->setValue($adapter, $logger);
        $method = $reflection->getMethod('extractResponseDiagnostics');

        // Scenario A: every diagnostic stage fails.
        $httpResponse = $this->createStub(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willThrowException(new \RuntimeException('Status failed: token='.$secret));
        $httpResponse->method('getHeaders')->willThrowException(new \RuntimeException('Headers failed: token='.$secret));
        $httpResponse->method('getContent')->willThrowException(new \RuntimeException('Body failed: token='.$secret));

        $diag = $method->invoke($adapter, new DeferredResult(
            new ResultConverter(),
            new RawHttpResult($httpResponse),
            ['stream' => true],
        ));

        $this->assertSame([
            'http_status_code' => null,
            'response_content_type' => null,
            'response_body_bytes' => null,
            'response_body_is_json' => null,
            'response_error_code' => null,
            'response_error_type' => null,
            'response_error_param' => null,
        ], $diag, 'Failed diagnostic stages must not change the returned shape.');

        $stages = array_map(
            static fn (array $record): mixed => $record['context']['diagnostic_stage'] ?? null,
            array_filter(
                $logger->records,
                static fn (array $record): bool => 'llm.provider.diagnostic_failed' === $record['message'],
            ),
        );
        $this->assertSame(['status_code', 'headers', 'body'], array_values($stages));

        foreach ($logger->records as $record) {
            $this->assertSame('warning', $record['level']);
            $this->assertSame('llm_platform', $record['context']['component'] ?? null);
            $this->assertSame('llm_platform.diagnostic_failed', $record['context']['event_type'] ?? null);
            $this->assertIsString($record['context']['exception_type'] ?? null);
        }

        $encoded = json_encode($logger->records);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString($secret, $encoded, 'Credentials in an exception message must not reach diagnostic logs.');
        $this->assertSame(
            ['Status failed: token=<redacted>', 'Headers failed: token=<redacted>', 'Body failed: token=<redacted>'],
            array_column(array_column($logger->records, 'context'), 'error'),
        );
    }

    private function invokeWithCancelBeforeFailure(bool $duringStream, \Throwable $failure, LoggerInterface $logger): PlatformInvocationResult
    {
        $cancelled = false;
        $token = $this->createStub(CancellationTokenInterface::class);
        $token->method('isCancellationRequested')->willReturnCallback(static function () use (&$cancelled): bool {
            return $cancelled;
        });
        $platform = $this->createStub(SymfonyPlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use (&$cancelled, $duringStream, $failure): DeferredResult {
            if (!$duringStream) {
                $cancelled = true;
                throw $failure;
            }

            return self::deferredStream(static function () use (&$cancelled, $failure): \Generator {
                yield new TextDelta('partial');
                $cancelled = true;
                throw $failure;
            });
        });

        return $this->createAdapter($platform, logger: $logger)->invoke(new ModelInvocationRequest(
            model: 'gpt-test',
            input: new ModelInvocationInput(runId: 'run-cancel-error', messages: []),
            options: new ModelInvocationOptions(cancelToken: $token),
        ));
    }

    private function createAdapter(SymfonyPlatformInterface $platform, int $maxRetries = 0, ?LoggerInterface $logger = null, ?DynamicToolDescriptionProcessor $processor = null): LlmPlatformAdapter
    {
        return new LlmPlatformAdapter(
            statusReader: new NullRunOperationalStatusReader(),
            toolDescriptionProcessor: $processor ?? new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver()),
            platform: $platform,
            transformContextHooks: [],
            convertToLlmHook: PlatformCollaborators::convertHook(new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock())),
            streamObserver: $this->createStub(LlmStreamObserverInterface::class),
            costCalculator: $this->createStub(CostCalculatorInterface::class),
            logger: $logger ?? new NullLogger(),
            denormalizer: AttributeSerializerValidatorTestFactory::denormalizer(),
            modelResolver: PlatformCollaborators::modelResolver(),
            providerRequestPreparer: new ProviderRequestPreparer(new EventDispatcher()),
            errorClassifier: new LlmProviderErrorClassifier(),
            toolCallSequenceValidator: new AgentMessageToolCallSequenceValidator(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            requestRetryPolicy: new LlmRequestRetryPolicy(
                maxRetries: $maxRetries,
                baseDelayMs: 0,
            ),
            clock: new MockClock(),
        );
    }

    /**
     * @param \Closure(): \Generator $stream
     */
    private static function deferredStream(\Closure $stream, ?RawResultInterface $raw = null): DeferredResult
    {
        $raw ??= new class implements RawResultInterface {
            public function getData(): array
            {
                return [];
            }

            public function getDataStream(): iterable
            {
                return [];
            }

            public function getObject(): object
            {
                return new \stdClass();
            }
        };

        return new DeferredResult(
            new class($stream) implements ResultConverterInterface {
                /**
                 * @param \Closure(): \Generator $stream
                 */
                public function __construct(private readonly \Closure $stream)
                {
                }

                public function supports(Model $model): bool
                {
                    return true;
                }

                public function convert(RawResultInterface $result, array $options = []): ResultInterface
                {
                    unset($result, $options);

                    return new StreamResult(($this->stream)());
                }

                public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
                {
                    return null;
                }
            },
            $raw,
            ['stream' => true],
        );
    }
}
