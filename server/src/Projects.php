<?php

declare(strict_types=1);

namespace TaskMan;

final class Projects
{
    public const TYPES = ['general', 'engineering', 'software', 'skill', 'other'];

    public static function get(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM projects WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$id, $a->userId]);
        $p = $st->fetch();
        if (!$p) {
            throw new HttpError(404, 'project not found');
        }
        $a->requireProject($id);
        return $p;
    }

    public static function list(Actor $a, bool $includeArchived = false): array
    {
        $a->require('read');
        $sql = 'SELECT p.id, p.name, p.code, p.client_code, p.client_name, p.description, p.type, p.status, p.brief_updated_at, p.updated_at, p.folder_id, p.sort_order, p.pinned,
                       (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.deleted = 0 AND t.status NOT IN (\'done\', \'cancelled\')) AS open_tasks,
                       (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.deleted = 0) AS total_tasks,
                       (SELECT COALESCE(SUM(u.input_tokens + u.output_tokens), 0) FROM ai_usage u WHERE u.project_id = p.id) AS tokens
                  FROM projects p WHERE p.user_id = ? AND p.deleted = 0'
            . ($includeArchived ? '' : " AND p.status <> 'archived'") . ' ORDER BY p.pinned DESC, p.sort_order, p.created_at DESC';
        $st = Db::pdo()->prepare($sql);
        $st->execute([$a->userId]);
        $rows = array_values(array_filter($st->fetchAll(), fn ($p) => $a->canProject($p['id'])));
        return array_map([Util::class, 'withTime'], $rows);
    }

    public static function create(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::createProject($a);
        $id = Sync::uuid();
        $type = in_array($in['type'] ?? '', self::TYPES, true) ? $in['type'] : 'general';
        Sync::serverInsert('projects', [
            'id' => $id, 'user_id' => $a->userId, 'name' => Util::str($in, 'name', 255, true),
            'description' => Util::str($in, 'description', 20000), 'type' => $type, 'status' => 'active',
            'code' => Util::str($in, 'code', 64), 'client_code' => Util::str($in, 'client_code', 64),
            'client_name' => Util::str($in, 'client_name', 255),
            'profile' => array_key_exists('profile', $in) ? self::profileJson($in['profile']) : null,
        ]);
        if ($a->memberId !== null) {
            Db::pdo()->prepare("REPLACE INTO project_members (project_id,member_id,level,created_at) VALUES (?,?,'manager',?)")->execute([$id,$a->memberId,Auth::now()]);
        }
        History::log($a, $id, null, 'project_created', (string)$in['name']);
        return ['project_id' => $id];
    }

    public static function update(Actor $a, array $in): array
    {
        $a->require('write');
        $id = Util::id($in, 'project_id');
        $p = self::get($a, $id);
        $f = [];
        foreach (['name' => 255, 'description' => 20000, 'code' => 64, 'client_code' => 64, 'client_name' => 255] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $f[$k] = Util::str($in, $k, $max, $k === 'name');
            }
        }
        if (array_key_exists('profile', $in)) {
            $f['profile'] = self::profileJson($in['profile']);
        }
        if (isset($in['type']) && in_array($in['type'], self::TYPES, true)) {
            $f['type'] = $in['type'];
        }
        if (isset($in['status']) && in_array($in['status'], ['active', 'archived'], true)) {
            $f['status'] = $in['status'];
        }
        $descChanged = array_key_exists('description', $f) && (string)$f['description'] !== (string)($p['description'] ?? '');
        if ($descChanged) {
            TextGuard::enforce($a, $id, 'description', $id, (string)($p['description'] ?? ''), (string)$f['description'], $in);
        }
        if ($f) {
            Sync::serverUpdate('projects', $id, $f);
            History::log($a, $id, null, 'project_updated', $f['name'] ?? $p['name']);
        }
        if ($descChanged) {
            WriteBack::versionDescription($a, $id, $p['description'] ?? null, $f['description']);
        }
        if (array_key_exists('description', $f)) {
            WriteBack::written($a, 'description', $id, null);
        }
        return ['ok' => true];
    }

    /**
     * Project profile (شناسنامه): {"companies":[{"name","role","phone","email"}], "people":[{"name","role","company",
     * "phone","email"}], "address", "phone", "email", "logo_file_id", "notes"}. Stored as JSON.
     */
    public static function profileJson(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v)) {
            $v = json_decode($v, true);
            if (!is_array($v)) {
                throw new HttpError(400, 'profile must be a JSON object');
            }
        }
        if (!is_array($v)) {
            throw new HttpError(400, 'profile must be an object');
        }
        $clean = [];
        foreach (['address', 'phone', 'email', 'logo_file_id', 'notes', 'location', 'capacity'] as $k) {
            if (isset($v[$k]) && is_scalar($v[$k]) && trim((string)$v[$k]) !== '') {
                $clean[$k] = mb_substr(trim((string)$v[$k]), 0, 2000);
            }
        }
        foreach (['companies' => ['name', 'role', 'phone', 'email', 'code'], 'people' => ['name', 'role', 'company', 'phone', 'email']] as $list => $keys) {
            foreach (array_slice((array)($v[$list] ?? []), 0, 100) as $item) {
                if (!is_array($item) || trim((string)($item['name'] ?? '')) === '') {
                    continue;
                }
                $row = [];
                foreach ($keys as $k) {
                    if (isset($item[$k]) && is_scalar($item[$k]) && trim((string)$item[$k]) !== '') {
                        $row[$k] = mb_substr(trim((string)$item[$k]), 0, 255);
                    }
                }
                $clean[$list][] = $row;
            }
        }
        return $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : null;
    }

    /** 2.1: the one-paragraph working rule every AI gets with the project context. */
    public const RULES_FOR_AI = 'مسیر اسناد را سرور تعیین می‌کند؛ فایل کمکی را در فضای کار بگذار؛ کد مدرک را در نام فایل بیاور؛ قبل از ساخت تسک، تسک‌های باز را بخوان.';

    /** Everything an AI needs to start working on a project, in one call. */
    public static function context(Actor $a, string $id, array $opt = []): array
    {
        $a->require('read');
        $p = self::get($a, $id);
        $pdo = Db::pdo();

        $modules = Policy::permissions($a)['modules'];
        $last = $pdo->prepare("SELECT MAX(created_at) FROM history WHERE project_id = ? AND deleted = 0 AND action <> 'brief_updated'");
        $last->execute([$id]);
        $lastActivity = (int)$last->fetchColumn();

        // 2.1: bounded page — the most recent official files and memories, with totals (fetch more with list_files / list_memories).
        $fileLimit = max(1, min(300, (int)($opt['files_limit'] ?? 50)));
        $memLimit = max(1, min(100, (int)($opt['memories_limit'] ?? 30)));
        $rules = DocRules::forProject($a->userId, $id);
        $ws = rtrim((string)$rules['workspace'], '/') . '/';
        $wsLike = strtr($ws, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $full = ($opt['detail'] ?? 'compact') === 'full';
        $mem = $pdo->prepare('SELECT id, kind, content, tags, topic, author, pinned, updated_at, state, version_no, evidence, supersedes FROM memories
                               WHERE project_id = ? AND deleted = 0 AND state <> \'superseded\' AND replaced_by IS NULL
                               ORDER BY pinned DESC, (state = \'confirmed\') DESC, FIELD(kind, \'instruction\', \'decision\', \'preference\', \'fact\', \'summary\', \'note\'), updated_at DESC LIMIT ' . $memLimit);
        $mem->execute([$id]);
        $memCnt = $pdo->prepare("SELECT COUNT(*) FROM memories WHERE project_id = ? AND deleted = 0 AND state <> 'superseded' AND replaced_by IS NULL");
        $memCnt->execute([$id]);
        $memTotal = (int)$memCnt->fetchColumn();

        $con = $pdo->prepare('SELECT id, name, phone, role FROM contacts WHERE project_id = ? AND deleted = 0 ORDER BY name');
        $con->execute([$id]);

        // Real files only; MDL rows planned without a file (version 0) are listed apart so they are never taken for a download.
        // Official files only: the AI workspace and document parts (native files / sheets of a primary) are counted, not listed.
        $fil = $pdo->prepare('SELECT id, path, version_no, size, category, doc_code, revision, locked_by, locked_until, updated_at FROM files
                               WHERE project_id = ? AND deleted = 0 AND version_no > 0 AND path NOT LIKE ? AND doc_parent_id IS NULL
                               ORDER BY updated_at DESC, path LIMIT ' . $fileLimit);
        $fil->execute([$id, $wsLike]);
        $official = array_slice($fil->fetchAll(), 0, $fileLimit);
        $plan = $pdo->prepare('SELECT id, doc_code, doc_title, discipline, planned_at, updated_at FROM files
                                WHERE project_id = ? AND deleted = 0 AND version_no = 0 ORDER BY doc_code LIMIT 300');
        $plan->execute([$id]);
        $cnt = $pdo->prepare('SELECT SUM(version_no = 0) AS planned FROM files WHERE project_id = ? AND deleted = 0');
        $cnt->execute([$id]);
        $counts = $cnt->fetch() ?: [];
        // Totals by kind (paths only): official files vs. the AI workspace and document parts.
        $kinds = ['total' => 0, 'official' => 0, 'workspace' => 0, 'parts' => 0];
        $all = $pdo->prepare('SELECT path, doc_parent_id IS NOT NULL AS part FROM files WHERE project_id = ? AND deleted = 0 AND version_no > 0');
        $all->execute([$id]);
        foreach ($all->fetchAll() as $f) {
            $kinds['total']++;
            $k = DocRules::inWorkspace($rules, (string)$f['path']) ? 'workspace' : ((int)$f['part'] ? 'parts' : 'official');
            $kinds[$k]++;
        }

        return [
            'project' => Util::withTime([
                'file_view' => $p['file_view'],'date_basis' => $p['date_basis'],'timezone' => $p['timezone'],'file_view_confirmed' => (bool)$p['file_view_confirmed'],
                'id' => $p['id'], 'name' => $p['name'], 'type' => $p['type'], 'status' => $p['status'],
                'description' => $p['description'], 'code' => $p['code'] ?? null, 'client_code' => $p['client_code'] ?? null,
                'client_name' => $p['client_name'] ?? null,
                'profile' => empty($p['profile']) ? null : json_decode((string)$p['profile'], true),
            ]),
            'brief' => $p['brief'],
            'brief_updated_at' => $p['brief_updated_at'] === null ? null : (int)$p['brief_updated_at'],
            'brief_updated_time' => $p['brief_updated_at'] ? date('Y-m-d H:i', intdiv((int)$p['brief_updated_at'], 1000)) : null,
            'brief_author' => $p['brief_author'],
            'brief_is_stale' => $lastActivity > (int)$p['brief_updated_at'],
            'open_tasks' => in_array('tasks', $modules, true) ? ($full ? Tasks::tree($a, $id, false, 200) : self::compactTasks(Tasks::tree($a, $id, false, 200))) : [],
            'memories' => in_array('memories', $modules, true) ? self::contextMemories($a, $id, $mem->fetchAll(), $opt, $full, $memLimit) : [],
            'standing_memories' => in_array('memories', $modules, true) ? MemoryEngine::standing($a, $id, 8) : [],
            'memory_counts' => in_array('memories', $modules, true) ? ['total' => $memTotal, 'listed' => min($memTotal, $memLimit),
                'has_more' => $memTotal > $memLimit] : null,
            'contacts' => in_array('contacts', $modules, true) ? $con->fetchAll() : [],
            'files' => in_array('documents', $modules, true)
                ? array_map(fn ($r) => Util::withTime($r + ['planned_only' => false]), $official) : [],
            'planned_documents' => in_array('documents', $modules, true)
                ? array_map(fn ($r) => Util::withTime($r + ['planned_only' => true]), $plan->fetchAll()) : [],
            'file_counts' => in_array('documents', $modules, true)
                ? ['files' => $kinds['official'], 'planned_without_file' => (int)($counts['planned'] ?? 0)] : null,
            'file_page' => in_array('documents', $modules, true)
                ? $kinds + ['listed' => count($official), 'limit' => $fileLimit, 'has_more' => $kinds['official'] > count($official),
                    'more' => 'list_files / browse_files'] : null,
            'doc_rules' => in_array('documents', $modules, true)
                ? ['rules' => $rules, 'labels' => DocRules::labels((string)$rules['lang']), 'tool' => 'get_doc_rules'] : null,
            'rules_for_ai' => self::RULES_FOR_AI,
            'recent_activity' => in_array('reports', $modules, true) ? ($full ? History::list($a, $id, null, 25) : array_map(
                fn ($h) => ['action' => $h['action'], 'details' => mb_substr((string)($h['details'] ?? ''), 0, 160), 'by' => $h['actor_name'] ?? null,
                    'time' => $h['created_time'] ?? null, 'task_id' => $h['task_id'] ?? null],
                History::list($a, $id, null, 12)
            )) : [],
            'context_manifest' => Collaboration::manifest($a, $id),
            'handoff' => in_array('reports', $modules, true) ? WorkRuns::list($a, ['project_id' => $id,'limit' => 5]) : ['runs' => []],
            'context_instructions' => 'Bounded, compact context page (detail="full" for the long form). memories = the most relevant current memories'
                . ' (pass focus="what you are about to do" to rank them for your work; recall for more). standing_memories = pinned rules and'
                . ' preferences to always follow. Proposed memories were saved by an AI and not yet confirmed by a person. Cite exact file versions.',
        ];
    }

    /** 2.2: open tasks without the long texts (an AI reads a task fully with get_task when it works on it). */
    private static function compactTasks(array $tree): array
    {
        $out = [];
        foreach ($tree as $t) {
            $row = ['id' => $t['id'], 'title' => $t['title'], 'status' => $t['status'], 'priority' => $t['priority'] ?? null];
            foreach (['due_at', 'due_time', 'assignee_name', 'blocked_reason', 'claimed_until', 'tags', 'starred'] as $k) {
                if (!empty($t[$k])) {
                    $row[$k] = $k === 'blocked_reason' ? mb_substr((string)$t[$k], 0, 160) : $t[$k];
                }
            }
            if (!empty($t['description'])) {
                $d = (string)$t['description'];
                $row['description'] = mb_substr($d, 0, 180) . (mb_strlen($d) > 180 ? '…' : '');
            }
            if (!empty($t['subtasks'])) {
                $row['subtasks'] = self::compactTasks($t['subtasks']);
            }
            $out[] = $row;
        }
        return $out;
    }

    /** 2.2: memories for the context page — ranked for "focus" when given, else the most important current ones. */
    private static function contextMemories(Actor $a, string $pid, array $rows, array $opt, bool $full, int $limit): array
    {
        $focus = trim((string)($opt['focus'] ?? ''));
        if ($focus !== '') {
            $r = MemoryEngine::recall($a, $focus, ['project_id' => $pid, 'limit' => $limit, 'max_chars' => $full ? 20000 : 500, 'semantic' => true]);
            if ($r['memories']) {
                return $r['memories'];
            }
        }
        return array_map(fn ($m) => $full ? Util::withTime($m) : MemoryEngine::present($m, 500), $rows);
    }

    public static function updateBrief(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            $id = Util::id($in, 'project_id');
            self::get($a, $id);
            $brief = Util::str($in, 'brief', 60000, true);
            $p = self::get($a, $id);
            $current = (int)($p['brief_updated_at'] ?? 0);
            // Controlled update: an AI must say which version it read, so it cannot silently overwrite a newer brief.
            if (array_key_exists('base_brief_updated_at', $in) && $in['base_brief_updated_at'] !== null && $in['base_brief_updated_at'] !== '') {
                if ((int)$in['base_brief_updated_at'] !== $current) {
                    throw new HttpError(409, 'the brief was changed by ' . ($p['brief_author'] ?? 'someone') . ' after you read it: '
                        . 'call get_project_context again, merge the new brief into yours, then retry with the new brief_updated_at');
                }
            } elseif ($a->type() === 'agent' && $current > 0) {
                throw new HttpError(428, "pass base_brief_updated_at (the brief_updated_at value from get_project_context) "
                    . 'so a newer brief written by another AI is not overwritten');
            }
            TextGuard::enforce($a, $id, 'brief', $id, (string)($p['brief'] ?? ''), $brief, $in);
            $now = max(Auth::now(), $current + 1);
            Db::pdo()->prepare("INSERT INTO brief_versions (project_id, field, brief, author, created_at) VALUES (?, 'brief', ?, ?, ?)")
                ->execute([$id, $brief, $a->name, $now]);
            WriteBack::written($a, 'brief', $id, $now);
            Sync::serverUpdate('projects', $id, ['brief' => $brief, 'brief_updated_at' => $now, 'brief_author' => $a->name]);
            History::log($a, $id, null, 'brief_updated', mb_substr($brief, 0, 200));
            return ['ok' => true, 'brief_updated_at' => $now];

        });
    }

    public static function briefVersions(Actor $a, string $id, int $limit = 20): array
    {
        $a->require('read');
        self::get($a, $id);
        $limit = max(1, min(100, $limit));
        $st = Db::pdo()->prepare("SELECT id, brief, author, created_at FROM brief_versions WHERE project_id = ? AND field = 'brief'
                                   ORDER BY created_at DESC LIMIT $limit");
        $st->execute([$id]);
        return array_map([Util::class, 'withTime'], $st->fetchAll());
    }

    public static function addContact(Actor $a, array $in): array
    {
        $a->require('write');
        $pid = Util::id($in, 'project_id');
        self::get($a, $pid);
        $phone = Util::str($in, 'phone', 32, true);
        if (strlen(Phone::key($phone)) < 6) {
            throw new HttpError(400, 'invalid phone number');
        }
        $existing = Phone::projectFor($a->userId, $phone);
        if ($existing === $pid) {
            return ['ok' => true, 'note' => 'already a contact of this project'];
        }
        $id = Sync::uuid();
        Sync::serverInsert('contacts', [
            'id' => $id, 'user_id' => $a->userId, 'project_id' => $pid,
            'name' => Util::str($in, 'name', 255) ?? $phone, 'phone' => $phone, 'role' => Util::str($in, 'role', 128),
        ]);
        History::log($a, $pid, null, 'contact_added', ($in['name'] ?? '') . " ($phone)");
        return ['contact_id' => $id, 'note' => $existing ? 'this number is also a contact of another project' : null];
    }
}
