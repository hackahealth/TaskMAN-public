<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Plain Markdown context for models that cannot call tools at all: the user gives the model a link
 * (read-only token in the URL) or pastes this text, and the model answers with a JSON change-list
 * that the user applies in the web app (POST /api/batch).
 */
final class Export
{
    public static function markdown(Actor $a, ?string $projectId): string
    {
        $md = "# TaskMAN context\n\n" . Guide::noToolsInstructions() . "\n\n## Agent guide\n\n" . Guide::text() . "\n\n";

        $pending = Pending::get($a);
        $md .= "## Pending work\n\n### Inbox (no project)\n";
        foreach ($pending['inbox'] as $t) {
            $md .= "- task_id `{$t['id']}` [{$t['source']}" . (isset($t['phone']) ? " {$t['phone']}" : '') . ", {$t['created_time']}] "
                . "**{$t['title']}**" . ($t['description'] ? ': ' . self::one($t['description']) : '') . "\n";
        }
        $md .= "\n### Notes not yet processed\n";
        foreach ($pending['unprocessed_notes'] as $t) {
            $md .= "- task_id `{$t['id']}` ({$t['project_name']}) **{$t['title']}**: " . self::one($t['description']) . "\n";
        }
        $md .= "\n### Projects with stale brief\n";
        foreach ($pending['stale_briefs'] as $p) {
            $md .= "- project_id `{$p['id']}` {$p['name']} ({$p['new_events']} new events)\n";
        }

        $md .= "\n## Projects\n";
        foreach (Projects::list($a) as $p) {
            $md .= "- project_id `{$p['id']}` **{$p['name']}** ({$p['type']}) — open tasks: {$p['open_tasks']}"
                . ($p['description'] ? ' — ' . self::one($p['description']) : '') . "\n";
        }

        if ($projectId !== null) {
            $c = Projects::context($a, $projectId);
            $md .= "\n## Project: {$c['project']['name']}\n\n### Brief\n" . ($c['brief'] ?: '_(none)_') . "\n\n### Open tasks\n";
            $walk = function (array $nodes, int $depth) use (&$walk, &$md) {
                foreach ($nodes as $n) {
                    $md .= str_repeat('  ', $depth) . "- [{$n['status']}] `{$n['id']}` {$n['title']}\n";
                    $walk($n['subtasks'] ?? [], $depth + 1);
                }
            };
            $walk($c['open_tasks'], 0);
            $md .= "\n### Memories\n";
            foreach ($c['memories'] as $m) {
                $md .= "- ({$m['kind']}) " . self::one($m['content']) . "\n";
            }
            $md .= "\n### Contacts\n";
            foreach ($c['contacts'] as $p) {
                $md .= "- {$p['name']} {$p['phone']}" . ($p['role'] ? " ({$p['role']})" : '') . "\n";
            }
            $md .= "\n### Recent activity\n";
            foreach ($c['recent_activity'] as $h) {
                $md .= "- {$h['created_time']} {$h['actor_name']}: {$h['action']} " . self::one((string)$h['details']) . "\n";
            }
        }
        return $md;
    }

    private static function one(string $s, int $max = 300): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }
}
