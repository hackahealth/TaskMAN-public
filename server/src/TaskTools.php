<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 task-manager tools (server core), merged into Tools::all(). Same format as Tools.php: description, input
 * (JSON schema), read, run. 'task_access' => true tells Tools::call that the tool checks per-task rights itself
 * (assignees and general tasks), instead of the generic project-level check for members.
 */
final class TaskTools
{
    private static function s(string $type, string $desc, array $extra = []): array
    {
        return ['type' => $type, 'description' => $desc] + $extra;
    }

    private static function obj(array $props, array $required = []): array
    {
        $o = ['type' => 'object', 'properties' => (object)$props, 'additionalProperties' => false];
        if ($required) {
            $o['required'] = $required;
        }
        return $o;
    }

    /** @return array<string, array{description:string, input:array, read:bool, run:callable}> */
    public static function tools(): array
    {
        $uuid = fn (string $d) => self::s('string', $d, ['format' => 'uuid']);
        $tid = $uuid('Task id (UUID).');
        $ids = fn (string $d) => self::s('array', $d, ['items' => ['type' => 'integer']]);
        $tz = self::s('string', 'IANA time zone for "today" (default Asia/Tehran).');
        return [
            'get_dashboard' => [
                'description' => 'Task dashboard: today, overdue, this week, important tasks per project, general (project-less) '
                    . 'tasks, tasks I delegated, waiting for review, blocked, workload per person and the Eisenhower matrix '
                    . '(do / plan / delegate / drop). scope "me" (default) = my tasks; "all" = everything I can see.',
                'input' => self::obj([
                    'scope' => self::s('string', 'me (default) or all.', ['enum' => ['me', 'all']]),
                    'person_id' => self::s('integer', 'Owner/admin: look at another person (users.id).'),
                    'limit' => self::s('integer', 'Max tasks per list (default 50).'),
                    'per_project' => self::s('integer', 'Tasks per project in important_by_project (default 5).'),
                    'tz' => $tz,
                ]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Dashboard::dashboard($a, $i),
            ],
            'query_tasks' => [
                'description' => 'Search tasks across projects with filters. Returns {tasks, total}.',
                'input' => self::obj([
                    'status' => self::s('string', 'Comma list of todo, doing, blocked, review, done, cancelled — or "open".'),
                    'project_id' => self::s('string', 'Project id, or "none" for tasks without a project.'),
                    'kind' => self::s('string', 'inbox, general or project.', ['enum' => TaskSchema::KINDS]),
                    'assignee' => self::s('string', '"me", "none" or a person id.'),
                    'priority_min' => self::s('integer', '0 low … 3 urgent.'),
                    'due_from' => self::s('string', 'Due on/after (date or ms).'),
                    'due_to' => self::s('string', 'Due on/before (date or ms).'),
                    'tag' => self::s('string', 'One tag.'),
                    'q' => self::s('string', 'Text in title or description.'),
                    'starred' => self::s('boolean', 'Only starred (true) / not starred (false).'),
                    'sort' => self::s('string', 'important (default), due, priority, updated.', ['enum' => ['important', 'due', 'priority', 'updated']]),
                    'limit' => self::s('integer', 'Page size (default 100, max 500).'),
                    'offset' => self::s('integer', 'Page offset.'),
                ]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Dashboard::query($a, array_map(fn ($v) => is_bool($v) ? ($v ? '1' : '0') : $v, $i)),
            ],
            'assign_task' => [
                'description' => 'Assign a task to people (users.id from list_users / GET /api/people). assign_mode "first": the '
                    . 'first assignee who finishes closes it; "all": everyone must finish. A private general task takes one '
                    . 'assignee. An empty list unassigns. Assigning an inbox item makes it a general task.',
                'input' => self::obj([
                    'task_id' => $tid, 'assignee_ids' => $ids('People to assign (replaces the list).'),
                    'assign_mode' => self::s('string', 'first (default) or all.', ['enum' => TaskSchema::ASSIGN_MODES]),
                    'watcher_ids' => $ids('People who follow the task (replaces the list).'),
                ], ['task_id', 'assignee_ids']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => Atomic::run($a->userId, fn () => Tasks::assign($a, Util::id($i, 'task_id'), $i)),
            ],
            'add_task_comment' => [
                'description' => 'Add a comment to a task (visible to everyone who sees the task).',
                'input' => self::obj([
                    'task_id' => $tid, 'body' => self::s('string', 'Comment text.'),
                    'kind' => self::s('string', 'text (default), voice or photo (with attachment_id).', ['enum' => TaskComments::KINDS]),
                    'attachment_id' => $uuid('Attachment of this task (voice/photo).'),
                ], ['task_id']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => TaskComments::add($a, Util::id($i, 'task_id'), $i),
            ],
            'list_task_comments' => [
                'description' => 'Comments of a task, oldest first.',
                'input' => self::obj(['task_id' => $tid, 'limit' => self::s('integer', 'Max (default 100).')], ['task_id']),
                'read' => true,
                'run' => fn (Actor $a, array $i) => TaskComments::list($a, Util::id($i, 'task_id'), $i),
            ],
            'log_time' => [
                'description' => 'Record time spent on a task: seconds (or minutes), or started_at + ended_at. Adds to the '
                    . "task's time_spent_sec. AIs: report tokens with complete_task/report_usage instead of time.",
                'input' => self::obj([
                    'task_id' => $tid, 'seconds' => self::s('integer', 'Duration in seconds.'),
                    'minutes' => self::s('number', 'Duration in minutes (instead of seconds).'),
                    'started_at' => self::s('string', 'Start (date-time or ms).'), 'ended_at' => self::s('string', 'End (date-time or ms).'),
                    'note' => self::s('string', 'What was done.'),
                ], ['task_id']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => TimeLog::add($a, Util::id($i, 'task_id'), $i),
            ],
            'start_timer' => [
                'description' => 'Start a timer on a task for the calling person (stops their other running timer).',
                'input' => self::obj(['task_id' => $tid, 'note' => self::s('string', 'Optional note.')], ['task_id']),
                'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => TimeLog::start($a, Util::id($i, 'task_id'), $i),
            ],
            'stop_timer' => [
                'description' => "Stop the calling person's running timer (optionally only if it runs on task_id).",
                'input' => self::obj(['task_id' => $tid, 'note' => self::s('string', 'What was done.')]),
                'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => TimeLog::stop($a, Util::id($i, 'task_id', false), $i),
            ],
            'link_tasks' => [
                'description' => 'Make task_id wait for depends_on_id (finish-to-start, plus lag_days). Loops are refused. When '
                    . 'the upstream chain makes a task miss its due date, the task gets delay_risk and its people are told.',
                'input' => self::obj([
                    'task_id' => $tid, 'depends_on_id' => $uuid('The task that must finish first.'),
                    'lag_days' => self::s('integer', 'Days to wait after it finishes (default 0).'),
                ], ['task_id', 'depends_on_id']), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => TaskLinks::add($a, Util::id($i, 'task_id'), $i),
            ],
            'unlink_tasks' => [
                'description' => 'Remove a dependency: by link_id, or by task_id + depends_on_id.',
                'input' => self::obj([
                    'link_id' => $uuid('Link id (from link_tasks or get_task.links).'),
                    'task_id' => $tid, 'depends_on_id' => $uuid('Upstream task.'),
                ]), 'read' => false, 'task_access' => true,
                'run' => fn (Actor $a, array $i) => TaskLinks::remove($a, self::linkId($a, $i)),
            ],
            'set_project_order' => [
                'description' => 'Owner/admin: arrange projects — folders (create with a new UUID + name, nest with parent_id, '
                    . 'order with sort_order) and projects (folder_id, sort_order ascending, pinned).',
                'input' => self::obj([
                    'folders' => self::s('array', 'Folders.', ['items' => self::obj([
                        'id' => $uuid('Folder id (new UUID to create).'), 'name' => self::s('string', 'Name.'),
                        'parent_id' => $uuid('Parent folder or null.'), 'sort_order' => self::s('integer', 'Order.'),
                        'color' => self::s('integer', 'ARGB color.'), 'deleted' => self::s('boolean', 'Remove the folder.'),
                    ], ['id'])]),
                    'projects' => self::s('array', 'Projects.', ['items' => self::obj([
                        'id' => $uuid('Project id.'), 'folder_id' => $uuid('Folder or null.'),
                        'sort_order' => self::s('integer', 'Order (ascending).'), 'pinned' => self::s('boolean', 'Pinned on top.'),
                    ], ['id'])]),
                ]), 'read' => false,
                'run' => fn (Actor $a, array $i) => ProjectOrder::save($a, $i),
            ],
            'plan_my_day' => [
                'description' => 'Suggested order of work for today for the calling person (or person_id, owner/admin): overdue '
                    . 'and due-today first, then important work, filled to the available hours with task estimates. No AI '
                    . 'call — use it as a starting point and explain it to the user.',
                'input' => self::obj([
                    'person_id' => self::s('integer', 'Owner/admin: plan for another person.'),
                    'hours' => self::s('number', 'Hours available today (default 8).'), 'tz' => $tz,
                ]), 'read' => true,
                'run' => fn (Actor $a, array $i) => Dashboard::planDay($a, $i),
            ],
        ];
    }

    /** 1.7 task fields shared by create_task / update_task (Tools.php). */
    public static function fieldProps(): array
    {
        $ids = fn (string $d) => self::s('array', $d, ['items' => ['type' => 'integer']]);
        return [
            'kind' => self::s('string', 'Without a project: inbox (unsorted, default) or general (a real task with no project).',
                ['enum' => ['inbox', 'general']]),
            'visibility' => self::s('string', 'General tasks: private (default: creator, assignees, watchers) or team (every member).',
                ['enum' => TaskSchema::VISIBILITY]),
            'assignee_ids' => $ids('People (users.id) responsible; a private task takes one. AIs use claim_task instead.'),
            'assign_mode' => self::s('string', 'first (default): the first assignee who finishes closes it; all: everyone must finish.',
                ['enum' => TaskSchema::ASSIGN_MODES]),
            'watcher_ids' => $ids('People who follow the task.'),
            'start_at' => self::s('string', 'Start date (date or ms).'),
            'estimate_min' => self::s('integer', 'Estimated work in minutes.'),
            'starred' => self::s('boolean', 'Important flag (independent of priority).'),
            'blocked_reason' => self::s('string', 'Why it is blocked (required with status blocked).'),
            'checklist' => self::s('array', 'Checklist items {id?, t: text, d: done}. Replaces the list.', ['items' => self::obj([
                'id' => self::s('string', 'Short id (kept when editing).'), 't' => self::s('string', 'Text.'),
                'd' => self::s('boolean', 'Done.'),
            ], ['t'])]),
            'tags' => self::s('array', 'Tags (replaces the list).', ['items' => ['type' => 'string']]),
        ];
    }

    private static function linkId(Actor $a, array $i): string
    {
        if (!empty($i['link_id'])) {
            return Util::id($i, 'link_id');
        }
        $st = Db::pdo()->prepare('SELECT id FROM task_links WHERE user_id = ? AND task_id = ? AND depends_on_id = ? AND deleted = 0');
        $st->execute([$a->userId, Util::id($i, 'task_id'), Util::id($i, 'depends_on_id')]);
        $id = $st->fetchColumn();
        if (!$id) {
            throw new HttpError(404, 'link not found');
        }
        return (string)$id;
    }
}
