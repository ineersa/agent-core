<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Catalog;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogBuilder;
use Ineersa\CodingAgent\Mcp\Config\McpConfigDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Mcp\DTO\McpOAuthConfigDTO;
use PHPUnit\Framework\TestCase;

/**
 * Tests the catalog-construction policy moved out of
 * McpInitializeSessionHandler: ordering, sanitization, field fallbacks,
 * failed-server entries, exclude filters, cross-server collisions, and
 * config-hash determinism — without lifecycle behavior.
 */
final class McpToolCatalogBuilderTest extends TestCase
{
    private TestLogger $logger;
    private McpToolCatalogBuilder $builder;

    protected function setUp(): void
    {
        $this->logger = new TestLogger();
        $this->builder = new McpToolCatalogBuilder($this->logger);
    }

    public function testNeedsAuthenticationAndOauthHash(): void
    {
        $config = static fn (string $secret): McpConfigDTO => new McpConfigDTO(['remote' => new McpServerDefinitionDTO('remote', url: 'https://example.test', oauth: new McpOAuthConfigDTO(clientSecret: $secret))]);
        $hash = $this->builder->computeConfigHash($config('first-secret'));
        $this->assertNotSame($hash, $this->builder->computeConfigHash($config('second-secret')));
        $catalog = $this->builder->build($config('first-secret'), 'run', $hash, ['remote' => ['status' => 'needs_auth', 'transport' => 'http', 'tools' => [], 'errorMessage' => 'Login required']]);
        $this->assertSame(McpServerCatalogStatusEnum::NEEDS_AUTH, $catalog->servers['remote']->status);
        $this->assertSame('Login required', $catalog->servers['remote']->errorMessage);
        $this->assertSame([], $catalog->servers['remote']->tools);
    }

    public function testBuildAppliesExcludesAndSkipsCrossServerCollisions(): void
    {
        $config = new McpConfigDTO([
            'a.b' => new McpServerDefinitionDTO(name: 'a.b', excludeTools: ['secret'], description: 'Configured secret'),
            'a_b' => new McpServerDefinitionDTO(name: 'a_b', description: 'Configured collision'),
        ]);

        $catalog = $this->builder->build($config, 'run-1', 'hash', [
            'a.b' => self::connected('stdio', [
                ['name' => 'secret', 'description' => '', 'inputSchema' => []],
                ['name' => 'tool', 'description' => 'From a.b', 'inputSchema' => []],
            ]) + ['description' => 'Advertises secret'],
            // "a.b" and "a_b" both sanitize to "a_b" — second tool collides.
            'a_b' => self::connected('stdio', [
                ['name' => 'tool', 'description' => 'From a_b', 'inputSchema' => []],
            ]) + ['description' => 'Advertises colliding tool'],
        ]);

        $this->assertSame(
            ['a_b_tool'],
            array_map(static fn ($t): string => $t->hatfieldName, $catalog->servers['a.b']->tools),
        );
        $this->assertNull($catalog->servers['a.b']->description);
        $this->assertNull($catalog->servers['a_b']->description);
        $this->assertCount(0, $catalog->servers['a_b']->tools, 'Duplicate mapped name must be skipped');

        $this->assertSame('tool.excluded', $this->logger->records[0]['context']['mcp_event']);
        $this->assertSame('secret', $this->logger->records[0]['context']['mcp_tool_name']);
        $this->assertSame('tool.duplicate', $this->logger->records[1]['context']['mcp_event']);
        $this->assertSame('a_b_tool', $this->logger->records[1]['context']['hatfield_name']);
    }

    public function testConfiguredDescriptionAndHashIgnoreProtocolDescription(): void
    {
        $results = ['fixture' => self::connected('stdio', [['name' => 'read']]) + ['description' => ' Protocol summary ']];
        $hashes = [];
        foreach ([[null, null], [" \t", null], [' Configured summary ', 'Configured summary']] as [$description, $expected]) {
            $config = new McpConfigDTO(['fixture' => new McpServerDefinitionDTO(name: 'fixture', description: $description)]);
            $hash = $this->builder->computeConfigHash($config);
            $hashes[] = $hash;
            $catalog = $this->builder->build($config, 'test', $hash, $results);
            $this->assertSame($expected, $catalog->servers['fixture']->description);
        }
        $this->assertSame($hashes[0], $hashes[1]);
        $this->assertNotSame($hashes[0], $hashes[2]);
    }

    public function testComputeConfigHashIsDeterministicOrderIndependentAndChangeSensitive(): void
    {
        $a = new McpServerDefinitionDTO(name: 'a', command: 'cmd-a');
        $b = new McpServerDefinitionDTO(name: 'b', command: 'cmd-b');

        $hash = $this->builder->computeConfigHash(new McpConfigDTO(['a' => $a, 'b' => $b]));

        $this->assertSame($hash, $this->builder->computeConfigHash(new McpConfigDTO(['a' => $a, 'b' => $b])));
        $this->assertSame($hash, $this->builder->computeConfigHash(new McpConfigDTO(['b' => $b, 'a' => $a])));
        $this->assertNotSame($hash, $this->builder->computeConfigHash(new McpConfigDTO([
            'a' => new McpServerDefinitionDTO(name: 'a', command: 'cmd-a', discovery: McpServerDiscoveryEnum::CodeMode),
            'b' => $b,
        ])));
        $this->assertNotSame($hash, $this->builder->computeConfigHash(new McpConfigDTO([
            'a' => new McpServerDefinitionDTO(name: 'a', command: 'cmd-a', excludeTools: ['x']),
            'b' => $b,
        ])));
        $this->assertNotSame($hash, $this->builder->computeConfigHash(new McpConfigDTO([
            'a' => new McpServerDefinitionDTO(name: 'a', command: 'cmd-a', env: ['K' => 'v']),
            'b' => $b,
        ])));
    }

    public function testComputeConfigHashPropagatesJsonException(): void
    {
        $config = new McpConfigDTO([
            'broken' => new McpServerDefinitionDTO(
                name: 'broken',
                command: 'cmd',
                env: ['K' => "\xB1\x31"],
            ),
        ]);

        $this->expectException(\JsonException::class);
        $this->builder->computeConfigHash($config);
    }

    public function testBuildProducesFullCatalogShape(): void
    {
        $config = new McpConfigDTO([
            'first' => new McpServerDefinitionDTO(name: 'first'),
            'my server!' => new McpServerDefinitionDTO(name: 'my server!', discovery: McpServerDiscoveryEnum::CodeMode, description: 'Reads fixture data'),
            'broken' => new McpServerDefinitionDTO(name: 'broken'),
        ]);

        $outputSchema = ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]];
        $catalog = $this->builder->build($config, 'run-1', 'cfg-hash', [
            'first' => self::connected('stdio', [
                ['name' => 'get$data', 'description' => 'A', 'inputSchema' => ['type' => 'object'], 'outputSchema' => $outputSchema],
                ['name' => '___'],
                ['name' => ''],
            ]),
            'my server!' => self::connected('http', [
                ['name' => 'read', 'description' => 'B', 'inputSchema' => []],
            ]) + ['description' => 'Reads fixture data'],
            'broken' => [
                'status' => 'failed',
                'transport' => 'http',
                'tools' => [],
                'errorMessage' => 'Connection refused',
            ],
        ]);

        $array = $catalog->toArray();

        // Root keys, metadata, and server ordering.
        $this->assertSame(
            ['schemaVersion', 'runId', 'generatedAt', 'generation', 'configHash', 'servers'],
            array_keys($array),
        );
        $this->assertSame(1, $array['schemaVersion']);
        $this->assertSame('run-1', $array['runId']);
        $this->assertSame(1, $array['generation']);
        $this->assertSame('cfg-hash', $array['configHash']);
        $this->assertSame(['first', 'my server!', 'broken'], array_keys($array['servers']));

        // Sanitized mapping, field fallbacks, empty-name skip.
        $this->assertSame([
            ['hatfieldName' => 'first_get_data', 'serverName' => 'first', 'mcpName' => 'get$data', 'description' => 'A', 'inputSchema' => ['type' => 'object'], 'outputSchema' => $outputSchema],
            ['hatfieldName' => 'first_unknown', 'serverName' => 'first', 'mcpName' => '___', 'description' => '', 'inputSchema' => []],
        ], $array['servers']['first']['tools']);
        $this->assertSame('my_server_read', $array['servers']['my server!']['tools'][0]['hatfieldName']);

        $this->assertSame('Reads fixture data', $array['servers']['my server!']['description']);
        $this->assertSame('codemode', $array['servers']['my server!']['discovery']);

        // Failed server entry with diagnostic-safe error.
        $this->assertSame([
            'serverName' => 'broken',
            'transport' => 'http',
            'status' => 'failed',
            'errorMessage' => 'Connection refused',
            'description' => null,
            'discovery' => 'direct',
            'client' => false,
            'tools' => [],
        ], $array['servers']['broken']);
    }

    /**
     * @param list<array<string, mixed>> $tools
     *
     * @return array{status: 'connected', transport: string, tools: list<array<string, mixed>>}
     */
    private static function connected(string $transport, array $tools): array
    {
        return ['status' => 'connected', 'transport' => $transport, 'tools' => $tools];
    }
}
