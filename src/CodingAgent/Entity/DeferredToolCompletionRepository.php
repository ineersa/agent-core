<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Entity;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\DeferredToolInterruptionReasonEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Domain\Tool\DTO\DeferredToolCompletionMetadataDTO;
use Ineersa\AgentCore\Domain\Tool\DTO\ToolPayloadReferenceDTO;
use Ineersa\CodingAgent\Session\Exception\ToolPayloadException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @extends ServiceEntityRepository<DeferredToolCompletion>
 */
final class DeferredToolCompletionRepository extends ServiceEntityRepository implements DeferredToolCompletionRepositoryInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly ToolPayloadStoreInterface $payloads,
        private readonly ToolBatchStoreInterface $batches,
        private readonly RunLockManager $locks,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct($registry, DeferredToolCompletion::class);
    }

    public function registerPending(DeferredToolCompletionCorrelation $correlation): DeferredToolCompletionCorrelation
    {
        return $this->locks->synchronized($correlation->runId, fn () => $this->payloads->withStorage($correlation->runId, fn () => $this->registerLocked($correlation, stampReadyAt: true)));
    }

    public function preparePending(DeferredToolCompletionCorrelation $correlation): DeferredToolCompletionCorrelation
    {
        return $this->locks->synchronized($correlation->runId, fn () => $this->payloads->withStorage($correlation->runId, fn () => $this->registerLocked($correlation, stampReadyAt: false)));
    }

    public function findByRunAndToolCall(string $runId, string $toolCallId): ?DeferredToolCompletionCorrelation
    {
        return $this->locks->synchronized($runId, function () use ($runId, $toolCallId): ?DeferredToolCompletionCorrelation {
            $id = $this->getEntityManager()->getConnection()->fetchOne('SELECT deferred_id FROM tool_deferred_completion WHERE run_id = ? AND tool_call_id = ?', [$runId, $toolCallId]);

            return false !== $id ? $this->findByDeferredId($id) : null;
        });
    }

    public function statusForRunAndToolCall(string $runId, string $toolCallId): ?DeferredToolCompletionStatusEnum
    {
        $status = $this->getEntityManager()->getConnection()->fetchOne('SELECT status FROM tool_deferred_completion WHERE run_id = ? AND tool_call_id = ?', [$runId, $toolCallId]);

        return false !== $status ? DeferredToolCompletionStatusEnum::from($status) : null;
    }

    public function findByDeferredId(string $deferredId): ?DeferredToolCompletionCorrelation
    {
        $metadata = $this->findMetadataByDeferredId($deferredId);
        if (null === $metadata) {
            return null;
        }

        return $this->locks->synchronized($metadata->reference->runId, function () use ($deferredId): ?DeferredToolCompletionCorrelation {
            $fresh = $this->findMetadataByDeferredId($deferredId);
            if (null === $fresh || DeferredToolCompletionStatusEnum::Pending !== $fresh->status) {
                return null;
            }
            $correlation = $this->payloads->readCorrelation($fresh->reference);
            $reference = $fresh->reference;
            if ([$correlation->deferredId, $correlation->runId, $correlation->turnNo, $correlation->stepId, $correlation->toolCallId, $correlation->attempt, $correlation->idempotencyKey]
                !== [$deferredId, $reference->runId, $reference->turnNo, $reference->stepId, $reference->toolCallId, $reference->attempt, $reference->idempotencyKey]) {
                throw new ToolPayloadException('Deferred correlation reference does not match its index.');
            }

            return $correlation;
        });
    }

    public function findMetadataByRunAndToolCall(string $runId, string $toolCallId): ?DeferredToolCompletionMetadataDTO
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne('SELECT deferred_id FROM tool_deferred_completion WHERE run_id = ? AND tool_call_id = ?', [$runId, $toolCallId]);

        return false !== $id ? $this->findMetadataByDeferredId($id) : null;
    }

    public function findMetadataByDeferredId(string $deferredId): ?DeferredToolCompletionMetadataDTO
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative('SELECT * FROM tool_deferred_completion WHERE deferred_id = ?', [$deferredId]);
        if (false === $row) {
            return null;
        }
        $reference = $this->serializer->deserialize($row['body_reference_json'], ToolPayloadReferenceDTO::class, 'json');
        $this->validateReference($reference);
        $identity = [$reference->runId, $reference->turnNo, $reference->stepId, $reference->toolCallId, $reference->attempt, $reference->idempotencyKey, $reference->orderIndex, $reference->toolName];
        $storedIdentity = [$row['run_id'], $row['turn_no'], $row['step_id'], $row['tool_call_id'], $row['attempt'], $row['idempotency_key'], $row['order_index'], $row['tool_name']];
        $status = DeferredToolCompletionStatusEnum::tryFrom($row['status']);
        if ('correlation' !== $reference->kind || $identity !== $storedIdentity || null === $status) {
            throw new ToolPayloadException('Deferred correlation reference does not match its index.');
        }

        $accepted = null;
        if (null !== $row['accepted_result_reference_json']) {
            $accepted = $this->serializer->deserialize($row['accepted_result_reference_json'], ToolPayloadReferenceDTO::class, 'json');
            $this->validateReference($accepted);
            if ('result' !== $accepted->kind || [$accepted->runId, $accepted->turnNo, $accepted->stepId, $accepted->toolCallId, $accepted->attempt, $accepted->idempotencyKey, $accepted->orderIndex]
                !== [$row['run_id'], $row['turn_no'], $row['step_id'], $row['tool_call_id'], $row['attempt'], $row['idempotency_key'], $row['order_index']]) {
                throw new ToolPayloadException('Deferred accepted result reference does not match its index.');
            }
        }

        $accepted ??= DeferredToolCompletionStatusEnum::Pending === $status ? $this->payloads->findFirstResult($reference) : null;

        return new DeferredToolCompletionMetadataDTO($row['deferred_id'], $reference, $status, null !== $row['ready_at'] ? new \DateTimeImmutable($row['ready_at']) : null, null !== $row['backgrounded_at'] ? new \DateTimeImmutable($row['backgrounded_at']) : null, $accepted, null === $row['interruption_reason'] ? null : DeferredToolInterruptionReasonEnum::from($row['interruption_reason']), (bool) $row['continuation_required']);
    }

    public function runRequiresContinuation(string $runId): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne('SELECT 1 FROM tool_deferred_completion d LEFT JOIN background_completion_receipt r ON r.deferred_id = d.deferred_id WHERE d.continuation_required = 1 AND (d.run_id = ? OR r.destination_run_id = ?) LIMIT 1', [$runId, $runId]);
    }

    public function status(string $deferredId): ?DeferredToolCompletionStatusEnum
    {
        $status = $this->getEntityManager()->getConnection()->fetchOne('SELECT status FROM tool_deferred_completion WHERE deferred_id = ?', [$deferredId]);

        return false !== $status ? DeferredToolCompletionStatusEnum::from($status) : null;
    }

    public function markCompleted(string $deferredId): void
    {
        $em = $this->getEntityManager();
        $updated = $em->getConnection()->executeStatement(
            'UPDATE tool_deferred_completion SET status = :completed, updated_at = :now WHERE deferred_id = :deferred_id AND status = :pending',
            [
                'completed' => DeferredToolCompletionStatusEnum::Completed->value,
                'pending' => DeferredToolCompletionStatusEnum::Pending->value,
                'deferred_id' => $deferredId,
                'now' => Clock::get()->now()->format('Y-m-d H:i:s'),
            ],
        );

        if ($updated > 0) {
            // DBAL write bypasses the identity map; detach any stale managed row so status()/find* read fresh state.
            $managed = $this->findOneBy(['deferredId' => $deferredId]);
            if ($managed instanceof DeferredToolCompletion) {
                $em->detach($managed);
            }

            return;
        }

        // Fallback only runs when the conditional SQL update matched zero rows.
        // Refresh before deciding so a cached pending status cannot force a second write.
        $entity = $this->findFreshOneBy(['deferredId' => $deferredId]);
        if (!$entity instanceof DeferredToolCompletion) {
            return;
        }

        if (DeferredToolCompletionStatusEnum::Completed === $entity->status) {
            return;
        }

        $entity->status = DeferredToolCompletionStatusEnum::Completed;
        $em->flush();
    }

    public function markReady(string $deferredId): void
    {
        $entity = $this->require($deferredId);
        $this->locks->synchronized($entity->runId, function () use ($deferredId): void {
            $fresh = $this->require($deferredId);
            if (null !== $fresh->readyAt) {
                return;
            }
            if (DeferredToolCompletionStatusEnum::Pending !== $fresh->status) {
                throw new ToolPayloadException('Deferred completion is no longer pending for readiness.');
            }
            $fresh->readyAt = Clock::get()->now();
            $this->getEntityManager()->flush();
        });
    }

    public function markBackgrounded(string $deferredId, \DateTimeImmutable $acceptedAt): void
    {
        $entity = $this->require($deferredId);
        $this->locks->synchronized($entity->runId, function () use ($deferredId, $acceptedAt): void {
            $fresh = $this->require($deferredId);
            if (null !== $fresh->backgroundedAt) {
                return;
            }
            if (DeferredToolCompletionStatusEnum::Pending !== $fresh->status || null === $fresh->readyAt || null !== $fresh->acceptedResultReferenceJson) {
                throw new ToolPayloadException('Deferred completion is not ready for backgrounding.');
            }
            $fresh->backgroundedAt = $acceptedAt;
            $this->getEntityManager()->flush();
        });
    }

    private function require(string $deferredId): DeferredToolCompletion
    {
        $entity = $this->findFreshOneBy(['deferredId' => $deferredId]);
        if (!$entity instanceof DeferredToolCompletion) {
            throw new ToolPayloadException('Deferred completion has no registered correlation.');
        }

        return $entity;
    }

    private function validateReference(ToolPayloadReferenceDTO $reference): void
    {
        $errors = $this->validator->validate($reference);
        if (0 !== \count($errors)) {
            throw new ValidationFailedException($reference, $errors);
        }
    }

    private function registerLocked(DeferredToolCompletionCorrelation $correlation, bool $stampReadyAt): DeferredToolCompletionCorrelation
    {
        $existing = $this->findFreshOneBy([
            'runId' => $correlation->runId,
            'toolCallId' => $correlation->toolCallId,
        ]);

        if ($existing instanceof DeferredToolCompletion) {
            return $this->toCorrelation($existing);
        }

        $call = $this->batches->loadCallReference($correlation->runId, $correlation->turnNo, $correlation->stepId, $correlation->toolCallId);
        $schedule = $this->batches->loadSchedule($correlation->runId, $correlation->turnNo, $correlation->stepId);
        if (null === $call || $call->attempt !== $correlation->attempt || $call->idempotencyKey !== $correlation->idempotencyKey || null === $schedule || !isset($schedule->inFlight[$correlation->toolCallId]) || isset($schedule->completedIds[$correlation->toolCallId])) {
            throw new ToolPayloadException('Deferred registration no longer has an active invocation.');
        }
        $reference = $this->payloads->publishCorrelation($correlation);
        $now = Clock::get()->now()->format('Y-m-d H:i:s');

        try {
            $row = [
                'deferred_id' => $correlation->deferredId,
                'run_id' => $correlation->runId,
                'turn_no' => $correlation->turnNo,
                'step_id' => $correlation->stepId,
                'attempt' => $correlation->attempt,
                'idempotency_key' => $correlation->idempotencyKey,
                'tool_call_id' => $correlation->toolCallId,
                'tool_name' => $correlation->toolName,
                'body_reference_json' => $this->serializer->serialize($reference, 'json'),
                'order_index' => $correlation->orderIndex,
                'tool_idempotency_key' => $correlation->toolIdempotencyKey,
                'mode' => $correlation->mode,
                'timeout_seconds' => $correlation->timeoutSeconds,
                'tools_ref' => $correlation->toolsRef,
                'status' => DeferredToolCompletionStatusEnum::Pending->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($stampReadyAt) {
                // Late registrations after a DeferredToolCompletionOutcome are already ready.
                $row['ready_at'] = $now;
            }
            $this->getEntityManager()->getConnection()->insert('tool_deferred_completion', $row);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->resolveRegistrationConflict($correlation, $exception);
        }

        $inserted = $this->findOneBy([
            'runId' => $correlation->runId,
            'toolCallId' => $correlation->toolCallId,
        ]);

        if (!$inserted instanceof DeferredToolCompletion) {
            throw new \RuntimeException(\sprintf('Deferred tool registration for run "%s" tool call "%s" succeeded but row could not be loaded.', $correlation->runId, $correlation->toolCallId));
        }

        return $this->toCorrelation($inserted);
    }

    private function resolveRegistrationConflict(
        DeferredToolCompletionCorrelation $correlation,
        UniqueConstraintViolationException $exception,
    ): DeferredToolCompletionCorrelation {
        $byRunTool = $this->findFreshOneBy([
            'runId' => $correlation->runId,
            'toolCallId' => $correlation->toolCallId,
        ]);

        if ($byRunTool instanceof DeferredToolCompletion) {
            return $this->toCorrelation($byRunTool);
        }

        $byDeferredId = $this->findFreshOneBy(['deferredId' => $correlation->deferredId]);
        if ($byDeferredId instanceof DeferredToolCompletion) {
            if ($byDeferredId->runId !== $correlation->runId || $byDeferredId->toolCallId !== $correlation->toolCallId) {
                throw new \RuntimeException(\sprintf('Deferred id "%s" is already registered for run "%s" tool call "%s"; cannot register run "%s" tool call "%s".', $correlation->deferredId, $byDeferredId->runId, $byDeferredId->toolCallId, $correlation->runId, $correlation->toolCallId));
            }

            return $this->toCorrelation($byDeferredId);
        }

        throw $exception;
    }

    /**
     * Load one row with committed field values for mutable status decisions.
     *
     * Status-bearing reads overwrite identity-map copies before deciding
     * whether a correlation body must still exist.
     *
     * @param array<string, mixed> $criteria
     */
    private function findFreshOneBy(array $criteria): ?DeferredToolCompletion
    {
        $qb = $this->createQueryBuilder('d');
        $i = 0;
        foreach ($criteria as $field => $value) {
            $param = 'p'.$i;
            $qb->andWhere(\sprintf('d.%s = :%s', $field, $param))
                ->setParameter($param, $value);
            ++$i;
        }

        $entity = $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity instanceof DeferredToolCompletion ? $entity : null;
    }

    private function toCorrelation(DeferredToolCompletion $entity): DeferredToolCompletionCorrelation
    {
        // Completed rows retain only their bounded dedupe identity. Their data
        // may have been legitimately removed after canonical batch settlement.
        if (DeferredToolCompletionStatusEnum::Pending !== $entity->status) {
            throw new ToolPayloadException('Completed deferred invocation has no live correlation body.');
        }
        $reference = $this->serializer->deserialize($entity->bodyReferenceJson, ToolPayloadReferenceDTO::class, 'json');
        $correlation = $this->payloads->readCorrelation($reference);
        if ($correlation->deferredId !== $entity->deferredId || $correlation->runId !== $entity->runId || $correlation->turnNo !== $entity->turnNo || $correlation->stepId !== $entity->stepId || $correlation->toolCallId !== $entity->toolCallId || $correlation->attempt !== $entity->attempt || $correlation->idempotencyKey !== $entity->idempotencyKey) {
            throw new ToolPayloadException('Deferred correlation reference does not match its index.');
        }

        return $correlation;
    }
}
