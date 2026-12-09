<?php

declare(strict_types=1);

namespace TaskMan;

final class CollaborationSchema
{
    public static function migrate(): void
    {
        $pdo = Db::pdo();
        $columns = [
            'users' => ['permissions' => 'TEXT NULL', 'access_version' => 'BIGINT NOT NULL DEFAULT 1'],
            'projects' => ['file_view_confirmed' => 'TINYINT NOT NULL DEFAULT 0','file_view' => "VARCHAR(16) NOT NULL DEFAULT 'auto'", 'date_basis' => "VARCHAR(16) NOT NULL DEFAULT 'uploaded'", 'timezone' => "VARCHAR(64) NOT NULL DEFAULT 'UTC'"],
            'memories' => ['version_no' => 'INT NOT NULL DEFAULT 1', 'state' => "VARCHAR(16) NOT NULL DEFAULT 'confirmed'", 'evidence' => 'TEXT NULL', 'supersedes' => 'CHAR(36) NULL', 'confirmed_by' => 'VARCHAR(64) NULL'],
            'agent_jobs' => ['connection_id' => 'INT NULL','requested_by' => 'INT NULL'],
            'agents' => ['limits_json' => 'TEXT NULL'],
        ];
        foreach ($columns as $table => $cols) {
            foreach ($cols as $col => $def) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
                $st->execute([$table, $col]);
                if (!(int)$st->fetchColumn()) {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                }
            }
        }
        foreach ([
            "CREATE TABLE IF NOT EXISTS download_tickets (sig_hash CHAR(64) PRIMARY KEY,token_hash CHAR(64) NOT NULL,actor_json TEXT NOT NULL,file_id CHAR(36) NOT NULL,version_no INT NOT NULL,expires_at BIGINT NOT NULL,INDEX(expires_at))",
            "CREATE TABLE IF NOT EXISTS knowledge_chunks (id BIGINT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,project_id CHAR(36) NOT NULL,file_id CHAR(36) NOT NULL,version_no INT NOT NULL,chunk_no INT NOT NULL,body TEXT NOT NULL,embedding_json MEDIUMTEXT NOT NULL,model_hash CHAR(64) NOT NULL,INDEX(user_id,project_id),INDEX(file_id,version_no))",
            "CREATE TABLE IF NOT EXISTS preview_tickets (id CHAR(48) PRIMARY KEY,token_hash CHAR(64) NOT NULL,file_id CHAR(36) NOT NULL,version_no INT NOT NULL,expires_at BIGINT NOT NULL,INDEX(expires_at))",
            "CREATE TABLE IF NOT EXISTS agent_runs (id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NULL, task_id CHAR(36) NULL, job_id CHAR(36) NULL, agent_id INT NOT NULL, member_id INT NULL, model VARCHAR(128) NULL, goal TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'running', context_version BIGINT NULL, report MEDIUMTEXT NULL, changes_text MEDIUMTEXT NULL, remaining TEXT NULL, blockers TEXT NULL, next_step TEXT NULL, artifacts TEXT NULL, started_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, finished_at BIGINT NULL, lease_until BIGINT NOT NULL, INDEX(user_id, project_id, updated_at), INDEX(agent_id, status))",
            "CREATE TABLE IF NOT EXISTS run_events (id BIGINT AUTO_INCREMENT PRIMARY KEY, run_id CHAR(36) NOT NULL, actor_id INT NOT NULL, tool VARCHAR(64) NOT NULL, details MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL, INDEX(run_id, id))",
            "CREATE TABLE IF NOT EXISTS memory_versions (id BIGINT AUTO_INCREMENT PRIMARY KEY, memory_id CHAR(36) NOT NULL, version_no INT NOT NULL, snapshot MEDIUMTEXT NOT NULL, author VARCHAR(64) NOT NULL, created_at BIGINT NOT NULL, UNIQUE KEY(memory_id, version_no))",
            "CREATE TABLE IF NOT EXISTS workspace_events (id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NULL, task_id CHAR(36) NULL, actor VARCHAR(128) NOT NULL, action VARCHAR(64) NOT NULL, details MEDIUMTEXT NULL, created_at BIGINT NOT NULL, INDEX(user_id, project_id, id))",
            "CREATE TABLE IF NOT EXISTS project_visits (user_id INT NOT NULL, person_id INT NOT NULL, project_id CHAR(36) NOT NULL, event_id BIGINT NOT NULL DEFAULT 0, PRIMARY KEY(user_id, person_id, project_id))",
        ] as $sql) {
            $pdo->exec($sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        }
    }
}
