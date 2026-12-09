<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 REST routes of the scheduling group (called from index.php before the main switch):
 *  POST /api/tasks/{id}/reminders {remind_offsets?, remind_at?}   GET /api/reminders?days=7 (my upcoming reminders)
 *  POST /api/tasks/{id}/recurrence {recurrence|null}             POST /api/tasks/{id}/snooze {days?|remind_at?}
 *  GET/POST /api/templates   POST /api/templates/{id}/apply {project_id?, due_at?, start_at?, assignee_ids?}   DELETE /api/templates/{id}
 *  GET/POST /api/settings/notify
 *  GET/POST /api/integrations/gcal   GET /api/integrations/gcal/start   GET /api/integrations/gcal/callback
 *  GET /api/health
 * Task writes go through Tools::call so the same access checks apply as for AI tools.
 */
final class ScheduleRoutes
{
    public static function handle(string $path, string $method): void
    {
        if (!str_starts_with($path, '/api/')) {
            return;
        }
        $uuid = '([0-9a-fA-F-]{36})';
        if ($path === '/api/integrations/gcal/callback' && $method === 'GET') {
            GoogleCalendar::callback();
        }
        if ($method === 'POST' && preg_match("#^/api/tasks/$uuid/(reminders|recurrence|snooze)$#", $path, $m)) {
            $tool = ['reminders' => 'set_reminder', 'recurrence' => 'set_recurrence', 'snooze' => 'snooze_task'][$m[2]];
            $body = Http::body();
            if ($m[2] === 'recurrence' && !array_key_exists('recurrence', $body)) {
                $body = ['recurrence' => $body ?: null];
            }
            Http::json(Tools::call(Auth::actor(), $tool, ['task_id' => strtolower($m[1])] + $body));
        }
        switch (true) {
            case $path === '/api/reminders' && $method === 'GET':
                Http::json(Reminders::upcoming(Auth::actor(), max(1, min(60, (int)($_GET['days'] ?? 7)))));
                // no break
            case $path === '/api/templates' && $method === 'GET':
                Http::json(Tools::call(Auth::actor(), 'list_templates', isset($_GET['project_id']) ? ['project_id' => (string)$_GET['project_id']] : []));
                // no break
            case $path === '/api/templates' && $method === 'POST':
                Http::json(Tools::call(Auth::actor(), 'save_template', Http::body()));
                // no break
            case $method === 'DELETE' && preg_match("#^/api/templates/$uuid$#", $path, $m) === 1:
                Http::json(Tools::call(Auth::actor(), 'save_template', ['template_id' => strtolower($m[1]), 'delete' => true]));
                // no break
            case $method === 'POST' && preg_match("#^/api/templates/$uuid/apply$#", $path, $m) === 1:
                Http::json(Tools::call(Auth::actor(), 'apply_template', ['template_id' => strtolower($m[1])] + Http::body()));
                // no break
            case $path === '/api/settings/notify' && $method === 'GET':
                Http::json(Notify::getSettings(Auth::actor()));
                // no break
            case $path === '/api/settings/notify' && $method === 'POST':
                Http::json(Notify::saveSettings(Auth::actor(), Http::body()));
                // no break
            case $path === '/api/integrations/gcal' && $method === 'GET':
                Http::json(GoogleCalendar::status(Auth::actor()));
                // no break
            case $path === '/api/integrations/gcal' && $method === 'POST':
                Http::json(GoogleCalendar::save(Auth::actor(), Http::body()));
                // no break
            case $path === '/api/integrations/gcal/start':
                Http::json(GoogleCalendar::start(Auth::actor()));
                // no break
            case $path === '/api/health' && $method === 'GET':
                Http::json(Health::report(Auth::actor()));
        }
    }
}
