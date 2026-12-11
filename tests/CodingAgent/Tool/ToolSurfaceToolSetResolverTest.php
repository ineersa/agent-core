<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Extends {@see IsolatedKernelTestCase} for the production resolver chain, whose project configures an MCP
 * server for all runs and a `specific` one.
 */
final class ToolSurfaceToolSetResolverTest extends IsolatedKernelTestCase
{
    private const array ALL = ['bash', 'read', 'edit', 'ask_human', 'view_image', 'bg_status', 'schedule', 'fixture_echo', 'fixture_extension', 'subagent', 'notify_parent'];

    public function testTheCliSurfaceOffersOnlyItsDirectToolsAndDropsTheFileTools(): void
    {
        $active = new ActiveToolSet(self::ALL, self::ALL, ['read' => 'parallel', 'bg_status' => 'parallel'], ['fixture_echo' => 5, 'edit' => 9]);
        $narrowed = $this->resolver($active, ToolSurfaceModeEnum::Cli)->resolve('toolset:run:7:turn:3', 3, '7');

        $this->assertSame(['bash', 'ask_human', 'view_image', 'subagent', 'notify_parent'], $narrowed->toolNames);
        // The hatfield CLI reaches the rest from bash: MCP, extension and core tools alike. Bash does the file tools' work.
        $this->assertSame(['bash', 'ask_human', 'view_image', 'bg_status', 'schedule', 'fixture_echo', 'fixture_extension', 'subagent', 'notify_parent'], $narrowed->allowListNames);
        $this->assertSame(['bg_status' => 'parallel'], $narrowed->executionModes);
        $this->assertSame(['fixture_echo' => 5], $narrowed->timeoutSeconds);
    }

    public function testTheDirectSurfaceAndACliSetWithoutBashAreUnchanged(): void
    {
        $active = new ActiveToolSet(self::ALL, self::ALL);
        $this->assertSame($active, $this->resolver($active, ToolSurfaceModeEnum::Direct)->resolve('registered'));

        // Without bash there is no CLI to reach the other tools, so a grant such as read-only stays usable.
        $withoutBash = new ActiveToolSet(['read', 'fixture_echo', 'subagent'], ['read', 'fixture_echo', 'subagent']);
        $this->assertSame($withoutBash, $this->resolver($withoutBash, ToolSurfaceModeEnum::Cli)->resolve('registered'));
    }

    /**
     * Through the whole production chain, with numeric run ids: on `cli` no MCP tool is a provider tool, and
     * each run may still execute those it may use; on `direct` they are provider tools, a child's its granted ones.
     */
    public function testTheProductionChainOffersMcpToolsOnTheDirectSurfaceOnly(): void
    {
        $container = self::getContainer();
        $filters = $container->get(ToolFilterRuntimeConfig::class);
        $surface = $filters->surface;
        // As every command's startup applies them: they hide code_mode.
        $filters->applyToRegistry($container->get(ToolRegistryInterface::class));
        try {
            $sessions = $container->get(HatfieldSessionStore::class);
            $parent = $sessions->createSession('surface parent');
            $child = $sessions->createSession('surface child');
            $this->assertIsNumeric($child);
            $tool = static fn (string $server, string $name): McpToolDefinitionDTO => new McpToolDefinitionDTO($server.'_'.$name, $server, $name, 'Fixture', ['type' => 'object']);
            $container->get(McpToolCatalogStoreInterface::class)->write($parent, new McpToolCatalogDTO(runId: $parent, servers: [
                'docs' => new McpServerCatalogEntryDTO('docs', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('docs', 'search')]),
                'private' => new McpServerCatalogEntryDTO('private', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('private', 'read')]),
            ]));
            $this->startRun($parent, null, []);
            $this->startRun($child, $parent, ['bash', 'read', 'docs_search', 'private_read']);
            $resolver = $container->get(ToolSetResolverInterface::class);

            $filters->surface = ToolSurfaceModeEnum::Cli;
            $parentSet = $resolver->resolve('toolset:run:'.$parent.':turn:1', 1, $parent);
            $this->assertContains('bash', $parentSet->toolNames);
            $this->assertNotContains('docs_search', $parentSet->toolNames);
            $this->assertNotContains('read', $parentSet->toolNames);
            $this->assertContains('docs_search', $parentSet->allowListNames);
            $this->assertNotContains('private_read', $parentSet->allowListNames, 'A specific server is for granted runs only.');
            $childSet = $resolver->resolve('toolset:run:'.$child.':turn:1', 1, $child);
            $this->assertSame(['bash'], $childSet->toolNames);
            $this->assertContains('private_read', $childSet->allowListNames, 'The child was granted the specific server.');
            $this->assertNotContains('read', $childSet->allowListNames, 'Bash does the granted read\'s work.');

            $filters->surface = ToolSurfaceModeEnum::Direct;
            $parentSet = $resolver->resolve('toolset:run:'.$parent.':turn:1', 1, $parent);
            $this->assertContains('docs_search', $parentSet->toolNames);
            $this->assertContains('read', $parentSet->toolNames);
            $this->assertContains('edit', $parentSet->toolNames);
            $this->assertNotContains('private_read', $parentSet->toolNames);
            $this->assertNotContains('code_mode', $parentSet->toolNames, 'Neither surface offers code mode.');
            $childSet = $resolver->resolve('toolset:run:'.$child.':turn:1', 1, $child);
            $this->assertContains('private_read', $childSet->toolNames);
            $this->assertNotContains('edit', $childSet->toolNames);
        } finally {
            $filters->surface = $surface;
        }
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        $directory = realpath($classCwd.'/.hatfield');
        if ($directory !== $classCwd.'/.hatfield' || file_exists($directory.'/mcp.json') || is_link($directory.'/mcp.json')) {
            throw new \LogicException('Expected a disposable, empty MCP fixture destination.');
        }
        (new Filesystem())->dumpFile($directory.'/mcp.json', json_encode(['mcpServers' => [
            'docs' => ['command' => \PHP_BINARY],
            'private' => ['command' => \PHP_BINARY, 'availability' => 'specific'],
        ]], \JSON_THROW_ON_ERROR));
    }

    /**
     * A run with its run_started record and operational projection; a child also has its parent and tool grant.
     *
     * @param list<string> $allowedTools
     */
    private function startRun(string $run, ?string $parent, array $allowedTools): void
    {
        $container = self::getContainer();
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running, turnNo: 1, parentRunId: $parent));
        $metadata = ['model' => 'model', 'reasoning' => 'medium', 'session' => []];
        if (null !== $parent) {
            $metadata['session'] = ['kind' => 'agent_child', 'parent_run_id' => $parent, 'agent_name' => 'probe', 'artifact_id' => 'artifact-'.$run];
            $metadata['tools_scope'] = ['allowed_tools' => $allowedTools, 'mcp' => ['mode' => 'specific', 'tools' => ['docs_search', 'private_read']]];
        }
        $source = $container->get(RunHistorySourceProviderInterface::class)->historySource($run);
        (new Filesystem())->mkdir(\dirname($source->path));
        $record = $container->get(EventPayloadNormalizer::class)->normalize($run, 1, 0, 'run_started', ['payload' => ['metadata' => $metadata]]);
        file_put_contents($source->path, json_encode($record, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
    }

    private function resolver(ActiveToolSet $active, ToolSurfaceModeEnum $surface): ToolSurfaceToolSetResolver
    {
        $inner = $this->createStub(ToolSetResolverInterface::class);
        $inner->method('resolve')->willReturn($active);
        $filters = new ToolFilterRuntimeConfig();
        $filters->surface = $surface;

        return new ToolSurfaceToolSetResolver($inner, $filters);
    }
}
