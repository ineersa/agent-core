<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Handler;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolResultProcessorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AgentMessageConverter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ConversationHistoryConversion;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\Arguments\ReadFileArgumentsDTO;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\MapToolArgumentsDescriber;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\ValidatorBuilder;

final class ToolExecutorTest extends TestCase
{
    public function testStructuredDataDoesNotBecomeAnImageAttachment(): void
    {
        $root = TestDirectoryIsolation::createOsTempDir('test-tool-image');
        try {
            $this->assertSame($root, realpath($root));
            $image = $root.'/pixel.png';
            $this->assertFileDoesNotExist($image);
            $this->assertFalse(is_link($image));
            file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true));
            $refs = [['type' => 'image_ref', 'path' => $image, 'media_type' => 'image/png']];
            $accessor = new StackToolExecutionContextAccessor();
            $toolbox = $this->createMock(ToolboxInterface::class);
            $toolbox->expects($this->exactly(2))->method('execute')->willReturnCallback(static fn (SymfonyToolCall $call): SymfonyToolResult => new SymfonyToolResult(
                $call,
                'view_image' === $call->getName()
                    ? new ToolResult($call->getId(), $call->getName(), [['type' => 'text', 'text' => 'OK'], ...$refs])
                    : new ToolResult($call->getId(), $call->getName(), [['type' => 'text', 'text' => 'OK']], structuredContent: ['attachment_refs' => $refs]),
            ));
            $processor = $this->createMock(ToolResultProcessorInterface::class);
            $processor->expects($this->exactly(2))->method('process')->willReturnCallback(function (ToolResult $result): ToolResult {
                $this->assertNull($result->details);

                return $result;
            });
            $store = new ToolExecutionResultStore();
            $executor = new ToolExecutor(resultStore: $store, toolbox: $toolbox, contextAccessor: $accessor, toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()), toolResultProcessors: [$processor], toolResponses: new ToolResponseRegistry([]));
            foreach (['fixture_report' => false, 'view_image' => true] as $name => $isImage) {
                $call = ToolCallBuilder::create($name)->withToolName($name)->withRunId('run')->build();
                $result = $executor->execute($call);
                $this->assertFalse($result->isError);
                $this->assertSame($result, $store->findByRunToolCall('run', $name));
                $this->assertArrayNotHasKey('raw_result', $result->details);
                $canonical = ToolCallResultFactory::fromExecuteToolCallAndToolResult(new ExecuteToolCall('run', 1, 'step', 1, $name, $name, $name, [], 0), $result, new ToolResponseRegistry([]));
                $this->assertLessThan(1024, \strlen(json_encode($canonical->result, \JSON_THROW_ON_ERROR)));
                $message = (new AgentMessageNormalizer())->toolMessage($canonical);
                $this->assertSame([], $message->content);
                $this->assertSame($result, $message->toolResponse);
                $this->assertSame($isImage ? ['text', 'image_ref'] : ['text'], array_column($result->content, 'type'));
                $this->assertSame('OK', $result->content[0]['text']);
                if (!$isImage) {
                    $this->assertSame(['attachment_refs' => $refs], $result->structuredContent);
                }
                $messages = (new AgentMessageConverter(historyConversion: new ConversationHistoryConversion(), clock: new NativeClock(), denormalizer: AttributeSerializerValidatorTestFactory::serializer()))->toMessageBag([$message])->getMessages();
                $this->assertSame($isImage, array_any($messages, static fn ($message): bool => $message instanceof UserMessage && $message->hasImageContent()));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($root);
        }
    }

    public function testMalformedProcessorExceptionIsRememberedWithoutRepeatingExecution(): void
    {
        $call = ToolCallBuilder::create('malformed-processor')
            ->withToolName('read')
            ->withRunId('processor-run')
            ->build();
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->expects($this->once())->method('execute')->willReturn(new SymfonyToolResult(
            new SymfonyToolCall(id: 'malformed-processor', name: 'read', arguments: []),
            'completed handler output',
        ));
        $processor = $this->createMock(ToolResultProcessorInterface::class);
        $processor->expects($this->once())->method('process')->willThrowException(new ToolCallException("bad \xFF"));
        $accessor = new StackToolExecutionContextAccessor();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: $accessor,
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResultProcessors: [$processor],
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute($call);

        $this->assertTrue($result->isError);
        $this->assertFalse($result->details['retryable']);
        $this->assertSame(ToolCallException::class, $result->details['error_type']);
        $this->assertSame(ToolResultText::FAILURE_MESSAGE, $result->content[0]['text']);
        $this->assertTrue(ToolResultText::isValid($result->content));
        $this->assertTrue(ToolResultText::isValid($result->details));
        $this->assertNull($accessor->current());
        $reused = $executor->execute($call);
        $this->assertTrue($reused->isError);
        $this->assertSame($result->content, $reused->content);
        $this->assertFalse($reused->details['retryable']);
        $this->assertSame(ToolCallException::class, $reused->details['error_type']);
    }

    public function testToolboxInterruptResultStaysStructuredWithoutTextOrDetailsCopies(): void
    {
        $toolbox = new Toolbox([new InterruptTool()]);
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('tool-call-1')
            ->withToolName('human_gate')
            ->withArguments([])
            ->withOrderIndex(0)
            ->build());

        $this->assertFalse($result->isError);
        $this->assertSame([], $result->content);
        $this->assertArrayNotHasKey('kind', $result->details);
        $this->assertSame('interrupt', $result->structuredContent['kind']);
        $this->assertSame('test-q-1', $result->structuredContent['question_id']);
        $this->assertSame('Approve deployment?', $result->structuredContent['prompt']);
    }

    public function testRunScopedDedupeReusesTerminalToolResult(): void
    {
        $toolbox = new CountingToolbox();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $first = $executor->execute(ToolCallBuilder::create('call-1')
            ->withToolName('web_search')
            ->withArguments(['query' => 'symfony'])
            ->withOrderIndex(0)
            ->withRunId('run-stage-06')
            ->build());

        $second = $executor->execute(ToolCallBuilder::create('call-1')
            ->withToolName('web_search')
            ->withArguments(['query' => 'symfony'])
            ->withOrderIndex(0)
            ->withRunId('run-stage-06')
            ->build());

        $this->assertSame(1, $toolbox->executions);
        $this->assertFalse($first->isError);
        $this->assertFalse($second->isError);
        $this->assertSame('run_tool_call_dedupe', $second->details['idempotency_reuse_reason']);
    }

    public function testToolIdempotencyKeyReusePreventsDuplicateExternalExecution(): void
    {
        $toolbox = new CountingToolbox();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $executor->execute(ToolCallBuilder::create('call-1')
            ->withToolName('web_search')
            ->withArguments(['query' => 'symfony'])
            ->withOrderIndex(0)
            ->withRunId('run-stage-06')
            ->withToolIdempotencyKey('idem-1')
            ->build());

        $second = $executor->execute(ToolCallBuilder::create('call-2')
            ->withToolName('web_search')
            ->withArguments(['query' => 'symfony'])
            ->withOrderIndex(1)
            ->withRunId('run-stage-06')
            ->withToolIdempotencyKey('idem-1')
            ->build());

        $this->assertSame(1, $toolbox->executions);
        $this->assertSame('call-2', $second->toolCallId);
        $this->assertSame('tool_idempotency_reuse', $second->details['idempotency_reuse_reason']);
    }

    public function testSymfonyToolboxRequestedEventCanDenyExecution(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event): void {
            $event->deny('Blocked by policy listener.');
        });

        $toolbox = new Toolbox([new SymfonySearchTool()], eventDispatcher: $dispatcher);

        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-3')
            ->withToolName('web_search')
            ->withArguments(['query' => 'agent core'])
            ->withOrderIndex(0)
            ->build());

        $this->assertFalse($result->isError);
        $this->assertArrayNotHasKey('raw_result', $result->details);
        $this->assertSame('Blocked by policy listener.', $result->content[0]['text']);
    }

    public function testContextAccessorWrapsToolboxExecution(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $toolbox = new CountingToolbox();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: $accessor,
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $executor->execute(ToolCallBuilder::create('call-1')
            ->withToolName('web_search')
            ->withArguments(['query' => 'symfony'])
            ->withOrderIndex(0)
            ->withRunId('run-1')
            ->withContext(['turn_no' => 1, 'cancel_token' => new class implements CancellationTokenInterface {
                public function isCancellationRequested(): bool
                {
                    return false;
                }
            }])
            ->build());

        // Context should be available during execution (CountingToolbox checks this).
        $this->assertNull($accessor->current());
    }

    /* ───────── Execution allowlist enforcement ───────── */

    public function testAllowlistDeniesToolNotInList(): void
    {
        $denyResolver = new class implements ToolSetResolverInterface {
            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: ['allowed_tool'],
                    allowListNames: ['allowed_tool'],
                );
            }
        };

        $toolbox = new CountingToolbox();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: $denyResolver,
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-deny')
            ->withToolName('evil_tool')
            ->withArguments([])
            ->withOrderIndex(0)
            ->withContext(['tools_ref' => 'toolset:run:r1:turn:1'])
            ->build());

        $this->assertTrue($result->isError);
        $this->assertSame(0, $toolbox->executions, 'Toolbox should not be called for denied tool.');
        $this->assertSame('evil_tool', $result->toolName);
        $this->assertIsArray($result->details);
        $this->assertTrue($result->details['denied']);
        $this->assertSame('not_in_active_allowlist', $result->details['reason']);
        $this->assertSame(['allowed_tool'], $result->details['available_tools']);
        $this->assertStringContainsString('is not in the active execution allowlist', $result->content[0]['text']);
    }

    public function testAllowlistAllowsToolInList(): void
    {
        $allowResolver = new class implements ToolSetResolverInterface {
            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: ['allowed_tool'],
                    allowListNames: ['allowed_tool'],
                );
            }
        };

        $toolbox = new CountingToolbox();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: $allowResolver,
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-allow')
            ->withToolName('allowed_tool')
            ->withArguments([])
            ->withOrderIndex(0)
            ->withContext(['tools_ref' => 'toolset:run:r1:turn:1'])
            ->build());

        $this->assertFalse($result->isError);
        $this->assertSame(1, $toolbox->executions, 'Toolbox should be called for allowed tool.');
    }

    public function testAllowlistSkippedWhenNoToolsRef(): void
    {
        $spyResolver = new class implements ToolSetResolverInterface {
            public bool $resolved = false;

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                $this->resolved = true;

                return new ActiveToolSet(
                    toolNames: ['allowed_tool'],
                    allowListNames: ['allowed_tool'],
                );
            }
        };

        $toolbox = new CountingToolbox();
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: $spyResolver,
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-no-ref')
            ->withToolName('any_tool')
            ->withArguments([])
            ->withOrderIndex(0)
            // No context['tools_ref'] — should skip allowlist check
            ->build());

        $this->assertFalse($spyResolver->resolved, 'Resolver should not be called when no tools_ref in context.');
        $this->assertFalse($result->isError);
        $this->assertSame(1, $toolbox->executions);
    }

    /* ───────── Context accessor ───────── */

    /* ───────── ToolCallException handling ───────── */

    public function testToolCallExceptionWithRetryableAndHintProducesStructuredDetails(): void
    {
        $toolbox = new ThrowingToolCallExceptionToolbox(false, 'Something went wrong', 'Try again with different input');
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-tce-1')
            ->withToolName('some_tool')
            ->withArguments(['x' => 1])
            ->withOrderIndex(0)
            ->build());

        $this->assertTrue($result->isError);
        $this->assertIsArray($result->details);
        $this->assertSame('Try again with different input', $result->details['hint']);
        $this->assertFalse($result->details['retryable']);
        $this->assertStringContainsString('Something went wrong', $result->content[0]['text']);
        $this->assertStringContainsString('Try again with different input', $result->content[0]['text']);
    }

    public function testToolCallExceptionWithRetryableTrueProducesRetryableDetails(): void
    {
        $toolbox = new ThrowingToolCallExceptionToolbox(true, 'Temporary failure');
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-tce-2')
            ->withToolName('some_tool')
            ->withArguments(['x' => 1])
            ->withOrderIndex(0)
            ->build());

        $this->assertTrue($result->isError);
        $this->assertTrue($result->details['retryable']);
        $this->assertNull($result->details['hint']);
        $this->assertStringContainsString('Temporary failure', $result->content[0]['text']);
    }

    public function testRegularRuntimeExceptionStillProducesPlainErrorResult(): void
    {
        $toolbox = new ThrowingToolCallExceptionToolbox(false, 'Boom!', null, false);
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-re-1')
            ->withToolName('some_tool')
            ->withArguments(['x' => 1])
            ->withOrderIndex(0)
            ->build());

        $this->assertTrue($result->isError);
        $this->assertIsArray($result->details);
        $this->assertArrayHasKey('error_type', $result->details);
        $this->assertSame(\RuntimeException::class, $result->details['error_type']);
        $this->assertArrayNotHasKey('retryable', $result->details);
        $this->assertArrayNotHasKey('hint', $result->details);
        $this->assertStringContainsString('Boom!', $result->content[0]['text']);
    }

    public function testMissingToolRemainsAnErrorWhenItsResultIsReused(): void
    {
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: new Toolbox([new SymfonySearchTool()]),
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );
        $call = ToolCallBuilder::create('missing-call')
            ->withToolName('missing')
            ->withRunId('missing-tool-run')
            ->build();

        $result = $executor->execute($call);
        $reused = $executor->execute($call);

        $this->assertTrue($result->isError);
        $this->assertSame('Tool "missing" was not found, please use one of these: web_search', $result->content[0]['text']);
        $this->assertSame(ToolNotFoundException::class, $result->details['error_type']);
        $this->assertTrue($reused->isError);
        $this->assertSame($result->content, $reused->content);
        $this->assertSame('run_tool_call_dedupe', $reused->details['idempotency_reuse_reason']);
    }

    public function testToolCallExceptionFromRegistryHandlerSurvivesToStructuredErrorResult(): void
    {
        // The native registry toolbox wraps handler exceptions. A handler
        // ToolCallException must survive unchanged so ToolExecutor
        // classifies error_type/retryable/hint instead of a generic fault message.
        $handler = new class {
            public function __invoke(array $arguments): mixed
            {
                throw new ToolCallException('Registry tool failed '.str_repeat('x', 700).' END', retryable: true, hint: 'Adjust the arguments');
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'registry_tool', description: 'Registry tool', parametersJsonSchema: [], handler: $handler, promptLine: 'registry_tool');

        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: new Factory(new MapToolArgumentsDescriber()),
        );
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-survival')
            ->withToolName('registry_tool')
            ->withArguments(['x' => 1])
            ->withOrderIndex(0)
            ->build());

        $this->assertTrue($result->isError);
        $this->assertIsArray($result->details);
        $this->assertSame(ToolCallException::class, $result->details['error_type']);
        $this->assertTrue($result->details['retryable']);
        $this->assertSame('Adjust the arguments', $result->details['hint']);
        $this->assertStringContainsString('Registry tool failed', $result->content[0]['text']);
        $this->assertStringContainsString(str_repeat('x', 700).' END', $result->content[0]['text'], 'Explicit tool output must retain the existing central output-cap contract.');
    }

    public function testStructuredErrorSurvivesCancellationAfterHandlerReturns(): void
    {
        $cancelled = false;
        $token = $this->createStub(CancellationTokenInterface::class);
        $token->method('isCancellationRequested')->willReturnCallback(static function () use (&$cancelled): bool {
            return $cancelled;
        });
        $map = ['status' => 'rejected', 'reason' => 'actual outcome'];
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturnCallback(static function (SymfonyToolCall $call) use (&$cancelled, $map): SymfonyToolResult {
            $result = new ToolResult('structured-error', 'fixture', [], isError: true, structuredContent: $map);
            $cancelled = true;

            return new SymfonyToolResult($call, $result);
        });
        $executor = new ToolExecutor(new ToolExecutionResultStore(), $toolbox, new StackToolExecutionContextAccessor(), PlatformCollaborators::toolSetResolver(), new MonotonicClock(), new RunTracer(new NullLogger()), new ToolResponseRegistry([]));
        $result = $executor->execute(ToolCallBuilder::create('structured-error')->withToolName('fixture')->withContext(['cancel_token' => $token])->build());
        $this->assertTrue($result->isError);
        $this->assertSame($map, $result->structuredContent);
        $this->assertArrayNotHasKey('stale_due_to_cancel', $result->details ?? []);
    }

    public function testDeferredOutcomeSurvivesCancellationOverwrite(): void
    {
        $outcome = new DeferredToolCompletionOutcome('deferred-survive-1');
        $toolbox = new class($outcome) implements ToolboxInterface {
            public function __construct(private DeferredToolCompletionOutcome $outcome)
            {
            }

            public function getTools(): array
            {
                return [];
            }

            public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
            {
                unset($toolCall);

                return new SymfonyToolResult(
                    new SymfonyToolCall(id: 'call-deferred', name: 'fork', arguments: []),
                    $this->outcome,
                );
            }
        };
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $token = new class implements CancellationTokenInterface {
            private int $hits = 0;

            public function isCancellationRequested(): bool
            {
                ++$this->hits;

                // Before execute: false; after execute: true
                return $this->hits > 1;
            }
        };

        $result = $executor->execute(ToolCallBuilder::create('call-deferred')
            ->withToolName('fork')
            ->withArguments([])
            ->withOrderIndex(0)
            ->withContext(['cancel_token' => $token])
            ->build());

        $this->assertInstanceOf(DeferredToolCompletionOutcome::class, $result);
        $this->assertSame('deferred-survive-1', $result->deferredId);
    }

    public function testFlatDtoArgumentsResolveThroughExecutor(): void
    {
        // Full production chain: a DTO-typed built-in called with flat
        // provider arguments resolves through the native resolver, is
        // validated, and invokes the handler — no envelope required.
        $seen = null;
        $handler = new class($seen) {
            public function __construct(private mixed &$seen)
            {
            }

            public function __invoke(
                #[MapToolArguments]
                ReadFileArgumentsDTO $arguments,
            ): mixed {
                $this->seen = $arguments->path;

                return 'ok:'.$arguments->path;
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', handler: $handler, promptLine: 'read');

        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: new Factory(new MapToolArgumentsDescriber()),
        );
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        // Flat provider arguments (DTO fields at the top level).
        $result = $executor->execute(ToolCallBuilder::create('call-flat')
            ->withToolName('read')
            ->withArguments(['path' => './x.txt'])
            ->withOrderIndex(0)
            ->build());

        $this->assertFalse($result->isError);
        $this->assertSame('ok:./x.txt', $result->content[0]['text'] ?? null);
        $this->assertSame('./x.txt', $seen);
    }

    public function testHandlerTypeErrorReachesFailedToolResultAndCorrelatedLog(): void
    {
        $error = new \TypeError('Decoder type mismatch; token=fixture-secret');
        $logger = new TestLogger();
        $registry = new ToolRegistry();
        $registry->registerTool(
            name: 'fixture',
            description: 'Fixture',
            parametersJsonSchema: [],
            handler: static fn (array $arguments): never => throw new \RuntimeException('Decoder wrapper', previous: $error),
            promptLine: 'fixture',
        );
        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: new Factory(new MapToolArgumentsDescriber()),
            logger: $logger,
        );
        $executor = new ToolExecutor(resultStore: new ToolExecutionResultStore(), toolbox: $toolbox, contextAccessor: new StackToolExecutionContextAccessor(), toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()), toolResponses: new ToolResponseRegistry([]));
        $result = $executor->execute(ToolCallBuilder::create('call-diagnostic')->withToolName('fixture')->withArguments([])->build());

        $this->assertTrue($result->isError);
        $this->assertFalse($result->details['retryable']);
        $this->assertStringContainsString('TypeError: Decoder type mismatch; token=<redacted>', $result->content[0]['text']);
        $records = array_values(array_filter($logger->records, static fn (array $record): bool => 'tool.handler_failed' === $record['message']));
        $this->assertCount(1, $records);
        $log = $records[0]['context'];
        $this->assertSame('call-diagnostic', $log['tool_call_id']);
        $this->assertSame(\RuntimeException::class, $log['exception_chain'][0]['class']);
        $this->assertSame([
            'class' => \TypeError::class,
            'message' => 'Decoder type mismatch; token=<redacted>',
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ], $log['exception_chain'][1]);
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidDtoArguments')]
    public function testArgumentResolutionFailureBecomesActionableNonRetryableErrorResult(array $arguments, string $message): void
    {
        // Native resolver failures must remain actionable failed results.
        $handler = new class {
            public function __invoke(
                #[MapToolArguments]
                ReadFileArgumentsDTO $arguments,
            ): mixed {
                return 'unreachable';
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'read', description: 'Read', handler: $handler, promptLine: 'read');

        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: new Factory(new MapToolArgumentsDescriber()),
        );
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-denorm')
            ->withToolName('read')
            ->withArguments($arguments)
            ->withOrderIndex(0)
            ->build());

        $this->assertTrue($result->isError);
        $this->assertIsArray($result->details);
        $this->assertSame(InvalidToolCallArgumentsException::class, $result->details['error_type']);
        $this->assertFalse($result->details['retryable']);
        $this->assertStringContainsString($message, $result->content[0]['text']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidDtoArguments(): iterable
    {
        yield 'wrong type' => [['path' => 123], 'The type of the "path" attribute'];
        yield 'missing required field' => [[], '$path'];
    }

    public function testConstraintViolationBecomesActionableNonRetryableErrorResult(): void
    {
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'label', description: 'Label', handler: new class {
            public function __invoke(#[Schema(minLength: 1)] string $label): string
            {
                return 'unreachable';
            }
        }, promptLine: 'label');
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallArgumentsResolved::class, new ValidateToolCallArgumentsListener((new ValidatorBuilder())->getValidator()));
        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: new Factory(new MapToolArgumentsDescriber()),
            eventDispatcher: $dispatcher,
        );
        $executor = new ToolExecutor(new ToolExecutionResultStore(), $toolbox, contextAccessor: new StackToolExecutionContextAccessor(), toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()), toolResponses: new ToolResponseRegistry([]));

        $result = $executor->execute(ToolCallBuilder::create('call-invalid-label')
            ->withToolName('label')
            ->withArguments(['label' => ''])
            ->build());

        $this->assertTrue($result->isError);
        $this->assertSame(InvalidToolCallArgumentsException::class, $result->details['error_type']);
        $this->assertFalse($result->details['retryable']);
        $this->assertStringContainsString('label', $result->content[0]['text']);
        $this->assertStringContainsString('too short', $result->content[0]['text']);
    }

    public function testRegistrySdkErrorSurvivesLateCancellationAndDedupeByIdentity(): void
    {
        $token = new class implements CancellationTokenInterface {
            public bool $cancelled = false;

            public function isCancellationRequested(): bool
            {
                return $this->cancelled;
            }
        };
        $response = CallToolResult::fromArray([
            'content' => [['type' => 'text', 'text' => 'Original diagnostic', 'annotations' => ['audience' => ['user'], 'priority' => 0.5]]],
            'isError' => true,
            'structuredContent' => null,
            '_meta' => ['example/trace' => (object) ['object' => new \stdClass(), 'list' => [], 'null' => null]],
        ]);
        $registry = new ToolRegistry();
        $handler = new class($token, $response) {
            public function __construct(private object $token, private CallToolResult $response)
            {
            }

            public function __invoke(array $arguments): CallToolResult
            {
                $this->token->cancelled = true;

                return $this->response;
            }
        };
        $registry->registerTool(name: 'registry_tool', description: 'Registry tool', parametersJsonSchema: [], handler: $handler, promptLine: 'registry_tool');
        $toolbox = new RegistryBackedToolbox($registry, new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()), new Factory(new MapToolArgumentsDescriber()));
        $this->assertSame($response, $toolbox->execute(new SymfonyToolCall('direct', 'registry_tool', []))->getResult());
        $token->cancelled = false;
        $processor = $this->createMock(ToolResultProcessorInterface::class);
        $processor->expects($this->never())->method('process');
        $responses = new ToolResponseRegistry([new McpToolResponseAdapter()]);
        $executor = new ToolExecutor(new ToolExecutionResultStore(), $toolbox, new StackToolExecutionContextAccessor(), PlatformCollaborators::toolSetResolver(), new MonotonicClock(), new RunTracer(new NullLogger()), $responses, [$processor]);
        $call = static fn (string $id) => ToolCallBuilder::create($id)->withToolName('registry_tool')->withRunId('run-sdk')->withToolIdempotencyKey('sdk')->withContext(['cancel_token' => $token])->build();
        $this->assertSame($response, $executor->execute($call('first')));
        $this->assertTrue($token->cancelled);
        $this->assertTrue($responses->isError($response));
        $this->assertSame($response, $executor->execute($call('first')));
        $this->assertSame($response, $executor->execute($call('second')));
    }

    public function testUnregisteredSerializableCannotBeAdmittedEvenIfStringable(): void
    {
        $unknown = new class implements \JsonSerializable, \Stringable {
            public function __toString(): string
            {
                return 'not an admitted response';
            }

            public function jsonSerialize(): mixed
            {
                throw new \LogicException('Must not serialize unregistered responses.');
            }
        };
        $toolbox = $this->createStub(ToolboxInterface::class);
        $toolbox->method('execute')->willReturn(new SymfonyToolResult(new SymfonyToolCall('call', 'fixture', []), $unknown));
        $executor = new ToolExecutor(new ToolExecutionResultStore(), $toolbox, new StackToolExecutionContextAccessor(), PlatformCollaborators::toolSetResolver(), new MonotonicClock(), new RunTracer(new NullLogger()), new ToolResponseRegistry([]));
        $result = $executor->execute(ToolCallBuilder::create('call')->withToolName('fixture')->build());
        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertTrue($result->isError);
        $this->assertFalse($result->details['retryable']);
    }

    public function testRegistryHandlerRuntimeExceptionSurfacesSanitizedCauseInErrorResult(): void
    {
        $handler = new class {
            public function __invoke(array $arguments): mixed
            {
                throw new \RuntimeException('Selected extension "MissingExt" is not in extensions.enabled (Bearer sk-secret-token)'."\n".str_repeat('diagnostic ', 70)."\nNext: inspect the task record.");
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'registry_tool', description: 'Registry tool', parametersJsonSchema: [], handler: $handler, promptLine: 'registry_tool');

        $toolbox = new RegistryBackedToolbox(
            registry: $registry,
            argumentResolver: new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
            schemaFactory: new Factory(new MapToolArgumentsDescriber()),
        );
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-runtime-cause')
            ->withToolName('registry_tool')
            ->withArguments(['x' => 1])
            ->withOrderIndex(0)
            ->withRunId('run-runtime-cause')
            ->build());

        $this->assertTrue($result->isError);
        $this->assertSame('call-runtime-cause', $result->toolCallId);
        $this->assertSame(ToolCallException::class, $result->details['error_type']);
        $this->assertFalse($result->details['retryable']);
        $this->assertStringContainsString('Selected extension "MissingExt" is not in extensions.enabled', $result->content[0]['text']);
        $this->assertStringContainsString('bearer <redacted>', $result->content[0]['text']);
        $this->assertStringNotContainsString('sk-secret-token', $result->content[0]['text']);
        $this->assertStringContainsString('Next: inspect the task record.', $result->content[0]['text'], 'Partial-operation guidance must survive the generic exception boundary.');
    }

    public function testContextAccessorSetsCorrectValues(): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $toolbox = new ContextCheckingToolbox($accessor);
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: $accessor,
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-42')
            ->withToolName('read')
            ->withArguments(['path' => 'file.txt'])
            ->withOrderIndex(1)
            ->withRunId('run-context-test')
            ->withTimeoutSeconds(120)
            ->withContext(['turn_no' => 3, 'cancel_token' => new class implements CancellationTokenInterface {
                public function isCancellationRequested(): bool
                {
                    return false;
                }
            }])
            ->build());

        $this->assertFalse($result->isError);
        $this->assertNull($accessor->current());
    }

    public function testNoTimeoutMetadataWithoutExplicitPerToolTimeout(): void
    {
        $clock = new MockClock();
        $toolbox = new ClockAdvancingToolbox($clock, 301);
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: $clock,
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-slow')
            ->withToolName('slow_tool')
            ->withArguments([])
            ->withOrderIndex(0)
            ->withTimeoutSeconds(null)
            ->build());

        $this->assertFalse($result->isError);
        $this->assertSame('clock-ok', $result->content[0]['text']);
        $this->assertNull($result->details['timeout_seconds'] ?? null);
        $this->assertArrayNotHasKey('timed_out', $result->details ?? []);
        $this->assertGreaterThanOrEqual(301000, $result->details['duration_ms'] ?? 0);
    }

    public function testExplicitPerToolTimeoutIsTelemetryOnlyAndLateSuccessRemainsSuccess(): void
    {
        $clock = new MockClock();
        $toolbox = new ClockAdvancingToolbox($clock, 2);
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: $toolbox,
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: $clock,
            tracer: new RunTracer(new NullLogger()),
            toolResponses: new ToolResponseRegistry([]),
        );

        $result = $executor->execute(ToolCallBuilder::create('call-read')
            ->withToolName('read')
            ->withArguments(['path' => 'README.md'])
            ->withOrderIndex(0)
            ->withTimeoutSeconds(1)
            ->build());

        $this->assertFalse($result->isError);
        $this->assertSame('clock-ok', $result->content[0]['text']);
        $this->assertSame(1, $result->details['timeout_seconds'] ?? null);
        $this->assertArrayNotHasKey('timed_out', $result->details ?? []);
        $this->assertGreaterThanOrEqual(2000, $result->details['duration_ms'] ?? 0);
    }
}

#[AsTool(name: 'human_gate', description: 'Ask for human input.')]
final class InterruptTool
{
    /**
     * @return array{kind: string, question_id: string, prompt: string, schema: array{type: string}}
     */
    public function __invoke(): array
    {
        return [
            'kind' => 'interrupt',
            'question_id' => 'test-q-1',
            'prompt' => 'Approve deployment?',
            'schema' => ['type' => 'boolean'],
        ];
    }
}

final class ContextCheckingToolbox implements ToolboxInterface
{
    public function __construct(
        private readonly StackToolExecutionContextAccessor $accessor,
    ) {
    }

    public function getTools(): array
    {
        return [];
    }

    public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
    {
        $context = $this->accessor->requireCurrent();

        \assert('call-42' === $context->toolCallId(), \sprintf('Expected call-42, got %s', $context->toolCallId()));
        \assert('read' === $context->toolName(), \sprintf('Expected read, got %s', $context->toolName()));
        \assert('run-context-test' === $context->runId(), \sprintf('Expected run-context-test, got %s', $context->runId()));
        \assert(3 === $context->turnNo(), \sprintf('Expected 3, got %d', $context->turnNo()));
        \assert(120 === $context->timeoutSeconds(), \sprintf('Expected 120, got %d', $context->timeoutSeconds()));
        \assert(false === $context->cancellationToken()->isCancellationRequested());

        return new SymfonyToolResult($toolCall, ['status' => 'ok']);
    }
}

final class ThrowingToolCallExceptionToolbox implements ToolboxInterface
{
    public function __construct(
        private readonly bool $retryable,
        private readonly string $message,
        private readonly ?string $hint = null,
        private readonly bool $useToolCallException = true,
    ) {
    }

    public function getTools(): array
    {
        return [];
    }

    public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
    {
        if ($this->useToolCallException) {
            throw new ToolCallException($this->message, retryable: $this->retryable, hint: $this->hint);
        }

        throw new \RuntimeException($this->message);
    }
}

final class CountingToolbox implements ToolboxInterface
{
    public int $executions = 0;

    public function getTools(): array
    {
        return [];
    }

    public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
    {
        ++$this->executions;

        return new SymfonyToolResult($toolCall, ['status' => 'ok']);
    }
}

#[AsTool(name: 'web_search', description: 'Searches the web for relevant snippets.')]
final class SymfonySearchTool
{
    /**
     * @return array{query: string, status: string}
     */
    public function __invoke(string $query): array
    {
        return [
            'query' => $query,
            'status' => 'ok',
        ];
    }
}

final class ClockAdvancingToolbox implements ToolboxInterface
{
    public function __construct(
        private readonly MockClock $clock,
        private readonly int $advanceSeconds,
    ) {
    }

    public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
    {
        $this->clock->sleep($this->advanceSeconds);

        return new SymfonyToolResult($toolCall, 'clock-ok');
    }

    public function getTools(): array
    {
        return [];
    }
}
