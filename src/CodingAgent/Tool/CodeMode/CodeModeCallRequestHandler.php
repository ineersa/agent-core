<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\CodeMode;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolCallFailure;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\RunCancellationToken;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolDescriptionDTO;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpFunctionDeclarationGenerator;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Tool\CodeMode\DTO\CodeModeCallRequestDTO;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsMessageHandler(fromTransport: 'code_mode_requests')]
final readonly class CodeModeCallRequestHandler
{
    public function __construct(
        private ValidatorInterface $validator,
        private DeferredToolCompletionRepositoryInterface $deferred,
        private ToolBatchStoreInterface $batches,
        private CodeModeProcessOwner $processes,
        private RunOperationalStatusReaderInterface $status,
        private StackToolExecutionContextAccessor $contexts,
        private CodeModeNestedToolExecutor $executor,
        private ToolSetResolverInterface $toolSets,
        #[Autowire(service: 'agent.command.bus')] private MessageBusInterface $commands,
        private CodeModeReplyTransportFactory $replies,
        private McpDiscoveryService $discovery,
        private NormalizerInterface $normalizer,
        private ToolRegistryInterface $registry,
    ) {
    }

    public function __invoke(CodeModeCallRequestDTO $request): void
    {
        $rootId = $request->rootId ?? $request->invocationId;
        $metadata = $this->deferred->findMetadataByDeferredId($rootId);
        $runId = $metadata?->reference->runId ?? $request->runId;
        $process = null === $runId ? null : $this->processes->invocation($runId, $request->invocationId);
        if (null === $process || null === $runId || $rootId !== $request->invocationId) {
            throw new UnrecoverableMessageHandlingException('Code-mode invocation is not ready.');
        }
        $standaloneTurn = $process['standaloneTurn'];
        $policy = $process['policy'];
        $call = null;
        if (null === $metadata && null !== $standaloneTurn) {
            $ref = CodeModeTerminalIdentity::forInvocation($runId, $rootId);
        } else {
            if (null === $metadata || DeferredToolCompletionStatusEnum::Pending !== $metadata->status || null === $metadata->readyAt || CodeModeTool::NAME !== $metadata->reference->toolName) {
                throw new UnrecoverableMessageHandlingException('Code-mode invocation is not ready.');
            }
            $ref = $metadata->reference;
            $call = $this->batches->loadCall($ref->runId, $ref->turnNo, $ref->stepId, $ref->toolCallId);
            if (null === $call || CodeModeTool::NAME !== $call->toolName || $ref->attempt !== $call->attempt() || $ref->idempotencyKey !== $call->idempotencyKey() || $ref->orderIndex !== $call->orderIndex) {
                throw new UnrecoverableMessageHandlingException('Code-mode invocation evidence does not match the canonical call.');
            }
        }
        $turn = $call?->turnNo() ?? $standaloneTurn ?? 0;
        $ownerId = $call->toolCallId ?? $rootId;
        $respond = function (array $reply) use ($runId, $request, $ref): void {
            $body = $this->processes->withReplyWorkspace($runId, $request->invocationId,
                fn (string $workspace) => $this->replies->publish($workspace, $ref, $reply));
            if (null !== $body) {
                $this->replies->send($request->invocationId, $request->callId, $body);
            }
        };
        if (0 !== $this->validator->validate($request)->count()
            || ([] !== $request->arguments && array_is_list($request->arguments))) {
            $respond(['ok' => false, 'error' => 'Invalid code-mode call request.']);

            return;
        }
        if ('admit' === $request->operation) {
            if ($process['fenced'] || isset($process['interruption']) || null !== $metadata?->interruptionReason) {
                $reply = ['ok' => false, 'error' => 'Code-mode launch is no longer admitted.'];
            } else {
                // Admission carries the declarations the script defines as functions,
                // for the same tool set its nested calls are checked against.
                $active = $this->toolSets->resolve($call->toolsRef ?? 'registered', $turn, $runId);
                $names = array_values(array_filter($active->allowListNames, static fn (string $name): bool => !CodeModeUnsupportedTools::isDirect($name)));
                $reply = ['ok' => true, 'result' => ['functions' => $this->registry->runtimeDefinitions($names)]];
            }
            $respond($reply);

            return;
        }
        $execute = function () use ($request, $call, $rootId, $policy, $runId, $turn, $ownerId): array {
            try {
                $parent = new RunCancellationToken($this->status, $runId);
                $unavailable = fn (bool $backgrounded): bool => $this->processes->hasExited($runId, $rootId)
                    || isset($this->processes->invocation($runId, $rootId)['interruption'])
                    || ($this->processes->deadline($runId, $rootId, $backgrounded) ?? \PHP_INT_MAX) <= hrtime(true);
                $token = null !== $call ? new CodeModeCancellationToken($parent, $this->deferred, $rootId, $unavailable)
                    : new class($parent, $unavailable) implements CancellationTokenInterface {
                        public function __construct(private RunCancellationToken $parent, private \Closure $unavailable)
                        {
                        }

                        public function isCancellationRequested(): bool
                        {
                            return $this->parent->isCancellationRequested() || ($this->unavailable)(false);
                        }
                    };
                if ($token->isCancellationRequested()) {
                    return ['ok' => false, 'error' => 'Code-mode invocation cancelled or expired.'];
                }
                if ('notice' === $request->operation) {
                    $message = $request->arguments['message'] ?? null;
                    if (!\is_string($message) || '' === trim($message) || \strlen($message) > 8192 || !mb_check_encoding($message, 'UTF-8')) {
                        return ['ok' => true, 'result' => ['status' => 'refused', 'reason' => 'invalid_message']];
                    }
                    $identity = 'code-mode-notice:'.$request->invocationId.':'.$request->callId;
                    $this->commands->dispatch(new DeliverBackgroundCompletionDTO($runId, $identity,
                        \sprintf("Intermediate code_mode notice (run_id: %s, tool_call_id: %s).\n\n%s", $runId, $ownerId, $message),
                        origin: ['tool_call_id' => $ownerId, 'retire_on_owner_cancel' => true],
                    ));

                    return ['ok' => true, 'result' => ['status' => 'submitted', 'notice_id' => $identity]];
                }
                if ('tool' !== $request->operation && 'function' !== $request->operation) {
                    $arguments = $this->discoveryArguments($request);
                    $active = $this->toolSets->resolve($call->toolsRef ?? 'registered', $turn, $runId);
                    $result = match ($request->operation) {
                        'search_tools' => $this->discovery->searchTools($active, $runId, $arguments['query'], $arguments['server'] ?? null, $arguments['limit'] ?? 20),
                        'describe_tool' => $this->discovery->describeTool($active, $runId, $arguments['name']),
                        'describe_server' => $this->discovery->describeServer($active, $runId, $arguments['server'], $arguments['limit'] ?? 20),
                        default => throw new \LogicException('Expected a validated MCP discovery operation.'),
                    };
                    // Schema objects must not be normalized to associative arrays by Serializer.
                    $value = $this->normalizer->normalize($result, context: [AbstractNormalizer::IGNORED_ATTRIBUTES => ['outputSchema']]);

                    if ($result instanceof McpToolDescriptionDTO) {
                        // The generic payload store decodes JSON maps as arrays. Carry the schema
                        // as JSON inside this reply so even empty and numeric-key maps survive.
                        $value['outputSchema'] = null === $result->outputSchema ? null
                            : CodeModeValueCodec::encodeJson((object) $result->outputSchema, 'MCP discovery result');
                    }

                    return ['ok' => true, 'result' => CodeModeValueCodec::assertEncodable($value, 'MCP discovery result')];
                }
                if (CodeModeUnsupportedTools::isDirect($request->name)) {
                    return ['ok' => false, 'error' => CodeModeUnsupportedTools::rejectionMessage($request->name)];
                }
                $active = $this->toolSets->resolve($call->toolsRef ?? 'registered', $turn, $runId);
                $allowed = \in_array($request->name, $active->allowListNames, true);
                // A tool with a function is called as that function; mcp_tool() reaches MCP tools only.
                $definition = $this->registry->toolDefinition($request->name);
                $hasFunction = null !== $definition?->runtimeDefinition;
                if ('tool' === $request->operation && !$definition?->handler instanceof McpToolHandler) {
                    return $allowed && $hasFunction
                        ? ['ok' => false, 'error' => \sprintf('Tool "%s" is not an MCP tool.', $request->name), 'hint' => \sprintf('Call %s(...) instead of mcp_tool().', $request->name)]
                        : ['ok' => false, 'error' => \sprintf('Tool "%s" is not available in code_mode: mcp_tool() reaches MCP tools only.', $request->name)];
                }
                if ('function' === $request->operation && !$hasFunction) {
                    return ['ok' => false, 'error' => \sprintf('Tool "%s" has no code mode function.', $request->name)];
                }
                if (!$allowed) {
                    return ['ok' => false, 'error' => \sprintf('Tool "%s" is not in the active execution allowlist.', $request->name)];
                }
                $arguments = $request->arguments;
                // A generated MCP function whose schema has no PHP signature takes the JSON arguments
                // object as its one parameter; from here the call is the mcp_tool() call.
                if ('function' === $request->operation && $definition?->handler instanceof McpToolHandler && McpFunctionDeclarationGenerator::isFallback((string) $definition->runtimeDefinition)) {
                    $arguments = $arguments['arguments'] ?? [];
                    if (!\is_array($arguments) || ([] !== $arguments && array_is_list($arguments))) {
                        return ['ok' => false, 'error' => \sprintf('%s() takes the JSON arguments object as an array with string keys.', McpFunctionDeclarationGenerator::functionName($request->name))];
                    }
                }
                $owner = new ToolContext($runId, $turn, $ownerId, 'code_mode', $token, null, $call->orderIndex ?? 0, stepId: $call?->stepId(), parentModel: $call?->parentModel, retainOutput: $policy['retainOutput'], attachmentOwnerToolCallId: $policy['attachmentOwner']);
                $id = 'code-mode-'.hash('sha256', $request->invocationId.':'.$request->callId);
                $value = $this->contexts->with($owner, fn (): mixed => $this->executor->execute($id, $request->name, $arguments, $owner, $token));
                if ($value instanceof DeferredToolCompletionOutcome || $value instanceof ToolExecutionHumanInputSuspension) {
                    return ['ok' => false, 'error' => 'Deferred or interactive results are not supported in nested calls.'];
                }

                return ['ok' => true, 'result' => CodeModeValueCodec::assertEncodable($value, 'Nested tool result')];
            } catch (\Throwable $error) {
                // The same fields a direct call's failure carries; the script's ToolError keeps them.
                $failure = ToolCallFailure::describe($error);

                return ['ok' => false, ...$failure, 'error' => mb_check_encoding($failure['error'], 'UTF-8') ? $failure['error'] : CodeModeValueCodec::MALFORMED_MESSAGE];
            }
        };
        $respond($execute());
    }

    /** @return array{query?: string, name?: string, server?: ?string, limit?: int} */
    private function discoveryArguments(CodeModeCallRequestDTO $request): array
    {
        $selector = [new Assert\Sequentially([new Assert\Type('string'), new Assert\NotBlank(normalizer: 'trim')])];
        $limit = new Assert\Optional([new Assert\NotNull(), new Assert\Type('integer'), new Assert\Range(min: 1, max: 100)]);
        $fields = match ($request->operation) {
            'search_tools' => ['query' => $selector, 'server' => new Assert\Optional(new Assert\Type('string')), 'limit' => $limit],
            'describe_tool' => ['name' => $selector],
            'describe_server' => ['server' => $selector, 'limit' => $limit],
            default => throw new \LogicException('Expected a validated MCP discovery operation.'),
        };
        $errors = $this->validator->validate($request->arguments, new Assert\Collection(fields: $fields));
        if (0 !== $errors->count()) {
            throw new ValidationFailedException($request->arguments, $errors);
        }

        /** @var array{query?: string, name?: string, server?: ?string, limit?: int} $arguments */
        $arguments = $request->arguments;

        return $arguments;
    }
}
