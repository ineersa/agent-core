<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Tool\AgentCancelTool;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Validator\ConstraintViolationListInterface;

final class AgentCancelToolTest extends IsolatedKernelTestCase
{
    public function testSubmitsNativeCancellationForOnlyTheSelectedChild(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $transport = $c->get('messenger.transport.run_control');
        $transport->reset();

        $this->assertSame(['status' => 'cancellation_requested', 'agent_id' => $f->agentId], $this->execute($f->parent, ['agent_id' => $f->agentId]));
        $sent = $transport->getSent();
        $this->assertCount(1, $sent);
        $command = $sent[0]->getMessage();
        $this->assertInstanceOf(ApplyCommand::class, $command);
        $this->assertSame($f->child, $command->runId());
        $this->assertSame(CoreCommandKind::Cancel, $command->kind);

        $statuses = $c->get(RunOperationalStatusReaderInterface::class);
        $this->assertSame(RunStatus::Running, $statuses->findOperationalStatus($f->child)?->status);
        // A child with no in-flight operation can settle immediately at the native owner boundary.
        $active = $c->get(ActiveRunContextInterface::class);
        $active->loadRecovered($f->childState->with(['pendingToolCalls' => []]));
        $c->get('agent.command.bus')->dispatch($sent[0], [new ReceivedStamp('run_control')]);
        $this->assertSame(RunStatus::Cancelled, $statuses->findOperationalStatus($f->child)?->status);
        $this->assertSame(RunStatus::Running, $statuses->findOperationalStatus($f->parent)?->status);
        $events = $c->get(EventStoreInterface::class)->allFor($f->child);
        $this->assertNotNull(array_find($events, static fn ($event): bool => 'agent_end' === $event->type && 'cancelled' === ($event->payload['reason'] ?? null)));
    }

    public function testResumedChildUsesItsCurrentBatchOrigin(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        ChildRunFixture::registeredCall($c, $f->parent, 'resume', 2);
        $c->get(DeferredSubagentBatchRepository::class)->reserveBatch(
            $f->lifecycle.'-resume', $f->parent, 2, 'resume', 0, new \DateTimeImmutable('+1 hour'),
            new DeferredSubagentBatchChildIntentDTO($f->child, $f->artifact, 'scout', 'resume task', 'model', 'medium', resumeAfterSequence: 1),
        );

        $this->assertRefused($f->parent, $f->agentId, 'current branch');
        $f->append($f->parent, 4, 2, 'turn_advanced', ['turn_no' => 2, 'step_id' => 'resume-step']);
        $f->append($f->parent, 5, 2, 'llm_step_completed', ['assistant_message' => ['tool_calls' => [['id' => 'resume', 'name' => 'agent_resume']]]]);

        $this->assertSame(['status' => 'cancellation_requested', 'agent_id' => $f->agentId], $this->execute($f->parent, ['agent_id' => $f->agentId]));
    }

    public function testReattachedChildIsCancellableOnceItsContinuationIsBoundToTheCurrentLifetime(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $transport = $c->get('messenger.transport.run_control');
        $transport->reset();
        // A parent reattach starts a new lifetime: the earlier child stays refused, as every control requires.
        $c->get(AgentArtifactRegistry::class)->beginParentLifetime($f->parent);
        $this->assertRefused($f->parent, $f->agentId, 'Unknown direct child');

        // agent_resume binds the child when its continuation starts; from then on the live controls reach it.
        $c->get(AgentArtifactRegistry::class)->bindToCurrentParentLifetime($f->parent, $f->artifact);
        $this->assertSame(['status' => 'cancellation_requested', 'agent_id' => $f->agentId], $this->execute($f->parent, ['agent_id' => $f->agentId]));
        $this->assertCount(1, $transport->getSent());
    }

    public function testToolIsMainOnlyAndRequiresExactlyOneNonblankHandle(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c, [AgentCancelTool::NAME]);
        $resolver = $c->get(ToolSetResolverInterface::class);
        $this->assertContains(AgentCancelTool::NAME, $resolver->resolve('current', runId: $f->parent)->allowListNames);
        $this->assertNotContains(AgentCancelTool::NAME, $resolver->resolve('current', runId: $f->child)->allowListNames);

        $missing = $this->execute($f->parent, []);
        $this->assertIsString($missing);
        $this->assertStringContainsString('agent_id', $missing);
        foreach ([['agent_id' => ' '], ['agent_id' => $f->artifact], ['agent_id' => $f->child]] as $arguments) {
            $this->assertInstanceOf(ConstraintViolationListInterface::class, $this->execute($f->parent, $arguments));
        }

        // A child's model call is refused before the handler: the child is not offered the tool.
        $refusal = $this->execute($f->child, ['agent_id' => $f->agentId]);
        $this->assertInstanceOf(ToolExecutionRefusal::class, $refusal);
        $this->assertStringStartsWith('Tool "agent_cancel" is not among the tools offered to this run.', $refusal->result);

        // The handler refuses a child on its own too, for a call outside a model step.
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('requires an active main run');
        $this->execute($f->child, ['agent_id' => $f->agentId], null);
    }

    public function testRefusesTerminalForeignAndPriorLifetimeTargetsWithoutDispatching(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $foreign = new SubmissionFixture($c);
        $transport = $c->get('messenger.transport.run_control');
        $transport->reset();
        // Handles are parent-local: another parent's child is unknown here.
        if ($foreign->agentId !== $f->agentId) {
            $this->assertRefused($f->parent, $foreign->agentId, \sprintf('Unknown agent_id "%s" in the current parent session.', $foreign->agentId));
        }
        $this->assertRefused($f->parent, 'otter-0001', 'Unknown agent_id "otter-0001"');

        $f->status($f->child, RunStatus::Completed);
        $this->assertRefused($f->parent, $f->agentId, 'requires an active child');

        $f->status($f->child, RunStatus::Running);
        $c->get(AgentArtifactRegistry::class)->beginParentLifetime($f->parent);
        $this->assertRefused($f->parent, $f->agentId, 'Unknown direct child');
        $this->assertSame([], $transport->getSent());
    }

    private function assertRefused(string $parent, string $agentId, string $message): void
    {
        try {
            $this->execute($parent, ['agent_id' => $agentId]);
            $this->fail('Expected cancellation to be refused.');
        } catch (ToolCallException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /** @param array<string, string> $arguments */
    private function execute(string $runId, array $arguments, ?string $stepId = 'step'): mixed
    {
        $c = self::getContainer();
        $toolbox = new FaultTolerantToolbox($c->get(ToolboxInterface::class));
        $context = new ToolContext($runId, 1, 'cancel-child', AgentCancelTool::NAME, new NullCancellationToken(), null, stepId: $stepId);

        return $c->get(StackToolExecutionContextAccessor::class)->with($context, static fn () => $toolbox->execute(new ToolCall('cancel-child', AgentCancelTool::NAME, $arguments))->getResult());
    }
}
