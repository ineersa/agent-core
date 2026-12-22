<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunBatchLifecyclePolicyDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunTerminalOutcomeDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\PreparedAgentChildRunDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Lifecycle\ChildRunArtifactLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Result\SubagentChildRunArtifactFinalizer;
use Psr\Log\LoggerInterface;

/**
 * Runtime child start and canonical launch-abort for deferred launch.
 */
final class DeferredSubagentBatchRuntimeStartService
{
    public function __construct(
        private readonly RunOperationalStatusReaderInterface $statuses,
        private readonly AgentRunnerInterface $agentRunner,
        private readonly ChildRunArtifactLifecycleService $artifactLifecycle,
        private readonly SubagentChildRunArtifactFinalizer $artifactFinalizer,
        private readonly ChildRunBatchLifecyclePolicyDTO $lifecyclePolicy,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws DeferredSubagentBatchRuntimeStartFailure when a runtime start fails (after abort cleanup)
     */
    public function startPrepared(
        string $parentRunId,
        string $toolCallId,
        ChildRunIdentityDTO $identity,
        PreparedAgentChildRunDTO $prepared,
    ): void {
        if (null !== $this->statuses->findOperationalStatus($prepared->identity->childRunId)) {
            return;
        }

        try {
            $this->agentRunner->start($prepared->startRunInput);
        } catch (\Throwable $e) {
            $this->abort($parentRunId, $toolCallId, $identity, $e, 'runtime_start');

            throw new DeferredSubagentBatchRuntimeStartFailure($e);
        }
    }

    /**
     * Cancels a child that already runs and records the launch failure once. A
     * terminal artifact keeps its outcome. A failing abort is logged only, so
     * the caller still reports the launch failure itself.
     */
    public function abort(
        string $parentRunId,
        string $toolCallId,
        ChildRunIdentityDTO $identity,
        \Throwable $cause,
        string $phase,
    ): void {
        try {
            $this->logger->warning('child_run.launch_aborted', [
                'run_id' => $parentRunId,
                'component' => 'agent.execution',
                'event_type' => 'child_run.launch_aborted',
                'exception_class' => $cause::class,
                'abort_phase' => $phase,
            ]);

            if (!$this->artifactLifecycle->hasRegistryEntry($parentRunId, $identity->artifactId)) {
                return;
            }

            $status = $this->artifactLifecycle->getArtifactStatus($parentRunId, $identity->artifactId);
            if (\in_array($status, [
                AgentArtifactStatusEnum::Completed,
                AgentArtifactStatusEnum::Failed,
                AgentArtifactStatusEnum::Cancelled,
                AgentArtifactStatusEnum::NeedsClarification,
            ], true)) {
                return;
            }

            if (AgentArtifactStatusEnum::Running === $status) {
                $this->agentRunner->cancel($identity->childRunId, $this->lifecyclePolicy->launchAbortCancelReason);
            }

            $this->artifactFinalizer->apply(new ChildRunTerminalOutcomeDTO(
                $identity,
                AgentArtifactStatusEnum::Failed,
                summary: 'Child run failed to start.',
                failureReason: $cause->getMessage(),
            ));
        } catch (\Throwable $abortFailure) {
            $this->logger->warning('deferred_subagent_batch.launch_abort_failed', [
                'run_id' => $parentRunId,
                'tool_call_id' => $toolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.launch_abort_failed',
                'abort_phase' => $phase,
                'exception_class' => $abortFailure::class,
            ]);
        }
    }
}
