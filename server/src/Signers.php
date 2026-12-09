<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Who prepares, checks and approves each document, letter and transmittal — by the names the owner chooses.
 *
 * A signer is an AI (shown by the person's name the owner gave it: first name, last name, title), a user of this
 * workspace (owner or member) or any other name typed in. Each project has defaults per kind (document, letter,
 * transmittal); one document can override them. What the outside world sees (transmittals, letters, later the
 * client portal) is only these names, never which AI did the work.
 */
final class Signers
{
    public const ROLES = ['author', 'reviewer', 'approver'];
    public const KINDS = ['document', 'letter', 'transmittal'];
    public const DEFAULT_LABELS = ['author' => 'تهیه‌کننده', 'reviewer' => 'کنترل‌کننده', 'approver' => 'تأییدکننده'];
    public const KIND_LABELS = ['document' => 'مدارک فنی', 'letter' => 'نامه‌ها', 'transmittal' => 'ترنسمیتال‌ها'];

    /** The role words shown everywhere (the owner may rename them, e.g. «بازبین» instead of «کنترل‌کننده»). */
    public static function labels(int $uid): array
    {
        $l = Settings::get($uid, 'signer_labels');
        $out = self::DEFAULT_LABELS;
        foreach (is_array($l) ? $l : [] as $k => $v) {
            if (isset($out[$k]) && is_string($v) && trim($v) !== '') {
                $out[$k] = mb_substr(trim($v), 0, 32);
            }
        }
        return $out;
    }

    public static function kindOf(array $file): string
    {
        return ($file['category'] ?? '') === 'letter' ? 'letter' : 'document';
    }

    public const LANGS = ['fa', 'en'];
    public const NAME_FIELDS = ['name_en' => 128, 'title_en' => 128, 'initials' => 16];

    /** The other forms of a name: English name and title, abbreviation (e.g. «Y.T.» or «ی.ط»). */
    private static function forms(array $r): array
    {
        $out = [];
        foreach (array_keys(self::NAME_FIELDS) as $k) {
            $v = trim((string)($r[$k] ?? ''));
            $out[$k] = $v === '' ? null : $v;
        }
        return $out;
    }

    /** name_en / title_en / initials from input (only the keys given; '' clears). */
    public static function formsFromInput(array $in): array
    {
        $f = [];
        foreach (self::NAME_FIELDS as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = trim((string)$in[$k]);
                $f[$k] = $v === '' ? null : mb_substr($v, 0, $max);
            }
        }
        return $f;
    }

    /** A document's language: set by hand (doc_lang), otherwise English only when its title is in English. */
    public static function langOf(array $file): string
    {
        $l = $file['doc_lang'] ?? null;
        if (in_array($l, self::LANGS, true)) {
            return $l;
        }
        // File names are often Latin for Persian documents, so only the title counts; Persian by default.
        $t = (string)($file['doc_title'] ?? '');
        return !preg_match('/[\x{0600}-\x{06FF}]/u', $t) && preg_match_all('/[A-Za-z]/', $t) >= 3 ? 'en' : 'fa';
    }

    /** The name written on a document in this language (English name for English documents; falls back). */
    public static function nameIn(?array $s, string $lang): ?string
    {
        if (!$s) {
            return null;
        }
        return $lang === 'en' ? (($s['name_en'] ?? null) ?: ($s['name'] ?? null)) : (($s['name'] ?? null) ?: ($s['name_en'] ?? null));
    }

    public static function titleIn(?array $s, string $lang): ?string
    {
        if (!$s) {
            return null;
        }
        return $lang === 'en' ? (($s['title_en'] ?? null) ?: ($s['title'] ?? null)) : ($s['title'] ?? null);
    }

    private static function fullName(array $r): ?string
    {
        $n = trim(trim((string)($r['first_name'] ?? '')) . ' ' . trim((string)($r['last_name'] ?? '')));
        return $n !== '' ? $n : null;
    }

    /** Every person who can sign: AIs (with their names), users, plus names already typed in this workspace. */
    public static function candidates(int $uid): array
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT id, name, kind, model, first_name, last_name, title, name_en, title_en, initials FROM agents WHERE user_id = ? ORDER BY name');
        $st->execute([$uid]);
        $ai = array_map(fn($r) => ['type' => 'ai', 'id' => (int)$r['id'], 'agent' => $r['name'], 'model' => $r['model'],
            'name' => self::fullName($r), 'title' => $r['title']] + self::forms($r), $st->fetchAll());
        $st = $pdo->prepare('SELECT id, username, display_name, first_name, last_name, title, name_en, title_en, initials FROM users
                              WHERE (id = ? OR owner_id = ?) AND disabled = 0 ORDER BY owner_id IS NOT NULL, username');
        $st->execute([$uid, $uid]);
        $users = array_map(fn($r) => ['type' => 'user', 'id' => (int)$r['id'], 'username' => $r['username'],
            'name' => self::fullName($r) ?? ($r['display_name'] ?: $r['username']), 'title' => $r['title']] + self::forms($r), $st->fetchAll());
        $st = $pdo->prepare('SELECT name, MAX(title) AS title, MAX(name_en) AS name_en, MAX(title_en) AS title_en, MAX(initials) AS initials FROM doc_signers WHERE user_id = ? AND name IS NOT NULL GROUP BY name ORDER BY name LIMIT 100');
        $st->execute([$uid]);
        $names = array_map(fn($r) => ['type' => 'name', 'name' => $r['name'], 'title' => $r['title']] + self::forms($r), $st->fetchAll());
        return ['ai' => $ai, 'users' => $users, 'names' => $names];
    }

    /** A stored row → what is shown: name and title (an AI without a name shows nothing to outsiders). */
    private static function show(int $uid, array $row): array
    {
        $pdo = Db::pdo();
        if ($row['agent_id'] !== null) {
            $st = $pdo->prepare('SELECT name, first_name, last_name, title, name_en, title_en, initials FROM agents WHERE id = ? AND user_id = ?');
            $st->execute([(int)$row['agent_id'], $uid]);
            $r = $st->fetch() ?: [];
            return ['type' => 'ai', 'id' => (int)$row['agent_id'], 'name' => self::fullName($r), 'title' => $r['title'] ?? null,
                'agent' => $r['name'] ?? null] + self::forms($r);
        }
        if ($row['member_id'] !== null) {
            $st = $pdo->prepare('SELECT username, display_name, first_name, last_name, title, name_en, title_en, initials FROM users WHERE id = ?');
            $st->execute([(int)$row['member_id']]);
            $r = $st->fetch() ?: [];
            return ['type' => 'user', 'id' => (int)$row['member_id'],
                'name' => self::fullName($r) ?? (($r['display_name'] ?? null) ?: ($r['username'] ?? null)), 'title' => $r['title'] ?? null]
                + self::forms($r);
        }
        return ['type' => 'name', 'name' => $row['name'], 'title' => $row['title']] + self::forms($row);
    }

    private static function rows(int $uid, string $pid, string $fileId): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM doc_signers WHERE user_id = ? AND project_id = ? AND file_id = ?');
        $st->execute([$uid, $pid, $fileId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[$r['kind']][$r['role']] = self::show($uid, $r);
        }
        return $out;
    }

    /** Project defaults: kind => role => signer. */
    public static function projectDefaults(int $uid, string $pid): array
    {
        return self::rows($uid, $pid, '');
    }

    /** Resolved signers of one document: role => signer + source (document | project) or null. */
    public static function forFile(int $uid, array $file, ?array $defaults = null): array
    {
        $kind = self::kindOf($file);
        $own = self::rows($uid, $file['project_id'], $file['id'])[$kind] ?? [];
        $def = ($defaults ?? self::projectDefaults($uid, $file['project_id']))[$kind] ?? [];
        $lang = self::langOf($file);
        $out = [];
        foreach (self::ROLES as $role) {
            $s = $own[$role] ?? $def[$role] ?? null;
            $out[$role] = $s === null ? null : $s + ['source' => isset($own[$role]) ? 'document' : 'project',
                'in_document' => self::nameIn($s, $lang), 'title_in_document' => self::titleIn($s, $lang)];
        }
        return $out;
    }

    /** For the MDL: file id => role => name, two queries for the whole project. */
    public static function namesForProject(int $uid, string $pid, array $docs): array
    {
        $def = self::projectDefaults($uid, $pid);
        $st = Db::pdo()->prepare("SELECT * FROM doc_signers WHERE user_id = ? AND project_id = ? AND file_id <> ''");
        $st->execute([$uid, $pid]);
        $own = [];
        foreach ($st->fetchAll() as $r) {
            $own[$r['file_id']][$r['kind']][$r['role']] = self::show($uid, $r);
        }
        $out = [];
        foreach ($docs as $d) {
            $kind = self::kindOf($d);
            $lang = self::langOf($d);
            foreach (self::ROLES as $role) {
                $s = $own[$d['id']][$kind][$role] ?? $def[$kind][$role] ?? null;
                $out[$d['id']][$role] = self::nameIn($s, $lang);
            }
        }
        return $out;
    }

    /** Names only (for MDL rows, transmittals, letters, the outside world). */
    public static function names(array $resolved): array
    {
        return array_map(fn($s) => $s['name'] ?? null, $resolved);
    }

    /** For transmittals of a project: role => signer. */
    public static function forKind(int $uid, string $pid, string $kind): array
    {
        $def = self::projectDefaults($uid, $pid)[$kind] ?? [];
        return array_combine(self::ROLES, array_map(fn($r) => $def[$r] ?? null, self::ROLES));
    }

    /** get_document_signers: the project's defaults (and one document's, with file_id), labels and who can sign. */
    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        if (!empty($in['file_id'])) {
            $f = FileStore::resolve($a, $in);
            $pid = $f['project_id'];
        } else {
            $pid = Util::id($in, 'project_id');
            Projects::get($a, $pid);
            $f = null;
        }
        $def = self::projectDefaults($a->userId, $pid);
        $out = ['project_id' => $pid, 'labels' => self::labels($a->userId), 'roles' => self::ROLES, 'kinds' => self::KIND_LABELS,
            'defaults' => $def, 'missing' => empty($def['document']), 'candidates' => self::candidates($a->userId)];
        if ($f !== null) {
            $out['file_id'] = $f['id'];
            $out['kind'] = self::kindOf($f);
            $out['document'] = self::rows($a->userId, $pid, $f['id'])[$out['kind']] ?? (object)[];
            $out['resolved'] = self::forFile($a->userId, $f, $def);
        }
        return $out;
    }

    /**
     * set_document_signers: signers = [{kind?, role, signer: {type: ai|user|name, id?, name?, title?} | null}].
     * Without file_id they are the project's defaults (manager level); with file_id they apply to that document only.
     */
    public static function set(Actor $a, array $in): array
    {
        $a->require('write');
        if (!empty($in['file_id'])) {
            $f = FileStore::resolve($a, $in);
            $pid = $f['project_id'];
            $fileId = $f['id'];
            $a->requireLevel($pid, 'editor');
        } else {
            $pid = Util::id($in, 'project_id');
            Projects::get($a, $pid);
            $a->requireLevel($pid, 'manager');
            $f = null;
            $fileId = '';
        }
        $list = $in['signers'] ?? null;
        if (!is_array($list) || !$list) {
            throw new HttpError(400, "give 'signers': [{kind, role, signer}]");
        }
        $pdo = Db::pdo();
        $done = [];
        foreach ($list as $s) {
            if (!is_array($s)) {
                continue;
            }
            $kind = $f !== null ? self::kindOf($f) : (string)($s['kind'] ?? 'document');
            $role = (string)($s['role'] ?? '');
            if (!in_array($kind, self::KINDS, true) || !in_array($role, self::ROLES, true)) {
                throw new HttpError(400, 'kind must be ' . implode('/', self::KINDS) . ' and role ' . implode('/', self::ROLES));
            }
            $who = $s['signer'] ?? null;
            if ($who === null || $who === [] || ($who['type'] ?? '') === 'none') {
                $pdo->prepare('DELETE FROM doc_signers WHERE project_id = ? AND file_id = ? AND kind = ? AND role = ? AND user_id = ?')
                    ->execute([$pid, $fileId, $kind, $role, $a->userId]);
                $done[] = "$kind.$role: —";
                continue;
            }
            [$agentId, $memberId, $name, $title] = self::check($a, (array)$who);
            $fm = $name === null ? [] : self::formsFromInput((array)$who);
            $pdo->prepare('REPLACE INTO doc_signers (user_id, project_id, file_id, kind, role, agent_id, member_id, name, title,
                                                     name_en, title_en, initials, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$a->userId, $pid, $fileId, $kind, $role, $agentId, $memberId, $name, $title,
                    $fm['name_en'] ?? null, $fm['title_en'] ?? null, $fm['initials'] ?? null, Auth::now()]);
            $done[] = "$kind.$role";
        }
        $what = 'امضاکنندگان ' . ($f ? ($f['doc_code'] ?: $f['path']) : 'پیش‌فرض پروژه') . ': ' . implode(', ', $done);
        History::log($a, $pid, null, 'signers', $what);
        if ($f !== null) {
            Documents::event($a, $f, 'info', null, 'signers', null);
        }
        return ['ok' => true] + ($f !== null ? ['resolved' => self::forFile($a->userId, $f)] : ['defaults' => self::projectDefaults($a->userId, $pid)]);
    }

    /** @return array{0:?int,1:?int,2:?string,3:?string} */
    private static function check(Actor $a, array $w): array
    {
        $type = (string)($w['type'] ?? '');
        $pdo = Db::pdo();
        if ($type === 'ai') {
            $st = $pdo->prepare('SELECT id FROM agents WHERE user_id = ? AND ' . (isset($w['id']) ? 'id = ?' : 'name = ?'));
            $st->execute([$a->userId, $w['id'] ?? (string)($w['agent'] ?? '')]);
            $id = $st->fetchColumn();
            if ($id === false) {
                throw new HttpError(404, 'no such AI in this workspace');
            }
            return [(int)$id, null, null, null];
        }
        if ($type === 'user') {
            $id = (int)($w['id'] ?? 0);
            $st = $pdo->prepare('SELECT id FROM users WHERE id = ? AND (id = ? OR owner_id = ?)');
            $st->execute([$id, $a->userId, $a->userId]);
            if ($st->fetchColumn() === false) {
                throw new HttpError(404, 'no such user in this workspace');
            }
            return [null, $id, null, null];
        }
        if ($type === 'name') {
            $name = trim((string)($w['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 128) {
                throw new HttpError(400, 'give the name (max 128 characters)');
            }
            $title = trim((string)($w['title'] ?? ''));
            return [null, null, $name, $title === '' ? null : mb_substr($title, 0, 128)];
        }
        throw new HttpError(400, 'signer.type must be ai, user, name or none');
    }

    /** set_ai_name: the person's name (and job title) an AI signs with. Owner/admin. */
    public static function nameAi(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT id, name FROM agents WHERE user_id = ? AND ' . (isset($in['agent_id']) ? 'id = ?' : 'name = ?'));
        $st->execute([$a->userId, $in['agent_id'] ?? (string)($in['agent'] ?? '')]);
        $ag = $st->fetch();
        if (!$ag) {
            throw new HttpError(404, "no such AI (give agent_id or agent = its connection name)");
        }
        $f = [];
        foreach (['first_name' => 64, 'last_name' => 64, 'title' => 128] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = trim((string)$in[$k]);
                $f[$k] = $v === '' ? null : mb_substr($v, 0, $max);
            }
        }
        $f += self::formsFromInput($in);
        if ($f) {
            $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f)));
            $pdo->prepare("UPDATE agents SET $set WHERE id = ?")->execute([...array_values($f), (int)$ag['id']]);
        }
        History::log($a, null, null, 'ai_named', $ag['name'] . ' → ' . trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? '')));
        return ['ok' => true, 'agent_id' => (int)$ag['id']];
    }

    /** Projects (the caller can manage) whose document signers are not chosen yet — the app and the AIs ask the user. */
    public static function missing(Actor $a): array
    {
        $st = Db::pdo()->prepare("SELECT p.id, p.name FROM projects p
                                   WHERE p.user_id = ? AND p.deleted = 0 AND p.status = 'active'
                                     AND NOT EXISTS (SELECT 1 FROM doc_signers s WHERE s.project_id = p.id AND s.file_id = ''
                                                     AND s.kind = 'document')
                                   ORDER BY p.updated_at DESC LIMIT 50");
        $st->execute([$a->userId]);
        return array_values(array_filter($st->fetchAll(), fn($p) => $a->canProject($p['id'])));
    }

    /** «تهیه‌کننده: …  کنترل‌کننده: …  تأییدکننده: …» lines for letters. */
    public static function signatureBlock(int $uid, array $resolved, string $lang = 'fa'): string
    {
        $labels = $lang === 'en' ? ['author' => 'Prepared by', 'reviewer' => 'Checked by', 'approver' => 'Approved by'] : self::labels($uid);
        $lines = [];
        foreach (self::ROLES as $r) {
            $s = $resolved[$r] ?? null;
            $n = self::nameIn($s, $lang);
            if ($n) {
                $t = self::titleIn($s, $lang);
                $lines[] = $labels[$r] . ': ' . $n . ($t ? ' — ' . $t : '');
            }
        }
        return implode("\n", $lines);
    }
}
