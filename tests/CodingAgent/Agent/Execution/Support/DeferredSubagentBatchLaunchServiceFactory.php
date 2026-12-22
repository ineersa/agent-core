<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Support;

use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Tests\Support\NullRunOperationalStatusReader;
use Ineersa\CodingAgent\Agent\ChildExtensionSelectionService;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionCatalog;
use Ineersa\CodingAgent\Agent\Execution\AgentDepthGuard;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchPreparationService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Agent\Execution\SubagentToolSetResolver;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Tool\CodingAgentToolSetResolver;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolSurfaceToolSetResolver;
use Symfony\Component\Clock\NativeClock;

final class DeferredSubagentBatchLaunchServiceFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function build(array $overrides): DeferredSubagentBatchLaunchService
    {
        $defaults = [
            'catalog' => new AgentDefinitionCatalog([]),
            'depthGuard' => new AgentDepthGuard(),
            'policyResolver' => null,
            'promptBuilder' => null,
            'skillsContextBuilder' => null,
            'artifactRegistry' => null,
            'agentRunner' => null,
            'runStateRebuilder' => null,
            'metadataReader' => null,
            'relationshipReader' => null,
            'contextAccessor' => null,
            'logger' => null,
            'agentsConfig' => new AgentsConfig(),
            'appConfig' => null,
            'modelResolver' => null,
            'batchRepository' => null,
            'artifactFinalizer' => null,
            // Prefer container services for selection validation + owner-tagged tools.
            'childExtensionSelection' => null,
            'toolRegistry' => null,
            'launchInputFactory' => null,
        ];

        $args = array_merge($defaults, $overrides);

        foreach (['policyResolver', 'promptBuilder', 'skillsContextBuilder', 'artifactRegistry', 'agentRunner', 'runStateRebuilder', 'metadataReader', 'relationshipReader', 'contextAccessor', 'logger', 'appConfig', 'modelResolver', 'batchRepository', 'artifactFinalizer', 'childExtensionSelection', 'toolRegistry'] as $required) {
            if (null === $args[$required]) {
                throw new \InvalidArgumentException(\sprintf('DeferredSubagentBatchLaunchServiceFactory requires override "%s".', $required));
            }
        }

        if (!$args['runStateRebuilder'] instanceof RunStateRebuilderInterface) {
            throw new \InvalidArgumentException('DeferredSubagentBatchLaunchServiceFactory requires runStateRebuilder to be a RunStateRebuilderInterface instance.');
        }
        if (!$args['childExtensionSelection'] instanceof ChildExtensionSelectionService) {
            throw new \InvalidArgumentException('DeferredSubagentBatchLaunchServiceFactory requires childExtensionSelection to be a ChildExtensionSelectionService instance.');
        }
        if (!$args['toolRegistry'] instanceof ToolRegistry) {
            throw new \InvalidArgumentException('DeferredSubagentBatchLaunchServiceFactory requires toolRegistry to be a ToolRegistry instance.');
        }

        $childToolSets = $args['childToolSets'] ?? new SubagentToolSetResolver(new CodingAgentToolSetResolver($args['toolRegistry']), $args['metadataReader'], $args['toolRegistry']);
        $launchInputFactory = $args['launchInputFactory'] instanceof SubagentChildLaunchInputFactory
            ? $args['launchInputFactory']
            : new SubagentChildLaunchInputFactory(
                $args['promptBuilder'],
                $args['skillsContextBuilder'],
                $args['appConfig'],
                $args['childExtensionSelection'],
                $args['toolRegistry'],
                $args['metadataReader'],
                $args['modelResolver'],
                $args['mcpContext'],
                $args['hatfieldToolsContext'],
                $childToolSets,
                new ToolSurfaceToolSetResolver($childToolSets, $args['toolFilters'] ?? new ToolFilterRuntimeConfig()),
                $args['scratch'],
            );
        $identityFactory = new DeferredSubagentBatchIdentityFactory();

        return new DeferredSubagentBatchLaunchService(
            new DeferredSubagentBatchPreparationService(
                $args['relationshipReader'],
                $args['depthGuard'],
                $args['catalog'],
                $args['policyResolver'],
                $identityFactory,
                $launchInputFactory,
            ),
            $args['batchRepository'],
            $identityFactory,
            $args['artifactRegistry'],
            $args['artifactFinalizer'],
            $args['operationalStatusReader'] ?? new NullRunOperationalStatusReader(),
            $args['agentRunner'],
            $args['contextAccessor'],
            $args['agentsConfig'],
            $args['logger'],
            new NativeClock(),
        );
    }
}
