<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\CodeMode;

use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/**
 * Generated context declaring the PHP functions code_mode scripts can call.
 *
 * It lists only what the tool set has, so it is generated context rebuilt with
 * the conversation's other context messages; the code_mode tool description
 * stays static and lists no functions.
 */
final readonly class CodeModeRuntimeContextBuilder
{
    public const string SOURCE = 'code_mode_runtime';

    public function __construct(private ToolRegistryInterface $registry)
    {
    }

    /** @param list<string>|null $allowedTools A child's final tool names; null is the parent's tool set. */
    public function build(?array $allowedTools = null): string
    {
        if (null === $this->registry->toolDefinition(CodeModeTool::NAME)) {
            return '';
        }
        if (null !== $allowedTools && !\in_array(CodeModeTool::NAME, $allowedTools, true)) {
            return '';
        }
        $names = $allowedTools ?? array_map(static fn (ToolDefinitionDTO $tool): string => $tool->name, $this->registry->activeToolDefinitions());
        $definitions = $this->registry->runtimeDefinitions($names);
        if ([] === $definitions) {
            return '';
        }

        return "<code_mode_functions>\n"
            ."PHP functions code_mode scripts can call. Each runs its tool as a nested call with the tool's validation, hooks and errors, and returns what its @return describes. Reach any other tool with tool(name, arguments). A failed call throws ToolError, a RuntimeException with readonly \$hint and \$retryable.\n\n"
            ."```php\n".implode("\n\n", $definitions)."\n```\n"
            .'</code_mode_functions>';
    }
}
