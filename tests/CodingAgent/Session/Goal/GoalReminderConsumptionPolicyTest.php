<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\Goal;

use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Session\Goal\GoalReminderConsumptionPolicy;
use Ineersa\CodingAgent\Session\Goal\SessionGoalService;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class GoalReminderConsumptionPolicyTest extends IsolatedKernelTestCase
{
    public function testPauseRejectsAutomaticRemindersAndDoesNotConsumeOrdinaryInput(): void
    {
        $container = self::getContainer();
        $id = $container->get(HatfieldSessionStore::class)->createSession('', 'Objective');
        $state = new RunState($id, RunStatus::Completed);
        $policy = $container->get(GoalReminderConsumptionPolicy::class);
        $make = static fn (array $metadata): PendingCommand => new PendingCommand($id, CoreCommandKind::FollowUp, 'command', ['message' => ['metadata' => $metadata]]);
        $automatic = $make(['system_reminder' => true]);
        $this->assertNull($policy->prepare($state, $automatic));
        $goals = $container->get(SessionGoalService::class);
        $this->assertTrue($goals->pause($id));
        $this->assertNotNull($policy->prepare($state, $automatic)?->retirementReason);
        $this->assertNull($policy->prepare($state, $make([])));
        $this->assertTrue($goals->isPaused($id), 'Preparing consumption must not change persistent state.');
    }
}
