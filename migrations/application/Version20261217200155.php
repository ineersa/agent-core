<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217200155 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove code-mode process, deferred completion and receipt data.';
    }

    public function up(Schema $schema): void
    {
        // Intermediate notices had no deferred ID. Match their producer metadata
        // as well as their ID, since extensions choose their own notification IDs.
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__background_completion_receipt AS
            SELECT
                identity,
                source_run_id,
                accepted_destination_run_id,
                destination_run_id,
                root_run_id,
                text,
                forwarded_text,
                disposition,
                origin
            FROM
                background_completion_receipt
            WHERE
                deferred_id IS NULL AND NOT (
                    identity GLOB 'code-mode-notice:*:*'
                    AND json_type(origin, '$.tool_call_id') IS 'text'
                    AND json_type(origin, '$.retire_on_owner_cancel') IS 'true'
                )
        SQL);
        // Retire only the matching pending mailbox entry for each removed receipt.
        // Consumed identities may already have been reused by unrelated commands.
        $this->addSql(<<<'SQL'
            DELETE FROM run_command
            WHERE (run_id, idempotency_key) IN (
                SELECT destination_run_id, identity FROM background_completion_receipt
                WHERE disposition = 'pending'
                  AND identity NOT IN (SELECT identity FROM __temp__background_completion_receipt)
            )
        SQL);
        $this->addSql('DROP TABLE background_completion_receipt');
        $this->addSql(<<<'SQL'
            CREATE TABLE background_completion_receipt (
                identity VARCHAR(255) NOT NULL,
                source_run_id VARCHAR(255) NOT NULL,
                accepted_destination_run_id VARCHAR(255) NOT NULL,
                destination_run_id VARCHAR(255) NOT NULL,
                root_run_id VARCHAR(255) NOT NULL,
                text CLOB NOT NULL,
                forwarded_text CLOB NOT NULL,
                disposition VARCHAR(32) NOT NULL,
                origin CLOB DEFAULT '[]' NOT NULL,
                PRIMARY KEY (identity)
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO background_completion_receipt (
                identity, source_run_id, accepted_destination_run_id,
                destination_run_id, root_run_id,
                text, forwarded_text, disposition,
                origin
            )
            SELECT
                identity,
                source_run_id,
                accepted_destination_run_id,
                destination_run_id,
                root_run_id,
                text,
                forwarded_text,
                disposition,
                origin
            FROM
                __temp__background_completion_receipt
        SQL);
        $this->addSql('DROP TABLE __temp__background_completion_receipt');
        $this->addSql(<<<'SQL'
            CREATE INDEX background_completion_forwarding ON background_completion_receipt (root_run_id, disposition)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__background_process AS
            SELECT
                id,
                pid,
                pgid,
                session_id,
                command,
                log_path,
                status_path,
                started_at,
                finished_at,
                exit_code,
                stopped_by_user,
                backgrounded_at,
                tool_call_id,
                background_requested,
                deadline_nanoseconds,
                completion_notified_at,
                status,
                created_at,
                updated_at
            FROM
                background_process
            WHERE
                code_mode_id IS NULL
        SQL);
        // Receipt identities outlive process rows: never reuse a retired Bash ID.
        $this->addSql('CREATE TEMPORARY TABLE __temp__background_process_seq AS SELECT seq FROM sqlite_sequence WHERE name = \'background_process\'');
        $this->addSql('DROP TABLE background_process');
        $this->addSql(<<<'SQL'
            CREATE TABLE background_process (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                pid INTEGER DEFAULT NULL,
                pgid INTEGER DEFAULT NULL,
                session_id VARCHAR(255) NOT NULL,
                command VARCHAR(255) NOT NULL,
                log_path VARCHAR(255) NOT NULL,
                status_path VARCHAR(255) NOT NULL,
                started_at DATETIME DEFAULT NULL,
                finished_at DATETIME DEFAULT NULL,
                exit_code INTEGER DEFAULT NULL,
                stopped_by_user BOOLEAN NOT NULL,
                backgrounded_at DATETIME DEFAULT NULL,
                tool_call_id VARCHAR(255) DEFAULT NULL,
                background_requested BOOLEAN DEFAULT 0 NOT NULL,
                deadline_nanoseconds BIGINT DEFAULT NULL,
                completion_notified_at DATETIME DEFAULT NULL,
                status VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO background_process (
                id, pid, pgid, session_id, command,
                log_path, status_path, started_at,
                finished_at, exit_code, stopped_by_user,
                backgrounded_at, tool_call_id, background_requested,
                deadline_nanoseconds, completion_notified_at,
                status, created_at, updated_at
            )
            SELECT
                id,
                pid,
                pgid,
                session_id,
                command,
                log_path,
                status_path,
                started_at,
                finished_at,
                exit_code,
                stopped_by_user,
                backgrounded_at,
                tool_call_id,
                background_requested,
                deadline_nanoseconds,
                completion_notified_at,
                status,
                created_at,
                updated_at
            FROM
                __temp__background_process
        SQL);
        $this->addSql('DROP TABLE __temp__background_process');
        $this->addSql('UPDATE sqlite_sequence SET seq = (SELECT MAX(v) FROM (SELECT seq AS v FROM sqlite_sequence WHERE name = \'background_process\' UNION ALL SELECT seq AS v FROM __temp__background_process_seq)) WHERE name = \'background_process\'');
        $this->addSql('INSERT INTO sqlite_sequence (name, seq) SELECT \'background_process\', seq FROM __temp__background_process_seq WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = \'background_process\')');
        $this->addSql('DROP TABLE __temp__background_process_seq');
        $this->addSql('CREATE INDEX idx_bg_process_finished_at ON background_process (finished_at)');
        $this->addSql('CREATE INDEX idx_bg_process_session_id ON background_process (session_id)');
        $this->addSql('CREATE INDEX idx_bg_process_pid ON background_process (pid)');
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__tool_deferred_completion AS
            SELECT
                id,
                deferred_id,
                run_id,
                turn_no,
                step_id,
                attempt,
                idempotency_key,
                tool_call_id,
                tool_name,
                body_reference_json,
                order_index,
                tool_idempotency_key,
                mode,
                timeout_seconds,
                tools_ref,
                status,
                created_at,
                updated_at,
                ready_at
            FROM
                tool_deferred_completion
            WHERE
                tool_name <> 'code_mode'
        SQL);
        $this->addSql('DROP TABLE tool_deferred_completion');
        $this->addSql(<<<'SQL'
            CREATE TABLE tool_deferred_completion (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                deferred_id VARCHAR(36) NOT NULL,
                run_id VARCHAR(255) NOT NULL,
                turn_no INTEGER NOT NULL,
                step_id VARCHAR(255) NOT NULL,
                attempt INTEGER NOT NULL,
                idempotency_key VARCHAR(255) NOT NULL,
                tool_call_id VARCHAR(255) NOT NULL,
                tool_name VARCHAR(255) NOT NULL,
                body_reference_json VARCHAR(16384) NOT NULL,
                order_index INTEGER NOT NULL,
                tool_idempotency_key VARCHAR(255) DEFAULT NULL,
                mode VARCHAR(32) DEFAULT NULL,
                timeout_seconds INTEGER DEFAULT NULL,
                tools_ref VARCHAR(255) DEFAULT NULL,
                status VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                ready_at DATETIME DEFAULT NULL
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO tool_deferred_completion (
                id, deferred_id, run_id, turn_no, step_id,
                attempt, idempotency_key, tool_call_id,
                tool_name, body_reference_json,
                order_index, tool_idempotency_key,
                mode, timeout_seconds, tools_ref,
                status, created_at, updated_at, ready_at
            )
            SELECT
                id,
                deferred_id,
                run_id,
                turn_no,
                step_id,
                attempt,
                idempotency_key,
                tool_call_id,
                tool_name,
                body_reference_json,
                order_index,
                tool_idempotency_key,
                mode,
                timeout_seconds,
                tools_ref,
                status,
                created_at,
                updated_at,
                ready_at
            FROM
                __temp__tool_deferred_completion
        SQL);
        $this->addSql('DROP TABLE __temp__tool_deferred_completion');
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_tool_deferred_completion_run_tool_call ON tool_deferred_completion (run_id, tool_call_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_tool_deferred_completion_deferred_id ON tool_deferred_completion (deferred_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_deferred_pending ON tool_deferred_completion (run_id, status, turn_no, step_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE background_completion_receipt ADD COLUMN deferred_id VARCHAR(36) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE
                background_completion_receipt
            ADD
                COLUMN invocation_reference_json CLOB DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__background_process AS
            SELECT
                id,
                pid,
                pgid,
                session_id,
                command,
                log_path,
                status_path,
                started_at,
                finished_at,
                exit_code,
                stopped_by_user,
                backgrounded_at,
                tool_call_id,
                background_requested,
                deadline_nanoseconds,
                completion_notified_at,
                status,
                created_at,
                updated_at
            FROM
                background_process
        SQL);
        // Receipt identities outlive process rows: never reuse a retired Bash ID.
        $this->addSql('CREATE TEMPORARY TABLE __temp__background_process_seq AS SELECT seq FROM sqlite_sequence WHERE name = \'background_process\'');
        $this->addSql('DROP TABLE background_process');
        $this->addSql(<<<'SQL'
            CREATE TABLE background_process (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                pid INTEGER DEFAULT NULL,
                pgid INTEGER DEFAULT NULL,
                session_id VARCHAR(255) NOT NULL,
                command VARCHAR(255) NOT NULL,
                log_path VARCHAR(255) NOT NULL,
                status_path VARCHAR(255) NOT NULL,
                started_at DATETIME DEFAULT NULL,
                finished_at DATETIME DEFAULT NULL,
                exit_code INTEGER DEFAULT NULL,
                stopped_by_user BOOLEAN NOT NULL,
                backgrounded_at DATETIME DEFAULT NULL,
                tool_call_id VARCHAR(255) DEFAULT NULL,
                background_requested BOOLEAN DEFAULT 0 NOT NULL,
                deadline_nanoseconds BIGINT DEFAULT NULL,
                completion_notified_at DATETIME DEFAULT NULL,
                status VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                code_mode_id VARCHAR(36) DEFAULT NULL,
                code_mode_launch CLOB DEFAULT NULL
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO background_process (
                id, pid, pgid, session_id, command,
                log_path, status_path, started_at,
                finished_at, exit_code, stopped_by_user,
                backgrounded_at, tool_call_id, background_requested,
                deadline_nanoseconds, completion_notified_at,
                status, created_at, updated_at
            )
            SELECT
                id,
                pid,
                pgid,
                session_id,
                command,
                log_path,
                status_path,
                started_at,
                finished_at,
                exit_code,
                stopped_by_user,
                backgrounded_at,
                tool_call_id,
                background_requested,
                deadline_nanoseconds,
                completion_notified_at,
                status,
                created_at,
                updated_at
            FROM
                __temp__background_process
        SQL);
        $this->addSql('DROP TABLE __temp__background_process');
        $this->addSql('UPDATE sqlite_sequence SET seq = (SELECT MAX(v) FROM (SELECT seq AS v FROM sqlite_sequence WHERE name = \'background_process\' UNION ALL SELECT seq AS v FROM __temp__background_process_seq)) WHERE name = \'background_process\'');
        $this->addSql('INSERT INTO sqlite_sequence (name, seq) SELECT \'background_process\', seq FROM __temp__background_process_seq WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = \'background_process\')');
        $this->addSql('DROP TABLE __temp__background_process_seq');
        $this->addSql('CREATE INDEX idx_bg_process_pid ON background_process (pid)');
        $this->addSql('CREATE INDEX idx_bg_process_session_id ON background_process (session_id)');
        $this->addSql('CREATE INDEX idx_bg_process_finished_at ON background_process (finished_at)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_42D909BC4F42C1D6 ON background_process (code_mode_id)');
        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE __temp__tool_deferred_completion AS
            SELECT
                id,
                deferred_id,
                run_id,
                turn_no,
                step_id,
                attempt,
                idempotency_key,
                tool_call_id,
                tool_name,
                body_reference_json,
                order_index,
                tool_idempotency_key,
                mode,
                timeout_seconds,
                tools_ref,
                status,
                ready_at,
                created_at,
                updated_at
            FROM
                tool_deferred_completion
        SQL);
        $this->addSql('DROP TABLE tool_deferred_completion');
        $this->addSql(<<<'SQL'
            CREATE TABLE tool_deferred_completion (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                deferred_id VARCHAR(36) NOT NULL,
                run_id VARCHAR(255) NOT NULL,
                turn_no INTEGER NOT NULL,
                step_id VARCHAR(255) NOT NULL,
                attempt INTEGER NOT NULL,
                idempotency_key VARCHAR(255) NOT NULL,
                tool_call_id VARCHAR(255) NOT NULL,
                tool_name VARCHAR(255) NOT NULL,
                body_reference_json VARCHAR(16384) NOT NULL,
                order_index INTEGER NOT NULL,
                tool_idempotency_key VARCHAR(255) DEFAULT NULL,
                mode VARCHAR(32) DEFAULT NULL,
                timeout_seconds INTEGER DEFAULT NULL,
                tools_ref VARCHAR(255) DEFAULT NULL,
                status VARCHAR(32) NOT NULL,
                ready_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                backgrounded_at DATETIME DEFAULT NULL,
                interruption_reason VARCHAR(32) DEFAULT NULL,
                continuation_required BOOLEAN DEFAULT 0 NOT NULL,
                accepted_result_reference_json VARCHAR(16384) DEFAULT NULL
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO tool_deferred_completion (
                id, deferred_id, run_id, turn_no, step_id,
                attempt, idempotency_key, tool_call_id,
                tool_name, body_reference_json,
                order_index, tool_idempotency_key,
                mode, timeout_seconds, tools_ref,
                status, ready_at, created_at, updated_at
            )
            SELECT
                id,
                deferred_id,
                run_id,
                turn_no,
                step_id,
                attempt,
                idempotency_key,
                tool_call_id,
                tool_name,
                body_reference_json,
                order_index,
                tool_idempotency_key,
                mode,
                timeout_seconds,
                tools_ref,
                status,
                ready_at,
                created_at,
                updated_at
            FROM
                __temp__tool_deferred_completion
        SQL);
        $this->addSql('DROP TABLE __temp__tool_deferred_completion');
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_deferred_pending ON tool_deferred_completion (run_id, status, turn_no, step_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_tool_deferred_completion_deferred_id ON tool_deferred_completion (deferred_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_tool_deferred_completion_run_tool_call ON tool_deferred_completion (run_id, tool_call_id)
        SQL);
        $this->addSql('CREATE INDEX idx_deferred_active_tool ON tool_deferred_completion (tool_name, status, run_id)');
    }
}
