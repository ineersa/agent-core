<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Entity\RunOperationalState;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Disposable, payload-free coordination projection. Canonical events remain authoritative.
 *
 * @extends ServiceEntityRepository<RunOperationalState>
 */
final class RunOperationalProjectionRepository extends ServiceEntityRepository implements RunOperationalStatusReaderInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct($registry, RunOperationalState::class);
    }

    public function replace(RunState $runState): void
    {
        $replacement = $this->projection($runState);
        $violations = $this->validator->validate($replacement);
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($replacement, $violations);
        }

        $entityManager = $this->getEntityManager();
        $entityManager->wrapInTransaction(function () use ($entityManager, $runState, $replacement): void {
            $state = $this->find($runState->runId);
            if (!$state instanceof RunOperationalState) {
                $entityManager->persist($replacement);
            } else {
                // Canonical RunState carries parent/owner identity; keep the managed row aligned.
                foreach (['parentRunId', 'ownerSessionId', 'status', 'lastEventSequence'] as $property) {
                    $state->{$property} = $replacement->{$property};
                }
            }

            $entityManager->flush();
        });
    }

    /** @return array{parent_run_id: ?string}|null */
    public function findRelationship(string $runId): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT parent_run_id FROM run_operational_state WHERE run_id = ?', [$runId],
        );

        return false === $row ? null : $row;
    }

    public function findOperationalStatus(string $runId): ?RunOperationalStatusDTO
    {
        // Bypass the identity map so long-lived cancellation polls observe
        // cross-process writes without refreshing the managed row.
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT status, last_event_sequence FROM run_operational_state WHERE run_id = ?',
            [$runId],
        );
        if (false === $row) {
            return null;
        }

        return new RunOperationalStatusDTO(RunStatus::from($row['status']), (int) $row['last_event_sequence']);
    }

    /**
     * The rows of the session's children stay: a tool call of a running child can be redelivered before anything loads
     * that child, and it needs to know the parent.
     */
    public function deleteForOwnerSession(string $ownerSessionId): int
    {
        $states = $this->findBy(['ownerSessionId' => $ownerSessionId, 'parentRunId' => null]);
        if ([] === $states) {
            return 0;
        }

        $entityManager = $this->getEntityManager();
        $entityManager->wrapInTransaction(static function () use ($entityManager, $states): void {
            foreach ($states as $state) {
                $entityManager->remove($state);
            }
            $entityManager->flush();
        });

        return \count($states);
    }

    private function projection(RunState $state): RunOperationalState
    {
        $projection = new RunOperationalState();
        $projection->runId = $state->runId;
        $projection->parentRunId = $state->parentRunId;
        $projection->ownerSessionId = $this->ownerSessionIdFor($state);
        $projection->status = $state->status;
        $projection->lastEventSequence = $state->lastSeq;

        return $projection;
    }

    private function ownerSessionIdFor(RunState $state): string
    {
        if (null === $state->parentRunId) {
            return $state->runId;
        }

        // Product policy: nested agent children are unsupported. Ownership is
        // the immediate parent session id carried on the child RunState.
        return $state->parentRunId;
    }
}
