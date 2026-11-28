<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal;

use Ineersa\AgentCore\Contract\CoordinationActionValidatorInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Session\Goal\DTO\PauseStalledGoalDTO;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class GoalPauseHandler implements CoordinationActionValidatorInterface
{
    public function __construct(private HatfieldSessionRepository $sessions, private ValidatorInterface $validator)
    {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(PauseStalledGoalDTO $action, VerifiedTransitionDTO $transition): void
    {
        $this->validate($action);
        if (($transition->work['run_id'] ?? null) !== $action->runId || !\in_array($action->sequence, $transition->eventSequences, true)
            || !array_any($transition->work['after_turn_actions'] ?? [], static fn (object $captured): bool => $captured instanceof DispatchLocalMetadataMessageDTO && serialize($captured->message) === serialize($action))) {
            throw new \RuntimeException('Automatic goal pause requires its verified completion transition.');
        }
        $this->sessions->pauseGoal($action->runId, $action->revision, $action->sequence);
    }

    public function supports(object $action): bool
    {
        return $action instanceof PauseStalledGoalDTO;
    }

    public function validate(object $action): void
    {
        $errors = $this->validator->validate($action);
        if (0 !== \count($errors)) {
            throw new ValidationFailedException($action, $errors);
        }
    }
}
