<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\Cli;

use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\Cli\HatfieldCliClient;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;

final class HatfieldToolsContextBuilderTest extends IsolatedKernelTestCase
{
    private const string BG_STATUS = "hatfield tools bg_status --action <list|log|stop> [--pid <integer>] [--verbose] — Inspect or stop this session's tracked background Bash jobs.";

    protected function tearDown(): void
    {
        self::getContainer()->get(ToolFilterRuntimeConfig::class)->surface = ToolSurfaceModeEnum::Cli;
        parent::tearDown();
    }

    /**
     * The CLI section: the instructions, then one line per tool `hatfield tools` reaches in the tool set,
     * never a tool the model calls itself, bash or an MCP tool. Without bash there is no section.
     */
    public function testItListsWhatHatfieldToolsReachesInTheToolSet(): void
    {
        $header = "<hatfield_cli>\n".implode("\n", HatfieldCliClient::PROMPT_GUIDELINES)."\n";
        $listing = $header."Tools you run with `hatfield tools`:\n";
        $container = self::getContainer();
        $container->get(ToolRegistryInterface::class)->addDynamicTool(name: 'fixture_read', description: 'Read fixture', parametersJsonSchema: ['type' => 'object', 'properties' => []], handler: $container->get(McpToolHandlerFactory::class)->create('fixture', 'read'));
        $builder = $container->get(HatfieldToolsContextBuilder::class);

        $this->assertSame(
            $listing.self::BG_STATUS."\n"
            ."hatfield tools hatfield_docs --operation <list|read> [--id <string>] — List or read bundled Hatfield documentation by logical document ID.\n"
            ."hatfield tools session_store --action <save|load|list|delete|clear> [--key <string>] [--value <json>] — Save, load, list, delete or clear small JSON working values in this conversation.\n"
            .'</hatfield_cli>',
            $builder->build(['bash', 'ask_human', 'subagent', 'view_image', 'bg_status', 'hatfield_docs', 'session_store', 'fixture_read']),
        );
        // A child with a narrower grant lists fewer.
        $this->assertSame($listing.self::BG_STATUS."\n</hatfield_cli>", $builder->build(['bash', 'bg_status']));
        // Nothing to list keeps the instructions, for MCP tools; no bash to run hatfield from has no section.
        $this->assertSame($header.'</hatfield_cli>', $builder->build(['bash', 'ask_human', 'fixture_read']));
        $this->assertSame('', $builder->build(['bg_status', 'hatfield_docs']));
    }

    public function testTheDirectSurfaceHasNoCli(): void
    {
        $container = self::getContainer();
        $container->get(ToolFilterRuntimeConfig::class)->surface = ToolSurfaceModeEnum::Direct;

        $this->assertSame('', $container->get(HatfieldToolsContextBuilder::class)->build(['bash', 'bg_status', 'hatfield_docs']));
    }
}
