<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Session;

use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\CommandMailboxPolicy;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\ToolCallResultHandler;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Domain\Run\PendingHumanInputRequestDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ExtensionMessageConsumptionPolicyTest extends IsolatedKernelTestCase
{
    public function testOnlyTheLastAnswerReleasesMailInArrivalOrder(): void
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession();
        $commands = $c->get(ApplyCommandHandler::class);
        $advance = $c->get(AdvanceRunHandler::class);
        $store = $c->get(CommandStoreInterface::class);
        $state = new RunState($run, RunStatus::Running);
        $peer = $this->followUp($run, 'peer');
        $state = $this->commit($state, $commands->handle($peer, $state));

        // Mail admitted before the interrupt must also respect the wait at consumption.
        $choice = ['question_id' => 'choice', 'prompt' => 'Pick one', 'ui_kind' => 'choice', 'choices' => [['label' => 'A'], ['label' => 'B']]];
        $other = ['question_id' => 'other', 'prompt' => 'Anything else?'];
        $waiting = $state->with(['status' => RunStatus::WaitingHuman, 'lastSeq' => 3, 'pendingHumanInputRequests' => [
            PendingHumanInputRequestDTO::modelTurnFromInterruptPayload($choice), PendingHumanInputRequestDTO::modelTurnFromInterruptPayload($other),
        ]]);
        $state = $this->commit($state, new HandlerResult($waiting, [new RunEvent($run, 2, 0, 'waiting_human', $choice), new RunEvent($run, 3, 0, 'waiting_human', $other)]));
        $notice = $commands->handle($this->followUp($run, 'worker finished'), $state);
        $this->assertNull($c->get(RuntimeEventMapper::class)->toRuntimeEvent($notice->events[0]));
        $state = $this->commit($state, $notice);
        $this->assertSame($waiting->pendingHumanInputRequests, $state->pendingHumanInputRequests);
        $this->assertEquals(new HandlerResult(), $commands->handle($peer, $state));
        $boundary = $this->advanceFrom($notice);
        $this->assertEquals(new HandlerResult(), $advance->handle($boundary, $state));
        $this->assertSame(['peer', 'worker finished'], $store->pendingKeys($run));
        $this->assertReplayMatches($state);

        $answer = new ApplyCommand($run, 0, 'answer', 1, 'answer', CoreCommandKind::HumanResponse, ['question_id' => 'choice', 'answer' => 'B']);
        $answered = $commands->handle($answer, $state);
        $this->assertSame('B', $answered->events[0]->payload['answer']);
        $state = $this->commit($state, $answered);
        $this->assertSame([$waiting->pendingHumanInputRequests[1]], $state->pendingHumanInputRequests);
        $this->assertEquals(new HandlerResult(), $advance->handle($boundary, $state));
        $this->assertEquals(new HandlerResult(), $commands->handle($answer, $state));

        $dismissed = $commands->handle(new ApplyCommand($run, 0, 'dismiss', 1, 'dismiss', CoreCommandKind::HumanResponse, ['question_id' => 'other', 'answer' => 'Cancelled by user']), $state);
        $state = $this->commit($state, $dismissed);
        $this->assertSame(RunStatus::Running, $state->status);
        $this->assertSame([], $state->pendingHumanInputRequests);
        $drain = $advance->handle($this->advanceFrom($dismissed), $state);
        $this->assertCount(1, $drain->effects);
        $this->assertInstanceOf(ExecuteLlmStepReference::class, $drain->effects[0]);
        $state = $this->commit($state, $drain);
        $this->assertSame([], $store->pendingKeys($run));
        $this->assertCount(4, $state->messages);
        $this->assertSame('peer', $state->messages[2]->content[0]['text']);
        $this->assertSame('worker finished', $state->messages[3]->content[0]['text']);
        $this->assertSame('hatfield-360', $state->messages[3]->metadata['extension_message']['source']);
        $this->assertEquals(new HandlerResult(), $advance->handle($boundary, $state));
        $this->assertReplayMatches($state);
    }

    public function testMailWaitsForApprovalAndThenForTheResumedToolResult(): void
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession();
        $commands = $c->get(ApplyCommandHandler::class);
        $tools = $c->get(ToolCallResultHandler::class);
        $advance = $c->get(AdvanceRunHandler::class);
        $call = new ExecuteToolCall($run, 1, 'step', 1, 'invoke', 'call', 'read', ['path' => 'example'], 0);
        TestToolBatchRegistration::register($c->get(ToolBatchCollector::class), $c->get(ToolBatchStoreInterface::class), $run, 1, 'step', [$call]);
        $state = new RunState($run, RunStatus::Running, turnNo: 1, pendingToolCalls: ['call' => false], activeStepId: 'step');
        $request = PendingHumanInputRequestDTO::toolCallFromPayload(
            ['question_id' => 'approval', 'prompt' => 'Allow?', 'ui_kind' => 'approval'],
            ['run_id' => $run, 'turn_no' => 1, 'step_id' => 'step', 'tool_call_id' => 'call'],
        );
        $suspend = new ToolCallResult($run, 1, 'step', 1, 'suspend', 'call', 0, pendingHumanInput: $request);
        $state = $this->commit($state, $tools->handle($suspend, $state));
        $mail = $commands->handle($this->followUp($run, 'notice'), $state);
        $state = $this->commit($state, $mail);
        $this->assertTrue($c->get(CommandMailboxPolicy::class)->applyPendingTurnStartCommands($state)->deferred);
        $this->assertEquals(new HandlerResult(), $advance->handle($this->advanceFrom($mail), $state));
        $approval = new ApplyCommand($run, 1, 'approve', 1, 'approve', CoreCommandKind::HumanResponse, ['question_id' => 'approval', 'answer' => 'Allow']);
        $resumed = $commands->handle($approval, $state);
        $this->assertSame('Allow', $resumed->postCommitEffects[0]->humanInputAnswer->answer);
        $state = $this->commit($state, $resumed);
        $this->assertEquals(new HandlerResult(), $advance->handle($this->advanceFrom($mail), $state));
        $done = $tools->handle(new ToolCallResult($run, 1, 'step', 1, 'done', 'call', 0, ['tool_name' => 'read', 'content' => [['type' => 'text', 'text' => 'result']]]), $state);
        $state = $this->commit($state, $done);
        $state = $this->commit($state, $advance->handle($this->advanceFrom($done), $state));
        $this->assertSame(['tool', 'user'], array_column($state->messages, 'role'));
        $this->assertSame('notice', $state->messages[1]->content[0]['text']);
        $this->assertSame([], $c->get(CommandStoreInterface::class)->pendingKeys($run));
    }

    #[TestWith([RunStatus::WaitingHuman, true])]
    #[TestWith([RunStatus::WaitingHuman, false])]
    #[TestWith([RunStatus::Running, true])]
    public function testEitherWaitSignalDefersMailButNotDeliberateFollowUp(RunStatus $status, bool $pending): void
    {
        $c = self::getContainer();
        $run = $c->get(HatfieldSessionStore::class)->createSession();
        $state = new RunState($run, $status, pendingHumanInputRequests: $pending ? [PendingHumanInputRequestDTO::modelTurnFromInterruptPayload(['question_id' => 'q'])] : []);
        $commands = $c->get(ApplyCommandHandler::class);
        $advance = $c->get(AdvanceRunHandler::class);
        $state = $this->commit($state, $commands->handle($this->followUp($run, 'mail'), $state));
        $boundary = new AdvanceRun($run, 0, 'boundary', 1, 'boundary');
        $this->assertEquals(new HandlerResult(), $advance->handle($boundary, $state));
        $state = $this->commit($state, $commands->handle($this->followUp($run, 'human', false), $state));
        $state = $this->commit($state, $advance->handle($boundary, $state));
        $this->assertSame(RunStatus::Running, $state->status);
        $this->assertSame([], $state->pendingHumanInputRequests);
        $this->assertSame('human', $state->messages[0]->content[0]['text']);
        $this->assertSame(['mail'], $c->get(CommandStoreInterface::class)->pendingKeys($run));
    }

    private function followUp(string $run, string $text, bool $automatic = true): ApplyCommand
    {
        return new ApplyCommand($run, 0, $text, 1, $text, CoreCommandKind::FollowUp, ['message' => [
            'role' => 'user', 'content' => [['type' => 'text', 'text' => $text]],
            'metadata' => $automatic ? ['extension_message' => ['source' => 'hatfield-360', 'label' => $text]] : [],
        ]]);
    }

    private function advanceFrom(HandlerResult $result): AdvanceRun
    {
        $dispatch = array_find($result->postCommitActions, static fn (object $action): bool => $action instanceof DispatchCoordinationMessageDTO);
        $this->assertInstanceOf(DispatchCoordinationMessageDTO::class, $dispatch);
        $this->assertInstanceOf(AdvanceRun::class, $dispatch->message);

        return $dispatch->message;
    }

    private function commit(RunState $state, HandlerResult $result): RunState
    {
        $c = self::getContainer();
        $this->assertNotNull($result->nextState);
        $c->get(PreparedTransitionEventStoreInterface::class)->appendTransition($result->events, ['run_id' => $state->runId, 'predecessor_seq' => $state->lastSeq, 'actions' => $result->postCommitActions]);
        $c->get(PendingTransitionRecovery::class)->recover($state->runId);

        return $result->nextState;
    }

    private function assertReplayMatches(RunState $state): void
    {
        $c = self::getContainer();
        $events = $c->get(PreparedTransitionEventStoreInterface::class)->allFor($state->runId);
        $replayed = $c->get(RunStateReducer::class)->replay(RunState::queued($state->runId), $events);
        $this->assertSame($state->status, $replayed->status);
        $this->assertSame($state->turnNo, $replayed->turnNo);
        $this->assertEquals($state->pendingHumanInputRequests, $replayed->pendingHumanInputRequests);
        $this->assertEquals($state->messages, $replayed->messages);
    }
}
