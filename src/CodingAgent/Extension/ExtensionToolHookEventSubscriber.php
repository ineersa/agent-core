<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use HelgeSverre\Toon\Toon;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Tool\ToolCallHumanInputAnswerDTO;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolResult as DomainToolResult;
use Ineersa\CodingAgent\Tool\Event\ToolCallFailedEvent;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerContextDTO;
use Ineersa\Hatfield\ExtensionApi\Approval\ApprovalAnswerHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionKindEnum;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionKindEnum;
use Mcp\Schema\Result\CallToolResult;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * Adapts Hatfield ExtensionApi tool hooks to Symfony AI toolbox lifecycle events.
 *
 * Tool-call hooks are wired to ToolCallRequested, whose native deny/setResult
 * controls can stop registry-backed tool execution before the handler runs.
 *
 * For RequireApproval decisions this subscriber returns a typed
 * {@see ToolExecutionHumanInputSuspension} (non-terminal). The tool worker exits;
 * AgentCore admits WaitingHuman + human_input.requested. When the human answers via
 * answer_human, ApplyCommandHandler requeues the exact ExecuteToolCall with a typed
 * internal answer. On resume, this subscriber validates correlation, invokes
 * ApprovalAnswerHookInterface for ONLY the originating hook, then continues remaining
 * hooks. Allow means the real handler runs for the original call — no extra LLM turn.
 *
 * This subscriber contains ZERO SafeGuard-specific knowledge. Any extension implementing
 * ApprovalAnswerHookInterface can drive its own vocabulary/outcome mapping.
 *
 * Tool-result hooks are currently observational: Symfony AI's
 * ToolCallSucceeded carries the readonly result; failures arrive through the
 * app-owned {@see ToolCallFailedEvent}, which carries the exact rewritten
 * flat provider ToolCall and the effective exception (the native
 * ToolCallFailed event exposes only the internal resolved parameter map).
 */
final readonly class ExtensionToolHookEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ExtensionHookRegistry $hookRegistry,
        private string $cwd,
        private ?StackToolExecutionContextAccessor $contextAccessor = null,
        private ?LoggerInterface $logger = null,
        private ?NoninteractiveChildRunProbe $noninteractiveChildProbe = null,
        private ?ChildRunExtensionAllowlistReaderInterface $extensionAllowlistReader = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ToolCallRequested::class => 'onToolCallRequested',
            ToolCallSucceeded::class => 'onToolCallSucceeded',
            ToolCallFailedEvent::class => 'onToolCallFailed',
        ];
    }

    public function onToolCallRequested(ToolCallRequested $event): void
    {
        $toolCall = $event->getToolCall();
        $context = $this->toolCallContext($toolCall);
        $humanInputAnswer = $this->contextAccessor?->current()?->humanInputAnswer();

        foreach ($this->hookRegistry->toolCallHooks($this->allowedExtensionsForCurrentRun()) as $hook) {
            // Resumed exact-call path: consume the typed answer for the originating hook only.
            if ($humanInputAnswer instanceof ToolCallHumanInputAnswerDTO
                && $this->isAnswerForHook($humanInputAnswer, $hook::class, $context)
            ) {
                try {
                    $this->applyResumedAnswer($event, $toolCall, $hook, $humanInputAnswer, $context);
                } catch (\Throwable $exception) {
                    $event->setResult(new ToolResult($toolCall, [
                        'denied' => true,
                        'reason' => 'approval_resume_failed',
                        'message' => \sprintf(
                            'Tool "%s" was denied: approval resume failed.',
                            $toolCall->getName(),
                        ),
                        'error_type' => $exception::class,
                    ]));

                    $this->logger?->error('tool.approval_resume_failed', [
                        'component' => 'extension.tool_hook_subscriber',
                        'event_type' => 'tool.approval_resume_failed',
                        'tool_name' => $toolCall->getName(),
                        'tool_call_id' => $toolCall->getId(),
                        'run_id' => $context->runId ?? '',
                        'error_type' => $exception::class,
                    ]);
                }

                // Allow falls through so remaining hooks (and the real handler) run.
                // Block/ReplaceResult already set a result — stop.
                if (null !== $event->getResult()) {
                    return;
                }

                // Consumed answer applies to only this originating hook.
                $humanInputAnswer = null;

                continue;
            }

            try {
                $decision = $hook->onToolCall($context);
            } catch (\Throwable $exception) {
                $event->setResult(new ToolResult($toolCall, [
                    'denied' => true,
                    'reason' => 'extension_tool_call_hook_failed',
                    'message' => \sprintf('Extension tool-call hook failed: %s', $exception->getMessage()),
                    'error_type' => $exception::class,
                ]));

                $this->logger?->error('extension.tool_call_hook_failed', [
                    'component' => 'extension.tool_hook_subscriber',
                    'event_type' => 'extension.tool_call_hook_failed',
                    'tool_name' => $toolCall->getName(),
                    'tool_call_id' => $toolCall->getId(),
                    'run_id' => $context->runId ?? '',
                    'error_type' => $exception::class,
                ]);

                return;
            }

            if (ToolCallDecisionKindEnum::Allow === $decision->kind) {
                continue;
            }

            if (ToolCallDecisionKindEnum::Block === $decision->kind) {
                $reason = $decision->reason ?? 'blocked_by_extension_hook';
                $event->setResult(new ToolResult($toolCall, array_replace(
                    [
                        'denied' => true,
                        'reason' => $reason,
                        'message' => \sprintf('Tool "%s" was blocked by extension hook: %s', $toolCall->getName(), $reason),
                    ],
                    $decision->details,
                )));

                return;
            }

            if (ToolCallDecisionKindEnum::ReplaceResult === $decision->kind) {
                $event->setResult(new ToolResult($toolCall, $decision->result));

                return;
            }

            if (ToolCallDecisionKindEnum::RequireApproval === $decision->kind) {
                try {
                    $this->handleRequireApproval($event, $toolCall, $hook, $decision, $context);

                    return;
                } catch (\Throwable $exception) {
                    $event->setResult(new ToolResult($toolCall, [
                        'denied' => true,
                        'reason' => 'approval_handler_failed',
                        'message' => \sprintf(
                            'Tool "%s" was denied: the approval handler failed.',
                            $toolCall->getName(),
                        ),
                        'error_type' => $exception::class,
                    ]));

                    $this->logger?->error('tool.approval_handler_failed', [
                        'component' => 'extension.tool_hook_subscriber',
                        'event_type' => 'tool.approval_handler_failed',
                        'tool_name' => $toolCall->getName(),
                        'tool_call_id' => $toolCall->getId(),
                        'run_id' => $context->runId ?? '',
                        'error_type' => $exception::class,
                    ]);

                    return;
                }
            }
        }

        // Resumed answer must be consumed by its originating hook. If no registered hook
        // matched (hook unloaded/disabled), fail closed — never fall through to the real handler.
        if ($humanInputAnswer instanceof ToolCallHumanInputAnswerDTO) {
            $event->setResult(new ToolResult($toolCall, [
                'denied' => true,
                'reason' => 'approval_origin_hook_unavailable',
                'message' => \sprintf(
                    'Tool "%s" was denied: the originating approval hook is unavailable.',
                    $toolCall->getName(),
                ),
            ]));

            $payloadHookId = $humanInputAnswer->requestPayload['hook_id'] ?? null;
            $payloadHookClass = $humanInputAnswer->requestPayload['hook_class'] ?? null;
            $this->logger?->error('tool.approval_origin_hook_unavailable', [
                'component' => 'extension.tool_hook_subscriber',
                'event_type' => 'tool.approval_origin_hook_unavailable',
                'tool_name' => $toolCall->getName(),
                'tool_call_id' => $toolCall->getId(),
                'run_id' => $context->runId ?? '',
                'question_id' => $humanInputAnswer->questionId,
                'hook_id' => \is_string($payloadHookId) ? $payloadHookId : null,
                'hook_class' => \is_string($payloadHookClass) ? $payloadHookClass : null,
            ]);
        }
    }

    public function onToolCallSucceeded(ToolCallSucceeded $event): void
    {
        $result = $event->getResult()->getResult();
        if ($result instanceof CallToolResult) {
            $encoder = new JsonEncoder();
            $data = $encoder->decode($encoder->encode($result, JsonEncoder::FORMAT), JsonEncoder::FORMAT, ['json_decode_associative' => true]);
            $this->runResultHooks(
                toolCall: $event->getResult()->getToolCall(),
                isError: $result->isError,
                content: $data['content'],
                details: ['raw_result' => $data],
            );

            return;
        }
        $this->runResultHooks(
            toolCall: $event->getResult()->getToolCall(),
            isError: $result instanceof DomainToolResult && $result->isError,
            content: $result instanceof DomainToolResult ? $result->content : $this->contentBlocks($result),
            details: $result instanceof DomainToolResult ? [] : ['raw_result' => $result],
            structuredContent: $result instanceof DomainToolResult ? $result->structuredContent : null,
            explicitNullStructuredContent: $result instanceof DomainToolResult && $result->explicitNullStructuredContent,
        );
    }

    public function onToolCallFailed(ToolCallFailedEvent $event): void
    {
        // The app-owned event carries the exact rewritten flat provider
        // ToolCall and the effective original failure; result hooks must
        // never see the internal resolved parameter map.
        $this->runResultHooks(
            toolCall: $event->toolCall,
            isError: true,
            content: $this->contentBlocks($event->exception->getMessage()),
            details: [
                'error_type' => $event->exception::class,
                'message' => $event->exception->getMessage(),
            ],
        );
    }

    /**
     * Emit a typed non-terminal suspension through canonical human input.
     */
    private function handleRequireApproval(
        ToolCallRequested $event,
        ToolCall $toolCall,
        ToolCallHookInterface $hook,
        ToolCallDecisionDTO $decision,
        ToolCallContextDTO $context,
    ): void {
        if (true === ($context->metadata['noninteractive_execution'] ?? false) || true === ($context->metadata['noninteractive_child_run'] ?? false)) {
            $noninteractiveExecution = true === ($context->metadata['noninteractive_execution'] ?? false);
            $reason = $decision->reason ?? ($noninteractiveExecution ? 'approval_denied_noninteractive' : 'approval_denied_noninteractive_child');
            $event->setResult(new ToolResult($toolCall, array_replace(
                [
                    'denied' => true,
                    'reason' => $reason,
                    'message' => \sprintf(
                        $noninteractiveExecution
                            ? 'Tool "%s" was denied: human approval is not available for this noninteractive execution.'
                            : 'Tool "%s" was denied: human approval is not available for noninteractive child subagent runs.',
                        $toolCall->getName(),
                    ),
                    'auto_denied' => true,
                    'noninteractive_child_run' => true === ($context->metadata['noninteractive_child_run'] ?? false),
                    'noninteractive_execution' => $noninteractiveExecution,
                ],
                $decision->details,
            )));

            $eventType = $noninteractiveExecution ? 'tool.approval_denied_noninteractive' : 'tool.approval_denied_noninteractive_child';
            $this->logger?->info($eventType, [
                'run_id' => $context->runId ?? '',
                'session_id' => $context->runId ?? '',
                'component' => 'extension.tool_hook_subscriber',
                'event_type' => $eventType,
                'tool_call_id' => $toolCall->getId(),
                'tool_name' => $toolCall->getName(),
                'hook_class' => $hook::class,
            ]);

            return;
        }

        $runId = $context->runId ?? '';
        $toolCallId = $toolCall->getId();
        $details = $decision->details;
        $questionId = (string) ($details['question_id'] ?? '');
        $prompt = (string) ($details['prompt'] ?? 'Approval required.');
        $schema = $details['schema'] ?? ['type' => 'string'];
        if (!\is_array($schema)) {
            $schema = ['type' => 'string'];
        }

        if ('' === $runId || '' === $toolCallId || '' === $questionId) {
            throw new \LogicException('RequireApproval suspension requires runId, toolCallId, and question_id.');
        }

        $hookId = $this->hookRegistryId($hook::class);
        $turnNo = $context->turnNo ?? 0;
        $stepId = $this->ambientStepId();
        if (null === $stepId || '' === $stepId) {
            // step_id is required for batch resume; ExecuteToolCallWorker always sets it.
            throw new \LogicException('RequireApproval suspension requires step_id in tool execution context.');
        }

        $payload = array_replace($details, [
            'kind' => 'interrupt',
            'question_id' => $questionId,
            'prompt' => $prompt,
            'schema' => $schema,
            'tool_call_id' => $toolCallId,
            'tool_name' => $toolCall->getName(),
            'ui_kind' => 'choice',
            'hook_id' => $hookId,
            'hook_class' => $hook::class,
            'approval_context' => $details,
        ]);

        $continuationRef = [
            'run_id' => $runId,
            'turn_no' => $turnNo,
            'step_id' => $stepId,
            'tool_call_id' => $toolCallId,
        ];

        $request = PendingHumanInputRequestDTO::toolCallFromPayload($payload, $continuationRef);

        $this->logger?->info('tool.approval_suspension_created', [
            'run_id' => $runId,
            'component' => 'extension.tool_hook_subscriber',
            'event_type' => 'tool.approval_suspension_created',
            'question_id' => $questionId,
            'tool_call_id' => $toolCallId,
            'hook_class' => $hook::class,
        ]);

        $event->setResult(new ToolResult($toolCall, new ToolExecutionHumanInputSuspension($request)));
    }

    /**
     * @param ToolCallHookInterface $hook
     */
    private function applyResumedAnswer(
        ToolCallRequested $event,
        ToolCall $toolCall,
        object $hook,
        ToolCallHumanInputAnswerDTO $answer,
        ToolCallContextDTO $context,
    ): void {
        if (!$hook instanceof ApprovalAnswerHookInterface) {
            throw new \LogicException(\sprintf('Resumed approval answer targets hook "%s" which does not implement ApprovalAnswerHookInterface.', $hook::class));
        }

        $answerText = \is_string($answer->answer) ? $answer->answer : (string) json_encode($answer->answer);
        $approvalContext = $answer->requestPayload['approval_context'] ?? $answer->requestPayload;
        if (!\is_array($approvalContext)) {
            $approvalContext = [];
        }

        $approvalAnswerContext = new ApprovalAnswerContextDTO(
            questionId: $answer->questionId,
            answer: $answerText,
            toolName: $toolCall->getName(),
            approvalContext: $approvalContext,
            runId: $context->runId,
            toolCallId: $toolCall->getId(),
        );

        $hook->onApprovalAnswered($approvalAnswerContext);
        $outcome = $hook->resolveApprovalAnswer($approvalAnswerContext);

        match ($outcome->kind) {
            ToolCallDecisionKindEnum::Allow => null,
            // Encode denial as TOON so transcript/tool output is human-readable
            // (raw PHP arrays become JSON via Symfony AI serialization).
            ToolCallDecisionKindEnum::Block => $event->setResult(new ToolResult($toolCall, Toon::encode([
                'denied' => true,
                'reason' => $outcome->reason ?? 'denied',
                'message' => $outcome->details['message'] ?? \sprintf('Tool "%s" was denied.', $toolCall->getName()),
            ]))),
            ToolCallDecisionKindEnum::ReplaceResult => $event->setResult(new ToolResult($toolCall, $outcome->result)),
            ToolCallDecisionKindEnum::RequireApproval => throw new \LogicException('resolveApprovalAnswer must not return RequireApproval.'),
        };
    }

    private function isAnswerForHook(
        ToolCallHumanInputAnswerDTO $answer,
        string $hookClass,
        ToolCallContextDTO $context,
    ): bool {
        $payloadHookId = $answer->requestPayload['hook_id'] ?? null;
        $payloadHookClass = $answer->requestPayload['hook_class'] ?? null;
        $expectedHookId = $this->hookRegistryId($hookClass);

        // Both identities are required when the suspension payload includes them
        // (canonical Path A always embeds both). Fail closed if either is missing
        // or mismatched so a forged answer cannot target another hook.
        if (!\is_string($payloadHookClass) || '' === $payloadHookClass
            || !\is_string($payloadHookId) || '' === $payloadHookId
        ) {
            return false;
        }
        if ($payloadHookClass !== $hookClass || $payloadHookId !== $expectedHookId) {
            return false;
        }

        $refToolCallId = $answer->continuationRef['tool_call_id'] ?? null;
        if (!\is_string($refToolCallId) || $refToolCallId !== $context->toolCallId) {
            return false;
        }

        $refRunId = $answer->continuationRef['run_id'] ?? null;
        if (\is_string($refRunId) && '' !== $refRunId && null !== $context->runId && $refRunId !== $context->runId) {
            return false;
        }

        if ($answer->questionId !== ($answer->requestPayload['question_id'] ?? null)) {
            return false;
        }

        return true;
    }

    private function hookRegistryId(string $hookClass): string
    {
        // Stable registry identity across processes.
        return hash('crc32b', $hookClass);
    }

    /**
     * @param array<int, array<string, mixed>> $content
     * @param array<string, mixed>             $details
     */
    private function runResultHooks(ToolCall $toolCall, bool $isError, array $content, array $details, mixed $structuredContent = null, bool $explicitNullStructuredContent = false): void
    {
        $currentIsError = $isError;
        $currentDetails = $details;

        foreach ($this->hookRegistry->toolResultHooks($this->allowedExtensionsForCurrentRun()) as $hook) {
            try {
                $decision = $hook->onToolResult($this->toolResultContext(
                    toolCall: $toolCall,
                    isError: $currentIsError,
                    content: $content,
                    details: $currentDetails,
                    structuredContent: $structuredContent,
                    explicitNullStructuredContent: $explicitNullStructuredContent,
                ));
            } catch (\Throwable $exception) {
                $this->logger?->error('extension.tool_result_hook_failed', [
                    'component' => 'extension.tool_hook_subscriber',
                    'event_type' => 'extension.tool_result_hook_failed',
                    'tool_name' => $toolCall->getName(),
                    'tool_call_id' => $toolCall->getId(),
                    'run_id' => $this->contextAccessor?->current()?->runId() ?? '',
                    'hook_class' => $hook::class,
                    'error_type' => $exception::class,
                ]);

                continue;
            }

            if (ToolResultDecisionKindEnum::Keep === $decision->kind) {
                continue;
            }

            if (ToolResultDecisionKindEnum::Replace !== $decision->kind) {
                continue;
            }

            $currentIsError = $decision->isError ?? $currentIsError;
            if (null !== $decision->content) {
                $content = $decision->content;
                $structuredContent = null;
                $explicitNullStructuredContent = false;
            }
            $currentDetails = $decision->details ?? $currentDetails;
        }
    }

    /**
     * @return list<string>|null null = parent/global (no filter)
     */
    private function allowedExtensionsForCurrentRun(): ?array
    {
        if (null === $this->extensionAllowlistReader) {
            return null;
        }

        $runId = $this->contextAccessor?->current()?->runId();
        if (null === $runId || '' === $runId) {
            return null;
        }

        return $this->extensionAllowlistReader->readAllowedExtensions($runId);
    }

    private function toolCallContext(ToolCall $toolCall): ToolCallContextDTO
    {
        $current = $this->contextAccessor?->current();

        return new ToolCallContextDTO(
            toolCallId: $toolCall->getId(),
            toolName: $toolCall->getName(),
            arguments: $toolCall->getArguments(),
            orderIndex: $current?->orderIndex() ?? 0,
            runId: $current?->runId(),
            turnNo: $current?->turnNo(),
            cwd: $this->cwd,
            metadata: [
                'signature' => $toolCall->getSignature(),
                'timeout_seconds' => $current?->timeoutSeconds(),
                'noninteractive_execution' => false === $current?->allowsHumanInput(),
                'noninteractive_child_run' => null !== $this->noninteractiveChildProbe
                    && $this->noninteractiveChildProbe->isNoninteractiveChildRun($current?->runId()),
                'step_id' => $this->ambientStepId(),
            ],
        );
    }

    private function ambientStepId(): ?string
    {
        $current = $this->contextAccessor?->current();
        if (null === $current) {
            return null;
        }

        $stepId = $current->stepId();
        if (null !== $stepId && '' !== $stepId) {
            return $stepId;
        }

        $answer = $current->humanInputAnswer();
        if ($answer instanceof ToolCallHumanInputAnswerDTO) {
            $fromAnswer = $answer->continuationRef['step_id'] ?? null;
            if (\is_string($fromAnswer) && '' !== $fromAnswer) {
                return $fromAnswer;
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $content
     * @param array<string, mixed>             $details
     */
    private function toolResultContext(ToolCall $toolCall, bool $isError, array $content, array $details, mixed $structuredContent, bool $explicitNullStructuredContent): ToolResultContextDTO
    {
        $current = $this->contextAccessor?->current();

        return new ToolResultContextDTO(
            toolCallId: '' !== $toolCall->getId() ? $toolCall->getId() : ($current?->toolCallId() ?? ''),
            toolName: $toolCall->getName(),
            arguments: $toolCall->getArguments(),
            isError: $isError,
            content: $content,
            details: $details,
            runId: $current?->runId(),
            turnNo: $current?->turnNo(),
            cwd: $this->cwd,
            metadata: [
                'signature' => $toolCall->getSignature(),
                'timeout_seconds' => $current?->timeoutSeconds(),
                'result_replacement_mutable' => false,
            ],
            structuredContent: $structuredContent,
            explicitNullStructuredContent: $explicitNullStructuredContent,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function contentBlocks(mixed $result): array
    {
        return [[
            'type' => 'text',
            'text' => $this->normalizeResultText($result),
        ]];
    }

    private function normalizeResultText(mixed $result): string
    {
        if (null === $result) {
            return '';
        }

        if (\is_string($result)) {
            return $result;
        }

        if (\is_scalar($result)) {
            return (string) $result;
        }

        if ($result instanceof \Stringable) {
            return (string) $result;
        }

        $encoded = json_encode($result, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return false === $encoded ? '{}' : $encoded;
    }
}
