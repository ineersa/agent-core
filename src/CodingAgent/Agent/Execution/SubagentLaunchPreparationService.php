<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution;

use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\PreparedAgentChildRunDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Lifecycle\ChildRunArtifactLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentLaunchDefinitionPolicyService;
use Symfony\Component\Uid\Uuid;

/**
 * Subagent application orchestrator: policy, reservation ordering, and typed launch construction.
 */
final class SubagentLaunchPreparationService
{
    public function __construct(
        private readonly SubagentLaunchDefinitionPolicyService $definitionPolicy,
        private readonly ChildRunArtifactLifecycleService $artifactLifecycle,
        private readonly SubagentChildLaunchInputFactory $launchInputFactory,
    ) {
    }

    public function reserveIdentity(ChildRunIdentityDTO $identity): void
    {
        $this->artifactLifecycle->reservePending($identity);
    }

    public function assertDepthAllowed(string $parentRunId): void
    {
        $this->definitionPolicy->assertDepthAllowed($parentRunId);
    }

    public function requireForegroundDefinition(string $agentName): AgentDefinitionDTO
    {
        return $this->definitionPolicy->requireForegroundDefinition($agentName);
    }

    public function prepareFromDefinition(
        string $parentRunId,
        AgentDefinitionDTO $definition,
        string $agentName,
        string $task,
        ?string $artifactId = null,
        ?string $childRunId = null,
        bool $skipReservation = false,
        ?ChildRunIdentityDTO $identityTemplate = null,
        ?string $parentModel = null,
        ?ToolLaunchContextDTO $launchContext = null,
        ?string $modelOverride = null,
        ?string $reasoningOverride = null,
    ): PreparedAgentChildRunDTO {
        $artifactId ??= 'agent_'.bin2hex(random_bytes(8));
        $childRunId ??= Uuid::v4()->toRfc4122();

        // Resolve concrete identity once before DTO construction (or reuse deferred plan identity).
        $identity = $identityTemplate ?? $this->newSubagentIdentity(
            $parentRunId,
            $childRunId,
            $artifactId,
            $agentName,
            $task,
            $definition,
            $parentModel,
        );

        $policy = $this->definitionPolicy->resolveToolPolicy($definition, $parentRunId);

        $prepared = $this->launchInputFactory->buildPrepared(
            $identity,
            $definition,
            $policy['tools'],
            $policy['mcp'],
            parentModel: $parentModel,
            launchContext: $launchContext,
            modelOverride: $modelOverride,
            reasoningOverride: $reasoningOverride,
        );

        if (!$skipReservation) {
            $this->artifactLifecycle->reservePending($prepared->identity);
        }

        return $prepared;
    }

    private function newSubagentIdentity(
        string $parentRunId,
        string $childRunId,
        string $artifactId,
        string $agentName,
        string $task,
        AgentDefinitionDTO $definition,
        ?string $parentModel,
    ): ChildRunIdentityDTO {
        $launch = $this->launchInputFactory->resolveLaunchIdentity($definition, $parentRunId, $parentModel);

        return new ChildRunIdentityDTO(
            parentRunId: $parentRunId,
            childRunId: $childRunId,
            artifactId: $artifactId,
            displayName: $agentName,
            taskSummary: $task,
        );
    }
}
