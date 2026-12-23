<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222185225 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__deferred_subagent_batch AS SELECT id, lifecycle_id, parent_run_id, parent_turn_no, parent_tool_call_id, parent_order_index, launch_status, terminal_completion_enqueued_at, projection_version, started_at, deadline_at, interruption_kind, created_at, updated_at, parent_model, backgrounded_at FROM deferred_subagent_batch');
        $this->addSql('DROP TABLE deferred_subagent_batch');
        $this->addSql('CREATE TABLE deferred_subagent_batch (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, lifecycle_id VARCHAR(36) NOT NULL, parent_run_id VARCHAR(255) NOT NULL, parent_turn_no INTEGER NOT NULL, parent_tool_call_id VARCHAR(255) NOT NULL, parent_order_index INTEGER NOT NULL, launch_status VARCHAR(32) NOT NULL, terminal_completion_enqueued_at DATETIME DEFAULT NULL, projection_version INTEGER DEFAULT 1 NOT NULL, started_at DATETIME DEFAULT NULL, deadline_at DATETIME DEFAULT NULL, interruption_kind VARCHAR(32) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, parent_model VARCHAR(255) DEFAULT NULL, backgrounded_at DATETIME DEFAULT NULL, outcome VARCHAR(32) DEFAULT NULL, outcome_summary CLOB DEFAULT \'\' NOT NULL, outcome_failure_reason CLOB DEFAULT \'\' NOT NULL, resumed_child_run_id VARCHAR(36) DEFAULT NULL, resume_task CLOB DEFAULT \'\' NOT NULL, resume_after_sequence INTEGER DEFAULT NULL)');
        $this->addSql('INSERT INTO deferred_subagent_batch (id, lifecycle_id, parent_run_id, parent_turn_no, parent_tool_call_id, parent_order_index, launch_status, terminal_completion_enqueued_at, projection_version, started_at, deadline_at, interruption_kind, created_at, updated_at, parent_model, backgrounded_at) SELECT id, lifecycle_id, parent_run_id, parent_turn_no, parent_tool_call_id, parent_order_index, launch_status, terminal_completion_enqueued_at, projection_version, started_at, deadline_at, interruption_kind, created_at, updated_at, parent_model, backgrounded_at FROM __temp__deferred_subagent_batch');
        $this->addSql('DROP TABLE __temp__deferred_subagent_batch');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_batch_parent_tool ON deferred_subagent_batch (parent_run_id, parent_tool_call_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_batch_lifecycle ON deferred_subagent_batch (lifecycle_id)');
        $this->addSql('CREATE INDEX idx_batch_resumed_child ON deferred_subagent_batch (resumed_child_run_id)');
        $this->addSql('CREATE INDEX idx_batch_unfinished ON deferred_subagent_batch (parent_run_id, terminal_completion_enqueued_at)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__deferred_subagent_child AS SELECT id, batch_lifecycle_id, child_run_id, artifact_id, agent_name, task, child_event_cursor, child_lifecycle_projection, projection_version, terminal_completed_at, terminal_status, created_at, updated_at, launch_model, launch_reasoning, provider_cache_key FROM deferred_subagent_child');
        $this->addSql('DROP TABLE deferred_subagent_child');
        $this->addSql('CREATE TABLE deferred_subagent_child (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, batch_lifecycle_id VARCHAR(36) NOT NULL, child_run_id VARCHAR(36) NOT NULL, artifact_id VARCHAR(64) NOT NULL, agent_name VARCHAR(255) NOT NULL, task CLOB NOT NULL, child_event_cursor INTEGER NOT NULL, child_lifecycle_projection CLOB DEFAULT NULL, projection_version INTEGER DEFAULT 1 NOT NULL, terminal_completed_at DATETIME DEFAULT NULL, terminal_status VARCHAR(32) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, launch_model VARCHAR(255) NOT NULL, launch_reasoning VARCHAR(64) NOT NULL, provider_cache_key VARCHAR(36) DEFAULT NULL, agent_id VARCHAR(32) DEFAULT NULL)');
        $this->addSql('INSERT INTO deferred_subagent_child (id, batch_lifecycle_id, child_run_id, artifact_id, agent_name, task, child_event_cursor, child_lifecycle_projection, projection_version, terminal_completed_at, terminal_status, created_at, updated_at, launch_model, launch_reasoning, provider_cache_key) SELECT id, batch_lifecycle_id, child_run_id, artifact_id, agent_name, task, child_event_cursor, child_lifecycle_projection, projection_version, terminal_completed_at, terminal_status, created_at, updated_at, launch_model, launch_reasoning, provider_cache_key FROM __temp__deferred_subagent_child');
        $this->addSql('DROP TABLE __temp__deferred_subagent_child');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_child_run ON deferred_subagent_child (child_run_id)');
        $this->addSql('CREATE INDEX idx_child_batch ON deferred_subagent_child (batch_lifecycle_id)');
        $this->addSql('CREATE INDEX idx_child_active ON deferred_subagent_child (terminal_status, terminal_completed_at, batch_lifecycle_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__deferred_subagent_batch AS SELECT id, lifecycle_id, parent_run_id, parent_turn_no, parent_tool_call_id, parent_order_index, parent_model, launch_status, terminal_completion_enqueued_at, backgrounded_at, projection_version, started_at, deadline_at, interruption_kind, created_at, updated_at FROM deferred_subagent_batch');
        $this->addSql('DROP TABLE deferred_subagent_batch');
        $this->addSql('CREATE TABLE deferred_subagent_batch (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, lifecycle_id VARCHAR(36) NOT NULL, parent_run_id VARCHAR(255) NOT NULL, parent_turn_no INTEGER NOT NULL, parent_tool_call_id VARCHAR(255) NOT NULL, parent_order_index INTEGER NOT NULL, parent_model VARCHAR(255) DEFAULT NULL, launch_status VARCHAR(32) NOT NULL, terminal_completion_enqueued_at DATETIME DEFAULT NULL, backgrounded_at DATETIME DEFAULT NULL, projection_version INTEGER DEFAULT 1 NOT NULL, started_at DATETIME DEFAULT NULL, deadline_at DATETIME DEFAULT NULL, interruption_kind VARCHAR(32) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, aggregate_progress_revision INTEGER NOT NULL, delivered_progress_revision INTEGER NOT NULL, interruption_requested_at DATETIME DEFAULT NULL, interruption_progress_enqueued_at DATETIME DEFAULT NULL, completion_source CLOB DEFAULT NULL)');
        $this->addSql('INSERT INTO deferred_subagent_batch (id, lifecycle_id, parent_run_id, parent_turn_no, parent_tool_call_id, parent_order_index, parent_model, launch_status, terminal_completion_enqueued_at, backgrounded_at, projection_version, started_at, deadline_at, interruption_kind, created_at, updated_at) SELECT id, lifecycle_id, parent_run_id, parent_turn_no, parent_tool_call_id, parent_order_index, parent_model, launch_status, terminal_completion_enqueued_at, backgrounded_at, projection_version, started_at, deadline_at, interruption_kind, created_at, updated_at FROM __temp__deferred_subagent_batch');
        $this->addSql('DROP TABLE __temp__deferred_subagent_batch');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_batch_lifecycle ON deferred_subagent_batch (lifecycle_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_batch_parent_tool ON deferred_subagent_batch (parent_run_id, parent_tool_call_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__deferred_subagent_child AS SELECT id, batch_lifecycle_id, child_run_id, provider_cache_key, artifact_id, agent_name, task, launch_model, launch_reasoning, child_event_cursor, child_lifecycle_projection, projection_version, terminal_completed_at, terminal_status, created_at, updated_at FROM deferred_subagent_child');
        $this->addSql('DROP TABLE deferred_subagent_child');
        $this->addSql('CREATE TABLE deferred_subagent_child (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, batch_lifecycle_id VARCHAR(36) NOT NULL, child_run_id VARCHAR(36) NOT NULL, provider_cache_key VARCHAR(36) DEFAULT NULL, artifact_id VARCHAR(64) NOT NULL, agent_name VARCHAR(255) NOT NULL, task CLOB NOT NULL, launch_model VARCHAR(255) NOT NULL, launch_reasoning VARCHAR(64) NOT NULL, child_event_cursor INTEGER NOT NULL, child_lifecycle_projection CLOB DEFAULT NULL, projection_version INTEGER DEFAULT 1 NOT NULL, terminal_completed_at DATETIME DEFAULT NULL, terminal_status VARCHAR(32) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, batch_index INTEGER NOT NULL, launch_status VARCHAR(32) NOT NULL, started_at DATETIME DEFAULT NULL)');
        $this->addSql('INSERT INTO deferred_subagent_child (id, batch_lifecycle_id, child_run_id, provider_cache_key, artifact_id, agent_name, task, launch_model, launch_reasoning, child_event_cursor, child_lifecycle_projection, projection_version, terminal_completed_at, terminal_status, created_at, updated_at) SELECT id, batch_lifecycle_id, child_run_id, provider_cache_key, artifact_id, agent_name, task, launch_model, launch_reasoning, child_event_cursor, child_lifecycle_projection, projection_version, terminal_completed_at, terminal_status, created_at, updated_at FROM __temp__deferred_subagent_child');
        $this->addSql('DROP TABLE __temp__deferred_subagent_child');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_child_run ON deferred_subagent_child (child_run_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_deferred_subagent_child_batch_index ON deferred_subagent_child (batch_lifecycle_id, batch_index)');
        $this->addSql('CREATE INDEX idx_child_active ON deferred_subagent_child (terminal_status, terminal_completed_at, launch_status, batch_lifecycle_id)');
    }
}
