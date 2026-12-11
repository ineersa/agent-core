<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261211175928 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the code-mode columns of background_process';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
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
                status,
                created_at,
                updated_at,
                backgrounded_at,
                completion_notified_at,
                tool_call_id,
                background_requested,
                deadline_nanoseconds
            FROM
                background_process
        SQL);
        // Preserve retired record IDs: retained completion receipts reference them.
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
                status VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                backgrounded_at DATETIME DEFAULT NULL,
                completion_notified_at DATETIME DEFAULT NULL,
                tool_call_id VARCHAR(255) DEFAULT NULL,
                background_requested BOOLEAN DEFAULT 0 NOT NULL,
                deadline_nanoseconds BIGINT DEFAULT NULL
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO background_process (
                id, pid, pgid, session_id, command,
                log_path, status_path, started_at,
                finished_at, exit_code, stopped_by_user,
                status, created_at, updated_at, backgrounded_at,
                completion_notified_at, tool_call_id,
                background_requested, deadline_nanoseconds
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
                status,
                created_at,
                updated_at,
                backgrounded_at,
                completion_notified_at,
                tool_call_id,
                background_requested,
                deadline_nanoseconds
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
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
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
        // Preserve retired record IDs: retained completion receipts reference them.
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
    }
}
