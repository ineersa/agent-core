<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\CodeMode;

use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ReplaceTool;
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

    /** The bootstrap's own PHP functions, declared for the script author. */
    private const string HELPERS = <<<'TEXT'
        PHP helpers; unavailable through tool(). MCP discovery covers currently registered, permitted tools; server readiness may lag.

        ```php
        /**
         * Invoke a permitted MCP or extension tool without a declared function.
         * Also supports a declared tool whose PHP function failed to load, as reported on stderr.
         * Direct tools and other built-ins are excluded. $arguments is a named map, passed unchanged.
         */
        function tool(string $name, array $arguments = []): mixed

        /**
         * Ranked MCP tool search. Null/blank $server covers all servers; $limit: 1-100.
         * @return array{matches: list<array{name: string, server: string, description: string}>, truncated: bool}
         */
        function searchTools(string $query, ?string $server = null, int $limit = 20): array

        /**
         * Full MCP schema by runtime tool name. Nested outputSchema objects remain stdClass.
         * @return array{name: string, server: string, description: string, inputSchema: array, outputSchema: array|stdClass|null}
         */
        function describeTool(string $name): array

        /**
         * MCP server catalog by configured alias; $limit: 1-100.
         * @return array{server: string, description: string, toolCount: int, tools: list<array{name: string, server: string, description: string}>, truncated: bool}
         */
        function describeServer(string $server, int $limit = 20): array

        /**
         * Submit an intermediate notice to this script's owner. Nonblank UTF-8, at most 8192 bytes.
         * Submission does not confirm delivery.
         * @return array{status: 'submitted', notice_id: string}|array{status: 'refused', reason: string}
         */
        function notify_owner(string $message): array

        /** Encode a value as TOON text. */
        function toon_encode(mixed $value): string

        /** Decode TOON text; scalars remain scalars. */
        function toon_decode(string $toon): mixed
        ```

        TEXT;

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

        $replace = array_intersect([ReplaceTool::NAME, ReplaceTool::ALL_NAME], array_keys($definitions));
        $header = [];
        if ([] !== $replace) {
            $header[] = implode('/', $replace).' match exact bytes. A missing or empty $old throws without writing; $old === $new succeeds without writing. lines are 1-based starts in the updated file.';
        }
        // Every tool set with code_mode offers bash directly too (CodeModeUnsupportedTools::DIRECT_AND_SCRIPT).
        if (isset($definitions[BashTool::NAME])) {
            $header[] = 'bash is also a direct tool with the same contract.';
        }

        return "<code_mode_functions>\n"
            .([] !== $header ? implode("\n", $header)."\n\n" : '')
            ."```php\n".implode("\n\n", $definitions)."\n```\n\n"
            .self::HELPERS
            .'</code_mode_functions>';
    }
}
