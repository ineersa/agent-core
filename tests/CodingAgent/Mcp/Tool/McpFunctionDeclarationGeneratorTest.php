<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\CodingAgent\Mcp\Tool\McpFunctionDeclarationGenerator;
use PHPUnit\Framework\TestCase;

final class McpFunctionDeclarationGeneratorTest extends TestCase
{
    public function testMapsEachTypeAndPutsRequiredParametersFirst(): void
    {
        $declaration = McpFunctionDeclarationGenerator::generate('websearch_search', "Search the web.\nSecond line.", [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'description' => "Most results\nignored second line"],
                'query' => ['type' => 'string', 'description' => 'Search terms'],
                'score' => ['type' => 'number'],
                'safe' => ['type' => 'boolean'],
                'filters' => ['type' => 'object'],
                'sites' => ['type' => 'array'],
                'mode' => ['type' => 'string', 'enum' => ['fast', 'deep']],
                'either' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]],
                'pick' => ['oneOf' => [['type' => 'string']]],
                'union' => ['type' => ['string', 'null']],
                'free' => [],
                'needed' => ['enum' => [1, 2]],
            ],
            'required' => ['query', 'needed'],
        ]);

        $this->assertSame(<<<'PHP'
            /**
             * Search the web.
             * Second line.
             *
             * @param int|null $limit Most results
             * @param string $query Search terms
             * @param float|null $score
             * @param bool|null $safe
             * @param array|null $filters
             * @param array|null $sites
             * @param mixed $mode
             * @param mixed $either
             * @param mixed $pick
             * @param mixed $union
             * @param mixed $free
             * @param mixed $needed
             *
             * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: mixed} The MCP result envelope, as mcp_tool() returns it
             */
            function websearch_search(string $query, mixed $needed, ?int $limit = null, ?float $score = null, ?bool $safe = null, ?array $filters = null, ?array $sites = null, mixed $mode = null, mixed $either = null, mixed $pick = null, mixed $union = null, mixed $free = null)
            PHP, $declaration);
        $this->assertFalse(McpFunctionDeclarationGenerator::isFallback($declaration));
        $this->assertDeclares('websearch_search', $declaration);
    }

    public function testAPropertyPhpCannotNameFallsBackToTheArgumentsObjectAndStillListsIt(): void
    {
        $declaration = McpFunctionDeclarationGenerator::generate('docs_fetch', 'Fetch a page.', [
            'type' => 'object',
            'properties' => ['url' => ['type' => 'string', 'description' => 'Page address'], 'max-length' => ['type' => 'integer']],
            'required' => ['url'],
        ]);

        $this->assertSame(<<<'PHP'
            /**
             * Fetch a page.
             *
             * @param array $arguments The JSON arguments object:
             *   - url (string, required) Page address
             *   - max-length (int|null)
             *
             * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: mixed} The MCP result envelope, as mcp_tool() returns it
             */
            function docs_fetch(array $arguments = [])
            PHP, $declaration);
        $this->assertTrue(McpFunctionDeclarationGenerator::isFallback($declaration));
        $this->assertDeclares('docs_fetch', $declaration);
    }

    public function testASchemaThatIsNotAPlainObjectFallsBack(): void
    {
        foreach ([
            ['type' => 'array'],
            ['type' => 'object', 'anyOf' => [['required' => ['a']]], 'properties' => ['a' => ['type' => 'string']]],
            ['type' => 'object', 'properties' => 'not a map'],
        ] as $schema) {
            $this->assertTrue(McpFunctionDeclarationGenerator::isFallback(McpFunctionDeclarationGenerator::generate('odd_tool', 'Odd.', $schema)), json_encode($schema, \JSON_THROW_ON_ERROR));
        }
        // An empty schema is an object without properties.
        $this->assertStringEndsWith("\nfunction odd_tool()", McpFunctionDeclarationGenerator::generate('odd_tool', 'Odd.', []));
    }

    public function testSchemaObjectsReadFromTheCatalogAreReadAsArrays(): void
    {
        $declaration = McpFunctionDeclarationGenerator::generate('docs_get', 'Get.', ['type' => 'object', 'properties' => (object) ['id' => (object) ['type' => 'integer']], 'required' => ['id']]);

        $this->assertStringEndsWith("\nfunction docs_get(int \$id)", $declaration);
    }

    public function testAReservedWordIsNotADeclarableName(): void
    {
        foreach (['list', 'print', 'match', 'class', 'echo', 'fn'] as $word) {
            $this->assertFalse(McpFunctionDeclarationGenerator::isDeclarableName($word), $word);
        }
        foreach (['docs_search', 'listing', 'mcp_1tool', 'readonly_list'] as $name) {
            $this->assertTrue(McpFunctionDeclarationGenerator::isDeclarableName($name), $name);
        }
    }

    public function testNamesAreIdentifiersAndTheDescriptionCannotCloseTheDocblock(): void
    {
        $this->assertSame('my_server_get_page', McpFunctionDeclarationGenerator::functionName('my-server_get-page'));
        $this->assertSame('mcp_1password_read', McpFunctionDeclarationGenerator::functionName('1password_read'));

        $declaration = McpFunctionDeclarationGenerator::generate('my-server_get-page', 'Ends early */ function evil() {} /*', ['type' => 'object', 'properties' => ['q' => ['type' => 'string', 'description' => 'q */ x']]]);

        $this->assertStringContainsString(' * Ends early *\/ function evil() {} /*', $declaration);
        $this->assertStringContainsString(' * @param string|null $q q *\/ x', $declaration);
        $this->assertDeclares('my_server_get_page', $declaration);
    }

    /** The declaration is the one valid PHP function the bootstrap defines from it. */
    private function assertDeclares(string $function, string $declaration): void
    {
        $tokens = token_get_all("<?php\n".$declaration."\n{\n}\n", \TOKEN_PARSE);
        $functions = [];
        foreach ($tokens as $index => $token) {
            if (\is_array($token) && \T_FUNCTION === $token[0]) {
                $functions[] = $tokens[$index + 2][1];
            }
        }
        $this->assertSame([$function], $functions);
    }
}
