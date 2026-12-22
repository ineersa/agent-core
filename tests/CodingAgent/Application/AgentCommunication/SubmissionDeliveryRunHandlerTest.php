<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\AgentCommunication;

use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentOperationDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\AcceptSubmissionDTO;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\DeliverSubmissionDTO;
use Ineersa\CodingAgent\Application\AgentCommunication\SubmissionDeliveryPolicy;
use Ineersa\CodingAgent\Application\AgentCommunication\SubmissionDeliveryRunHandler;
use Ineersa\CodingAgent\Application\AgentCommunication\SubmissionReceiptRepository;
use Ineersa\CodingAgent\Application\AgentCommunication\SubmissionRunHandler;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\Repair\SessionRepairServiceInterface;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\SerializerInterface;

final class SubmissionDeliveryRunHandlerTest extends IsolatedKernelTestCase
{
    public static function parentCompletionBoundaries(): iterable
    {
        yield 'before recipient admission' => [true];
        yield 'after queueing, before consumption' => [false];
    }

    #[DataProvider('parentCompletionBoundaries')]
    public function testAcceptedSteeringSurvivesNormalParentCompletion(bool $beforeAdmission): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $c->get(DeferredSubagentBatchRepository::class)->markBackgrounded($f->lifecycle, new \DateTimeImmutable());
        $delivery = $this->accept($f);
        if ($beforeAdmission) {
            $f->status($f->parent, RunStatus::Completed);
        }
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $f->childState);
        Assert::assertSame('agent_command_queued', $result->events[0]->type);
        Assert::assertCount(1, $result->postCommitActions); // enqueue only, never wake the parent
        $this->commit($f->childState, $result);
        $f->status($f->parent, RunStatus::Completed);
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($result->nextState->with(['pendingToolCalls' => [], 'activeStepId' => null]));
        Assert::assertSame('agent_command_applied', $boundary->eventSpecs[0]['type']);
        Assert::assertSame('agent_communication', $boundary->state->messages[array_key_last($boundary->state->messages)]->role);
        Assert::assertStringContainsString('Important guidance', $boundary->eventSpecs[0]['payload']['text']);
        Assert::assertSame(RunStatus::Running, $boundary->state->status);
    }

    public function testFullSharedMailboxRejectsNoticeWithoutEnqueueOrWakeAndKeepsDecision(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $c->get(DeferredSubagentBatchRepository::class)->markBackgrounded($f->lifecycle, new \DateTimeImmutable());
        $f->status($f->parent, RunStatus::Completed);
        $delivery = $this->accept($f, true);
        $state = $f->parentState->with(['lastSeq' => 3, 'status' => RunStatus::Completed, 'pendingToolCalls' => [], 'activeStepId' => null]);
        $mailbox = $c->get(CommandStoreInterface::class);
        for ($i = 0; $i < 100; ++$i) {
            $mailbox->enqueue(new PendingCommand($f->parent, CoreCommandKind::AppendMessage, 'existing-'.$i, []));
        }
        $handler = $c->get(SubmissionDeliveryRunHandler::class);
        $result = $handler->handle($delivery, $state);
        Assert::assertSame('agent_command_rejected', $result->events[0]->type);
        Assert::assertSame('Pending command mailbox cap (100) exceeded for run.', $result->events[0]->payload['reason']);
        Assert::assertSame($delivery->identity, $result->events[0]->payload['agent_communication']['identity']);
        Assert::assertSame([], $result->postCommitActions);
        Assert::assertSame([], $result->effects);
        Assert::assertSame([], $result->postCommitEffects);
        Assert::assertSame(100, $mailbox->countPending($f->parent));
        Assert::assertFalse($mailbox->has($f->parent, $delivery->identity));
        $this->commit($state, $result);
        $mailbox->markApplied($f->parent, 'existing-0');
        $duplicate = $handler->handle($delivery, $result->nextState);
        Assert::assertNull($duplicate->nextState);
        Assert::assertSame([], $duplicate->events);
        Assert::assertSame([], $duplicate->postCommitActions);
        Assert::assertSame(99, $mailbox->countPending($f->parent));
    }

    public function testAuthoredMessageCanUseTheLastSharedMailboxSlot(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f);
        $mailbox = $c->get(CommandStoreInterface::class);
        for ($i = 0; $i < 99; ++$i) {
            $mailbox->enqueue(new PendingCommand($f->child, CoreCommandKind::AppendMessage, 'existing-'.$i, []));
        }
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $f->childState);
        Assert::assertSame('agent_command_queued', $result->events[0]->type);
        $this->commit($f->childState, $result);
        Assert::assertSame(100, $mailbox->countPending($f->child));
        Assert::assertTrue($mailbox->has($f->child, $delivery->identity));
    }

    public function testDeliveryAndSourceDuplicatesRemainNoOpsAfterMailboxConsumptionAndIndexRebuild(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f);
        $handler = $c->get(SubmissionDeliveryRunHandler::class);
        $result = $handler->handle($delivery, $f->childState);
        Assert::assertCount(1, $result->events);
        Assert::assertNull($c->get(RuntimeEventMapper::class)->toRuntimeEvent($result->events[0]));
        $this->commit($f->childState, $result);
        $state = $result->nextState;
        Assert::assertSame($f->childState->pendingToolCalls, $state->pendingToolCalls);
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($state);
        Assert::assertSame('agent_communication', $boundary->state->messages[array_key_last($boundary->state->messages)]->role);
        Assert::assertStringContainsString('not a human request or runtime control', $boundary->eventSpecs[0]['payload']['text']);
        $advance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->child, 1, 'boundary', 1, 'boundary'), $state->with(['pendingToolCalls' => [], 'activeStepId' => null]));
        $this->commit($state, $advance);
        Assert::assertSame([], $c->get(CommandStoreInterface::class)->pending($f->child));
        $source = $c->get(RunHistorySourceProviderInterface::class)->historySource($f->child);
        (new Filesystem())->remove(\dirname($source->path).'/history-index.sqlite');
        Assert::assertSame([], $handler->handle($delivery, $advance->nextState)->events);
        $duplicate = $c->get(SubmissionRunHandler::class)->handle(new AcceptSubmissionDTO($f->parent, $delivery->identity), $f->parentState);
        Assert::assertSame([], $duplicate->events);
        Assert::assertSame([], $handler->handle($duplicate->postCommitEffects[1], $advance->nextState)->events);
    }

    public function testForeignRecipientCannotUseCanonicalSourceReceipt(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f);
        $this->expectException(\RuntimeException::class);
        $c->get(SubmissionDeliveryRunHandler::class)->handle(new DeliverSubmissionDTO($f->parent, $delivery->sourceRunId, $delivery->identity), $f->parentState);
    }

    public function testAdmissionDoesNotReplaceAnInFlightProviderOperation(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f);
        $state = $f->childState->with(['pendingToolCalls' => [], 'currentOperation' => new CurrentOperationDTO(1, 'provider-step', 1, 'provider-key')]);
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $state);
        Assert::assertSame($state->currentOperation, $result->nextState->currentOperation);
        Assert::assertSame($state->messages, $result->nextState->messages);
        Assert::assertSame([], $result->effects);
        Assert::assertCount(1, $result->postCommitActions);
    }

    public function testLaterResumeFencesAlreadyAcceptedSteeringAtApplication(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f);
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $f->childState);
        $this->commit($f->childState, $result);
        $c->get(DeferredSubagentBatchRepository::class)->reserveBatch('later-resume', $f->parent, 1, 'resume', 0, new \DateTimeImmutable('+1 hour'), new DeferredSubagentBatchChildIntentDTO($f->child, $f->artifact, 'scout', 'new task', 'model', 'medium', resumeAfterSequence: 1));
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($result->nextState);
        Assert::assertSame('agent_command_rejected', $boundary->eventSpecs[0]['type']);
        Assert::assertSame($result->nextState->messages, $boundary->state->messages);
    }

    public function testHumanWaitAndCompactionDeferWithoutLosingTheOriginalContinuation(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $f->status($f->child, RunStatus::Compacting);
        $delivery = $this->accept($f);
        $state = $f->childState->with(['status' => RunStatus::Compacting]);
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $state);
        Assert::assertCount(1, $result->postCommitActions); // enqueue only, no advance
        $this->commit($state, $result);
        $mailbox = $c->get(CommandMailboxPolicy::class);
        $compacting = $mailbox->applyPendingTurnStartCommands($result->nextState);
        Assert::assertSame([], $compacting->eventSpecs);
        Assert::assertEquals($result->nextState, $compacting->state);
        $waiting = $result->nextState->with(['status' => RunStatus::WaitingHuman, 'pendingHumanInputRequests' => ['approval' => ['request_id' => 'exact-request']]]);
        $human = $mailbox->applyPendingTurnStartCommands($waiting);
        Assert::assertSame([], $human->eventSpecs);
        Assert::assertSame($waiting->pendingHumanInputRequests, $human->state->pendingHumanInputRequests);
        $humanAdvance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->child, 1, 'human-boundary', 1, 'human-boundary'), $waiting->with(['pendingToolCalls' => []]));
        Assert::assertSame([], $humanAdvance->events);
        Assert::assertSame([], $humanAdvance->effects);
        Assert::assertCount(1, $c->get(CommandStoreInterface::class)->pending($f->child));
        $ready = $mailbox->applyPendingTurnStartCommands($waiting->with(['status' => RunStatus::Running, 'pendingHumanInputRequests' => []]));
        Assert::assertSame('agent_command_applied', $ready->eventSpecs[0]['type']);
    }

    public function testForegroundNoticeSurvivesNormalChildFinishWithoutResolvingItsParentCall(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f, true);
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $f->parentState);
        Assert::assertSame($f->parentState->pendingToolCalls, $result->nextState->pendingToolCalls);
        Assert::assertCount(1, $result->postCommitActions);
        $this->commit($f->parentState, $result);
        $f->status($f->child, RunStatus::Completed);
        $batches = $c->get(DeferredSubagentBatchRepository::class);
        $batch = $batches->findByLifecycleId($f->lifecycle);
        Assert::assertNotNull($batch);
        $batches->markTerminalCompletionEnqueued($f->lifecycle, new \DateTimeImmutable(), $batch->projectionVersion);
        $advance = $c->get(AdvanceRunHandler::class)->handle(new AdvanceRun($f->parent, 1, 'blocked', 1, 'blocked'), $result->nextState);
        Assert::assertSame([], $advance->events);
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($result->nextState->with(['pendingToolCalls' => []]));
        Assert::assertSame('agent_command_applied', $boundary->eventSpecs[0]['type']);
    }

    public function testCompletedMainWakeIsRevalidatedBeforeAdvancement(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $batches = $c->get(DeferredSubagentBatchRepository::class);
        $batches->markBackgrounded($f->lifecycle, new \DateTimeImmutable());
        $f->status($f->parent, RunStatus::Completed);
        $delivery = $this->accept($f, true);
        foreach (['spawn', 'steer'] as $index => $call) {
            $result = new ToolCallResult($f->parent, 1, 'step', 1, 'key-'.$call, $call, $index, ['content' => [['type' => 'text', 'text' => 'done']]], false);
            $f->append($f->parent, 4 + $index, 1, 'tool_execution_end', $c->get(ToolExecutionEndPayloadCodec::class)->toEventPayload($result));
        }
        $f->append($f->parent, 6, 1, 'tool_batch_committed');
        $f->append($f->parent, 7, 1, 'agent_end', ['reason' => 'completed']);
        $state = $f->parentState->with(['lastSeq' => 7, 'status' => RunStatus::Completed, 'pendingToolCalls' => [], 'activeStepId' => null]);
        foreach ([RunStatus::Cancelled, RunStatus::Failed] as $status) {
            $terminal = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $state->with(['status' => $status]));
            Assert::assertSame([], $terminal->postCommitActions);
            Assert::assertSame('agent_command_rejected', $terminal->events[0]->type);
        }
        $result = $c->get(SubmissionDeliveryRunHandler::class)->handle($delivery, $state);
        Assert::assertCount(2, $result->postCommitActions);
        // Persist only admission here; inspect the captured wake without dispatching it.
        $queued = new HandlerResult($result->nextState, $result->events, postCommitActions: [$result->postCommitActions[0]]);
        $this->commit($state, $queued);
        $c->get(ActiveRunContextInterface::class)->loadRecovered($queued->nextState);
        $repair = $c->get(SessionRepairServiceInterface::class);
        $owner = $c->get('messenger.transport.run_control');
        $owner->reset();
        Assert::assertSame(1, $repair->repair($f->parent, true, 'lost-notice-wake')->activeOperationsRedriven);
        $wake = $owner->getSent()[0]->getMessage();
        Assert::assertInstanceOf(AdvanceRun::class, $wake);
        $allowed = $c->get(AdvanceRunHandler::class)->handle($wake, $result->nextState);
        Assert::assertSame(RunStatus::Running, $allowed->nextState->status);
        $f->status($f->child, RunStatus::Completed);
        Assert::assertSame(0, $repair->repair($f->parent, true, 'stale-notice')->activeOperationsRedriven);
        Assert::assertCount(1, $owner->getSent());
        $refused = $c->get(AdvanceRunHandler::class)->handle($wake, $result->nextState);
        Assert::assertSame(RunStatus::Completed, $refused->nextState->status);
        Assert::assertSame([], $refused->effects);
        Assert::assertSame('agent_command_rejected', $refused->events[0]->type);
    }

    public function testTerminalChildCannotReceiveSteeringAndHistoryDiscardRetiresAcceptedGuidance(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f);
        $handler = $c->get(SubmissionDeliveryRunHandler::class);
        $terminal = $handler->handle($delivery, $f->childState->with(['status' => RunStatus::Completed]));
        Assert::assertSame('agent_command_rejected', $terminal->events[0]->type);
        Assert::assertSame([], $terminal->postCommitActions);
        $result = $handler->handle($delivery, $f->childState);
        $this->commit($f->childState, $result);
        $f->append($f->parent, 5, 0, 'history_position_set', ['position_turn_no' => 0, 'reason' => 'history_select']);
        $boundary = $c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($result->nextState);
        Assert::assertSame('agent_command_rejected', $boundary->eventSpecs[0]['type']);
        Assert::assertSame($result->nextState->messages, $boundary->state->messages);
    }

    public static function unreadableAgentIds(): iterable
    {
        foreach (['missing entry' => false, 'corrupt registry' => true] as $fault => $corrupt) {
            yield $fault.', admitted' => [$corrupt, false];
            yield $fault.', rejected' => [$corrupt, true];
        }
    }

    #[DataProvider('unreadableAgentIds')]
    public function testAuthenticatedNoticeStillReachesItsParentWhenTheAgentIdIsUnavailable(bool $corrupt, bool $fullMailbox): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $delivery = $this->accept($f, true);
        $path = $c->get(SessionAgentArtifactPathResolver::class)->registryPath($f->parent);
        $this->assertStringStartsWith(realpath(getcwd()).\DIRECTORY_SEPARATOR, realpath($path));
        $this->assertFalse(is_link($path));
        $corrupt ? file_put_contents($path, 'corrupt') : unlink($path);
        $mailbox = $c->get(CommandStoreInterface::class);
        for ($i = 0; $fullMailbox && $i < 100; ++$i) {
            $mailbox->enqueue(new PendingCommand($f->parent, CoreCommandKind::AppendMessage, 'existing-'.$i, []));
        }
        $logger = new TestLogger();
        $handler = new SubmissionDeliveryRunHandler(
            $c->get(SubmissionReceiptRepository::class), $c->get(SubmissionDeliveryPolicy::class), $c->get(RunHistorySourceProviderInterface::class),
            $c->get(EventFactory::class), $c->get(SerializerInterface::class), $c->get(ApplyCommandHandler::class), $c->get(AgentArtifactRegistry::class), $logger,
        );

        $result = $handler->handle($delivery, $f->parentState);

        // Only the label is dropped: attribution, routing and refusal are unchanged.
        $provenance = $result->events[0]->payload['agent_communication'];
        Assert::assertSame(['identity' => $delivery->identity, 'source_run_id' => $f->child, 'tool_name' => 'notify_parent', 'lifecycle_id' => $f->lifecycle], $provenance);
        if ($fullMailbox) {
            Assert::assertSame('agent_command_rejected', $result->events[0]->type);
            Assert::assertSame([], $result->postCommitActions);
        } else {
            Assert::assertSame('agent_command_queued', $result->events[0]->type);
            $message = $result->postCommitActions[0]->command->payload['message'];
            Assert::assertStringStartsWith(\sprintf('Agent message from child (informational notice), activity %s. ', $f->lifecycle), $message['content'][0]['text']);
            Assert::assertSame($provenance, $message['metadata']['agent_communication']);
        }
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record['level']));
        Assert::assertCount(1, $warnings);
        Assert::assertSame('agent_communication.notice_agent_id_unavailable', $warnings[0]['message']);
        Assert::assertSame($f->parent, $warnings[0]['context']['run_id']);
        Assert::assertSame($f->child, $warnings[0]['context']['source_run_id']);
        Assert::assertStringContainsString($corrupt ? 'Corrupt registry.json' : 'no agent artifact reservation', $warnings[0]['context']['error']);
    }

    private function accept(SubmissionFixture $f, bool $notice = false): DeliverSubmissionDTO
    {
        $receipt = $f->prepare($notice);
        $f->register($receipt);
        $state = $notice ? $f->childState : $f->parentState;
        $result = self::getContainer()->get(SubmissionRunHandler::class)->handle(new AcceptSubmissionDTO($state->runId, $receipt->identity), $state);
        $this->commit($state, $result);
        Assert::assertInstanceOf(DeliverSubmissionDTO::class, $result->postCommitEffects[1]);

        return $result->postCommitEffects[1];
    }

    private function commit(RunState $state, HandlerResult $result): void
    {
        $c = self::getContainer();
        PreparedEventStoreSeeder::commitBeforePublication($c, $state->runId, $state->lastSeq, $result->events, $result->postCommitActions);
        $c->get(PendingTransitionRecovery::class)->recover($state->runId);
    }
}
