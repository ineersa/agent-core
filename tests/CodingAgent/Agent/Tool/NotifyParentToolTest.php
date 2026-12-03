<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Tool;

use Ineersa\AgentCore\Application\Handler\ExecuteToolCallWorker;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\AgentToolPolicyResolver;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\AcceptSubmissionDTO;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\CompleteSubmissionDTO;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\DeliverSubmissionDTO;
use Ineersa\CodingAgent\Application\AgentCommunication\SubmissionReceiptRepository;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\History\HistoryPromptTextExtractor;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use PHPUnit\Framework\Assert;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class NotifyParentToolTest extends IsolatedKernelTestCase
{
    public function testConfiguredNoticeReachesParentWithoutSettlingTheChildWait(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $transport = $c->get('messenger.transport.run_control');
        $transport->reset();
        $state = $f->childState;
        $target = $f->parentState;
        $call = new ExecuteToolCall($state->runId, 1, 'step', 1, 'source-execution', 'notice', 'notify_parent', ['text' => 'Important guidance'], 0, toolsRef: 'current');
        TestToolBatchRegistration::register($c->get(ToolBatchCollector::class), $c->get(ToolBatchStoreInterface::class), $state->runId, 1, 'step', [$call]);
        // The producer seals intent only. The executing tool creates its own
        // deferred outcome, then the worker publishes its existing registration.
        $executionBus = $c->get('agent.execution.bus');
        $sealed = $executionBus->dispatch($call);
        Assert::assertNull($c->get(DeferredToolCompletionRepositoryInterface::class)->statusForRunAndToolCall($state->runId, $call->toolCallId));
        $handled = $executionBus->dispatch($sealed, [new ReceivedStamp('tool')]);
        Assert::assertNotNull($handled->last(HandledStamp::class));
        Assert::assertNull($handled->last(HandledStamp::class)->getResult());
        $sent = $transport->getSent();
        Assert::assertCount(1, $sent);
        $accept = $sent[0]->getMessage();
        Assert::assertInstanceOf(AcceptSubmissionDTO::class, $accept);
        $active = $c->get(ActiveRunContextInterface::class);
        $active->loadRecovered($state);
        $bus = $c->get('agent.command.bus');
        $bus->dispatch($accept, [new ReceivedStamp('run_control')]);
        Assert::assertNotNull($c->get(SubmissionReceiptRepository::class)->receipt($state->runId, $accept->identity));
        $sent = $transport->getSent();
        $messages = array_map(static fn ($envelope) => $envelope->getMessage(), $sent);
        $completion = array_find($messages, static fn (object $message): bool => $message instanceof CompleteSubmissionDTO);
        $delivery = array_find($messages, static fn (object $message): bool => $message instanceof DeliverSubmissionDTO);
        Assert::assertInstanceOf(CompleteSubmissionDTO::class, $completion);
        Assert::assertInstanceOf(DeliverSubmissionDTO::class, $delivery);
        Assert::assertSame('source_accepted', $completion->completion->structuredContent['status']);
        Assert::assertSame([['type' => 'text', 'text' => 'Submission persisted at source. This does not confirm receiver delivery or attention.']], $completion->completion->content);
        Assert::assertNull($completion->completion->details);
        Assert::assertStringContainsString('does not confirm receiver delivery or attention', $completion->completion->structuredContent['message']);
        $bus->dispatch($completion, [new ReceivedStamp('run_control')]);
        Assert::assertSame(DeferredToolCompletionStatusEnum::Completed, $c->get(DeferredToolCompletionRepositoryInterface::class)->status($accept->identity));
        $active->loadRecovered($target);
        $bus->dispatch($delivery, [new ReceivedStamp('run_control')]);
        $admitted = $active->requireLoaded($target->runId);
        Assert::assertSame($target->pendingToolCalls, $admitted->pendingToolCalls);
        Assert::assertSame($target->messages, $admitted->messages);
        $bus->dispatch(new AdvanceRun($target->runId, 1, 'blocked', 1, 'blocked'), [new ReceivedStamp('run_control')]);
        Assert::assertSame($admitted->messages, $active->requireLoaded($target->runId)->messages);
        // Represent completion of the recipient's unrelated tools. The next real
        // owner boundary, not recipient admission, appends the authored message.
        $active->loadRecovered($admitted->with(['pendingToolCalls' => [], 'activeStepId' => null]));
        $bus->dispatch(new AdvanceRun($target->runId, 1, 'safe', 1, 'safe'), [new ReceivedStamp('run_control')]);
        $applied = $active->requireLoaded($target->runId);
        $message = $applied->messages[array_key_last($applied->messages)];
        Assert::assertSame('agent_communication', $message->role);
        Assert::assertStringContainsString('Important guidance', $message->content[0]['text']);
        Assert::assertSame($accept->identity, $message->metadata['agent_communication']['identity']);
        Assert::assertStringContainsString('child (informational notice)', $message->content[0]['text']);
        $notifications = [];
        $mapper = $c->get(RuntimeEventMapper::class);
        foreach ($c->get(EventStoreInterface::class)->allFor($target->runId) as $event) {
            if ($accept->identity !== ($event->payload['idempotency_key'] ?? null)) {
                continue;
            }
            Assert::assertSame('', HistoryPromptTextExtractor::extract($event->type, $event->payload));
            $runtime = $mapper->toRuntimeEvent($event);
            if (null === $runtime) {
                continue;
            }
            Assert::assertNotContains($runtime->type, [RuntimeEventTypeEnum::UserMessageSubmitted->value, RuntimeEventTypeEnum::UserMessageQueued->value]);
            if (RuntimeEventTypeEnum::ModelNotification->value === $runtime->type) {
                $notifications[] = $runtime;
            }
        }
        Assert::assertCount(1, $notifications);
        Assert::assertSame($message->content[0]['text'], $notifications[0]->payload['text']);
        Assert::assertSame($accept->identity, $notifications[0]->payload['id']);
        Assert::assertSame('notify_parent', $notifications[0]->payload['kind']);
    }

    public function testSchemaDoesNotExposeDestinationOrControlOptions(): void
    {
        $tools = self::getContainer()->get(ToolboxInterface::class)->getTools();
        $tool = array_find($tools, static fn ($tool): bool => 'notify_parent' === $tool->getName());
        Assert::assertNotNull($tool);
        Assert::assertSame(['text'], array_keys($tool->getParameters()['properties']));
        Assert::assertSame(['text'], $tool->getParameters()['required']);
        Assert::assertArrayNotHasKey('pattern', $tool->getParameters()['properties']['text']);
    }

    public function testExplicitChildAllowlistDeniesNoticeBeforeNativeSubmission(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c, ['read']);
        Assert::assertNotContains('notify_parent', $c->get(ToolSetResolverInterface::class)->resolve('current', runId: $f->child)->toolNames);
        $call = new ExecuteToolCall($f->child, 1, 'step', 1, 'denied', 'notice', 'notify_parent', ['text' => 'Important guidance'], 0, toolsRef: 'current');
        $result = ($c->get(ExecuteToolCallWorker::class))($call);
        Assert::assertNotNull($result);
        Assert::assertTrue($result->isError);
        Assert::assertNull($c->get(DeferredToolCompletionRepositoryInterface::class)->statusForRunAndToolCall($f->child, 'notice'));
    }

    public function testInheritAllAndExplicitPolicyCannotOverrideExclusionsOrEnableNestedLaunches(): void
    {
        $c = self::getContainer();
        $f = new SubmissionFixture($c);
        $registry = $c->get(ToolRegistryInterface::class);
        $registry->setExcludedToolNames(['notify_parent']);
        try {
            $resolver = $c->get(AgentToolPolicyResolver::class);
            foreach ([null, ['notify_parent', 'agent_steer', 'subagent', 'fork', 'agent_resume', 'read']] as $tools) {
                $policy = $resolver->resolve(new AgentDefinitionDTO('probe', 'probe', $tools), $f->parent);
                // Explicit policy retains authored names; actual registry visibility
                // and per-run intersection must still win over that request.
                $effective = array_intersect($policy['tools'], $registry->activeToolNames());
                foreach (['notify_parent', 'agent_steer', 'subagent', 'fork', 'agent_resume'] as $forbidden) {
                    Assert::assertNotContains($forbidden, $effective);
                }
            }
            Assert::assertNotContains('notify_parent', $c->get(ToolSetResolverInterface::class)->resolve('current', runId: $f->child)->toolNames);
        } finally {
            $registry->setExcludedToolNames([]);
        }
    }
}
