<?php

declare(strict_types=1);

namespace TaskMan;

/** 1.7 REST routes of the task manager (server core). Called from public/index.php before the main switch. */
final class TaskRoutes
{
    public static function handle(string $path, string $method): void
    {
        if (!str_starts_with($path, '/api/')) {
            return;
        }
        $u = '([0-9a-fA-F-]{36})';
        $m = [];
        switch (true) {
            case $method === 'GET' && $path === '/api/dashboard':
                Http::json(Dashboard::dashboard(Auth::actor(), $_GET));
                // no break
            case $method === 'GET' && $path === '/api/tasks/query':
                Http::json(Dashboard::query(Auth::actor(), $_GET));
                // no break
            case $method === 'GET' && $path === '/api/people':
                $a = Auth::actor();
                $a->require('read');
                $pid = Util::id($_GET, 'project_id', false);
                if ($pid !== null) {
                    Projects::get($a, $pid);
                }
                Http::json(['people' => array_values(array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'],
                    'initials' => $p['initials']], Tasks::people($a->userId, $pid))), 'me' => $a->personId()]);
                // no break
            case $method === 'POST' && $path === '/api/projects/order':
                Http::json(ProjectOrder::save(Auth::actor(), Http::body()));
                // no break
            case $method === 'GET' && $path === '/api/projects/order':
                $a = Auth::actor();
                $a->require('read');
                Http::json(ProjectOrder::current($a));
                // no break
            case $method === 'DELETE' && preg_match("#^/api/tasks/links/$u$#", $path, $m) === 1:
                Http::json(TaskLinks::remove(Auth::actor(), strtolower($m[1])));
                // no break
            case $method === 'POST' && preg_match("#^/api/tasks/$u/assign$#", $path, $m) === 1:
                $a = Auth::actor();
                $a->require('write');
                Policy::module($a, 'tasks');
                Http::json(Atomic::run($a->userId, fn () => Tasks::assign($a, strtolower($m[1]), Http::body())));
                // no break
            case $method === 'POST' && preg_match("#^/api/tasks/$u/timer/start$#", $path, $m) === 1:
                Http::json(TimeLog::start(self::tasks(), strtolower($m[1]), Http::body()));
                // no break
            case $method === 'POST' && preg_match("#^/api/tasks/$u/timer/stop$#", $path, $m) === 1:
                Http::json(TimeLog::stop(self::tasks(), strtolower($m[1]), Http::body()));
                // no break
            case $method === 'POST' && $path === '/api/timer/stop':
                Http::json(TimeLog::stop(self::tasks(), null, Http::body()));
                // no break
            case $method === 'GET' && $path === '/api/timer':
                $a = self::tasks();
                $run = TimeLog::running($a);
                Http::json(['running' => $run ? ['id' => $run['id'], 'task_id' => $run['task_id'], 'started_at' => (int)$run['started_at']] : null]);
                // no break
            case $method === 'POST' && preg_match("#^/api/tasks/$u/time$#", $path, $m) === 1:
                Http::json(TimeLog::add(self::tasks(), strtolower($m[1]), Http::body()));
                // no break
            case $method === 'GET' && preg_match("#^/api/tasks/$u/time$#", $path, $m) === 1:
                Http::json(TimeLog::forTask(self::tasks(), strtolower($m[1])));
                // no break
            case $method === 'POST' && preg_match("#^/api/tasks/$u/links$#", $path, $m) === 1:
                Http::json(TaskLinks::add(self::tasks(), strtolower($m[1]), Http::body()));
                // no break
            case $method === 'GET' && preg_match("#^/api/tasks/$u/links$#", $path, $m) === 1:
                $a = self::tasks();
                Tasks::get($a, strtolower($m[1]));
                Http::json(TaskLinks::forTask($a, strtolower($m[1])));
                // no break
            case $method === 'POST' && preg_match("#^/api/tasks/$u/comments$#", $path, $m) === 1:
                Http::json(TaskComments::add(self::tasks(), strtolower($m[1]), Http::body()));
                // no break
            case $method === 'GET' && preg_match("#^/api/tasks/$u/comments$#", $path, $m) === 1:
                Http::json(TaskComments::list(self::tasks(), strtolower($m[1]), $_GET));
        }
    }

    private static function tasks(): Actor
    {
        $a = Auth::actor();
        Policy::module($a, 'tasks');
        return $a;
    }
}
