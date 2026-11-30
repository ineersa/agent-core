<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\RunContextContributorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Tool\CodeModeTool;

/** Discovery updates join canonical history at the tail; the cached prefix stays intact. */
final readonly class McpRunContextContributor implements RunContextContributorInterface
{
    private const string SOURCE = 'mcp_discovery';

    public function __construct(private ToolSetResolverInterface $toolSets, private McpDiscoveryService $discovery)
    {
    }

    public function contextMessage(RunState $state): ?AgentMessage
    {
        $active = $this->toolSets->resolve('registered', $state->turnNo, $state->runId);
        $descriptions = [];
        if (\in_array(CodeModeTool::NAME, $active->toolNames, true) && \in_array(CodeModeTool::NAME, $active->allowListNames, true)) {
            foreach ($this->discovery->availableServers($active, $state->runId) as $server) {
                if ('codemode' === $server->discovery) {
                    $descriptions[] = $server->serverName.': '.$server->description;
                }
            }
        }

        $previous = null;
        foreach (array_reverse($state->messages) as $message) {
            if (self::SOURCE === ($message->metadata['source'] ?? null)) {
                $previous = $message;
                break;
            }
        }
        if ([] === $descriptions && null === $previous) {
            return null;
        }
        $text = [] === $descriptions
            ? 'No MCP servers currently require code-mode discovery in this run.'
            : "MCP servers available through code-mode discovery:\n".implode("\n", $descriptions)."\nCall searchTools(), describeTool(), and describeServer() directly as PHP functions; invoke selected tools with tool(name, arguments). These summaries replace earlier MCP availability summaries, not execution permissions.";
        $content = [['type' => 'text', 'text' => $text]];
        if ($previous?->content === $content) {
            return null;
        }

        return new AgentMessage(role: 'user-context', content: $content, metadata: ['source' => self::SOURCE]);
    }
}
