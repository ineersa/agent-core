<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222002817 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE run_operational_human_input');
        $this->addSql('DROP TABLE run_operational_tool_call');
        // The generated rebuild drops sqlite_sequence with the old table. Session ids are durable directory
        // names and session_id === run_id, so a retired id must not be reused after the upgrade. As in
        // Version20261208041945, capture the high-water mark in SQL and restore it after the rebuild.
        $this->addSql('CREATE TEMPORARY TABLE __temp__hatfield_session AS SELECT id, cwd, prompt, model, model_provider, model_name, reasoning, created_at, updated_at, name, provider_cache_key, draft, is_temporary, client_system_prompt, client_system_prompt_override FROM hatfield_session');
        $this->addSql('CREATE TEMPORARY TABLE __temp__hatfield_session_seq AS SELECT seq FROM sqlite_sequence WHERE name = \'hatfield_session\'');
        $this->addSql('DROP TABLE hatfield_session');
        $this->addSql('CREATE TABLE hatfield_session (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, cwd VARCHAR(255) NOT NULL, prompt VARCHAR(255) DEFAULT NULL, model VARCHAR(255) DEFAULT NULL, model_provider VARCHAR(255) DEFAULT NULL, model_name VARCHAR(255) DEFAULT NULL, reasoning VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, name VARCHAR(200) DEFAULT \'\' NOT NULL, provider_cache_key VARCHAR(36) DEFAULT NULL, draft BOOLEAN DEFAULT 0 NOT NULL, is_temporary BOOLEAN DEFAULT 0 NOT NULL, client_system_prompt CLOB DEFAULT NULL, client_system_prompt_override BOOLEAN DEFAULT 0 NOT NULL)');
        $this->addSql('INSERT INTO hatfield_session (id, cwd, prompt, model, model_provider, model_name, reasoning, created_at, updated_at, name, provider_cache_key, draft, is_temporary, client_system_prompt, client_system_prompt_override) SELECT id, cwd, prompt, model, model_provider, model_name, reasoning, created_at, updated_at, name, provider_cache_key, draft, is_temporary, client_system_prompt, client_system_prompt_override FROM __temp__hatfield_session');
        $this->addSql('DROP TABLE __temp__hatfield_session');
        $this->addSql('UPDATE sqlite_sequence SET seq = (SELECT MAX(v) FROM (SELECT seq AS v FROM sqlite_sequence WHERE name = \'hatfield_session\' UNION ALL SELECT seq AS v FROM __temp__hatfield_session_seq)) WHERE name = \'hatfield_session\'');
        $this->addSql('INSERT INTO sqlite_sequence (name, seq) SELECT \'hatfield_session\', seq FROM __temp__hatfield_session_seq WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = \'hatfield_session\')');
        $this->addSql('DROP TABLE __temp__hatfield_session_seq');
        $this->addSql('CREATE UNIQUE INDEX uniq_hatfield_session_provider_cache_key ON hatfield_session (provider_cache_key)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__run_operational_state AS SELECT run_id, parent_run_id, owner_session_id, status, last_event_sequence, created_at, updated_at FROM run_operational_state');
        $this->addSql('DROP TABLE run_operational_state');
        $this->addSql('CREATE TABLE run_operational_state (run_id VARCHAR(255) NOT NULL, parent_run_id VARCHAR(255) DEFAULT NULL, owner_session_id VARCHAR(255) NOT NULL, status VARCHAR(32) NOT NULL, last_event_sequence INTEGER NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (run_id))');
        $this->addSql('INSERT INTO run_operational_state (run_id, parent_run_id, owner_session_id, status, last_event_sequence, created_at, updated_at) SELECT run_id, parent_run_id, owner_session_id, status, last_event_sequence, created_at, updated_at FROM __temp__run_operational_state');
        $this->addSql('DROP TABLE __temp__run_operational_state');
        $this->addSql('CREATE INDEX idx_run_operational_state_status ON run_operational_state (status)');
        $this->addSql('CREATE INDEX idx_run_operational_state_owner ON run_operational_state (owner_session_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__tool_deferred_completion AS SELECT id, deferred_id, run_id, turn_no, step_id, attempt, idempotency_key, tool_call_id, tool_name, body_reference_json, order_index, mode, timeout_seconds, tools_ref, status, created_at, updated_at, ready_at FROM tool_deferred_completion');
        $this->addSql('DROP TABLE tool_deferred_completion');
        $this->addSql('CREATE TABLE tool_deferred_completion (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, deferred_id VARCHAR(36) NOT NULL, run_id VARCHAR(255) NOT NULL, turn_no INTEGER NOT NULL, step_id VARCHAR(255) NOT NULL, attempt INTEGER NOT NULL, idempotency_key VARCHAR(255) NOT NULL, tool_call_id VARCHAR(255) NOT NULL, tool_name VARCHAR(255) NOT NULL, body_reference_json VARCHAR(16384) NOT NULL, order_index INTEGER NOT NULL, mode VARCHAR(32) DEFAULT NULL, timeout_seconds INTEGER DEFAULT NULL, tools_ref VARCHAR(255) DEFAULT NULL, status VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, ready_at DATETIME DEFAULT NULL)');
        $this->addSql('INSERT INTO tool_deferred_completion (id, deferred_id, run_id, turn_no, step_id, attempt, idempotency_key, tool_call_id, tool_name, body_reference_json, order_index, mode, timeout_seconds, tools_ref, status, created_at, updated_at, ready_at) SELECT id, deferred_id, run_id, turn_no, step_id, attempt, idempotency_key, tool_call_id, tool_name, body_reference_json, order_index, mode, timeout_seconds, tools_ref, status, created_at, updated_at, ready_at FROM __temp__tool_deferred_completion');
        $this->addSql('DROP TABLE __temp__tool_deferred_completion');
        $this->addSql('CREATE INDEX idx_deferred_pending ON tool_deferred_completion (run_id, status, turn_no, step_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_tool_deferred_completion_deferred_id ON tool_deferred_completion (deferred_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_tool_deferred_completion_run_tool_call ON tool_deferred_completion (run_id, tool_call_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE run_operational_human_input (question_id VARCHAR(255) NOT NULL COLLATE "BINARY", order_index INTEGER NOT NULL, continuation_kind VARCHAR(32) NOT NULL COLLATE "BINARY", tool_call_id VARCHAR(255) DEFAULT NULL COLLATE "BINARY", status VARCHAR(32) NOT NULL COLLATE "BINARY", created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, run_id VARCHAR(255) NOT NULL COLLATE "BINARY", PRIMARY KEY (run_id, question_id), CONSTRAINT FK_E0D89FA284E3FEC4 FOREIGN KEY (run_id) REFERENCES run_operational_state (run_id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_run_operational_human_current ON run_operational_human_input (run_id, status, order_index)');
        $this->addSql('CREATE INDEX IDX_E0D89FA284E3FEC4 ON run_operational_human_input (run_id)');
        $this->addSql('CREATE TABLE run_operational_tool_call (batch_id VARCHAR(255) NOT NULL COLLATE "BINARY", tool_call_id VARCHAR(255) NOT NULL COLLATE "BINARY", order_index INTEGER NOT NULL, status VARCHAR(32) NOT NULL COLLATE "BINARY", attempt INTEGER NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, run_id VARCHAR(255) NOT NULL COLLATE "BINARY", PRIMARY KEY (run_id, batch_id, tool_call_id), CONSTRAINT FK_FC2305BB84E3FEC4 FOREIGN KEY (run_id) REFERENCES run_operational_state (run_id) ON UPDATE NO ACTION ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX idx_run_operational_tool_current ON run_operational_tool_call (run_id, batch_id, status, order_index)');
        $this->addSql('CREATE INDEX IDX_FC2305BB84E3FEC4 ON run_operational_tool_call (run_id)');
        $this->addSql('ALTER TABLE hatfield_session ADD COLUMN parent_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE hatfield_session ADD COLUMN root_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE run_operational_state ADD COLUMN turn_no INTEGER NOT NULL');
        $this->addSql('ALTER TABLE run_operational_state ADD COLUMN active_step_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE run_operational_state ADD COLUMN last_applied_advance_key VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE run_operational_state ADD COLUMN last_applied_compaction_key VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE run_operational_state ADD COLUMN transition_version INTEGER NOT NULL');
        $this->addSql('ALTER TABLE tool_deferred_completion ADD COLUMN tool_idempotency_key VARCHAR(255) DEFAULT NULL');
    }
}
