<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

/**
 * The code mode declaration of an MCP tool of a `direct` server, generated from its inputSchema.
 *
 * Built-in and extension tools carry hand-written declarations; an MCP tool's schema comes from its
 * server, so its declaration is generated at registration. The declaration has the shape the script
 * bootstrap defines for any tool: a docblock and one `function <name>(...)` line, with no body and
 * no return type.
 */
final class McpFunctionDeclarationGenerator
{
    /** The bootstrap's own functions; a tool whose function name equals one gets no function. */
    public const array RESERVED_NAMES = ['mcp_tool', 'notify_owner', 'searchTools', 'describeTool', 'describeServer', 'toon_encode', 'toon_decode'];

    private const string FALLBACK_PARAMETERS = 'array $arguments = []';

    private const array SCALAR_TYPES = ['string' => 'string', 'integer' => 'int', 'number' => 'float', 'boolean' => 'bool', 'object' => 'array', 'array' => 'array'];

    /** A PHP identifier derived from the runtime tool name: hyphens and other characters become underscores. */
    public static function functionName(string $toolName): string
    {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $toolName) ?? $toolName;

        return 1 === preg_match('/^[0-9]/', $name) ? 'mcp_'.$name : $name;
    }

    /** Whether a declaration takes the whole JSON arguments object as its one parameter. */
    /**
     * Whether PHP accepts the name for a global function: a reserved word (list, print, match, class...) does not
     * parse there, and neither would the bootstrap's stand-in for a broken declaration.
     */
    public static function isDeclarableName(string $name): bool
    {
        $tokens = token_get_all('<?php function '.$name.'(){}');

        return \is_array($tokens[3] ?? null) && \T_STRING === $tokens[3][0] && $name === $tokens[3][1];
    }

    public static function isFallback(string $declaration): bool
    {
        return str_ends_with(rtrim($declaration), '('.self::FALLBACK_PARAMETERS.')');
    }

    /** @param array<string, mixed> $inputSchema */
    public static function generate(string $toolName, string $description, array $inputSchema): string
    {
        // The catalog keeps JSON objects of a schema as objects; read them as arrays.
        $inputSchema = json_decode(json_encode($inputSchema, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        $properties = $inputSchema['properties'] ?? [];
        $plainObject = 'object' === ($inputSchema['type'] ?? 'object') && \is_array($properties)
            && !isset($inputSchema['oneOf']) && !isset($inputSchema['anyOf']) && !isset($inputSchema['allOf']);
        if (!\is_array($properties)) {
            $properties = [];
        }
        $required = array_flip(array_filter(\is_array($inputSchema['required'] ?? null) ? $inputSchema['required'] : [], \is_string(...)));

        $parameters = [];
        $docs = [];
        foreach ($properties as $name => $schema) {
            $name = (string) $name;
            $schema = \is_array($schema) ? $schema : [];
            $type = self::type($schema);
            $optional = !isset($required[$name]);
            if (1 !== preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
                $plainObject = false;
            }
            $docType = $optional && 'mixed' !== $type ? $type.'|null' : $type;
            $summary = \is_string($schema['description'] ?? null) ? ' '.self::line($schema['description']) : '';
            $docs[] = [$docType, $name, $summary, $optional];
            // Required parameters come first; PHP deprecates an optional one before a required one.
            $parameters[$optional ? 1 : 0][] = ($optional && 'mixed' !== $type ? '?' : '').$type.' $'.$name.($optional ? ' = null' : '');
        }

        $lines = [];
        foreach (explode("\n", self::comment(trim($description))) as $line) {
            $lines[] = '' === $line ? ' *' : ' * '.$line;
        }
        if ($plainObject) {
            if ([] !== $docs) {
                $lines[] = ' *';
            }
            foreach ($docs as [$docType, $name, $summary]) {
                $lines[] = ' * @param '.$docType.' $'.$name.$summary;
            }
            $signature = implode(', ', [...$parameters[0] ?? [], ...$parameters[1] ?? []]);
        } else {
            $lines[] = ' *';
            $lines[] = ' * @param array $arguments The JSON arguments object'.([] !== $docs ? ':' : '.');
            foreach ($docs as [$docType, $name, $summary, $optional]) {
                $lines[] = ' *   - '.$name.' ('.$docType.($optional ? '' : ', required').')'.$summary;
            }
            $signature = self::FALLBACK_PARAMETERS;
        }
        $lines[] = ' *';
        $lines[] = ' * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: mixed} The MCP result envelope, as mcp_tool() returns it';

        return "/**\n".implode("\n", $lines)."\n */\nfunction ".self::functionName($toolName).'('.$signature.')';
    }

    /** @param array<string, mixed> $schema */
    private static function type(array $schema): string
    {
        $type = $schema['type'] ?? null;
        if (isset($schema['enum']) || isset($schema['const']) || isset($schema['oneOf']) || isset($schema['anyOf']) || isset($schema['allOf']) || !\is_string($type)) {
            return 'mixed';
        }

        return self::SCALAR_TYPES[$type] ?? 'mixed';
    }

    /** One docblock line: a parameter summary keeps the first line only. */
    private static function line(string $text): string
    {
        return self::comment(trim(explode("\n", trim($text))[0]));
    }

    /** Text placed inside the docblock cannot end it early. */
    private static function comment(string $text): string
    {
        return str_replace('*/', '*\/', $text);
    }
}
