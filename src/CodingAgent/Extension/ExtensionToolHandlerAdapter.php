<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Domain\Message\MessageContentText;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\Hatfield\ExtensionApi\Tool\ContextualExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\DTO\ToolResponseDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;

/**
 * Bridges an extension-facing tool handler to the internal ToolRegistry contract.
 *
 * Lives in the AppExtension layer — the only place allowed to depend on both
 * ExtensionApi and CodingAgent tool internals.
 *
 * Argument-only {@see ExtensionToolHandlerInterface} handlers keep the
 * argument-only signature. Contextual handlers receive a public
 * {@see ToolInvocationContextDTO} built from the ambient ToolExecutor context
 * (run id, cooperative cancellation token, and timeout budget).
 */
final readonly class ExtensionToolHandlerAdapter
{
    public function __construct(
        private ExtensionToolHandlerInterface|ContextualExtensionToolHandlerInterface $extensionHandler,
        private StackToolExecutionContextAccessor $contextAccessor,
        private ChildRunExtensionAllowlistReaderInterface $children,
        private bool $mainOnly = false,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function __invoke(array $arguments): mixed
    {
        if ($this->mainOnly && null !== $this->contextAccessor->current() && null !== $this->children->readAllowedExtensions($this->contextAccessor->requireCurrent()->runId())) {
            throw new \RuntimeException('This tool is available only to the main agent.');
        }
        if ($this->extensionHandler instanceof ContextualExtensionToolHandlerInterface) {
            $current = $this->contextAccessor->current();
            $runId = $current?->runId();
            if (null === $current || null === $runId || '' === trim($runId)) {
                throw new \LogicException('A tool execution context with runId is required for contextual extension tools.');
            }

            $response = ($this->extensionHandler)($arguments, new ToolInvocationContextDTO(
                runId: $runId,
                cancellationToken: new ExtensionToolCancellationTokenAdapter($current->cancellationToken()),
                timeoutSeconds: $current->timeoutSeconds(),
            ));
        } else {
            $response = ($this->extensionHandler)($arguments);
        }
        if (!$response instanceof ToolResponseDTO) {
            return $response;
        }
        $context = $this->contextAccessor->requireCurrent();

        $programmaticResult = null;
        if (null === $response->structuredContent) {
            $programmaticResult = [array_all($response->content, static fn (array $block): bool => 'text' === ($block['type'] ?? null))
                ? MessageContentText::join($response->content, textPartsOnly: true)
                : $response->content];
        }

        return new ToolResult($context->toolCallId(), $context->toolName(), $response->content, isError: $response->isError, programmaticResult: $programmaticResult, structuredContent: $response->structuredContent);
    }
}
