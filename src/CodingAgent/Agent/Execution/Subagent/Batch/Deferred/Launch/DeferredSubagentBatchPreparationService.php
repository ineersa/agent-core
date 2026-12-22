<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch;

use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolLaunchContextDTO;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionCatalog;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\AgentDepthGuard;
use Ineersa\CodingAgent\Agent\Execution\AgentToolPolicyResolver;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;

/**
 * Launch admission, the child's reserved identity, and its start input.
 */
final readonly class DeferredSubagentBatchPreparationService
{
    public function __construct(
        private RunRelationshipReaderInterface $relationshipReader,
        private AgentDepthGuard $depthGuard,
        private AgentDefinitionCatalog $catalog,
        private AgentToolPolicyResolver $policyResolver,
        private DeferredSubagentBatchIdentityFactory $identityFactory,
        private SubagentChildLaunchInputFactory $launchInputFactory,
    ) {
    }

    public function requireLaunchableDefinition(string $parentRunId, string $agentName): AgentDefinitionDTO
    {
        try {
            $this->relationshipReader->requireKnownTopLevel($parentRunId);
        } catch (\RuntimeException $e) {
            throw new ToolCallException($e->getMessage(), retryable: false);
        }

        $blockReason = $this->depthGuard->checkLaunchAllowed();
        if (null !== $blockReason) {
            throw new ToolCallException($blockReason, retryable: false);
        }

        try {
            return $this->catalog->require($agentName);
        } catch (\RuntimeException $e) {
            throw new ToolCallException(\sprintf('Agent "%s" is not available: %s', $agentName, $e->getMessage()), retryable: false);
        }
    }

    public function childIntent(
        ToolContext $context,
        AgentDefinitionDTO $definition,
        string $agentName,
        string $task,
        ?string $modelOverride,
        ?string $reasoningOverride,
        ?DeferredSubagentChildProjectionDTO $reservedChild,
    ): DeferredSubagentBatchChildIntentDTO {
        $ids = $this->identityFactory->childIdentity($context->runId(), $context->toolCallId(), 1);

        // A redelivered invocation keeps the identity it reserved: resolving again
        // could clamp against a catalog that changed since.
        $launch = null !== $reservedChild
            ? ['model' => $reservedChild->launchModel, 'reasoning' => $reservedChild->launchReasoning]
            : $this->launchInputFactory->resolveLaunchIdentity(
                $definition,
                $context->runId(),
                $context->parentModel(),
                $modelOverride,
                $reasoningOverride,
            );

        return new DeferredSubagentBatchChildIntentDTO(
            batchIndex: 1,
            childRunId: $ids['childRunId'],
            artifactId: $ids['artifactId'],
            agentName: $agentName,
            task: $task,
            launchModel: $launch['model'],
            launchReasoning: $launch['reasoning'],
        );
    }

    public function startInput(
        ChildRunIdentityDTO $identity,
        AgentDefinitionDTO $definition,
        DeferredSubagentBatchChildIntentDTO $intent,
        ?ToolLaunchContextDTO $launchContext,
    ): StartRunInput {
        $policy = $this->policyResolver->resolve($definition, $identity->parentRunId);

        return $this->launchInputFactory->build(
            $identity,
            $definition,
            $policy['tools'],
            $policy['mcp'],
            ['model' => $intent->launchModel, 'reasoning' => $intent->launchReasoning],
            $launchContext,
        );
    }
}
