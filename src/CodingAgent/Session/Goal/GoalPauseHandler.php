<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal;

use Ineersa\AgentCore\Contract\CoordinationActionValidatorInterface;
use Ineersa\AgentCore\Contract\Extension\HookSubscriberInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\DTO\FinalizeCommandMetadataDTO;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Ineersa\CodingAgent\Session\Goal\DTO\PauseStalledGoalDTO;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class GoalPauseHandler implements CoordinationActionValidatorInterface, HookSubscriberInterface
{
    /** @var array<string, int> Successful local actions awaiting ordinary publication. */
    private array $pauses = [];

    public function __construct(
        private readonly HatfieldSessionRepository $sessions,
        private readonly ValidatorInterface $validator,
        private readonly InMemoryRuntimeEventSink $sink,
        private readonly StdoutRuntimeEventSink $stdoutSink,
        #[Autowire('%env(bool:HATFIELD_CONSUMER_STDOUT_EVENTS)%')]
        private readonly bool $consumerStdoutEvents,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(PauseStalledGoalDTO $action, VerifiedTransitionDTO $transition): void
    {
        $this->validate($action);
        $sequence = $transition->eventSequences[$action->completionOrdinal] ?? null;
        if (($transition->work['run_id'] ?? null) !== $action->runId || null === $sequence
            || !array_any($transition->work['after_turn_actions'] ?? [], static fn (object $captured): bool => $captured instanceof DispatchLocalMetadataMessageDTO && serialize($captured->message) === serialize($action))) {
            throw new \RuntimeException('Automatic goal pause requires its verified completion transition.');
        }
        if ($this->sessions->pauseGoal($action->runId, $action->objective)) {
            $this->pauses[$action->runId] = $sequence;
        }
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function resume(FinalizeCommandMetadataDTO $action, VerifiedTransitionDTO $transition): void
    {
        $objective = $action->metadata['goal_resume'] ?? null;
        if (!\is_string($objective)) {
            return;
        }
        if (($transition->work['run_id'] ?? null) !== $action->runId || !array_any($transition->work['actions'] ?? [], static fn (object $captured): bool => $captured instanceof DispatchLocalMetadataMessageDTO && serialize($captured->message) === serialize($action))) {
            throw new \RuntimeException('Goal resume requires its verified admission transition.');
        }
        $this->sessions->resumeGoal($action->runId, $objective);
    }

    public function handleAfterTurnCommit(AfterTurnCommitHookContext $context): AfterTurnCommitHookContext
    {
        $sequence = $this->pauses[$context->runId] ?? null;
        unset($this->pauses[$context->runId]);
        if (null !== $sequence && \in_array($sequence, array_column($context->events, 'seq'), true)) {
            $event = new RuntimeEvent(RuntimeEventTypeEnum::ModelNotification->value, $context->runId, 0, [
                'id' => 'goal-paused-'.$context->runId.'-'.$sequence,
                'source' => 'runtime',
                'kind' => 'goal_paused',
                'severity' => 'info',
                'delivery' => 'transcript',
                'text' => 'Session goal paused after three automatic continuations without work beyond reading the goal. Use /goal resume to continue.',
                'metadata' => [],
            ]);
            ($this->consumerStdoutEvents ? $this->stdoutSink : $this->sink)->emit($event);
        }

        return $context;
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
