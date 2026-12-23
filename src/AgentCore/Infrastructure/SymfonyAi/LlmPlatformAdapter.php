<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\ConvertToLlmHookInterface;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Hook\LlmStreamObserverInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Hook\TransformContextHookInterface;
use Ineersa\AgentCore\Contract\Model\ModelResolverInterface;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Model\CostCalculatorInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\ModelResolutionOptions;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationCodec;
use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Exception\LlmStreamCancelledException;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryExecutor;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryPolicy;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Exception\ProviderErrorExceptionInterface;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Validation\ProviderErrorMetadataValidator;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface as SymfonyPlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

final readonly class LlmPlatformAdapter implements PlatformInterface
{
    /**
     * @param iterable<TransformContextHookInterface> $transformContextHooks
     */
    public function __construct(
        private RunOperationalStatusReaderInterface $statusReader,
        private DynamicToolDescriptionProcessor $toolDescriptionProcessor,
        private SymfonyPlatformInterface $platform,
        private iterable $transformContextHooks,
        private ConvertToLlmHookInterface $convertToLlmHook,
        private LlmStreamObserverInterface $streamObserver,
        private CostCalculatorInterface $costCalculator,
        private LoggerInterface $logger,
        private DenormalizerInterface $denormalizer,
        private ModelResolverInterface $modelResolver,
        private readonly ProviderRequestPreparer $providerRequestPreparer,
        private readonly LlmProviderErrorClassifier $errorClassifier,
        private readonly AgentMessageToolCallSequenceValidator $toolCallSequenceValidator,
        private readonly LlmRequestRetryObserverInterface $retryObserver,
        private readonly LlmRequestRetryPolicy $requestRetryPolicy,
        private readonly ClockInterface $clock,
    ) {
    }

    public function invoke(ModelInvocationRequest $request): PlatformInvocationResult
    {
        $runId = $request->input->runId ?? '';
        $stepId = $request->input->stepId;

        $executor = new LlmRequestRetryExecutor(
            policy: $this->requestRetryPolicy,
            clock: $this->clock,
            retryObserver: $this->retryObserver,
            logger: $this->logger,
        );

        return $executor->execute(
            invoke: fn (): PlatformInvocationResult => $this->invokeOnce($request),
            // Build token lazily so the executor does not consume a status-reader
            // poll before invokeOnce/consumeStream. Stream cancellation accounting
            // remains owned by consumeStream.
            isCancelled: function () use ($request): bool {
                return $this->cancellationToken($request)->isCancellationRequested();
            },
            runId: $runId,
            stepId: $stepId,
        );
    }

    private function invokeOnce(ModelInvocationRequest $request): PlatformInvocationResult
    {
        $cancelToken = $this->cancellationToken($request);
        $messages = $this->resolveContextMessages($request->input);
        $preTransformIds = $this->extractNotificationIds($messages);
        $messages = $this->applyTransformHooks($messages, $cancelToken, $request->input->runId);
        $modelNotifications = $this->extractNewModelNotifications($messages, $preTransformIds);

        // Preflight invariant: validate tool-call/tool-result sequence
        // before any provider call.  An assistant message with tool_calls
        // must be immediately followed by matching tool result messages,
        // or the provider will reject the request or produce orphaned
        // tool_call blocks in resumed runs.  This fails loudly — no
        // silent filtering.
        $this->toolCallSequenceValidator->validate($messages);

        $providerOptions = $this->buildProviderOptions($request);

        // Resolve ordinary turns from current session metadata at the provider
        // boundary. RunState is historical and must not be an execution override.
        $resolvedModel = $this->modelResolver->resolve(
            defaultModel: $request->model,
            hasConversationMessages: $this->hasConversationMessages($messages),
            input: $request->input,
            options: new ModelResolutionOptions(array_replace(
                $request->options->extraOptions,
                // Internal resolver signal only; never a provider wire field.
                null !== $request->options->toolsEnabled
                    ? ['toolsEnabled' => $request->options->toolsEnabled]
                    : [],
            )),
        );

        $messageBag = $this->convertMessages($messages, $cancelToken, $resolvedModel->model);

        $input = new Input($resolvedModel->model, $messageBag, $providerOptions);
        $this->toolDescriptionProcessor->processInput($input, $request->input);

        // Build a privacy-safe request summary for error diagnostics.
        // This is included in the error array when the request fails.
        $inputOptions = $input->getOptions();
        $availableToolsSnapshot = $this->captureAvailableToolsSnapshot($inputOptions);
        $requestSummary = [
            'model' => $resolvedModel->model,
            'reasoning' => $resolvedModel->reasoning,
            'input_count' => \count($messageBag->withoutSystemMessage()->getMessages()),
            'has_instructions' => null !== $messageBag->getSystemMessage(),
            'has_tools' => isset($inputOptions['tools']),
            'tool_count' => \is_array($inputOptions['tools'] ?? null) ? \count($inputOptions['tools']) : 0,
        ];

        $effectiveModel = $resolvedModel->model;

        // Provider transport can fail synchronously during invoke (e.g. HTTP
        // send_failure before asStream()). Classify here so bounded LLM retry sees
        // a retryable PlatformInvocationResult instead of a generic worker exception.
        LlmInvocationCancelScope::enter($cancelToken, $request->input->runId);
        try {
            $platform = new PreparedInvocationPlatform(
                $this->platform,
                $this->providerRequestPreparer,
                $resolvedModel,
                $request->input,
            );
            try {
                $deferredResult = $platform->invoke(
                    $input->getModel(),
                    $input->getMessageBag(),
                    array_replace($inputOptions, ['stream' => true]),
                );
            } catch (\Throwable $exception) {
                if ($this->isStreamCancellation($exception)) {
                    return new PlatformInvocationResult(
                        assistantMessage: null,
                        receivedStreamDeltas: false,
                        usage: [],
                        stopReason: 'aborted',
                        error: null,
                        model: $effectiveModel,
                        reasoning: $requestSummary['reasoning'],
                        modelNotifications: $modelNotifications,
                        availableTools: $availableToolsSnapshot['tools'],
                        availableToolsSchemaTokensEstimate: $availableToolsSnapshot['schema_tokens_estimate'],
                    );
                }

                return $this->errorResult(
                    assistantMessage: null,
                    receivedStreamDeltas: false,
                    exception: $exception,
                    deferredResult: null,
                    modelName: $effectiveModel,
                    requestSummary: $requestSummary,
                    modelNotifications: $modelNotifications,
                    availableTools: $availableToolsSnapshot['tools'],
                    availableToolsSchemaTokensEstimate: $availableToolsSnapshot['schema_tokens_estimate'],
                );
            }

            return $this->consumeStream(
                $deferredResult,
                $cancelToken,
                $request->input->runId ?? '',
                $request->input->stepId,
                $effectiveModel,
                $requestSummary,
                $modelNotifications,
                $request->options->streamObserverEnabled,
                $availableToolsSnapshot['tools'],
                $availableToolsSnapshot['schema_tokens_estimate'],
            );
        } finally {
            LlmInvocationCancelScope::leave();
        }
    }

    /**
     * Capture the exact final provider-visible tool set after description processing.
     *
     * Privacy-safe: tool names + one aggregate approximate schema token estimate only.
     * Never includes descriptions, schemas, handlers, secrets, or separate MCP server labels.
     * MCP affiliation is conveyed by the model-visible prefixed tool name itself.
     *
     * @param array<string, mixed> $inputOptions
     *
     * @return array{tools: list<string>, schema_tokens_estimate: int}
     */
    private function captureAvailableToolsSnapshot(array $inputOptions): array
    {
        $rawTools = $inputOptions['tools'] ?? null;
        if (!\is_array($rawTools) || [] === $rawTools) {
            return ['tools' => [], 'schema_tokens_estimate' => 0];
        }

        $tools = [];
        $schemaRecords = [];
        foreach ($rawTools as $tool) {
            if (!$tool instanceof Tool) {
                continue;
            }

            $tools[] = $tool->getName();

            $schemaRecords[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool->getName(),
                    'description' => $tool->getDescription(),
                    'parameters' => $tool->getParameters() ?? new \stdClass(),
                ],
            ];
        }

        if ([] === $tools) {
            return ['tools' => [], 'schema_tokens_estimate' => 0];
        }

        $json = json_encode($schemaRecords, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $estimate = false === $json ? 0 : (int) ceil(\strlen($json) / 4);

        return [
            'tools' => $tools,
            'schema_tokens_estimate' => $estimate,
        ];
    }

    /**
     * Execution callers must supply typed messages. Prompt reconstruction is
     * owned by run_control at a lifecycle boundary, never by an I/O worker.
     *
     * @return list<AgentMessage>
     */
    private function resolveContextMessages(ModelInvocationInput $input): array
    {
        return $input->messages ?? [];
    }

    /**
     * @param list<AgentMessage> $messages
     *
     * @return list<AgentMessage>
     */
    private function applyTransformHooks(array $messages, CancellationTokenInterface $cancelToken, ?string $runId): array
    {
        $transformed = $messages;

        foreach ($this->transformContextHooks as $hook) {
            $transformed = $hook->transformContext($transformed, $cancelToken, $runId);
        }

        return $transformed;
    }

    /**
     * @param list<AgentMessage> $messages
     * @param string             $modelName Model identifier for capability-aware
     *                                      hooks (e.g. image gating). Passed through
     *                                      to ConvertToLlmHookInterface::convertToLlm().
     */
    private function convertMessages(array $messages, CancellationTokenInterface $cancelToken, string $modelName = ''): MessageBag
    {
        return $this->convertToLlmHook->convertToLlm($messages, $cancelToken, $modelName);
    }

    /**
     * True when any non-system AgentMessage is present.
     *
     * @param list<AgentMessage> $messages
     */
    private function hasConversationMessages(array $messages): bool
    {
        foreach ($messages as $message) {
            if ('system' !== $message->role) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect notification IDs from all AgentMessages (pre-transform).
     *
     * Used for deduplication: only notifications whose IDs were NOT
     * present pre-transform are new and should be threaded downstream.
     *
     * @param list<AgentMessage> $messages
     *
     * @return array<string, true>
     */
    private function extractNotificationIds(array $messages): array
    {
        $ids = [];

        foreach ($messages as $message) {
            foreach (ModelNotificationCodec::denormalizeFromDetails($this->denormalizer, $message->details) as $notif) {
                // DTO construction guarantees nonblank id.
                $ids[$notif->id] = true;
            }
        }

        return $ids;
    }

    /**
     * Extract notifications newly added by transform context hooks.
     *
     * Compares post-transform message notification IDs against the
     * pre-transform set. Only notifications whose IDs were NOT already
     * present are collected — this prevents re-emitting primary-path
     * notifications that are already in message history.
     *
     * @param list<AgentMessage>  $messages
     * @param array<string, true> $seenIds  Notification IDs present pre-transform
     *
     * @return list<ModelNotificationDTO>
     */
    private function extractNewModelNotifications(array $messages, array $seenIds): array
    {
        $notifications = [];

        foreach ($messages as $message) {
            foreach (ModelNotificationCodec::denormalizeFromDetails($this->denormalizer, $message->details) as $notif) {
                // DTO construction guarantees nonblank id.
                if (!isset($seenIds[$notif->id])) {
                    $notifications[] = $notif;
                    $seenIds[$notif->id] = true;
                }
            }
        }

        return $notifications;
    }

    /**
     * Build only options that may cross the Symfony AI provider boundary.
     * Tool resolver correlation remains on ModelInvocationInput.
     *
     * When toolsEnabled === false, injects tools:[] to force an empty
     * toolbox regardless of ToolSetResolver or toolbox configuration.
     * This guarantees no-tools mode for compaction/summarization calls.
     *
     * @return array<string, mixed>
     */
    private function buildProviderOptions(ModelInvocationRequest $request): array
    {
        // thinking_level is a Hatfield model-resolution input. Every other
        // extra option is explicitly provider-facing.
        $options = array_diff_key($request->options->extraOptions, ['thinking_level' => true]);

        // Explicit no-tools flag: short-circuit all tool resolution by
        // injecting an empty tool array after generic options are merged.
        // The processor sees tools:[] and clears tool_descriptions,
        // preventing any toolbox/ToolSetResolver fallback.
        if (false === $request->options->toolsEnabled) {
            $options['tools'] = [];
        }

        return $options;
    }

    private function cancellationToken(ModelInvocationRequest $request): CancellationTokenInterface
    {
        if ($request->options->cancelToken instanceof CancellationTokenInterface) {
            return $request->options->cancelToken;
        }

        if (null !== $request->input->runId) {
            return new RunCancellationToken($this->statusReader, $request->input->runId);
        }

        return new NullCancellationToken();
    }

    /**
     * @param array<string, mixed>       $requestSummary     Privacy-safe request summary for error diagnostics
     * @param list<ModelNotificationDTO> $modelNotifications generic model notifications
     *                                                       produced by transform context hooks
     * @param list<string>               $availableTools
     */
    private function consumeStream(
        DeferredResult $deferredResult,
        CancellationTokenInterface $cancelToken,
        string $runId,
        ?string $stepId,
        string $modelName = '',
        array $requestSummary = [],
        array $modelNotifications = [],
        bool $streamObserverEnabled = true,
        array $availableTools = [],
        int $availableToolsSchemaTokensEstimate = 0,
    ): PlatformInvocationResult {
        $aborted = false;
        $builder = new AssistantStreamMessageBuilder();
        $receivedStreamDeltas = false;
        $accumulatedThinking = '';
        $thinkingSegmentStart = null;

        if ($streamObserverEnabled) {
            $this->notifyStreamStart($runId, $stepId, $modelName, (string) ($requestSummary['reasoning'] ?? ''));
        }

        try {
            // Check before the first delta so a cancel that landed during the
            // provider wait / buffered open still aborts without emitting work.
            if ($cancelToken->isCancellationRequested()) {
                $aborted = true;
            } else {
                foreach ($deferredResult->asStream() as $delta) {
                    if ($cancelToken->isCancellationRequested()) {
                        $aborted = true;
                        break;
                    }

                    if ($delta instanceof DeltaInterface) {
                        // Preserve native segment completions for framework reconstruction;
                        // only live observers need cumulative thinking for display.
                        $receivedStreamDeltas = true;
                        $builder->accumulate($delta);
                        if ($delta instanceof ThinkingDelta) {
                            $thinkingSegmentStart ??= \strlen($accumulatedThinking);
                            $accumulatedThinking .= $delta->getThinking();
                        } elseif ($delta instanceof ThinkingComplete) {
                            // ThinkingComplete finalizes one reasoning segment, while one model
                            // stream may contain several segments. Normalize completion payloads
                            // to cumulative text for live observers only; canonical reconstruction
                            // consumes the native segment completions already accumulated above.
                            $thinkingSegmentStart ??= \strlen($accumulatedThinking);
                            $completedThinking = $delta->getThinking();
                            $accumulatedThinking = substr($accumulatedThinking, 0, $thinkingSegmentStart).$completedThinking;
                            $thinkingSegmentStart = null;
                            $delta = new ThinkingComplete($accumulatedThinking, $delta->getSignature());
                        }

                        if ($streamObserverEnabled) {
                            $this->notifyDelta($runId, $stepId, $delta);
                        }
                    }
                }

                // Providers may buffer the full response and yield once; a cancel
                // that arrives after the last delta must still abort.
                if (!$aborted && $cancelToken->isCancellationRequested()) {
                    $aborted = true;
                }
            }
        } catch (\Throwable $exception) {
            if ($this->isStreamCancellation($exception)) {
                $this->abortConnection($deferredResult);

                if ($streamObserverEnabled) {
                    $this->notifyStreamEnd($runId, $stepId);
                }

                return new PlatformInvocationResult(
                    assistantMessage: $builder->getAssistantMessage(),
                    receivedStreamDeltas: $receivedStreamDeltas,
                    usage: $this->extractUsage($deferredResult, $modelName),
                    stopReason: 'aborted',
                    error: null,
                    model: $modelName,
                    reasoning: (string) ($requestSummary['reasoning'] ?? ''),
                    modelNotifications: $modelNotifications,
                    availableTools: $availableTools,
                    availableToolsSchemaTokensEstimate: $availableToolsSchemaTokensEstimate,
                );
            }

            if ($streamObserverEnabled) {
                $this->notifyStreamError($runId, $stepId, $exception);
            }

            $this->logger->warning('llm.provider.stream_error', $this->buildErrorLogContext(
                $exception,
                $runId,
                $stepId,
                $deferredResult,
                $requestSummary,
            ));

            return $this->errorResult(
                $builder->getAssistantMessage(),
                $receivedStreamDeltas,
                $exception,
                $deferredResult,
                $modelName,
                $requestSummary,
                $modelNotifications,
                $availableTools,
                $availableToolsSchemaTokensEstimate,
            );
        }

        if ($streamObserverEnabled) {
            $this->notifyStreamEnd($runId, $stepId);
        }

        if ($aborted) {
            $this->abortConnection($deferredResult);
        }

        $assistantMessage = $builder->getAssistantMessage();
        $stopReason = $aborted ? 'aborted' : $this->resolveStopReason($assistantMessage, $deferredResult);

        if (!$aborted) {
            $thinkingOnly = null !== $assistantMessage
                && !$assistantMessage->hasToolCalls()
                && null === $assistantMessage->asText();
            $emptyStream = null === $assistantMessage && !$receivedStreamDeltas;
            if ($thinkingOnly || $emptyStream) {
                $type = $thinkingOnly ? 'empty_assistant_content' : 'empty_response';
                $message = $thinkingOnly
                    ? 'LLM provider returned reasoning without a final assistant response.'
                    : 'LLM provider returned an empty response.';

                return new PlatformInvocationResult(
                    assistantMessage: null,
                    receivedStreamDeltas: $receivedStreamDeltas,
                    usage: $this->extractUsage($deferredResult, $modelName),
                    stopReason: 'error',
                    error: [
                        'type' => $type,
                        'message' => $message,
                        'retryable' => true,
                        'error_category' => 'provider',
                        'user_message' => $message,
                    ],
                    model: $modelName,
                    reasoning: (string) ($requestSummary['reasoning'] ?? ''),
                    modelNotifications: $modelNotifications,
                    availableTools: $availableTools,
                    availableToolsSchemaTokensEstimate: $availableToolsSchemaTokensEstimate,
                );
            }
        }

        return new PlatformInvocationResult(
            assistantMessage: $assistantMessage,
            receivedStreamDeltas: $receivedStreamDeltas,
            usage: $this->extractUsage($deferredResult, $modelName),
            stopReason: $stopReason,
            error: null,
            model: $modelName,
            reasoning: (string) ($requestSummary['reasoning'] ?? ''),
            modelNotifications: $modelNotifications,
            availableTools: $availableTools,
            availableToolsSchemaTokensEstimate: $availableToolsSchemaTokensEstimate,
        );
    }

    /**
     * @param array<string, mixed> $requestSummary Privacy-safe request summary
     *
     * @return array<string, mixed>
     */
    private function buildErrorLogContext(
        \Throwable $exception,
        string $runId,
        ?string $stepId,
        DeferredResult $deferredResult,
        array $requestSummary = [],
    ): array {
        $context = [
            'event_type' => 'llm.provider.stream_error',
            'run_id' => $runId,
            'session_id' => $runId,
            'component' => 'llm_platform',
            'step_id' => $stepId,
            'error_type' => $exception::class,
            'error_message' => mb_substr($exception->getMessage(), 0, 500),
        ];

        // Extract response diagnostics from the raw HTTP result if available.
        $responseDiagnostics = $this->extractResponseDiagnostics($deferredResult);
        foreach ($responseDiagnostics as $key => $value) {
            if (null !== $value) {
                $context[$key] = $value;
            }
        }

        $context = array_replace($context, $this->extractExceptionDiagnostics($exception));

        // Merge request summary (privacy-safe structural metadata).
        foreach ($requestSummary as $key => $value) {
            $context['request_'.$key] = $value;
        }

        return $context;
    }

    /**
     * Extract privacy-safe response diagnostics from a DeferredResult.
     *
     * JSON errors retain structural metadata only. Non-JSON HTTP errors include
     * a bounded excerpt with common credentials redacted for gateway diagnosis.
     *
     * @return array<string, mixed>
     */
    private function extractResponseDiagnostics(DeferredResult $deferredResult): array
    {
        $rawResult = $deferredResult->getRawResult();

        if (!$rawResult instanceof RawHttpResult) {
            return [];
        }

        try {
            $response = $rawResult->getObject();
        } catch (\Throwable $exception) {
            $this->logDiagnosticFailure('raw_result_get_object', $exception);

            return [];
        }

        $diag = [
            'http_status_code' => null,
            'response_content_type' => null,
            'response_body_bytes' => null,
            'response_body_is_json' => null,
            'response_error_code' => null,
            'response_error_type' => null,
            'response_error_param' => null,
        ];

        try {
            $diag['http_status_code'] = $response->getStatusCode();
        } catch (\Throwable $exception) {
            $this->logDiagnosticFailure('status_code', $exception);
        }

        try {
            $headers = $response->getHeaders(false);
            $diag['response_content_type'] = $headers['content-type'][0] ?? null;
            $requestId = $headers['x-request-id'][0] ?? $headers['request-id'][0] ?? null;
            if (null !== $requestId) {
                $diag['response_request_id'] = DiagnosticMessageSanitizer::sanitize($requestId, 200);
            }
        } catch (\Throwable $exception) {
            $this->logDiagnosticFailure('headers', $exception);
        }

        // Try to parse response body for structured error fields.
        // JSON error messages may echo conversation content, so omit free text.
        try {
            $body = $response->getContent(false);
        } catch (\Throwable $exception) {
            $this->logDiagnosticFailure('body', $exception);

            return $diag;
        }

        $diag['response_body_bytes'] = \strlen($body);
        $data = json_decode($body, true);

        if (null !== $data) {
            $diag['response_body_is_json'] = true;

            if (isset($data['error']) && \is_array($data['error'])) {
                $error = $data['error'];
                foreach (ProviderErrorMetadataValidator::validate($error) as $key => $value) {
                    $diag['response_error_'.$key] = $value;
                }
            }
        } else {
            $diag['response_body_is_json'] = false;
            if (null !== $diag['http_status_code'] && $diag['http_status_code'] >= 400) {
                $redacted = DiagnosticMessageSanitizer::redact($body);
                $redacted = mb_scrub($redacted, 'UTF-8');
                $diag['response_body_preview'] = mb_strcut($redacted, 0, 2048, 'UTF-8');
                $diag['response_body_truncated'] = \strlen($redacted) > 2048;
            }
        }

        return $diag;
    }

    /** @return array<string, int|string> */
    private function extractExceptionDiagnostics(\Throwable $exception): array
    {
        if (!$exception instanceof ProviderErrorExceptionInterface) {
            return [];
        }

        $diagnostics = [];
        foreach (ProviderErrorMetadataValidator::validate($exception->getProviderError()) as $key => $value) {
            $diagnostics['response_error_'.$key] = $value;
        }
        if (null !== $exception->getStatusCode()) {
            $diagnostics['http_status_code'] = $exception->getStatusCode();
        }

        return $diagnostics;
    }

    /**
     * Log a swallowed response-diagnostic failure as intentional local
     * degradation.
     *
     * The exception message is redacted and bounded. The exception object and
     * raw responses, bodies and headers are never logged.
     */
    private function logDiagnosticFailure(string $stage, \Throwable $exception): void
    {
        $this->logger->warning('llm.provider.diagnostic_failed', [
            'component' => 'llm_platform',
            'event_type' => 'llm_platform.diagnostic_failed',
            'diagnostic_stage' => $stage,
            'exception_type' => $exception::class,
            'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
        ]);
    }

    /**
     * @param array<string, mixed>       $requestSummary     Privacy-safe request summary
     * @param list<ModelNotificationDTO> $modelNotifications generic model notifications
     *                                                       from transform context hooks
     * @param list<string>               $availableTools
     */
    private function errorResult(
        ?AssistantMessage $assistantMessage,
        bool $receivedStreamDeltas,
        \Throwable $exception,
        ?DeferredResult $deferredResult,
        string $modelName = '',
        array $requestSummary = [],
        array $modelNotifications = [],
        array $availableTools = [],
        int $availableToolsSchemaTokensEstimate = 0,
    ): PlatformInvocationResult {
        $error = [
            'type' => $exception::class,
            'message' => mb_substr($exception->getMessage(), 0, 500),
        ];

        if ($exception instanceof ServerException && null !== $exception->getStatusCode()) {
            $error['http_status_code'] = $exception->getStatusCode();
        }

        // Include response diagnostics when a DeferredResult exists (stream-time failures).
        // Synchronous platform->invoke() failures have no DeferredResult/HTTP body.
        if (null !== $deferredResult) {
            $responseDiag = $this->extractResponseDiagnostics($deferredResult);
            foreach ($responseDiag as $key => $value) {
                if (null !== $value) {
                    $error[$key] = $value;
                }
            }
        }

        $error = array_replace($error, $this->extractExceptionDiagnostics($exception));

        // Include request summary.
        foreach ($requestSummary as $key => $value) {
            $error['request_'.$key] = $value;
        }

        // Classify the error with retryability, category, and sanitized user message.
        $error = $this->errorClassifier->classify($error);

        return new PlatformInvocationResult(
            assistantMessage: $assistantMessage,
            receivedStreamDeltas: $receivedStreamDeltas,
            usage: null !== $deferredResult ? $this->extractUsage($deferredResult, $modelName) : [],
            stopReason: 'error',
            error: $error,
            model: $modelName,
            reasoning: (string) ($requestSummary['reasoning'] ?? ''),
            modelNotifications: $modelNotifications,
            availableTools: $availableTools,
            availableToolsSchemaTokensEstimate: $availableToolsSchemaTokensEstimate,
        );
    }

    private function abortConnection(DeferredResult $deferredResult): void
    {
        try {
            $rawResult = $deferredResult->getRawResult();
            if ($rawResult instanceof RawHttpResult) {
                $rawResult->getObject()->cancel();
            }
        } catch (\Throwable $e) {
            // Connection cleanup failures following stream abort are
            // expected for already-closed or unestablished connections.
            // Log at info level: cleanup exceptions are expected for already-closed/unestablished connections but are kept visible for diagnostics.
            $this->logger->info('HTTP connection abort threw (expected for already-closed connections)', [
                'exception' => $e,
                'component' => 'llm_platform',
                'event_type' => 'llm_platform.abort_connection_exception',
            ]);
        }
    }

    private function isStreamCancellation(\Throwable $exception): bool
    {
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof LlmStreamCancelledException) {
                return true;
            }
        }

        // Transport wrappers may drop previous exceptions; re-check the scoped token.
        $token = LlmInvocationCancelScope::current();
        if (null === $token || !$token->isCancellationRequested()) {
            return false;
        }

        // The requested cancel still wins, but the result carries no error, so
        // an unrelated provider failure would otherwise leave no trace.
        if (LlmStreamCancelledException::MESSAGE !== $exception->getMessage()) {
            $runId = LlmInvocationCancelScope::currentRunId();
            $this->logger->warning('llm.provider.error_during_cancel', [
                'component' => 'llm_platform',
                'event_type' => 'llm.provider.error_during_cancel',
                'run_id' => $runId,
                'session_id' => $runId,
                'error_type' => $exception::class,
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
            ]);
        }

        return true;
    }

    private function resolveStopReason(?AssistantMessage $assistantMessage, DeferredResult $deferredResult): ?string
    {
        if ($assistantMessage?->hasToolCalls()) {
            return 'tool_call';
        }

        $finishReason = $deferredResult->getMetadata()->get('finish_reason');
        if (!$finishReason instanceof FinishReason) {
            return null;
        }

        return match ($finishReason->getCase()) {
            FinishReasonCase::STOP => 'stop',
            FinishReasonCase::LENGTH => 'length',
            FinishReasonCase::TOOL_CALL => 'tool_call',
            FinishReasonCase::CONTENT_FILTER => 'content_filter',
            FinishReasonCase::STOP_SEQUENCE => $finishReason->getRaw(),
            FinishReasonCase::OTHER => $finishReason->getRaw(),
        };
    }

    /**
     * @return array<string, int|float>
     */
    private function extractUsage(DeferredResult $deferredResult, string $modelName = ''): array
    {
        $tokenUsage = $deferredResult->getMetadata()->get('token_usage');

        if (!$tokenUsage instanceof TokenUsageInterface) {
            return [];
        }

        // Cache-read tokens: the primary signal for the TUI footer's
        // cache-hit percentage.  For providers that only report an
        // aggregate cached-tokens count (getCachedTokens) without
        // splitting read vs creation, treat the aggregate as cache-read.
        // Explicit cache-read telemetry takes precedence when available.
        $cacheReadTokens = $tokenUsage->getCacheReadTokens()
            ?? $tokenUsage->getCachedTokens();

        $usage = array_filter([
            'input_tokens' => $tokenUsage->getPromptTokens(),
            'output_tokens' => $tokenUsage->getCompletionTokens(),
            'thinking_tokens' => $tokenUsage->getThinkingTokens(),
            'tool_tokens' => $tokenUsage->getToolTokens(),
            'cached_tokens' => $tokenUsage->getCachedTokens(),
            'cache_read_tokens' => $cacheReadTokens,
            'cache_creation_tokens' => $tokenUsage->getCacheCreationTokens(),
            'total_tokens' => $tokenUsage->getTotalTokens(),
        ], static fn (mixed $value): bool => null !== $value);

        // Compute cost from model pricing and token usage.
        // Cost flows through LlmStepResult → events → RuntimeEventMapper
        // → RuntimeEvent → UsageProjection::accumulate() → TUI footer.
        if ('' !== $modelName) {
            $cost = $this->costCalculator->calculateCost($modelName, $usage);
            if (0.0 !== $cost) {
                $usage['cost'] = $cost;
            }
        }

        return $usage;
    }

    private function notifyStreamStart(string $runId, ?string $stepId, string $model, string $reasoning): void
    {
        $this->notifyObserver(
            $runId,
            $stepId,
            'LlmStreamObserver::onStreamStart threw',
            fn () => $this->streamObserver->onStreamStart($runId, $stepId, $model, $reasoning),
            static fn (\Throwable $e): array => ['exception' => $e],
        );
    }

    private function notifyDelta(string $runId, ?string $stepId, DeltaInterface $delta): void
    {
        $this->notifyObserver(
            $runId,
            $stepId,
            'LlmStreamObserver::onDelta threw',
            fn () => $this->streamObserver->onDelta($runId, $stepId, $delta),
            static fn (\Throwable $e): array => ['delta_class' => $delta::class, 'exception' => $e],
        );
    }

    private function notifyStreamEnd(string $runId, ?string $stepId): void
    {
        $this->notifyObserver(
            $runId,
            $stepId,
            'LlmStreamObserver::onStreamEnd threw',
            fn () => $this->streamObserver->onStreamEnd($runId, $stepId),
            static fn (\Throwable $e): array => ['exception' => $e],
        );
    }

    private function notifyStreamError(string $runId, ?string $stepId, \Throwable $error): void
    {
        $this->notifyObserver(
            $runId,
            $stepId,
            'LlmStreamObserver::onStreamError threw',
            fn () => $this->streamObserver->onStreamError($runId, $stepId, $error),
            static fn (\Throwable $e): array => ['observer_exception' => $e, 'original_error' => $error],
        );
    }

    /**
     * Guard and invoke one stream-observer callback, isolating observer
     * failures from model invocation.
     *
     * Observer failures must not break model invocation: this is intentional
     * diagnostic local degradation — the observer is an optional side-channel
     * and its failure should not abort the LLM request. Empty run IDs are
     * ignored before the required observer's callback runs.
     *
     * @param callable(): void                           $callback
     * @param callable(\Throwable): array<string, mixed> $failureContext builds the warning context for the thrown observer exception
     */
    private function notifyObserver(string $runId, ?string $stepId, string $warningMessage, callable $callback, callable $failureContext): void
    {
        if ('' === $runId) {
            return;
        }

        try {
            $callback();
        } catch (\Throwable $e) {
            $this->logger->warning($warningMessage, [
                'run_id' => $runId,
                'step_id' => $stepId,
                ...$failureContext($e),
            ]);
        }
    }
}
