<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Invokes the normal toolbox under an owner's nested execution context: a
 * `hatfield` CLI call made from a running bash call.
 *
 * A successful call returns its result; a failure is the failure a direct call
 * reports. An argument validation failure and a hook's refusal come unchanged,
 * so the CLI can report them as a usage error and a refusal.
 */
final readonly class NestedToolExecutor
{
    private const string TOOLBOX_LOCATOR_KEY = 'toolbox';

    private const string REGISTRY_LOCATOR_KEY = 'registry';

    public function __construct(
        private StackToolExecutionContextAccessor $contextAccessor,
        private ContainerInterface $toolboxLocator,
    ) {
    }

    /** @param array<string, mixed> $arguments */
    public function execute(
        string $toolCallId,
        string $name,
        array $arguments,
        ?ToolContext $parentContext,
        CancellationTokenInterface $cancelToken,
    ): mixed {
        $nestedContext = new ToolContext(
            runId: $parentContext?->runId() ?? '',
            turnNo: $parentContext?->turnNo() ?? 0,
            toolCallId: $toolCallId,
            toolName: $name,
            cancellationToken: $cancelToken,
            timeoutSeconds: null,
            orderIndex: 0,
            humanInputAnswer: null,
            stepId: $parentContext?->stepId(),
            parentModel: $parentContext?->parentModel(),
            allowsHumanInput: $parentContext?->allowsHumanInput() ?? true,
            retainOutput: $parentContext?->retainOutput() ?? false,
            attachmentOwnerToolCallId: $parentContext?->attachmentOwnerToolCallId(),
        );

        return $this->contextAccessor->with($nestedContext, function () use ($name, $arguments, $toolCallId): mixed {
            try {
                $toolboxResult = $this->toolbox()->execute(new ToolCall($toolCallId, $name, $arguments));
            } catch (ToolNotFoundException $exception) {
                throw new ToolCallException($exception->getMessage(), retryable: false, previous: $exception);
            } catch (ToolExecutionExceptionInterface $exception) {
                // The call request handler reports it as a direct call reports it.
                throw $exception->getPrevious() instanceof ToolCallException ? $exception->getPrevious() : $exception;
            }

            $result = $toolboxResult->getResult();
            if (!$result instanceof ToolResult) {
                // As the tool returned it; deferred and interactive outcomes, and a hook's refusal, stay objects for the caller to refuse.
                return $result;
            }
            if ($result->toolCallId !== $toolCallId || $result->toolName !== $name) {
                throw new ToolCallException('Typed tool result identity does not match its invocation.', retryable: false);
            }
            $failure = ToolResultText::failureMessage($result->content) ?? ToolResultText::failureMessage($result->details)
                ?? ToolResultText::failureMessage($result->structuredContent);
            if (null !== $failure) {
                throw new ToolCallException($failure, retryable: false);
            }
            // A CLI call prints by where its value came from, so a success gets the
            // result itself; a failure stays a failure.
            if (!$result->isError) {
                return $result;
            }
            $text = MessageContentText::join($result->content, textPartsOnly: true);

            throw new ToolCallException('' !== trim($text) ? $text : 'Nested tool returned an error.', retryable: false);
        });
    }

    /**
     * Whether a typed result prints as its structured content: when the value is
     * present, or when the tool declares an output schema and succeeded (so a
     * declared null stays null); otherwise it prints as the tool's text.
     */
    public function returnsStructuredContent(string $name, ToolResult $result): bool
    {
        return null !== $result->structuredContent
            || (!$result->isError && null !== $this->registry()->toolDefinition($name)?->outputJsonSchema);
    }

    private function registry(): ToolRegistryInterface
    {
        $registry = $this->toolboxLocator->get(self::REGISTRY_LOCATOR_KEY);
        if (!$registry instanceof ToolRegistryInterface) {
            throw new \LogicException(\sprintf('Nested toolbox locator must return ToolRegistryInterface, got %s.', get_debug_type($registry)));
        }

        return $registry;
    }

    private function toolbox(): ToolboxInterface
    {
        if (!$this->toolboxLocator->has(self::TOOLBOX_LOCATOR_KEY)) {
            throw new \LogicException('Nested toolbox locator is missing the toolbox entry.');
        }

        $toolbox = $this->toolboxLocator->get(self::TOOLBOX_LOCATOR_KEY);
        if (!$toolbox instanceof ToolboxInterface) {
            throw new \LogicException(\sprintf('Nested toolbox locator must return ToolboxInterface, got %s.', get_debug_type($toolbox)));
        }

        return $toolbox;
    }
}
