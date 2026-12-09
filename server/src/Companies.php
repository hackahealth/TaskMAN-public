<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2 company bank: one record per company (official name, English name, logo …) used by many projects in different
 * roles. Project parties (ارکان پروژه): client, consultant, contractor, own company, supervisor — each a company from the
 * bank, "not known yet" or "none in this project". Parties are mirrored into the project profile and give the logos of
 * generated documents.
 */
final class Companies
{
    public const ROLES = ['client', 'consultant', 'contractor', 'own', 'supervisor'];
    public const ROLE_FA = ['client' => 'کارفرما', 'consultant' => 'مشاور', 'contractor' => 'پیمانکار', 'own' => 'شرکت خودمان', 'supervisor' => 'ناظر'];
    private const MAX_LOGO = 512 * 1024;

    public static function tables(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS companies (
                id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, name VARCHAR(255) NOT NULL, name_en VARCHAR(255) NULL,
                short_name VARCHAR(64) NULL, national_id VARCHAR(32) NULL, phone VARCHAR(64) NULL, email VARCHAR(255) NULL,
                address VARCHAR(1000) NULL, website VARCHAR(255) NULL, logo MEDIUMBLOB NULL, logo_mime VARCHAR(32) NULL,
                norm_name VARCHAR(255) NOT NULL, created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
                deleted TINYINT NOT NULL DEFAULT 0, INDEX (user_id, norm_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS project_parties (
                project_id CHAR(36) NOT NULL, role VARCHAR(16) NOT NULL, company_id CHAR(36) NULL,
                status VARCHAR(8) NOT NULL DEFAULT \'set\', updated_by VARCHAR(64) NULL, updated_at BIGINT NOT NULL,
                PRIMARY KEY (project_id, role), INDEX (company_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    private static function norm(string $name): string
    {
        $n = MemoryEngine::normalize($name);
        $n = preg_replace('/\b(شرکت|مهندسی|مهندسين|سهامی|خاص|عام|بازرگانی|company|co|ltd|inc|llc|group|گروه)\b/u', ' ', $n) ?? $n;
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $n) ?? $n), 0, 255);
    }

    private static function row(array $c, bool $withLogo = false): array
    {
        $out = ['id' => $c['id'], 'name' => $c['name'], 'name_en' => $c['name_en'], 'short_name' => $c['short_name'],
            'national_id' => $c['national_id'], 'phone' => $c['phone'], 'email' => $c['email'], 'address' => $c['address'],
            'website' => $c['website'], 'has_logo' => !empty($c['logo_mime']), 'logo_url' => !empty($c['logo_mime']) ? '/api/companies/' . $c['id'] . '/logo' : null];
        if ($withLogo && !empty($c['logo'])) {
            $out['logo_base64'] = base64_encode((string)$c['logo']);
            $out['logo_mime'] = $c['logo_mime'];
        }
        return $out;
    }

    public static function get(Actor $a, string $id): array
    {
        $q = Db::pdo()->prepare('SELECT * FROM companies WHERE id = ? AND user_id = ? AND deleted = 0');
        $q->execute([$id, $a->userId]);
        $c = $q->fetch();
        if (!$c) {
            throw new HttpError(404, 'company not found');
        }
        return $c;
    }

    public static function list(Actor $a, array $in): array
    {
        $a->require('read');
        $args = [$a->userId];
        $sql = 'SELECT * FROM companies WHERE user_id = ? AND deleted = 0';
        if (!empty($in['query'])) {
            $sql .= ' AND (norm_name LIKE ? OR name LIKE ? OR name_en LIKE ? OR short_name LIKE ?)';
            $like = '%' . addcslashes(self::norm((string)$in['query']) ?: (string)$in['query'], '%_\\') . '%';
            $raw = '%' . addcslashes((string)$in['query'], '%_\\') . '%';
            array_push($args, $like, $raw, $raw, $raw);
        }
        $sql .= ' ORDER BY name LIMIT ' . max(1, min(500, (int)($in['limit'] ?? 100)));
        $q = Db::pdo()->prepare($sql);
        $q->execute($args);
        $rows = $q->fetchAll();
        $roles = [];
        if ($rows) {
            $ids = array_column($rows, 'id');
            $r = Db::pdo()->prepare('SELECT pp.company_id, pp.role, p.id AS project_id, p.name FROM project_parties pp JOIN projects p ON p.id = pp.project_id
                                      WHERE p.user_id = ? AND p.deleted = 0 AND pp.company_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $r->execute([$a->userId, ...$ids]);
            foreach ($r->fetchAll() as $x) {
                if ($a->canProject($x['project_id'])) {
                    $roles[$x['company_id']][] = ['project_id' => $x['project_id'], 'project' => $x['name'], 'role' => $x['role'], 'role_fa' => self::ROLE_FA[$x['role']] ?? $x['role']];
                }
            }
        }
        return ['companies' => array_map(fn ($c) => self::row($c) + ['projects' => $roles[$c['id']] ?? []], $rows)];
    }

    /** Create or edit a company. Same normalised name → the existing company is returned (no duplicates). */
    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        $now = Auth::now();
        $f = [];
        foreach (['name' => 255, 'name_en' => 255, 'short_name' => 64, 'national_id' => 32, 'phone' => 64, 'email' => 255, 'address' => 1000, 'website' => 255] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $f[$k] = Util::str($in, $k, $max);
            }
        }
        if (isset($in['logo_base64']) || isset($in['logo_file_id'])) {
            [$f['logo'], $f['logo_mime']] = self::logoBytes($a, $in);
        }
        $pdo = Db::pdo();
        if (!empty($in['company_id'])) {
            $c = self::get($a, Util::id($in, 'company_id'));
            if (isset($f['name'])) {
                if ($f['name'] === null || $f['name'] === '') {
                    throw new HttpError(400, 'name is required');
                }
                $f['norm_name'] = self::norm($f['name']);
            }
            if ($f) {
                $f['updated_at'] = $now;
                $set = implode(',', array_map(fn ($k) => "`$k` = ?", array_keys($f)));
                $pdo->prepare("UPDATE companies SET $set WHERE id = ?")->execute([...array_values($f), $c['id']]);
                History::log($a, null, null, 'company_updated', $f['name'] ?? $c['name']);
            }
            return ['company' => self::row(self::get($a, $c['id'])), 'created' => false];
        }
        $name = trim((string)($f['name'] ?? ''));
        if ($name === '') {
            throw new HttpError(400, 'name is required');
        }
        $norm = self::norm($name);
        $q = $pdo->prepare('SELECT * FROM companies WHERE user_id = ? AND deleted = 0 AND norm_name = ? LIMIT 1');
        $q->execute([$a->userId, $norm]);
        if ($old = $q->fetch()) {
            return ['company' => self::row($old), 'created' => false, 'duplicate_of' => $old['id'],
                'note' => 'A company with this name is already in the bank; it was not added again. Pass company_id to edit it.'];
        }
        $id = Sync::uuid();
        $cols = ['id' => $id, 'user_id' => $a->userId, 'norm_name' => $norm, 'created_by' => $a->name, 'created_at' => $now, 'updated_at' => $now] + $f;
        $pdo->prepare('INSERT INTO companies (' . implode(',', array_map(fn ($k) => "`$k`", array_keys($cols))) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($cols));
        History::log($a, null, null, 'company_added', $name);
        return ['company' => self::row(self::get($a, $id)), 'created' => true];
    }

    private static function logoBytes(Actor $a, array $in): array
    {
        if (!empty($in['logo_file_id'])) {
            $f = FileStore::resolve($a, ['file_id' => Util::id($in, 'logo_file_id')]);
            $v = FileStore::versionRow($f, null);
            $bytes = (string)file_get_contents(Blobs::path($a->userId, $v));
        } else {
            $bytes = base64_decode((string)$in['logo_base64'], true);
            if ($bytes === false) {
                throw new HttpError(400, 'logo_base64 is not valid base64');
            }
        }
        if (strlen($bytes) > self::MAX_LOGO) {
            throw new HttpError(413, 'logo must be at most 512 KB');
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw new HttpError(415, 'logo must be a PNG or JPEG image');
        }
        return [$bytes, $info[2] === IMAGETYPE_PNG ? 'image/png' : 'image/jpeg'];
    }

    public static function logo(Actor $a, string $id): void
    {
        $a->require('read');
        $c = self::get($a, $id);
        if (empty($c['logo'])) {
            throw new HttpError(404, 'no logo');
        }
        header('Content-Type: ' . $c['logo_mime']);
        header('Cache-Control: private, max-age=3600');
        echo $c['logo'];
    }

    // ------------------------------------------------------------------ project parties

    public static function parties(Actor $a, string $pid): array
    {
        $a->require('read');
        Projects::get($a, $pid);
        $q = Db::pdo()->prepare('SELECT pp.role, pp.status, pp.company_id, pp.updated_by, pp.updated_at, c.name, c.name_en, c.short_name, c.logo_mime
                                  FROM project_parties pp LEFT JOIN companies c ON c.id = pp.company_id AND c.deleted = 0 WHERE pp.project_id = ?');
        $q->execute([$pid]);
        $have = [];
        foreach ($q->fetchAll() as $r) {
            $have[$r['role']] = $r;
        }
        $out = [];
        foreach (self::ROLES as $role) {
            $r = $have[$role] ?? null;
            $out[] = ['role' => $role, 'role_fa' => self::ROLE_FA[$role],
                'status' => $r ? $r['status'] : 'ask', // ask = not answered yet: ask the user when defining the project
                'company' => $r && $r['company_id'] ? ['id' => $r['company_id'], 'name' => $r['name'], 'name_en' => $r['name_en'],
                    'short_name' => $r['short_name'], 'has_logo' => !empty($r['logo_mime'])] : null];
        }
        $missing = array_values(array_map(fn ($p) => $p['role'], array_filter($out, fn ($p) => $p['status'] === 'ask')));
        return ['project_id' => $pid, 'parties' => $out, 'unanswered' => $missing,
            'ask_user' => $missing ? 'ارکان پروژه را از کاربر بپرس: ' . implode('، ', array_map(fn ($r) => self::ROLE_FA[$r], $missing))
                . '. برای هر نقش شرکت را از بانک انتخاب کن (list_companies) یا با save_company بساز؛ «هنوز مشخص نیست» = unknown و «ندارد» = none.' : null];
    }

    /**
     * parties: {client: {company_id} | {name, name_en, logo_base64} | "unknown" | "none", …}
     */
    public static function setParties(Actor $a, array $in): array
    {
        $a->require('write');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $a->requireLevel($pid, 'editor');
        $parties = $in['parties'] ?? null;
        if (!is_array($parties) || !$parties) {
            throw new HttpError(400, 'parties must be an object like {"client": {"company_id": "…"}, "supervisor": "none"}');
        }
        $pdo = Db::pdo();
        $now = Auth::now();
        $created = [];
        foreach ($parties as $role => $v) {
            if (!in_array($role, self::ROLES, true)) {
                throw new HttpError(400, "unknown role $role (use " . implode(', ', self::ROLES) . ')');
            }
            $company = null;
            $status = 'set';
            if ($v === 'unknown' || $v === 'none' || $v === null) {
                $status = $v ?? 'unknown';
            } elseif (is_array($v) && !empty($v['company_id'])) {
                $company = self::get($a, Util::id($v, 'company_id'))['id'];
            } elseif (is_array($v) && !empty($v['name'])) {
                $r = self::save($a, $v);
                $company = $r['company']['id'];
                if ($r['created']) {
                    $created[] = $r['company'];
                }
            } else {
                throw new HttpError(400, "party $role needs company_id, name, \"unknown\" or \"none\"");
            }
            $pdo->prepare('REPLACE INTO project_parties (project_id, role, company_id, status, updated_by, updated_at) VALUES (?,?,?,?,?,?)')
                ->execute([$pid, $role, $company, $status, $a->name, $now]);
        }
        self::mirrorProfile($a, $p);
        History::log($a, $pid, null, 'project_parties', implode('، ', array_map(fn ($r) => self::ROLE_FA[$r] ?? $r, array_keys($parties))));
        return self::parties($a, $pid) + ['companies_created' => $created];
    }

    /** Keep profile.companies (used by documents, portal and older clients) in step with the parties. */
    private static function mirrorProfile(Actor $a, array $p): void
    {
        $profile = empty($p['profile']) ? [] : (json_decode((string)$p['profile'], true) ?: []);
        $rows = self::parties($a, $p['id'])['parties'];
        $keep = array_values(array_filter((array)($profile['companies'] ?? []), fn ($c) => !in_array($c['role'] ?? '', array_values(self::ROLE_FA), true)));
        foreach ($rows as $r) {
            if ($r['company']) {
                $keep[] = ['name' => $r['company']['name'], 'role' => $r['role_fa']];
            }
        }
        $profile['companies'] = $keep;
        $json = Projects::profileJson($profile);
        Sync::serverUpdate('projects', $p['id'], ['profile' => $json]);
    }

    /** Logo bytes of a party (for generated documents): [bytes, mime] or null. */
    public static function partyLogo(int $uid, string $pid, string $role): ?array
    {
        $q = Db::pdo()->prepare('SELECT c.logo, c.logo_mime FROM project_parties pp JOIN companies c ON c.id = pp.company_id AND c.deleted = 0
                                  WHERE pp.project_id = ? AND pp.role = ? AND c.user_id = ?');
        $q->execute([$pid, $role, $uid]);
        $r = $q->fetch();
        return $r && !empty($r['logo']) ? [(string)$r['logo'], (string)$r['logo_mime']] : null;
    }

    /** First fill of the bank from the companies written in project profiles (preview; apply adds them, without duplicates). */
    public static function importFromProjects(Actor $a, array $in): array
    {
        $a->require('read');
        $found = [];
        foreach (Projects::list($a, true) as $p) {
            $full = Projects::get($a, $p['id']);
            $names = [];
            if (!empty($full['client_name'])) {
                $names[] = ['name' => $full['client_name'], 'role' => 'client'];
            }
            $profile = empty($full['profile']) ? [] : (json_decode((string)$full['profile'], true) ?: []);
            foreach ((array)($profile['companies'] ?? []) as $c) {
                $role = array_search($c['role'] ?? '', self::ROLE_FA, true) ?: (in_array($c['role'] ?? '', self::ROLES, true) ? $c['role'] : null);
                $names[] = ['name' => (string)$c['name'], 'role' => $role, 'phone' => $c['phone'] ?? null, 'email' => $c['email'] ?? null];
            }
            foreach ($names as $n) {
                $key = self::norm($n['name']);
                if ($key === '') {
                    continue;
                }
                $found[$key] ??= ['name' => $n['name'], 'phone' => $n['phone'] ?? null, 'email' => $n['email'] ?? null, 'projects' => []];
                $found[$key]['projects'][] = ['project_id' => $p['id'], 'project' => $p['name'], 'role' => $n['role']];
            }
        }
        $existing = Db::pdo()->prepare('SELECT norm_name, id FROM companies WHERE user_id = ? AND deleted = 0');
        $existing->execute([$a->userId]);
        $have = array_column($existing->fetchAll(), 'id', 'norm_name');
        $plan = [];
        foreach ($found as $key => $c) {
            $plan[] = $c + ['already_in_bank' => isset($have[$key]), 'company_id' => $have[$key] ?? null];
        }
        $added = 0;
        if (!empty($in['apply'])) {
            $a->require('write');
            foreach ($plan as &$c) {
                if (!$c['already_in_bank']) {
                    $c['company_id'] = self::save($a, ['name' => $c['name'], 'phone' => $c['phone'], 'email' => $c['email']])['company']['id'];
                    $added++;
                }
                foreach ($c['projects'] as $pr) {
                    if ($pr['role'] && $a->canProject($pr['project_id'])) {
                        $q = Db::pdo()->prepare('SELECT 1 FROM project_parties WHERE project_id = ? AND role = ?');
                        $q->execute([$pr['project_id'], $pr['role']]);
                        if (!$q->fetchColumn()) {
                            Db::pdo()->prepare('INSERT INTO project_parties (project_id, role, company_id, status, updated_by, updated_at) VALUES (?,?,?,?,?,?)')
                                ->execute([$pr['project_id'], $pr['role'], $c['company_id'], 'set', $a->name, Auth::now()]);
                        }
                    }
                }
            }
            unset($c);
        }
        return ['companies' => $plan, 'count' => count($plan), 'applied' => !empty($in['apply']), 'added' => $added];
    }

    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $obj = fn (array $p, array $req = []) => ['type' => 'object', 'properties' => (object)$p] + ($req ? ['required' => $req] : []);
        $company = ['name' => $s('string', 'Official name (Persian).'), 'name_en' => $s('string', 'English name.'), 'short_name' => $s('string', 'Abbreviation.'),
            'national_id' => $s('string', 'National ID / registration number.'), 'phone' => $s('string', 'Phone.'), 'email' => $s('string', 'E-mail.'),
            'address' => $s('string', 'Address.'), 'website' => $s('string', 'Website.'),
            'logo_base64' => $s('string', 'PNG/JPEG logo, base64 (max 512 KB).'), 'logo_file_id' => $s('string', 'Or: a project file to take the logo from.')];
        return [
            'list_companies' => ['description' => 'Company bank: companies used by the projects (name, logo, roles in projects). Search with query.',
                'input' => $obj(['query' => $s('string', 'Part of the name.'), 'limit' => $s('integer', 'Max 500.')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => self::list($a, $i)],
            'save_company' => ['description' => 'Add a company to the bank (same name → the existing one is returned, never a duplicate) or edit one with company_id.',
                'input' => $obj(['company_id' => $s('string', 'Edit this company.')] + $company), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::save($a, $i)],
            'get_project_parties' => ['description' => 'Project parties (ارکان): client, consultant, contractor, own company, supervisor. unanswered = roles to ask the user about.',
                'input' => $obj(['project_id' => $s('string', 'Project UUID.')], ['project_id']), 'read' => true,
                'run' => fn (Actor $a, array $i) => self::parties($a, Util::id($i, 'project_id'))],
            'set_project_parties' => ['description' => 'Set project parties when defining a project. parties: {"client": {"company_id": "…"}, "consultant": {"name": "…", "logo_base64": "…"}, "supervisor": "none", "contractor": "unknown"}. A new name is added to the bank.',
                'input' => $obj(['project_id' => $s('string', 'Project UUID.'), 'parties' => $s('object', 'role → company')], ['project_id', 'parties']), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::setParties($a, $i)],
            'import_companies' => ['description' => 'First fill of the company bank from the companies in project profiles: preview (default), apply=true adds them without duplicates and sets the parties.',
                'input' => $obj(['apply' => $s('boolean', 'Add them (default: preview).')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::importFromProjects($a, $i)],
        ];
    }
}
