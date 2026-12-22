<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Contract\CoordinationActionValidatorInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Application\Message\DTO\ClaimParentCancellationDTO;
use Ineersa\CodingAgent\Application\Message\DTO\MarkChildBackgroundedDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class ChildBackgroundCoordinationHandler implements CoordinationActionValidatorInterface
{
    public function __construct(
        private DeferredSubagentBatchRepository $batches,
        private DeferredToolCompletionRepositoryInterface $deferred,
        private ValidatorInterface $validator,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(MarkChildBackgroundedDTO $action): void
    {
        $this->validate($action);
        // Both metadata writes share the owner transaction with batch settlement.
        $this->batches->markBackgrounded($action->lifecycleId, $action->acceptedAt);
        // Only the caller wait is completed. Native supervision remains in the
        // existing deferred batch until its ordinary terminal delivery.
        $this->deferred->markCompleted($action->lifecycleId);
    }

    /** The parent transaction only records the intent. The wake-up that follows it acts on the child. */
    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function claimParentCancellation(ClaimParentCancellationDTO $action): void
    {
        $this->validate($action);
        $this->batches->claimInterruption($action->lifecycleId, DeferredSubagentInterruptionKindEnum::ParentCancelled);
    }

    public function supports(object $action): bool
    {
        return $action instanceof MarkChildBackgroundedDTO || $action instanceof ClaimParentCancellationDTO || $action instanceof DeliverDeferredSubagentBatchLifecycleMessage;
    }

    public function validate(object $action): void
    {
        if (!$this->supports($action)) {
            throw new \InvalidArgumentException('Unsupported child background coordination action.');
        }
        $violations = $this->validator->validate($action);
        if (0 !== \count($violations)) {
            throw new ValidationFailedException($action, $violations);
        }
    }
}
