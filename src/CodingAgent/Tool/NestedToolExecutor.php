<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolCallFailure;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionHumanInputSuspension;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Invokes the normal toolbox under an owner's nested execution context: a code
 * mode script's call, or a `hatfield` CLI call made from a running bash call.
 *
 * A script gets a value it can branch on (structured content when the tool has
 * it); a CLI call gets the text a direct call returns, and an argument
 * validation failure and a hook's refusal unchanged, so the CLI can report them
 * as a usage error and a refusal.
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
        bool $programmatic = true,
    ): mixed {
        $nestedContext = new ToolContext(
            runId: $parentContext?->runId() ?? '',
            turnNo: $parentContext?->turnNo() ?? 0,
            toolCallId: $toolCallId,
            toolName: $name,
            cancellationToken: $cancelToken,
            // The live token follows deadline changes when the script detaches.
            timeoutSeconds: null,
            orderIndex: 0,
            humanInputAnswer: null,
            stepId: $parentContext?->stepId(),
            parentModel: $parentContext?->parentModel(),
            allowsHumanInput: $parentContext?->allowsHumanInput() ?? true,
            retainOutput: $parentContext?->retainOutput() ?? false,
            attachmentOwnerToolCallId: $parentContext?->attachmentOwnerToolCallId(),
            programmaticOutput: $programmatic,
        );

        return $this->contextAccessor->with($nestedContext, function () use ($name, $arguments, $toolCallId, $programmatic): mixed {
            try {
                $toolboxResult = $this->toolbox()->execute(new ToolCall($toolCallId, $name, $arguments));
            } catch (ToolNotFoundException $exception) {
                throw new ToolCallException($exception->getMessage(), retryable: false, previous: $exception);
            } catch (InvalidToolCallArgumentsException $exception) {
                throw $programmatic ? $this->invalidArguments($exception, $name) : $exception;
            } catch (ToolExecutionExceptionInterface $exception) {
                // The call request handler reports it as a direct call reports it.
                throw $exception->getPrevious() instanceof ToolCallException ? $exception->getPrevious() : $exception;
            }

            $result = $toolboxResult->getResult();
            if (!$result instanceof ToolResult) {
                // Deferred and interactive outcomes, and a hook's refusal, stay objects for the caller to refuse.
                return $programmatic || $result instanceof DeferredToolCompletionOutcome || $result instanceof ToolExecutionHumanInputSuspension
                    || $result instanceof ToolExecutionRefusal ? $result : ToolCallFailure::resultText($result);
            }
            if ($result->toolCallId !== $toolCallId || $result->toolName !== $name) {
                throw new ToolCallException('Typed tool result identity does not match its invocation.', retryable: false);
            }
            $failure = ToolResultText::failureMessage($result->content) ?? ToolResultText::failureMessage($result->details)
                ?? ToolResultText::failureMessage($result->structuredContent);
            if (null !== $failure) {
                throw new ToolCallException($failure, retryable: false);
            }
            // A structured result stays data the script can branch on, even
            // when the tool reports it as unsuccessful (e.g. a nonzero exit).
            if ($programmatic && $this->returnsStructuredContent($name, $result)) {
                return $result->structuredContent;
            }
            $text = MessageContentText::join($result->content, textPartsOnly: true);
            if ($result->isError) {
                throw new ToolCallException('' !== trim($text) ? $text : 'Nested tool returned an error.', retryable: false);
            }

            return $text;
        });
    }

    /**
     * The single rule choosing a typed result's script value: its structured
     * content when the value is present, or when the tool declares an output
     * schema and succeeded (so a declared null stays null); otherwise the
     * tool's text. A failure without structured content keeps its diagnostic.
     */
    private function returnsStructuredContent(string $name, ToolResult $result): bool
    {
        return null !== $result->structuredContent
            || (!$result->isError && null !== $this->registry()->toolDefinition($name)?->outputJsonSchema);
    }

    /** The validation failure of a script call, with the call written as the script writes it. */
    private function invalidArguments(InvalidToolCallArgumentsException $exception, string $name): ToolCallException
    {
        $parameters = null;
        foreach ($this->toolbox()->getTools() as $tool) {
            if ($tool->getName() === $name) {
                $parameters = $tool->getParameters();
            }
        }
        $declaration = $this->registry()->toolDefinition($name)?->runtimeDefinition;
        if (null !== $declaration) {
            $signature = preg_replace(['#/\*\*.*?\*/#s', '/^\s*function\s+/', '/\s+/'], ['', '', ' '], $declaration) ?? $declaration;

            return ToolCallFailure::invalidArguments($exception, $name.'()', trim($signature), $parameters);
        }

        return ToolCallFailure::invalidArguments($exception, \sprintf("mcp_tool('%s')", $name), \sprintf("mcp_tool('%s', [%s])", $name, ToolCallFailure::argumentFields($parameters)), $parameters);
    }

    private function registry(): ToolRegistryInterface
    {
        $registry = $this->toolboxLocator->get(self::REGISTRY_LOCATOR_KEY);
        if (!$registry instanceof ToolRegistryInterface) {
            throw new \LogicException(\sprintf('Code-mode toolbox locator must return ToolRegistryInterface, got %s.', get_debug_type($registry)));
        }

        return $registry;
    }

    private function toolbox(): ToolboxInterface
    {
        if (!$this->toolboxLocator->has(self::TOOLBOX_LOCATOR_KEY)) {
            throw new \LogicException('Code-mode toolbox locator is missing the toolbox entry.');
        }

        $toolbox = $this->toolboxLocator->get(self::TOOLBOX_LOCATOR_KEY);
        if (!$toolbox instanceof ToolboxInterface) {
            throw new \LogicException(\sprintf('Code-mode toolbox locator must return ToolboxInterface, got %s.', get_debug_type($toolbox)));
        }

        return $toolbox;
    }
}
