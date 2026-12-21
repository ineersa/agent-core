<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\CodingAgent\Agent\Context\AgentsContextBuilder;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpClientServerCatalogPruner;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplateService;
use Ineersa\CodingAgent\Runtime\InProcess\InProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionScratchDirectory;
use Ineersa\CodingAgent\Skills\SkillsContextBuilder;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextDiscovery;
use Ineersa\CodingAgent\SystemPrompt\AgentsContextRenderer;
use Ineersa\CodingAgent\SystemPrompt\SystemPromptBuilder;
use Ineersa\CodingAgent\Tool\Cli\HatfieldToolsContextBuilder;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Builds the controller's InProcessAgentSessionClient from a test container
 * with the runner (and optionally the command bus) a test observes.
 */
final class ControllerSessionClientFactory
{
    public static function create(ContainerInterface $container, AgentRunnerInterface $runner, ?MessageBusInterface $commandBus = null): InProcessAgentSessionClient
    {
        return new InProcessAgentSessionClient(
            runner: $runner,
            systemPromptBuilder: $container->get(SystemPromptBuilder::class),
            agentsContextDiscovery: $container->get(AgentsContextDiscovery::class),
            agentsContextRenderer: $container->get(AgentsContextRenderer::class),
            skillsContextBuilder: $container->get(SkillsContextBuilder::class),
            agentsContextBuilder: $container->get(AgentsContextBuilder::class),
            promptTemplateService: $container->get(PromptTemplateService::class),
            sessionMetaStore: $container->get(HatfieldSessionStore::class),
            modelResolver: $container->get(ModelResolver::class),
            commandBus: $commandBus ?? $container->get('agent.command.bus'),
            mcpContext: $container->get(McpContextBuilder::class),
            hatfieldToolsContext: $container->get(HatfieldToolsContextBuilder::class),
            toolSets: $container->get(SubagentToolSetResolver::class),
            toolSurface: $container->get(ToolSurfaceToolSetResolver::class),
            scratch: $container->get(SessionScratchDirectory::class),
            mcpClientServers: $container->get(McpClientServerCatalogPruner::class),
        );
    }
}
