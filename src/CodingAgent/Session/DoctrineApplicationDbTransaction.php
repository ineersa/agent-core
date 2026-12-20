<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session;

use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;

/** DBAL-backed application metadata transaction for owner-local writes. */
final readonly class DoctrineApplicationDbTransaction implements ApplicationDbTransactionInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function recordTransition(string $runId, string $identity): void
    {
        $this->connection->executeStatement(
            'INSERT INTO run_transition (run_id, transition_id) VALUES (?, ?) ON CONFLICT (run_id) DO UPDATE SET transition_id = excluded.transition_id',
            [$runId, $identity],
        );
    }

    public function committedTransition(string $runId): ?string
    {
        $identity = $this->connection->fetchOne('SELECT transition_id FROM run_transition WHERE run_id = ?', [$runId]);

        return false === $identity ? null : $identity;
    }

    public function transactional(callable $callback): mixed
    {
        $this->connection->beginTransaction();
        try {
            $result = $callback();
            $this->connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }
    }
}
