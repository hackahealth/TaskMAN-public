<?php

declare(strict_types=1);

namespace TaskMan;

/** Live authorization, shared by REST, MCP, sync and browser. */
final class Policy
{
    public const MODULES = ['projects', 'tasks', 'documents', 'contracts', 'finance', 'memories', 'contacts', 'ai', 'search', 'reports', 'portal', 'settings'];
    public static function permissions(Actor $a): array
    {
        if ($a->memberId === null) {
            return ['create_project' => $a->projectIds === null, 'modules' => self::MODULES, 'agents' => null];
        }
        $st = Db::pdo()->prepare('SELECT permissions FROM users WHERE id = ? AND owner_id = ?');
        $st->execute([$a->memberId, $a->userId]);
        $p = json_decode((string)$st->fetchColumn(), true) ?: [];
        return $p + ['create_project' => $a->role === 'admin', 'modules' => self::MODULES, 'agents' => null];
    }
    public static function module(Actor $a, string $module): void
    {
        if (!in_array($module, self::permissions($a)['modules'], true)) {
            throw new HttpError(403, "no access to module: $module");
        }
    }
    public static function agent(Actor $a, int $id): void
    {
        $ids = self::permissions($a)['agents'];
        if ($ids !== null && !in_array($id, array_map('intval', $ids), true)) {
            throw new HttpError(403, 'this AI connection is not allowed for this user');
        }
    }
    public static function createProject(Actor $a): void
    {
        self::module($a, 'projects');
        if (!self::permissions($a)['create_project'] || ($a->isAgent() && $a->projectIds !== null)) {
            throw new HttpError(403, 'creating projects is not allowed');
        }
    }
    public static function clean(Actor $a, array $p): array
    {
        $ids = $p['agents'] ?? null;
        if ($ids !== null) {
            $st = Db::pdo()->prepare('SELECT id FROM agents WHERE user_id = ?');
            $st->execute([$a->userId]);
            $ids = array_values(array_unique(array_map('intval', (array)$ids)));
            if (array_diff($ids, array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN)))) {
                throw new HttpError(400, 'unknown AI connection');
            }
        }
        return ['create_project' => !empty($p['create_project']), 'modules' => array_values(array_intersect(self::MODULES, (array)($p['modules'] ?? []))), 'agents' => $ids];
    }
    public static function moduleFor(string $name): ?string
    {
        if (preg_match('/^(me|get_agent_guide|list_users|save_user|set_project_access|project_members|list_connected_models|start_work_run|checkpoint_work_run|finish_work_run|get_handoff|get_project_context)$/', $name)) {
            return null;
        }
        return match (true) {
            in_array($name,['save_graph_relation','get_knowledge_graph','get_change_impact','get_mission_context'],true) => 'memories',
            str_contains($name,'proposal') => 'documents',
            $name === 'get_contract_account' || (bool)preg_match('/statement|invoice|receipt|finance|customer_/', $name) => 'finance',
            str_contains($name,'contract') && !str_contains($name,'task_contract') => 'contracts',
            $name === 'save_workflow_policy' => 'ai',
            in_array($name, ['list_work_runs','get_history','get_project_changes'], true) => 'reports',
            str_contains($name, 'memory') || in_array($name, ['remember', 'recall', 'forget', 'list_memories', 'memory_history', 'knowledge_links', 'consolidate_memories', 'reindex_memories']) => 'memories',
            str_starts_with($name, 'portal_') => 'portal',
            str_contains($name, 'compan') || str_contains($name, 'parties') => 'projects',
            str_contains($name, 'file') || $name === 'import_attachment' || str_contains($name, 'paradigm') || str_contains($name, 'document') || str_contains($name, 'upload') || str_contains($name, 'mdl') || str_contains($name, 'mdr') || str_contains($name, 'revision') || str_contains($name, 'transmittal') => 'documents',
            str_contains($name, 'task') || in_array($name, ['voice_command', 'get_dashboard', 'log_time', 'start_timer', 'stop_timer', 'plan_my_day'], true) || $name === 'create_subtasks' || $name === 'mark_processed' || $name === 'assign_project' => 'tasks',
            str_contains($name, 'contact') => 'contacts',
            $name === 'search' || $name === 'ask_project' => 'search',
            $name === 'reindex_knowledge' => 'documents',
            str_contains($name, 'settings') || str_contains($name, 'catalog') => 'settings',
            str_contains($name, 'agent') || str_contains($name, 'ai_') || str_contains($name, 'model') || str_contains($name, 'usage') => 'ai',
            str_contains($name, 'report') || str_contains($name, 'digest') => 'reports',
            str_contains($name, 'project') || str_contains($name, 'brief') => 'projects',
            default => null,
        };
    }
    public static function projectSelector(Actor $a): bool
    {
        return (bool)array_intersect(['projects','tasks','documents','contracts','finance','memories','contacts','reports','portal'], self::permissions($a)['modules']);
    }

    public static function tableModule(string $table): string
    {
        return ['projects' => 'projects','tasks' => 'tasks','files' => 'documents','attachments' => 'documents','contacts' => 'contacts','memories' => 'memories','history' => 'reports',
            'project_folders' => 'projects', 'task_comments' => 'tasks', 'time_entries' => 'tasks', 'task_links' => 'tasks', 'task_templates' => 'tasks'][$table];
    }
    public static function accessStamp(Actor $a): string
    {
        return hash('sha256', json_encode([$a->projectIds, $a->levels, self::permissions($a)]));
    }
}
