<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Context;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpServerToolAvailability;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/** Builds snapshots only at MCP lifecycle and child-launch boundaries. */
final readonly class McpContextBuilder
{
    public const string SOURCE = 'mcp_servers';

    public function __construct(
        private ToolSetResolverInterface $toolSets,
        private McpDiscoveryService $discovery,
        private McpToolRegistrar $registrar,
        private ToolRegistryInterface $registry,
        private McpConfigLoader $config,
        private McpServerToolAvailability $availability,
    ) {
    }

    public function forRun(string $runId): ?AgentMessage
    {
        return $this->build($this->toolSets->resolve('registered', runId: $runId), $runId);
    }

    public function forParentLaunch(string $runId): ?AgentMessage
    {
        // No operational relationship or run_started policy exists yet. Reuse
        // the main-run availability policy with the known parent launch scope.
        $this->registrar->registerUsingCatalogFrom($runId, $runId);
        [$catalog] = $this->registrar->registeredCatalog($runId);
        if (null === $catalog) {
            return null;
        }
        $tools = array_values(array_diff($this->registry->activeToolNames(), $this->availability->specificRuntimeToolNames($catalog, $this->config->load())));

        return $this->build(new ActiveToolSet($tools, $tools), $runId);
    }

    /** @param list<string> $allowedTools Final launch permissions, before run_started exists. */
    public function forChildLaunch(string $runId, string $parentRunId, array $allowedTools): ?AgentMessage
    {
        $this->registrar->registerUsingCatalogFrom($runId, $runId, $parentRunId);
        $tools = array_values(array_intersect($allowedTools, $this->registry->activeToolNames()));

        return $this->build(new ActiveToolSet($tools, $tools), $runId);
    }

    public static function isSnapshot(AgentMessage $message): bool
    {
        return 'user-context' === $message->role
            && self::SOURCE === ($message->metadata['source'] ?? null)
            && true === ($message->metadata['system_reminder'] ?? false);
    }

    public static function withdrawal(): AgentMessage
    {
        return self::message('No MCP servers currently require code-mode discovery in this run.');
    }

    private function build(ActiveToolSet $active, string $runId): ?AgentMessage
    {
        if (!\in_array(CodeModeTool::NAME, $active->toolNames, true)
            || !\in_array(CodeModeTool::NAME, $active->allowListNames, true)) {
            return null;
        }
        $descriptions = [];
        foreach ($this->discovery->availableServers($active, $runId) as $server) {
            if ('codemode' === $server->discovery) {
                $descriptions[] = $server->serverName.': '.$server->description;
            }
        }

        return [] === $descriptions ? null : self::message(implode("\n", $descriptions));
    }

    private static function message(string $description): AgentMessage
    {
        $text = "<mcp_servers>\nThis snapshot supersedes all earlier MCP server snapshots for this run. It describes discovery availability, not additional execution permissions.\n"
            .$description."\nCall searchTools(), describeTool(), and describeServer() directly as PHP functions; invoke selected tools with tool(name, arguments).\n</mcp_servers>";

        return new AgentMessage('user-context', [['type' => 'text', 'text' => $text]], metadata: ['source' => self::SOURCE, 'system_reminder' => true]);
    }
}
