<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 scheduling tools (merged into Tools::all()): reminders, recurrence, snooze, templates, system health.
 * Same definition format as Tools.php: name => {description, input (JSON schema), read, run(Actor, args)}.
 */
final class ScheduleTools
{
    private static function s(string|array $type, string $desc, array $extra = []): array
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

    /**
     * The task, when the caller may change its schedule: project tasks need editor level (or being an assignee);
     * project-less tasks: owner/admin, the creator or an assignee.
     */
    public static function editableTask(Actor $a, array $in): array
    {
        $a->require('write');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        if ($a->isAgent() || $a->levels === null) {
            return $t;
        }
        $pid = $a->personId();
        $assignee = in_array($pid, Notify::ids($t['assignee_ids'] ?? null), true);
        if ($t['project_id'] !== null) {
            $lv = $a->level($t['project_id']);
            if (!$assignee && ($lv === null || Actor::LEVELS[$lv] < Actor::LEVELS['editor'])) {
                throw new HttpError(403, 'your access to this project is not enough (needs editor / ویرایش)');
            }
            return $t;
        }
        if (!$assignee && (int)($t['created_by_id'] ?? 0) !== $pid) {
            throw new HttpError(403, 'only the creator, an assignee or an admin can change this task');
        }
        return $t;
    }

    public static function setRecurrence(Actor $a, array $in): array
    {
        $t = self::editableTask($a, $in);
        if (!array_key_exists('recurrence', $in)) {
            throw new HttpError(400, "'recurrence' is required (an object, or null to stop repeating)");
        }
        $rule = Recurrence::validate($in['recurrence'], $t['due_at'] === null ? null : (int)$t['due_at']);
        Sync::serverUpdate('tasks', $t['id'], ['recurrence' => $rule ? json_encode($rule, JSON_UNESCAPED_UNICODE) : null]);
        History::log($a, $t['project_id'], $t['id'], 'task_updated', ($rule ? 'تکرار: ' . Recurrence::describe($rule) : 'بدون تکرار') . ' — ' . $t['title']);
        $after = Tasks::get($a, $t['id']);
        TaskEvents::changed($a, $t, $after);
        $next = $rule ? Recurrence::next($rule, $t['due_at'] === null ? null : (int)$t['due_at'], Auth::now()) : null;
        return ['ok' => true, 'task_id' => $t['id'], 'recurrence' => $rule, 'description' => Recurrence::describe($rule),
            'next_due_at' => $next, 'next_due' => $next ? Jalali::format($next, true, null, false) : null];
    }

    /** @return array<string, array{description:string, input:array, read:bool, run:callable}> */
    public static function tools(): array
    {
        $uuid = fn (string $d) => self::s('string', $d, ['format' => 'uuid']);
        $tid = $uuid('Task id (UUID).');
        $offsets = self::s(['array', 'null'], 'Minutes before due_at to remind, e.g. [1440, 60] (one day and one hour before). null = the person\'s default.',
            ['items' => ['type' => 'integer']]);
        $rec = self::s(['object', 'null'], 'Repeat rule: {"freq":"daily|weekly|monthly|interval","every":1,"weekdays":[0..6] (0 = Saturday),'
            . '"month_day":1..31 (Jalali day of month),"mode":"calendar|completion","until":ms|null,"count":n|null}. null stops repeating. '
            . 'calendar = next slot on the schedule after the previous due date (missed slots skipped); completion = counted from when it was done.');
        $body = self::s('object', 'Template body: {"title","description","priority":0..3,"tags","checklist":[{"t":"text"}],'
            . '"subtasks":[{"title","offset_days","assignee_ids"}],"due_offset_days","remind_offsets","recurrence","assignee_ids","assign_mode","visibility"}. '
            . 'A template with recurrence = a recurring checklist.');
        return [
            'set_reminder' => [
                'description' => 'Set the reminders of a task: remind_offsets (minutes before the due time) and/or one manual reminder time remind_at. '
                    . 'Reminders go to the assignees (or the creator) by Bale/Telegram/e-mail as each person chose.',
                'input' => self::obj(['task_id' => $tid, 'remind_offsets' => $offsets,
                    'remind_at' => self::s(['string', 'integer', 'null'], 'One reminder at this time (ISO date-time or ms). null clears it.')], ['task_id']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Reminders::set($a, $i),
            ],
            'set_recurrence' => [
                'description' => 'Make a task repeat (or stop repeating). When a repeating task is done, its next instance is created '
                    . 'automatically with the same title, people, checklist (unchecked), tags and reminders.',
                'input' => self::obj(['task_id' => $tid, 'recurrence' => $rec], ['task_id', 'recurrence']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => self::setRecurrence($a, $i),
            ],
            'snooze_task' => [
                'description' => 'Postpone a task: move its due date by N days (default 1; a late task moves to N days from today), '
                    . 'or give remind_at to be reminded again at that time.',
                'input' => self::obj(['task_id' => $tid, 'days' => self::s('integer', 'Days to postpone (1..365, default 1).'),
                    'remind_at' => self::s(['string', 'integer', 'null'], 'Instead of moving the due date: remind again at this time (ISO or ms).')], ['task_id']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Reminders::snooze($a, $i),
            ],
            'list_templates' => [
                'description' => 'Task templates (checklists, standard procedures, recurring routines). With project_id: that project\'s plus the general ones.',
                'input' => self::obj(['project_id' => $uuid('Project id (optional).')]),
                'read' => true,
                'run' => fn (Actor $a, array $i) => Templates::list($a, $i),
            ],
            'save_template' => [
                'description' => 'Create or update a task template (template_id to update; delete=true removes it).',
                'input' => self::obj(['template_id' => $uuid('Template to update (omit to create).'), 'name' => self::s('string', 'Template name.'),
                    'project_id' => $uuid('Project the template belongs to (omit/null = general).'), 'body' => $body,
                    'delete' => self::s('boolean', 'Remove the template.')]),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Templates::save($a, $i),
            ],
            'apply_template' => [
                'description' => 'Create a task (with its sub-tasks and checklist) from a template. Returns the created task ids (main task first).',
                'input' => self::obj(['template_id' => $uuid('Template id.'), 'project_id' => $uuid('Project for the new task (default: the template\'s).'),
                    'due_at' => self::s(['string', 'integer'], 'Due date of the main task (ISO or ms). Sub-task offsets count from it.'),
                    'start_at' => self::s(['string', 'integer'], 'Start date (ISO or ms; default now).'),
                    'title' => self::s('string', 'Title instead of the template\'s.'),
                    'assignee_ids' => self::s('array', 'People (users.id) instead of the template\'s.', ['items' => ['type' => 'integer']])],
                    ['template_id']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => Templates::apply($a, $i),
            ],
            'system_health' => [
                'description' => 'Owner/admin: health of the TaskMAN server — cron, Bale/Telegram webhooks, mail, storages and the Windows agent, '
                    . 'reminder queue, database schema, PHP, disk space, recent errors, published app version.',
                'input' => self::obj([]),
                'read' => true,
                'run' => fn (Actor $a, array $i) => Health::report($a),
            ],
        ];
    }
}
