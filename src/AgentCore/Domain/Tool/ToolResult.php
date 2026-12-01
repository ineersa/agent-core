<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Tool;

final readonly class ToolResult
{
    /**
     * Initializes the tool result with call ID, name, content, details, and error status.
     *
     * @param array<int, array<string, mixed>> $content           model-facing text and image blocks
     * @param mixed                            $details           UI and log data; never sent to the model
     * @param mixed                            $structuredContent any JSON value for scripts and extensions; null is not persisted
     */
    public function __construct(
        public string $toolCallId,
        public string $toolName,
        public array $content,
        public mixed $details = null,
        public bool $isError = false,
        public mixed $structuredContent = null,
    ) {
    }
}
