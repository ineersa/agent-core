<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Extension\ExtensionToolHookEventSubscriber;
use Ineersa\CodingAgent\Extension\NoninteractiveChildRunProbe;
use Ineersa\CodingAgent\Tests\Support\CommandApprovalTestExtension;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class NoninteractiveChildRunProbeTest extends TestCase
{
    public function testDetectsNoninteractiveChildFromFirstEventWithoutReadingFullHistory(): void
    {
        $runId = 'child-run-1';
        $store = $this->createMock(EventStoreInterface::class);
        $store->expects($this->once())
            ->method('firstFor')
            ->with($runId)
            ->willReturn($this->runStarted($runId, 'agent_child', false));
        $store->expects($this->never())->method('allFor');

        $probe = new NoninteractiveChildRunProbe($store, AttributeSerializerValidatorTestFactory::denormalizer());

        $this->assertTrue($probe->isNoninteractiveChildRun($runId));
    }

    public function testReturnsFalseForMissingOrEmptyRunIds(): void
    {
        $store = new InMemoryEventStore();
        $probe = new NoninteractiveChildRunProbe($store, AttributeSerializerValidatorTestFactory::denormalizer());

        $this->assertFalse($probe->isNoninteractiveChildRun(null));
        $this->assertFalse($probe->isNoninteractiveChildRun(''));
        $this->assertFalse($probe->isNoninteractiveChildRun('missing-run'));
        $this->assertSame(1, $store->firstForCalls);
        $this->assertSame(0, $store->allForCalls);
    }

    public function testReturnsFalseForParentAndInteractiveChild(): void
    {
        $store = new InMemoryEventStore();
        $store->seed($this->runStarted('parent-run', 'parent', true));
        $store->seed($this->runStarted('interactive-child-run', 'agent_child', true));
        $probe = new NoninteractiveChildRunProbe($store, AttributeSerializerValidatorTestFactory::denormalizer());

        $this->assertFalse($probe->isNoninteractiveChildRun('parent-run'));
        $this->assertFalse($probe->isNoninteractiveChildRun('interactive-child-run'));
        $this->assertSame(2, $store->firstForCalls);
        $this->assertSame(0, $store->allForCalls);
    }

    public function testReturnsFalseWhenFirstEventIsNotRunStarted(): void
    {
        $runId = 'wrong-first-event';
        $store = new InMemoryEventStore();
        $store->seed(new RunEvent(
            runId: $runId,
            seq: 1,
            turnNo: 0,
            type: RunEventTypeEnum::AgentEnd->value,
            payload: [],
            createdAt: new \DateTimeImmutable(),
        ));
        $store->seed($this->runStarted($runId, 'agent_child', false, 2));
        $probe = new NoninteractiveChildRunProbe($store, AttributeSerializerValidatorTestFactory::denormalizer());

        $this->assertFalse($probe->isNoninteractiveChildRun($runId));
        $this->assertSame(1, $store->firstForCalls);
        $this->assertSame(0, $store->allForCalls);
    }

    public function testAnApprovalAHookAsksForInANoninteractiveChildRunIsRefused(): void
    {
        $store = new InMemoryEventStore();
        $store->seed($this->runStarted('child-run', 'agent_child', false));
        $hooks = new ExtensionHookRegistry();
        $hooks->addToolCallHook(new CommandApprovalTestExtension());
        $accessor = new StackToolExecutionContextAccessor();
        $subscriber = new ExtensionToolHookEventSubscriber(
            $hooks,
            '/tmp',
            $accessor,
            noninteractiveChildProbe: new NoninteractiveChildRunProbe($store, AttributeSerializerValidatorTestFactory::denormalizer()),
        );
        $call = new ToolCall('call-1', 'bash', ['command' => CommandApprovalTestExtension::COMMAND]);
        $event = new ToolCallRequested($call, new Tool(new ExecutionReference(self::class), 'bash', 'Fixture'));

        // The workers of a child inherit the channel of its parent, so the hook asks.
        $channel = getenv('HATFIELD_APPROVAL_CHANNEL');
        putenv('HATFIELD_APPROVAL_CHANNEL=controller');
        try {
            $accessor->with(new ToolContext(
                runId: 'child-run',
                turnNo: 1,
                toolCallId: 'call-1',
                toolName: 'bash',
                cancellationToken: new NullCancellationToken(),
                timeoutSeconds: 30,
                stepId: 'step-1',
            ), static function () use ($subscriber, $event): void {
                $subscriber->onToolCallRequested($event);
            });
        } finally {
            putenv('HATFIELD_APPROVAL_CHANNEL'.(false === $channel ? '' : '='.$channel));
        }

        $refusal = $event->getResult()?->getResult();
        $this->assertInstanceOf(ToolExecutionRefusal::class, $refusal);
        $this->assertIsArray($refusal->result);
        $this->assertSame('approval_denied_noninteractive_child', $refusal->result['reason']);
    }

    private function runStarted(string $runId, string $kind, bool $interactive, int $seq = 1): RunEvent
    {
        return new RunEvent(
            runId: $runId,
            seq: $seq,
            turnNo: 0,
            type: RunEventTypeEnum::RunStarted->value,
            payload: [
                'payload' => [
                    'metadata' => [
                        'session' => [
                            'kind' => $kind,
                            'interactive' => $interactive,
                            'parent_run_id' => 'parent-1',
                            'agent_name' => 'scout',
                            'artifact_id' => 'agent_child1',
                        ],
                        'model' => 'deepseek/deepseek-v4-flash',
                        'reasoning' => 'medium',
                        'tools_scope' => ['allowed_tools' => []],
                    ],
                ],
            ],
            createdAt: new \DateTimeImmutable(),
        );
    }
}
