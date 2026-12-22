<?php

declare(strict_types=1);

namespace TaskMan;

/** Work waiting for an AI: inbox triage, sub-task extraction from notes, stale project briefs. */
final class Pending
{
    public static function get(Actor $a, array $in = []): array
    {
        $a->require('read');
        $pdo = Db::pdo();
        // 2.1: compact by default — 10 items per list, long text cut to 300 characters (truncated:true); counts has the
        // totals (lists are read up to $cap rows) and has_more says which lists were cut. limit raises it up to 100.
        $limit = max(1, min(100, (int)($in['limit'] ?? 10)));
        $cap = 200;
        $out = ['inbox' => [], 'unprocessed_notes' => [], 'stale_briefs' => []];

        if ($a->canProject(null)) {
            $st = $pdo->prepare("SELECT id, title, LEFT(description, 301) AS description, source, source_ref, created_at FROM tasks
                                  WHERE user_id = ? AND deleted = 0 AND project_id IS NULL AND parent_id IS NULL
                                    AND status <> 'done' ORDER BY created_at DESC LIMIT $cap");
            $st->execute([$a->userId]);
            foreach ($st->fetchAll() as $t) {
                if (in_array($t['source'], ['call', 'sms'], true)) {
                    $t['phone'] = $t['source_ref'];
                }
                unset($t['source_ref']);
                $out['inbox'][] = Util::withTime($t);
            }
        }

        $st = $pdo->prepare("SELECT t.id, t.project_id, p.name AS project_name, t.title, LEFT(t.description, 301) AS description, t.source, t.desc_changed_at
                               FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                              WHERE t.user_id = ? AND t.deleted = 0 AND t.status <> 'done'
                                AND t.description IS NOT NULL AND t.description <> ''
                                AND t.desc_changed_at IS NOT NULL AND t.desc_changed_at > COALESCE(t.processed_at, 0)
                              ORDER BY t.desc_changed_at DESC LIMIT $cap");
        $st->execute([$a->userId]);
        foreach ($st->fetchAll() as $t) {
            if ($a->canProject($t['project_id'])) {
                $out['unprocessed_notes'][] = Util::withTime($t);
            }
        }

        $st = $pdo->prepare("SELECT p.id, p.name, p.brief_updated_at,
                                    (SELECT COUNT(*) FROM history h WHERE h.project_id = p.id AND h.deleted = 0
                                       AND h.action <> 'brief_updated' AND h.created_at > COALESCE(p.brief_updated_at, 0)) AS new_events
                               FROM projects p WHERE p.user_id = ? AND p.deleted = 0 AND p.status <> 'archived'");
        $st->execute([$a->userId]);
        foreach ($st->fetchAll() as $p) {
            if ((int)$p['new_events'] > 0 && $a->canProject($p['id'])) {
                $out['stale_briefs'][] = Util::withTime($p);
            }
        }
        // Tasks the user permitted an AI to do: this agent's own and "any AI, first come".
        $out['permitted_tasks'] = $a->isAgent() ? Ai::myTasks($a, ['limit' => $cap])['tasks'] : [];
        // AI work done by another model that waits for a second look (review_task approve / reject).
        $out['to_review'] = Tasks::toReview($a, $cap);
        // Projects whose document signers (prepared / checked / approved by) are not chosen: ask the user.
        $out['projects_without_signers'] = $a->isAgent() || $a->isAdmin() ? Signers::missing($a) : [];
        // Client portal: projects whose review codes / brand are not asked yet, and comment sheets waiting for replies.
        $out['projects_without_portal_setup'] = $a->isAgent() || $a->isAdmin() ? PortalAdmin::missing($a) : [];
        $out['portal_comment_sheets'] = PortalAdmin::waiting($a);
        $out['unfinished_runs'] = in_array('reports', Policy::permissions($a)['modules'], true) ? array_values(array_filter(WorkRuns::list($a, ['limit' => 100, 'explicit_only' => true])['runs'], fn ($r) => !$r['implicit'] && in_array($r['effective_status'], ['running','interrupted','blocked'], true))) : [];
        // A run here is a pointer: the full report and its events come from get_handoff / list_work_runs.
        $out['unfinished_runs'] = array_map(fn ($r) => array_intersect_key($r, array_flip(['id','project_id','task_id','agent','model',
            'goal','status','effective_status','report','remaining','blockers','next_step','started_at','updated_at'])), $out['unfinished_runs']);
        $q = Db::pdo()->prepare('SELECT id,name FROM projects WHERE user_id=? AND deleted=0 AND file_view_confirmed=0');
        $q->execute([$a->userId]);
        $out['projects_without_document_setup'] = array_values(array_filter($q->fetchAll(), fn ($p) => $a->canProject($p['id'])));
        $modules = Policy::permissions($a)['modules'];
        if (!in_array('tasks', $modules, true)) {
            foreach (['inbox','unprocessed_notes','permitted_tasks','to_review'] as $key) {
                $out[$key] = [];
            }
        }
        if (!in_array('projects', $modules, true)) {
            $out['stale_briefs'] = [];
        }
        if (!in_array('documents', $modules, true)) {
            $out['projects_without_signers'] = [];
            $out['projects_without_document_setup'] = [];
        }
        if (!in_array('portal', $modules, true)) {
            $out['portal_comment_sheets'] = [];
            $out['projects_without_portal_setup'] = [];
        }
        // 2.3: write-backs that never came and AI writes refused for damaging the text (the user decides)
        [$out['missed_writebacks'], $out['quarantined_writes']] = WriteBack::pending($a, $cap);
        $out['counts'] = array_map('count', $out);
        $out['has_more'] = [];
        foreach ($out['counts'] as $key => $n) {
            $out['has_more'][$key] = $n > $limit;
            $out[$key] = array_map([self::class, 'shorten'], array_slice($out[$key], 0, $limit));
        }
        $out['limit'] = $limit;
        return $out;
    }

    /** Cut long text fields of one item to 300 characters and say so. */
    private static function shorten(array $item): array
    {
        foreach (['description', 'result', 'goal', 'report', 'remaining', 'blockers', 'next_step'] as $f) {
            if (isset($item[$f]) && is_string($item[$f]) && mb_strlen($item[$f]) > 300) {
                $item[$f] = mb_substr($item[$f], 0, 300) . '…';
                $item['truncated'] = true;
            }
        }
        return $item;
    }
}
