<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Domain\Tool\ToolCallHumanInputAnswerDTO;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\AgentCore\Domain\Tool\ToolResult as DomainToolResult;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolHookEventSubscriber;
use Ineersa\CodingAgent\Tool\Event\ToolCallFailedEvent;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerContextDTO;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', $accessor);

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
        $this->assertSame($toolCall->getName(), $raw->request->payload['tool_name'] ?? null);
        $this->assertSame($toolCall->getArguments(), $raw->request->payload['arguments'] ?? null);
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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', $accessor);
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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', $accessor);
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

        $refusal = $this->refusalOf($event);

        // As it was written before it was marked, to the byte: TOON, which the transcript reads well.
        $this->assertSame("denied: true\nreason: safeguard_cancelled\nmessage: \"Tool \\\"write\\\" was cancelled by the user.\"", $refusal->result);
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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', $accessor, logger: $logger);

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
        $refusal = $this->refusalOf($event);

        // As it was written before it was marked, exactly; the answer that came back is not in it.
        $this->assertSame([
            'denied' => true,
            'reason' => 'approval_origin_hook_unavailable',
            'message' => 'Tool "write" was denied: the originating approval hook is unavailable.',
        ], $refusal->result);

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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', $accessor, logger: $logger);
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

        $refusal = $this->refusalOf($event);

        // As it was written before it was marked, exactly.
        $this->assertSame([
            'denied' => true,
            'reason' => 'extension_tool_call_hook_failed',
            'message' => 'Extension tool-call hook failed: private exception detail',
            'error_type' => \RuntimeException::class,
        ], $refusal->result);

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

    /**
     * The seven ways a hook stops a call leave the same mark on the answer, so that the executor renders it as
     * written and reports the call as refused. Each is named by the reason it writes:
     *
     * - `approval_resume_failed`: the answer to an approval came back and the hook could not apply it;
     * - `extension_tool_call_hook_failed`: the hook of the call threw;
     * - the reason of the hook: it blocked the call;
     * - `approval_handler_failed`: the approval it asked for could not be suspended;
     * - `approval_origin_hook_unavailable`: the answer came back for a hook that is gone;
     * - `approval_denied_noninteractive`: it asked for an approval where none can be asked;
     * - and the reason it gives: the approval was answered and it blocked the call.
     */
    public function testACallAHookBlockedIsAnsweredWithItsBlockMarkedAsRefused(): void
    {
        $refusal = $this->answered([new class implements ToolCallHookInterface {
            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::block('write_outside_cwd');
            }
        }]);

        $this->assertSame([
            'denied' => true,
            'reason' => 'write_outside_cwd',
            'message' => 'Tool "write" was blocked by extension hook: write_outside_cwd',
        ], $refusal->result);
    }

    public function testACallWhoseApprovalCannotBeAskedIsAnsweredAsRefused(): void
    {
        $refusal = $this->answered([$this->approvalHook()], allowsHumanInput: false);

        // As it was written before it was marked, exactly: the details of the approval it asked for included.
        $this->assertSame([
            'denied' => true,
            'reason' => 'approval_denied_noninteractive',
            'message' => 'Tool "write" was denied: human approval is not available for this noninteractive execution.',
            'auto_denied' => true,
            'noninteractive_child_run' => false,
            'noninteractive_execution' => true,
            'prompt' => 'Allow write?',
            'schema' => ['type' => 'string', 'enum' => ['✅ Allow', '❌ Deny']],
            'question_id' => 'q-approval',
        ], $refusal->result);
    }

    public function testACallWhoseApprovalCouldNotBeSuspendedIsAnsweredAsRefused(): void
    {
        // Without a step to resume at, the suspension of the approval cannot be made.
        $refusal = $this->answered([$this->approvalHook()], stepId: null);

        $this->assertSame([
            'denied' => true,
            'reason' => 'approval_handler_failed',
            'message' => 'Tool "write" was denied: the approval handler failed.',
            'error_type' => \LogicException::class,
        ], $refusal->result);
    }

    public function testACallWhoseApprovalAnswerTheHookCouldNotApplyIsAnsweredAsRefused(): void
    {
        // The hook that asked is there, but it no longer resolves answers: a hook that does not implement them.
        $hook = $this->approvalHook();
        $answer = new ToolCallHumanInputAnswerDTO(
            questionId: 'q-approval',
            answer: '✅ Allow',
            continuationRef: [
                'run_id' => 'run-1',
                'turn_no' => 1,
                'step_id' => 'step-1',
                'tool_call_id' => 'call-1',
            ],
            requestPayload: [
                'question_id' => 'q-approval',
                'hook_id' => hash('crc32b', $hook::class),
                'hook_class' => $hook::class,
                'approval_context' => [],
            ],
        );

        $refusal = $this->answered([$hook], $answer);

        // The answer that came back is not in the refusal.
        $this->assertSame([
            'denied' => true,
            'reason' => 'approval_resume_failed',
            'message' => 'Tool "write" was denied: approval resume failed.',
            'error_type' => \LogicException::class,
        ], $refusal->result);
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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp');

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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp');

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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp');

        $toolCall = new ToolCall('call-ok', 'read', ['path' => './ok.txt']);
        $content = [['type' => 'text', 'text' => 'ok']];
        $value = $typed ? new DomainToolResult('call-ok', 'read', $content, ['raw_result' => 'private programmatic value']) : 'ok';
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
        $this->assertSame($typed ? [] : ['raw_result' => 'ok'], $seen->details);
        $this->assertSame($value, $result->getResult());
    }

    #[TestWith([null, false])]
    #[TestWith([[], false])]
    #[TestWith([['value' => 42], false])]
    #[TestWith([['error' => 'ambiguous'], true, false])]
    #[TestWith([['value' => 42], false, false])]
    public function testResultHooksSeeCanonicalMapUntilContentIsReplaced(?array $map, bool $error, bool $hasPresentation = true): void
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
                    $this->seen[] = [$context->structuredContent, $context->isError, $context->content, $context->details];

                    return $this->decision;
                }
            });
        }
        $content = $hasPresentation ? [['type' => 'text', 'text' => 'presentation']] : [];
        $value = new DomainToolResult('call', 'fixture', $content, isError: $error, structuredContent: $map);
        (new ExtensionToolHookEventSubscriber($registry, '/tmp'))->onToolCallSucceeded(new ToolCallSucceeded(
            tool: new \stdClass(),
            definition: new Tool(reference: new ExecutionReference(self::class), name: 'fixture', description: 'test', parameters: null),
            arguments: [],
            result: new ToolResult(new ToolCall('call', 'fixture', []), $value),
        ));
        $this->assertSame([[$map, $error, $content, []], [$map, $error, $content, []], [null, $error, [], []]], $seen);
        $this->assertSame($map, $value->structuredContent);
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
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', logger: $logger);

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

    /**
     * The answer the hooks of a registry left to a call, which is a refusal: what the hook set, marked for the
     * executor. The call runs under the context of its execution, as the toolbox gives it.
     *
     * @param list<ToolCallHookInterface> $hooks
     */
    private function answered(
        array $hooks,
        ?ToolCallHumanInputAnswerDTO $answer = null,
        bool $allowsHumanInput = true,
        ?string $stepId = 'step-1',
    ): ToolExecutionRefusal {
        $registry = new ExtensionHookRegistry();
        foreach ($hooks as $hook) {
            $registry->addToolCallHook($hook);
        }
        $accessor = new StackToolExecutionContextAccessor();
        $subscriber = new ExtensionToolHookEventSubscriber($registry, '/tmp', $accessor);
        $event = $this->requested(new ToolCall('call-1', 'write', ['path' => '/tmp/x']));

        $accessor->with(new ToolContext(
            runId: 'run-1',
            turnNo: 1,
            toolCallId: 'call-1',
            toolName: 'write',
            cancellationToken: new NullCancellationToken(),
            timeoutSeconds: 30,
            humanInputAnswer: $answer,
            stepId: $stepId,
            allowsHumanInput: $allowsHumanInput,
        ), static function () use ($subscriber, $event): void {
            $subscriber->onToolCallRequested($event);
        });

        return $this->refusalOf($event);
    }

    /** A hook that asks for an approval of every call, and does not resolve answers. */
    private function approvalHook(): ToolCallHookInterface
    {
        return new class implements ToolCallHookInterface {
            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::requireApproval(
                    prompt: 'Allow write?',
                    questionId: 'q-approval',
                    schema: ['type' => 'string', 'enum' => ['✅ Allow', '❌ Deny']],
                );
            }
        };
    }

    /** What a hook set for a call it stopped: a refusal, which is the only answer this reads. */
    private function refusalOf(ToolCallRequested $event): ToolExecutionRefusal
    {
        $refusal = $event->getResult()?->getResult();
        $this->assertInstanceOf(ToolExecutionRefusal::class, $refusal, 'The call a hook stopped was not answered as refused.');

        return $refusal;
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
