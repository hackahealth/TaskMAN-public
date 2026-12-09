<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 (schema 14): real task manager — general/private tasks, several assignees, watchers, start/estimate, starred,
 * blocked/cancelled, recurrence, reminders, checklist, tags, time log, dependencies, templates, comments,
 * project folders + manual order, Google Calendar link. Idempotent: safe on fresh installs and re-runs.
 */
final class TaskSchema
{
    /** inbox = not sorted yet; general = a task that belongs to no project; project = inside a project. */
    public const KINDS = ['inbox', 'general', 'project'];
    /** For general tasks: private (creator, assignee, watchers) or team (every member). Default private. */
    public const VISIBILITY = ['private', 'team'];
    /** Several assignees: all must finish, or the first one who finishes closes it for everyone. */
    public const ASSIGN_MODES = ['first', 'all'];
    public const STATUSES = ['todo', 'doing', 'blocked', 'review', 'done', 'cancelled'];
    /** 0 low, 1 normal, 2 high, 3 urgent. */
    public const PRIORITY_MAX = 3;

    public const TASK_COLUMNS = [
        'kind' => "VARCHAR(8) NOT NULL DEFAULT 'inbox'",
        'visibility' => "VARCHAR(8) NOT NULL DEFAULT 'private'",
        'assignee_ids' => 'TEXT NULL',            // JSON list of users.id (people). AIs stay in assignee_type/assignee_name.
        'assign_mode' => "VARCHAR(8) NOT NULL DEFAULT 'first'",
        'done_ids' => 'TEXT NULL',                // JSON list of users.id who finished their part (assign_mode all)
        'watcher_ids' => 'TEXT NULL',             // JSON list of users.id
        'created_by_id' => 'INT NULL',
        'assigned_by_id' => 'INT NULL',
        'start_at' => 'BIGINT NULL',
        'estimate_min' => 'INT NULL',
        'starred' => 'TINYINT NOT NULL DEFAULT 0',
        'blocked_reason' => 'VARCHAR(500) NULL',
        'recurrence' => 'TEXT NULL',              // JSON, see docs/upgrades/plan-1.7-contract.md
        'recur_from_id' => 'CHAR(36) NULL',
        'remind_offsets' => 'VARCHAR(255) NULL',  // JSON list of minutes before due_at, e.g. [1440,60]; NULL = user default
        'remind_at' => 'BIGINT NULL',             // one manual reminder (ms)
        'checklist' => 'MEDIUMTEXT NULL',         // JSON [{"id":"…","t":"text","d":false}]
        'tags' => 'VARCHAR(500) NULL',            // comma list
        'time_spent_sec' => 'INT NOT NULL DEFAULT 0', // server-maintained sum of time_entries
        'template_id' => 'CHAR(36) NULL',
        'gcal_event_id' => 'VARCHAR(128) NULL',
        'delay_risk' => 'BIGINT NULL',            // server-managed: projected finish (ms) when a dependency makes it late
    ];

    public const PROJECT_COLUMNS = [
        'folder_id' => 'CHAR(36) NULL',
        'sort_order' => 'INT NOT NULL DEFAULT 0',
        'pinned' => 'TINYINT NOT NULL DEFAULT 0',
    ];

    private const SYNC_TAIL = "  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  deleted    TINYINT NOT NULL DEFAULT 0,
  rev        BIGINT NOT NULL,
  INDEX (user_id, rev)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /** @return list<string> */
    public static function tables(): array
    {
        $t = self::SYNC_TAIL;
        return [
            "CREATE TABLE IF NOT EXISTS project_folders (
  id         CHAR(36) PRIMARY KEY,
  user_id    INT NOT NULL,
  parent_id  CHAR(36) NULL,
  name       VARCHAR(255) NOT NULL,
  color      INT NULL,
  sort_order INT NOT NULL DEFAULT 0,
$t",
            "CREATE TABLE IF NOT EXISTS task_comments (
  id            CHAR(36) PRIMARY KEY,
  user_id       INT NOT NULL,
  task_id       CHAR(36) NOT NULL,
  project_id    CHAR(36) NULL,
  body          MEDIUMTEXT NULL,
  kind          VARCHAR(8) NOT NULL DEFAULT 'text',
  attachment_id CHAR(36) NULL,
  author_id     INT NULL,
  author_name   VARCHAR(64) NULL,
  INDEX (task_id),
$t",
            "CREATE TABLE IF NOT EXISTS time_entries (
  id         CHAR(36) PRIMARY KEY,
  user_id    INT NOT NULL,
  task_id    CHAR(36) NOT NULL,
  project_id CHAR(36) NULL,
  person_id  INT NULL,
  started_at BIGINT NOT NULL,
  ended_at   BIGINT NULL,
  seconds    INT NOT NULL DEFAULT 0,
  note       VARCHAR(500) NULL,
  INDEX (task_id),
  INDEX (person_id, ended_at),
$t",
            "CREATE TABLE IF NOT EXISTS task_links (
  id            CHAR(36) PRIMARY KEY,
  user_id       INT NOT NULL,
  task_id       CHAR(36) NOT NULL,
  depends_on_id CHAR(36) NOT NULL,
  project_id    CHAR(36) NULL,
  lag_days      INT NOT NULL DEFAULT 0,
  INDEX (task_id),
  INDEX (depends_on_id),
$t",
            "CREATE TABLE IF NOT EXISTS task_templates (
  id         CHAR(36) PRIMARY KEY,
  user_id    INT NOT NULL,
  project_id CHAR(36) NULL,
  name       VARCHAR(255) NOT NULL,
  body       MEDIUMTEXT NOT NULL,
$t",
            "CREATE TABLE IF NOT EXISTS task_reminders_sent (
  task_id   CHAR(36) NOT NULL,
  person_id INT NOT NULL,
  fire_at   BIGINT NOT NULL,
  channel   VARCHAR(16) NOT NULL,
  sent_at   BIGINT NOT NULL,
  PRIMARY KEY (task_id, person_id, fire_at, channel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public static function migrate(): void
    {
        $pdo = Db::pdo();
        foreach (['tasks' => self::TASK_COLUMNS, 'projects' => self::PROJECT_COLUMNS] as $table => $cols) {
            foreach ($cols as $col => $def) {
                if (!self::hasColumn($table, $col)) {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                }
            }
        }
        foreach (self::tables() as $sql) {
            $pdo->exec($sql);
        }
        // existing data: project tasks get kind=project; project-less ones stay in the inbox.
        $pdo->exec("UPDATE tasks SET kind = 'project' WHERE project_id IS NOT NULL AND kind <> 'project'");
        // projects keep today's order (newest first) as their initial manual order.
        $rows = $pdo->query('SELECT id, user_id FROM projects WHERE sort_order = 0 ORDER BY user_id, created_at DESC')->fetchAll();
        $n = [];
        $up = $pdo->prepare('UPDATE projects SET sort_order = ? WHERE id = ?');
        foreach ($rows as $r) {
            $n[$r['user_id']] = ($n[$r['user_id']] ?? 0) + 1;
            $up->execute([$n[$r['user_id']], $r['id']]);
        }
        foreach (['tasks' => ['t_due' => '(user_id, deleted, status, due_at)', 't_kind' => '(user_id, kind, deleted)']] as $table => $idx) {
            foreach ($idx as $name => $cols) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
                $st->execute([$table, $name]);
                if ((int)$st->fetchColumn() === 0) {
                    $pdo->exec("CREATE INDEX `$name` ON `$table` $cols");
                }
            }
        }
    }

    private static function hasColumn(string $table, string $col): bool
    {
        $st = Db::pdo()->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $st->execute([$table, $col]);
        return (int)$st->fetchColumn() > 0;
    }
}
