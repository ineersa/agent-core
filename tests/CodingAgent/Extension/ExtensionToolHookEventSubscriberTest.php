<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use HelgeSverre\Toon\Toon;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Application\Tool\ToolResponseRegistry;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Domain\Tool\ToolCallHumanInputAnswerDTO;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolResult as DomainToolResult;
use Ineersa\AgentCore\Infrastructure\Serialization\ToolResponseNormalizer;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolHookEventSubscriber;
use Ineersa\CodingAgent\Mcp\Tool\McpToolResponseAdapter;
use Ineersa\CodingAgent\Tool\Event\ToolCallFailedEvent;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerContextDTO;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/** Slice C: RequireApproval becomes typed suspension; resume applies exact-hook answer. */
final class ExtensionToolHookEventSubscriberTest extends TestCase
{
    public function testRequireApprovalReturnsTypedSuspensionWithoutBlocking(): void
    {
        $hook = new class implements ToolCallHookInterface, ApprovalAnswerHookInterface {
            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::requireApproval(
                    prompt: 'Allow rm?',
                    questionId: 'q-1',
                    schema: ['type' => 'string', 'enum' => ['✅ Allow', '❌ Deny']],
                    details: ['operation_key' => 'bash:rm'],
                );
            }

            public function onApprovalAnswered(ApprovalAnswerContextDTO $context): void
            {
            }

            public function resolveApprovalAnswer(ApprovalAnswerContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::allow();
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolCallHook($hook);
        $accessor = new StackToolExecutionContextAccessor();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])), $accessor);

        $toolCall = new ToolCall('call-1', 'bash', ['command' => 'rm -rf /tmp/x']);
        $event = $this->requested($toolCall);

        $accessor->with(new ToolContext(
            runId: 'run-1',
            turnNo: 2,
            toolCallId: 'call-1',
            toolName: 'bash',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 30,
            stepId: 'step-1',
        ), static function () use ($subscriber, $event): void {
            $subscriber->onToolCallRequested($event);
        });

        $result = $event->getResult();
        $this->assertNotNull($result);
        $raw = $result->getResult();
        $this->assertInstanceOf(ToolExecutionHumanInputSuspension::class, $raw);
        $this->assertSame('q-1', $raw->request->questionId);
        $this->assertSame('call-1', $raw->request->continuationRef['tool_call_id'] ?? null);
        $this->assertSame('step-1', $raw->request->continuationRef['step_id'] ?? null);
    }

    public function testResumedAllowInvokesOriginatingHookAndFallsThrough(): void
    {
        $answered = false;
        $hook = new class($answered) implements ToolCallHookInterface, ApprovalAnswerHookInterface {
            public function __construct(private bool &$answered)
            {
            }

            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                // Should not re-prompt when answer is present for this hook.
                return ToolCallDecisionDTO::requireApproval(
                    prompt: 'Allow?',
                    questionId: 'q-allow',
                    schema: ['type' => 'string', 'enum' => ['✅ Allow']],
                    details: [],
                );
            }

            public function onApprovalAnswered(ApprovalAnswerContextDTO $context): void
            {
                $this->answered = true;
            }

            public function resolveApprovalAnswer(ApprovalAnswerContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::allow();
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolCallHook($hook);
        $accessor = new StackToolExecutionContextAccessor();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])), $accessor);
        $hookId = hash('crc32b', $hook::class);

        $answer = new ToolCallHumanInputAnswerDTO(
            questionId: 'q-allow',
            answer: '✅ Allow',
            continuationRef: [
                'run_id' => 'run-1',
                'turn_no' => 1,
                'step_id' => 'step-1',
                'tool_call_id' => 'call-1',
            ],
            requestPayload: [
                'question_id' => 'q-allow',
                'hook_id' => $hookId,
                'hook_class' => $hook::class,
                'approval_context' => ['operation_key' => 'x'],
            ],
        );

        $toolCall = new ToolCall('call-1', 'bash', ['command' => 'echo hi']);
        $event = $this->requested($toolCall);

        $accessor->with(new ToolContext(
            runId: 'run-1',
            turnNo: 1,
            toolCallId: 'call-1',
            toolName: 'bash',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 30,
            humanInputAnswer: $answer,
            stepId: 'step-1',
        ), static function () use ($subscriber, $event): void {
            $subscriber->onToolCallRequested($event);
        });

        $this->assertTrue($answered);
        $this->assertNull($event->getResult()); // Allow → real handler may run
    }

    public function testResumedBlockEncodesDeniedPayloadAsToon(): void
    {
        $hook = new class implements ToolCallHookInterface, ApprovalAnswerHookInterface {
            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::requireApproval(
                    prompt: 'Allow write?',
                    questionId: 'q-block',
                    schema: ['type' => 'string', 'enum' => ['✅ Allow', '❌ Deny']],
                    details: [],
                );
            }

            public function onApprovalAnswered(ApprovalAnswerContextDTO $context): void
            {
            }

            public function resolveApprovalAnswer(ApprovalAnswerContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::block(
                    reason: 'safeguard_cancelled',
                    details: [
                        'message' => 'Tool "write" was cancelled by the user.',
                    ],
                );
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolCallHook($hook);
        $accessor = new StackToolExecutionContextAccessor();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])), $accessor);
        $hookId = hash('crc32b', $hook::class);

        $answer = new ToolCallHumanInputAnswerDTO(
            questionId: 'q-block',
            answer: 'Cancelled by user',
            continuationRef: [
                'run_id' => 'run-1',
                'turn_no' => 1,
                'step_id' => 'step-1',
                'tool_call_id' => 'call-1',
            ],
            requestPayload: [
                'question_id' => 'q-block',
                'hook_id' => $hookId,
                'hook_class' => $hook::class,
                'approval_context' => ['category' => 'write_outside_cwd'],
            ],
        );

        $toolCall = new ToolCall('call-1', 'write', ['path' => '/tmp/x']);
        $event = $this->requested($toolCall);

        $accessor->with(new ToolContext(
            runId: 'run-1',
            turnNo: 1,
            toolCallId: 'call-1',
            toolName: 'write',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 30,
            humanInputAnswer: $answer,
            stepId: 'step-1',
        ), static function () use ($subscriber, $event): void {
            $subscriber->onToolCallRequested($event);
        });

        $result = $event->getResult();
        $this->assertNotNull($result);
        $raw = $result->getResult();
        $this->assertIsString($raw);
        $decoded = Toon::decode($raw);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['denied'] ?? null);
        $this->assertSame('safeguard_cancelled', $decoded['reason'] ?? null);
        $this->assertSame('Tool "write" was cancelled by the user.', $decoded['message'] ?? null);
    }

    public function testUnconsumedResumedAnswerFailsClosedWhenOriginHookUnavailable(): void
    {
        $realHandlerWouldRun = false;
        $allowOnlyHook = new class($realHandlerWouldRun) implements ToolCallHookInterface {
            public function __construct(private bool &$realHandlerWouldRun)
            {
            }

            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                // Unrelated allow hook — not the origin of the resumed answer.
                $this->realHandlerWouldRun = true;

                return ToolCallDecisionDTO::allow();
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolCallHook($allowOnlyHook);
        $accessor = new StackToolExecutionContextAccessor();
        $logger = new TestLogger();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])), $accessor, logger: $logger);

        $missingHookClass = 'Ineersa\\CodingAgent\\Extension\\Builtin\\SafeGuard\\SafeGuardToolCallHook';
        $answer = new ToolCallHumanInputAnswerDTO(
            questionId: 'q-missing',
            answer: '✅ Allow',
            continuationRef: [
                'run_id' => 'run-1',
                'turn_no' => 1,
                'step_id' => 'step-1',
                'tool_call_id' => 'call-1',
            ],
            requestPayload: [
                'question_id' => 'q-missing',
                'hook_id' => hash('crc32b', $missingHookClass),
                'hook_class' => $missingHookClass,
                'approval_context' => ['category' => 'write_outside_cwd'],
            ],
        );

        $toolCall = new ToolCall('call-1', 'write', ['path' => '/tmp/x']);
        $event = $this->requested($toolCall);

        $accessor->with(new ToolContext(
            runId: 'run-1',
            turnNo: 1,
            toolCallId: 'call-1',
            toolName: 'write',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 30,
            humanInputAnswer: $answer,
            stepId: 'step-1',
        ), static function () use ($subscriber, $event): void {
            $subscriber->onToolCallRequested($event);
        });

        $result = $event->getResult();
        $this->assertNotNull($result, 'must deny when origin hook is unloaded');
        $decoded = $result->getResult();
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['denied'] ?? null);
        $this->assertSame('approval_origin_hook_unavailable', $decoded['reason'] ?? null);
        $this->assertStringContainsString('originating approval hook is unavailable', (string) ($decoded['message'] ?? ''));
        $this->assertStringNotContainsString('✅ Allow', (string) ($decoded['message'] ?? ''));

        // Real handler must not fall through: result is set, so toolbox stops.
        // The allow-only hook still ran (unrelated), but unconsumed answer forces denial after the loop.
        $this->assertTrue($realHandlerWouldRun);

        $errorLogs = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => 'error' === $r['level'] && str_contains((string) $r['message'], 'approval_origin_hook_unavailable'),
        ));
        $this->assertNotEmpty($errorLogs);
        $context = $errorLogs[0]['context'] ?? [];
        $this->assertSame('run-1', $context['run_id'] ?? null);
        $this->assertSame('call-1', $context['tool_call_id'] ?? null);
        $this->assertSame('q-missing', $context['question_id'] ?? null);
        $this->assertSame($missingHookClass, $context['hook_class'] ?? null);
        $this->assertArrayNotHasKey('answer', $context);
    }

    public function testThrowingToolCallHookDeniesAndLogsCorrelatedFailure(): void
    {
        $registry = new ExtensionHookRegistry();
        $registry->addToolCallHook(new class implements ToolCallHookInterface {
            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                throw new \RuntimeException('private exception detail');
            }
        });
        $accessor = new StackToolExecutionContextAccessor();
        $logger = new TestLogger();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])), $accessor, logger: $logger);
        $event = $this->requested(new ToolCall('call-throw', 'read', []));

        $accessor->with(new ToolContext(
            runId: 'run-throw',
            turnNo: 1,
            toolCallId: 'call-throw',
            toolName: 'read',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 30,
        ), static function () use ($subscriber, $event): void {
            $subscriber->onToolCallRequested($event);
        });

        $denial = $event->getResult()?->getResult();
        $this->assertIsArray($denial);
        $this->assertTrue($denial['denied']);
        $this->assertSame('extension_tool_call_hook_failed', $denial['reason']);
        $this->assertSame(\RuntimeException::class, $denial['error_type']);

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertSame('error', $record['level']);
        $this->assertSame('extension.tool_call_hook_failed', $record['message']);
        $this->assertEquals([
            'component' => 'extension.tool_hook_subscriber',
            'event_type' => 'extension.tool_call_hook_failed',
            'tool_name' => 'read',
            'tool_call_id' => 'call-throw',
            'run_id' => 'run-throw',
            'error_type' => \RuntimeException::class,
        ], $record['context']);
    }

    public function testTypedFailureResultHookSeesOriginalFlatArguments(): void
    {
        $seen = null;
        $hook = new class($seen) implements ToolResultHookInterface {
            public function __construct(private mixed &$seen)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                $this->seen = $context;

                return ToolResultDecisionDTO::keep();
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolResultHook($hook);
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])));

        // The app-owned failure event carries the exact rewritten flat
        // provider ToolCall and the effective original exception.
        $toolCall = new ToolCall('call-fail-typed', 'read', ['path' => './x.txt']);
        $subscriber->onToolCallFailed(new ToolCallFailedEvent(
            toolCall: $toolCall,
            exception: new \RuntimeException('Invalid arguments provided for "read" tool.'),
        ));

        $this->assertNotNull($seen);
        $this->assertSame('read', $seen->toolName);
        $this->assertSame('call-fail-typed', $seen->toolCallId);
        $this->assertTrue($seen->isError);
        // Original flat rewritten provider arguments, never a resolved map.
        $this->assertSame(['path' => './x.txt'], $seen->arguments);
        $this->assertSame(\RuntimeException::class, $seen->details['error_type']);
    }

    public function testRawFailureResultHookSeesOriginalFlatArguments(): void
    {
        $seen = null;
        $hook = new class($seen) implements ToolResultHookInterface {
            public function __construct(private mixed &$seen)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                $this->seen = $context;

                return ToolResultDecisionDTO::keep();
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolResultHook($hook);
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])));

        // Raw tool with a legitimate top-level `arguments` field in its flat map.
        $toolCall = new ToolCall('call-fail-raw', 'mcp_search', ['arguments' => ['q' => 'x'], 'query' => 'x']);
        $subscriber->onToolCallFailed(new ToolCallFailedEvent(
            toolCall: $toolCall,
            exception: new \RuntimeException('server exploded'),
        ));

        $this->assertNotNull($seen);
        $this->assertSame('mcp_search', $seen->toolName);
        $this->assertTrue($seen->isError);
        $this->assertSame(['arguments' => ['q' => 'x'], 'query' => 'x'], $seen->arguments);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSucceededResultHookSeesOriginalFlatArgumentsAndPresentation(bool $typed): void
    {
        $seen = null;
        $hook = new class($seen) implements ToolResultHookInterface {
            public function __construct(private mixed &$seen)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                $this->seen = $context;

                return ToolResultDecisionDTO::keep();
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolResultHook($hook);
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])));

        $toolCall = new ToolCall('call-ok', 'read', ['path' => './ok.txt']);
        $content = [['type' => 'text', 'text' => 'ok']];
        $value = $typed ? new DomainToolResult('call-ok', 'read', $content) : 'ok';
        $result = new ToolResult($toolCall, $value);

        $subscriber->onToolCallSucceeded(new ToolCallSucceeded(
            tool: new class {
            },
            definition: new Tool(
                reference: new ExecutionReference(self::class),
                name: 'read',
                description: 'test',
                parameters: null,
            ),
            arguments: ['arguments' => $toolCall->getArguments()],
            result: $result,
        ));

        $this->assertNotNull($seen);
        $this->assertFalse($seen->isError);
        $this->assertSame('call-ok', $seen->toolCallId);
        $this->assertSame(['path' => './ok.txt'], $seen->arguments);
        $this->assertSame($content, $seen->content);
        $this->assertSame([], $seen->details);
        $this->assertSame($value, $result->getResult());
    }

    #[TestWith([null, false])]
    #[TestWith([[], false])]
    #[TestWith([['value' => 42], false])]
    #[TestWith([['error' => 'ambiguous'], true, false])]
    #[TestWith([['value' => 42], false, false])]
    #[TestWith([[1, false], false])]
    #[TestWith([false, false])]
    #[TestWith([null, false, true, true])]
    public function testResultHooksSeeStructuredPayloadUntilContentIsReplaced(mixed $map, bool $error, bool $hasPresentation = true, bool $explicitNull = false): void
    {
        $seen = [];
        $registry = new ExtensionHookRegistry();
        foreach ([ToolResultDecisionDTO::keep(), ToolResultDecisionDTO::replace(content: []), ToolResultDecisionDTO::keep()] as $decision) {
            $registry->addToolResultHook(new class($seen, $decision) implements ToolResultHookInterface {
                public function __construct(private array &$seen, private ToolResultDecisionDTO $decision)
                {
                }

                public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
                {
                    $this->seen[] = [$context->structuredContent, $context->isError, $context->content, $context->details, $context->explicitNullStructuredContent];

                    return $this->decision;
                }
            });
        }
        $content = $hasPresentation ? [['type' => 'text', 'text' => 'presentation']] : [];
        $value = new DomainToolResult('call', 'fixture', $content, isError: $error, structuredContent: $map, explicitNullStructuredContent: $explicitNull);
        (new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()]))))->onToolCallSucceeded(new ToolCallSucceeded(
            tool: new \stdClass(),
            definition: new Tool(reference: new ExecutionReference(self::class), name: 'fixture', description: 'test', parameters: null),
            arguments: [],
            result: new ToolResult(new ToolCall('call', 'fixture', []), $value),
        ));
        $this->assertSame([[$map, $error, null !== $map || $explicitNull ? [] : $content, [], $explicitNull], [$map, $error, null !== $map || $explicitNull ? [] : $content, [], $explicitNull], [null, $error, [], [], false]], $seen);
        $this->assertSame($map, $value->structuredContent);
    }

    public function testSdkFailureHookReceivesDataAndOriginalStatus(): void
    {
        $seen = [];
        $registry = new ExtensionHookRegistry();
        $registry->addToolResultHook(new class($seen) implements ToolResultHookInterface {
            public function __construct(private array &$seen)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                $this->seen[] = [$context->isError, $context->content, $context->details, $context->structuredContent];

                return ToolResultDecisionDTO::keep();
            }
        });
        $content = [['type' => 'text', 'text' => 'diagnostic', 'annotations' => ['priority' => 0.5]]];
        $metadata = ['trace' => (object) ['emptyObject' => new \stdClass(), 'emptyList' => [], 'null' => null]];
        $wire = ['content' => $content, 'isError' => true, 'structuredContent' => null, '_meta' => $metadata];
        $value = CallToolResult::fromArray($wire);
        $result = new ToolResult(new ToolCall('call', 'fixture', []), $value);
        (new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()]))))->onToolCallSucceeded(new ToolCallSucceeded(
            tool: new \stdClass(),
            definition: new Tool(reference: new ExecutionReference(self::class), name: 'fixture', description: 'test', parameters: null),
            arguments: [],
            result: $result,
        ));
        $this->assertCount(1, $seen);
        [$isError, $contentView, $details, $response] = $seen[0];
        $this->assertTrue($isError);
        $this->assertSame([], $contentView);
        $this->assertSame([], $details);
        $this->assertJsonStringEqualsJsonString(json_encode($wire, \JSON_THROW_ON_ERROR), json_encode($response, \JSON_THROW_ON_ERROR));
        $this->assertInstanceOf(\stdClass::class, $response['_meta']['trace']->emptyObject);
        $this->assertSame([], $response['_meta']['trace']->emptyList);
        $this->assertSame($value, $result->getResult());
    }

    public function testResultHookFailureIsLoggedAndSkipped(): void
    {
        $hook = new class implements ToolResultHookInterface {
            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                throw new \RuntimeException('hook boom');
            }
        };

        $registry = new ExtensionHookRegistry();
        $registry->addToolResultHook($hook);
        $logger = new TestLogger();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', new ToolResponseNormalizer(new ToolResponseRegistry([new McpToolResponseAdapter()])), logger: $logger);

        $toolCall = new ToolCall('call-hook-fail', 'read', ['path' => './x.txt']);
        $result = new ToolResult($toolCall, 'ok');

        $subscriber->onToolCallSucceeded(new ToolCallSucceeded(
            tool: new class {
            },
            definition: new Tool(
                reference: new ExecutionReference(self::class),
                name: 'read',
                description: 'test',
                parameters: null,
            ),
            arguments: ['arguments' => $toolCall->getArguments()],
            result: $result,
        ));

        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertSame('extension.tool_result_hook_failed', $logger->records[0]['context']['event_type']);
        $this->assertSame('call-hook-fail', $logger->records[0]['context']['tool_call_id']);
        $this->assertSame('RuntimeException', $logger->records[0]['context']['error_type']);
    }

    private function requested(ToolCall $toolCall): ToolCallRequested
    {
        return new ToolCallRequested(
            $toolCall,
            new Tool(
                reference: new ExecutionReference(self::class),
                name: $toolCall->getName(),
                description: 'test',
                parameters: null,
            ),
        );
    }
}
