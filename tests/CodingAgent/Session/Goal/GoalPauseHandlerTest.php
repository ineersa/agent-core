<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Session\Goal;

use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\DTO\FinalizeCommandMetadataDTO;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Ineersa\CodingAgent\Session\Goal\DTO\PauseStalledGoalDTO;
use Ineersa\CodingAgent\Session\Goal\GoalPauseHandler;
use Ineersa\CodingAgent\Session\Goal\SessionGoalService;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class GoalPauseHandlerTest extends IsolatedKernelTestCase
{
    public function testCapturedOrdinalBindsToAllocatedGapAndPublishesOnlyAfterCommit(): void
    {
        $container = self::getContainer();
        $id = $container->get(HatfieldSessionStore::class)->createSession('', 'Objective');
        $sink = new InMemoryRuntimeEventSink();
        $handler = new GoalPauseHandler($container->get(HatfieldSessionRepository::class), $container->get(ValidatorInterface::class), $sink, $container->get(StdoutRuntimeEventSink::class), false);
        $pause = new PauseStalledGoalDTO($id, 'Objective', 1);
        $verified = new VerifiedTransitionDTO('transition', ['run_id' => $id, 'after_turn_actions' => [new DispatchLocalMetadataMessageDTO($pause)]], [12, 17]);
        $handler($pause, $verified);
        $handler($pause, $verified);
        $goals = $container->get(SessionGoalService::class);
        $this->assertTrue($goals->isPaused($id));
        $this->assertSame([], iterator_to_array($sink->drain($id)));
        $context = AfterTurnCommitHookContext::fromRunState(new RunState($id, RunStatus::Completed), [new RunEvent($id, 17, 1, 'agent_end', ['reason' => 'completed'])], 0);
        $handler->handleAfterTurnCommit($context);
        $handler->handleAfterTurnCommit($context);
        $notices = iterator_to_array($sink->drain($id));
        $this->assertCount(1, $notices);
        $this->assertSame(0, $notices[0]->seq);
        $this->assertSame('goal-paused-'.$id.'-17', $notices[0]->payload['id']);

        $resume = new FinalizeCommandMetadataDTO($id, 'resume', ['goal_resume' => 'Objective']);
        $handler->resume($resume, new VerifiedTransitionDTO('resume', ['run_id' => $id, 'actions' => [new DispatchLocalMetadataMessageDTO($resume)]]));
        $this->assertFalse($goals->isPaused($id));
        $this->assertSame('Objective', $goals->get($id));
    }

    public function testUncapturedPauseIsRejected(): void
    {
        $container = self::getContainer();
        $id = $container->get(HatfieldSessionStore::class)->createSession('', 'Objective');
        $this->expectExceptionMessage('Automatic goal pause requires its verified completion transition.');
        ($container->get(GoalPauseHandler::class))(new PauseStalledGoalDTO($id, 'Objective', 0), new VerifiedTransitionDTO('other', ['run_id' => $id], [17]));
    }
}
