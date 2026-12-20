<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Application\Message\DTO\BackgroundChildInvocationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\MarkChildBackgroundedDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;

final readonly class BackgroundChildInvocationHandler implements RunMessageHandler
{
    public function __construct(private DeferredSubagentBatchRepository $batches, private DeferredToolCompletionRepositoryInterface $deferred, private ToolCallResultHandler $results, private AgentArtifactRegistry $artifacts)
    {
    }

    public function supports(object $message): bool
    {
        return $message instanceof BackgroundChildInvocationDTO;
    }

    public function handle(object $message, RunState $state): HandlerResult
    {
        if (!$message instanceof BackgroundChildInvocationDTO) {
            throw new \InvalidArgumentException('Unsupported child background message.');
        }

        return $this->detach($message, $state);
    }

    private function detach(BackgroundChildInvocationDTO $message, RunState $state): HandlerResult
    {
        if (false !== ($state->pendingToolCalls[$message->toolCallId] ?? null)) {
            // Repeated requests and calls whose wait already settled are no-ops.
            return new HandlerResult();
        }
        if (null === $this->batches->findBackgroundCandidate($state->runId, $message->lifecycleId, $message->toolCallId)) {
            // The picker is a snapshot: completion/interruption may have won.
            return new HandlerResult();
        }
        $batch = $this->batches->findByParentRunAndToolCall($state->runId, $message->toolCallId);
        if (null === $batch) {
            throw new \LogicException('Eligible child background batch is missing.');
        }
        if ($batch->parentTurnNo !== $state->turnNo) {
            // A request from an older owner turn cannot detach current work.
            return new HandlerResult();
        }
        $correlation = $this->deferred->findByDeferredId($batch->lifecycleId);
        if (null === $correlation) {
            throw new \LogicException('Eligible child background registration is missing.');
        }
        if (1 !== \count($batch->children)) {
            throw new \LogicException('Child invocation requires exactly one reserved child.');
        }
        $child = $batch->children[0];
        $active = null === $child->childLifecycleProjection || !$child->childLifecycleProjection->childStatus->isTerminal();
        if (!$active) {
            // Natural completion won the race; let the existing lifecycle deliver it.
            return new HandlerResult(postCommitActions: [new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId)]);
        }
        $message = 'Child invocation moved to background. The same child keeps running under its original deadline. Its handoff will arrive automatically. Do not poll; end your turn if no independent work remains.';
        // Only launched children are candidates, and launch follows reservation.
        // A replayed request derives the same handle from the same registry position.
        $agentId = $this->artifacts->agentIdOf($state->runId, $child->artifactId)
            ?? throw new \LogicException('Eligible background child has no agent artifact reservation.');
        $ack = ToolCallResultFactory::fromDeferredCorrelationAndCompletion($correlation, [['type' => 'text', 'text' => \sprintf("%s\n%s agent_id: %s", $message, $child->agentName, $agentId)]], ['backgrounded' => true], structuredContent: [
            'agent_id' => $agentId,
            'status' => 'backgrounded',
            'message' => $message,
        ]);
        $result = $this->results->handle($ack, $state);

        // Reuse the canonical result/batch transition and its recoverable actions.
        // Record wait detachment before normal batch finalization and successors.
        return new HandlerResult($result->nextState, $result->events, $result->effects, $result->postCommitEffects, [
            new DispatchLocalMetadataMessageDTO(new MarkChildBackgroundedDTO($batch->lifecycleId, new \DateTimeImmutable())),
            ...$result->postCommitActions,
            new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId),
        ]);
    }
}
