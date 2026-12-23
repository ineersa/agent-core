<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Observation;

use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\DeferredSubagentBatchChildTurnHookSubscriber;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('db')]
final class DeferredSubagentBatchChildTurnHookSubscriberTest extends IsolatedKernelTestCase
{
    /** Only a child of a stored invocation wakes one. The handler ignores an invocation whose launch failed. */
    #[DataProvider('hookDispatchScenarioProvider')]
    public function testAfterTurnCommitWakesOnlyTrackedChildren(
        string $scenario,
        bool $reserveTrackedLaunched,
        bool $reserveFailedChild,
        bool $useUntrackedChild,
        int $expectedDispatches,
    ): void {
        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        /** @var DeferredSubagentChildRepository $childRepo */
        $childRepo = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $parent = 'parent-hook-'.$scenario;
        $tool = 'tool-hook-'.$scenario;
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $tracked = $factory->childIdentity($parent, $tool);

        if ('launch_failed_child' === $scenario) {
            $onlyFailed = $factory->childIdentity($parent, $tool);
            $batchRepo->reserveBatch(
                lifecycleId: $lifecycle,
                parentRunId: $parent,
                parentTurnNo: 2,
                parentToolCallId: $tool,
                parentOrderIndex: 0,
                deadlineAt: new \DateTimeImmutable('+600 seconds'),
                childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $onlyFailed['childRunId'], artifactId: $onlyFailed['artifactId'], agentName: 'worker', task: 'T2', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
            );
            $batchRepo->applyLaunchFailure($lifecycle);
        } elseif ($reserveTrackedLaunched) {
            $batchRepo->reserveBatch(
                lifecycleId: $lifecycle,
                parentRunId: $parent,
                parentTurnNo: 2,
                parentToolCallId: $tool,
                parentOrderIndex: 0,
                deadlineAt: new \DateTimeImmutable('+600 seconds'),
                childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $tracked['childRunId'], artifactId: $tracked['artifactId'], agentName: 'worker', task: 'T1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
            );
            $batchRepo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());
        }

        $subscriber = new DeferredSubagentBatchChildTurnHookSubscriber($childRepo);

        if ($useUntrackedChild) {
            $childRunId = 'untracked-child-'.$scenario;
        } elseif ('launch_failed_child' === $scenario) {
            $childRunId = $factory->childIdentity($parent, $tool)['childRunId'];
        } else {
            $childRunId = $tracked['childRunId'];
        }
        $events = [
            new AfterTurnCommitEventSummary(7, RunEventTypeEnum::LlmStepCompleted->value, ['usage' => ['input_tokens' => 3]]),
            new AfterTurnCommitEventSummary(8, RunEventTypeEnum::TurnAdvanced->value, ['turn_no' => 2]),
        ];
        $actions = $subscriber->prepareAfterTurnCommit(new AfterTurnCommitHookContext(
            runId: $childRunId,
            turnNo: 2,
            status: 'running',
            events: $events,
            effectsCount: 0,
            runState: new RunState($childRunId, RunStatus::Running, turnNo: 2),
        ));

        $this->assertCount($expectedDispatches, $actions);
        if ($expectedDispatches > 0) {
            $this->assertEquals([new DeliverDeferredSubagentBatchLifecycleMessage($lifecycle)], $actions);
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: bool, 3: bool, 4: int}>
     */
    public static function hookDispatchScenarioProvider(): array
    {
        return [
            'tracked_launched' => ['tracked_launched', true, false, false, 1],
            'untracked_child' => ['untracked_child', true, false, true, 0],
            'launch_failed_child' => ['launch_failed_child', false, true, false, 1],
        ];
    }
}
