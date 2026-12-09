<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * People in a workspace. The owner (users.owner_id NULL) owns all data; members log in with their own username and
 * see only the projects they were given, at a level: viewer (read), editor (work on tasks, files, comments) or
 * manager (also project settings, deletes, AI permissions). An admin member sees and manages everything.
 */
final class Members
{
    public const ROLES = ['admin', 'member'];

    /** users.id → [owner id, member id or null, role]. */
    public static function principal(int $uid): array
    {
        $st = Db::pdo()->prepare('SELECT id, owner_id, role FROM users WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch();
        if (!$u) {
            throw new HttpError(401, 'unknown user');
        }
        if ($u['owner_id'] === null) {
            return [(int)$u['id'], null, 'owner'];
        }
        return [(int)$u['owner_id'], (int)$u['id'], $u['role'] === 'admin' ? 'admin' : 'member'];
    }

    /** @return array<string,string> project_id => level */
    public static function levels(int $member): array
    {
        $st = Db::pdo()->prepare('SELECT project_id, level FROM project_members WHERE member_id = ?');
        $st->execute([$member]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[$r['project_id']] = $r['level'];
        }
        return $out;
    }

    public static function me(Actor $a): array
    {
        $st = Db::pdo()->prepare('SELECT id, username, display_name, role, bale_chat_id, telegram_chat_id FROM users WHERE id = ?');
        $st->execute([$a->personId()]);
        $u = $st->fetch() ?: [];
        return ['permissions' => Policy::permissions($a), 'access_stamp' => Policy::accessStamp($a), 'user_id' => (int)($u['id'] ?? 0), 'username' => $u['username'] ?? $a->name,
            'display_name' => $u['display_name'] ?? null, 'role' => $a->isAgent() ? 'agent' : $a->role,
            'is_admin' => $a->isAdmin(), 'levels' => $a->levels,
            'bale_linked' => !empty($u['bale_chat_id']), 'telegram_linked' => !empty($u['telegram_chat_id'])];
    }

    public static function list(Actor $a): array
    {
        $a->requireAdmin();
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT id, username, display_name, first_name, last_name, title, name_en, title_en, initials, owner_id, role, disabled, created_at,
                                    bale_chat_id IS NOT NULL AS bale, telegram_chat_id IS NOT NULL AS telegram
                               FROM users WHERE id = ? OR owner_id = ? ORDER BY owner_id IS NOT NULL, username');
        $st->execute([$a->userId, $a->userId]);
        $users = [];
        foreach ($st->fetchAll() as $u) {
            $id = (int)$u['id'];
            $users[] = Util::withTime([
                'user_id' => $id, 'username' => $u['username'], 'display_name' => $u['display_name'],
                'first_name' => $u['first_name'], 'last_name' => $u['last_name'], 'title' => $u['title'],
                'name_en' => $u['name_en'], 'title_en' => $u['title_en'], 'initials' => $u['initials'],
                'role' => $u['owner_id'] === null ? 'owner' : $u['role'], 'disabled' => (bool)$u['disabled'],
                'bale_linked' => (bool)$u['bale'], 'telegram_linked' => (bool)$u['telegram'], 'created_at' => (int)$u['created_at'],
                'permissions' => self::permissionsFor($a, $id),
                'projects' => $u['owner_id'] === null ? null : self::grants($a, $id),
            ]);
        }
        return ['users' => $users, 'levels' => array_keys(Actor::LEVELS), 'roles' => self::ROLES];
    }

    private static function permissionsFor(Actor $a, int $id): array
    {
        $q = Db::pdo()->prepare('SELECT permissions,role FROM users WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        return json_decode((string)$row['permissions'], true) ?: ['create_project' => $id === $a->userId || $row['role'] === 'admin','modules' => Policy::MODULES,'agents' => null];
    }

    private static function grants(Actor $a, int $member): array
    {
        $st = Db::pdo()->prepare('SELECT pm.project_id, pm.level, p.name FROM project_members pm
                                    JOIN projects p ON p.id = pm.project_id AND p.user_id = ? AND p.deleted = 0
                                   WHERE pm.member_id = ? ORDER BY p.name');
        $st->execute([$a->userId, $member]);
        return $st->fetchAll();
    }

    private static function member(Actor $a, int $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM users WHERE id = ? AND owner_id = ?');
        $st->execute([$id, $a->userId]);
        $u = $st->fetch();
        if (!$u) {
            throw new HttpError(404, 'user not found in this workspace');
        }
        return $u;
    }

    /** Create a user (username + password) or update one (user_id): display name, password, role, disabled. */
    public static function save(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $pdo = Db::pdo();
        $id = (int)($in['user_id'] ?? 0);
        $role = in_array($in['role'] ?? '', self::ROLES, true) ? $in['role'] : null;
        $pass = (string)($in['password'] ?? '');
        if ($pass !== '' && strlen($pass) < 8) {
            throw new HttpError(400, 'password must be at least 8 characters');
        }
        if ($id === 0) {
            $u = trim((string)($in['username'] ?? ''));
            if (!preg_match('/^[\p{L}\p{N}_.\-]{3,64}$/u', $u)) {
                throw new HttpError(400, 'username: 3-64 letters, digits, _ . -');
            }
            if ($pass === '') {
                throw new HttpError(400, 'password required (min 8 chars)');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
            $st->execute([$u]);
            if ((int)$st->fetchColumn() > 0) {
                throw new HttpError(409, 'this username is taken');
            }
            $pdo->prepare('INSERT INTO users (username, password_hash, created_at, owner_id, role, display_name)
                           VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$u, password_hash($pass, PASSWORD_DEFAULT), Auth::now(), $a->userId, $role ?? 'member',
                    Util::str($in, 'display_name', 128)]);
            $id = (int)$pdo->lastInsertId();
            History::log($a, null, null, 'user_created', "$u (" . ($role ?? 'member') . ')');
        } else {
            if ($id === $a->userId) {
                // The owner may change only their own name and password.
                $f = self::names($in);
                if (array_key_exists('display_name', $in)) {
                    $f['display_name'] = Util::str($in, 'display_name', 128);
                }
                if ($pass !== '') {
                    $f['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
                }
                self::update($id, $f);
                return ['ok' => true, 'user_id' => $id];
            }
            $m = self::member($a, $id);
            $f = self::names($in);
            if (array_key_exists('display_name', $in)) {
                $f['display_name'] = Util::str($in, 'display_name', 128);
            }
            if ($role !== null) {
                $f['role'] = $role;
            }
            if ($pass !== '') {
                $f['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
            }
            if (array_key_exists('disabled', $in)) {
                $f['disabled'] = empty($in['disabled']) ? 0 : 1;
            }
            self::update($id, $f);
            if (!empty($f['disabled']) || isset($f['password_hash'])) {
                // Disabling or a new password logs the user out everywhere.
                $pdo->prepare('UPDATE api_tokens SET revoked = 1 WHERE member_id = ? AND agent_id IS NULL')->execute([$id]);
            }
            History::log($a, null, null, 'user_updated', $m['username'] . ': ' . implode(', ', array_keys($f)));
        }
        if (isset($in['permissions'])) {
            $p = Policy::clean($a, (array)$in['permissions']);
            $pdo->prepare('UPDATE users SET permissions=?, access_version=access_version+1 WHERE id=? AND owner_id=?')->execute([json_encode($p),$id,$a->userId]);
        }
        if (isset($in['projects']) && is_array($in['projects'])) {
            foreach ($in['projects'] as $g) {
                if (is_array($g)) {
                    self::setAccess($a, ['user_id' => $id, 'project_id' => $g['project_id'] ?? null, 'level' => $g['level'] ?? null]);
                }
            }
        }
        return ['ok' => true, 'user_id' => $id];
    }

    /** First name, last name and job title (shown as signer of documents). */
    private static function names(array $in): array
    {
        $f = [];
        foreach (['first_name' => 64, 'last_name' => 64, 'title' => 128] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = trim((string)$in[$k]);
                $f[$k] = $v === '' ? null : mb_substr($v, 0, $max);
            }
        }
        return $f + Signers::formsFromInput($in);
    }

    private static function update(int $id, array $f): void
    {
        if (!$f) {
            return;
        }
        $set = implode(', ', array_map(fn ($k) => "`$k` = ?", array_keys($f)));
        Db::pdo()->prepare("UPDATE users SET $set WHERE id = ?")->execute([...array_values($f), $id]);
    }

    /** Give a member access to a project at a level (viewer / editor / manager), or take it away (level none). */
    public static function setAccess(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $id = (int)($in['user_id'] ?? 0);
        $m = self::member($a, $id);
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $level = (string)($in['level'] ?? 'none');
        if ($level === 'none' || $level === '') {
            Db::pdo()->prepare('DELETE FROM project_members WHERE project_id = ? AND member_id = ?')->execute([$pid, $id]);
        } elseif (isset(Actor::LEVELS[$level])) {
            Db::pdo()->prepare('REPLACE INTO project_members (project_id, member_id, level, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$pid, $id, $level, Auth::now()]);
        } else {
            throw new HttpError(400, 'level must be viewer, editor, manager or none');
        }
        History::log($a, $pid, null, 'access', "{$m['username']}: $level — {$p['name']}");
        return ['ok' => true];
    }

    public static function projectMembers(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $st = Db::pdo()->prepare('SELECT u.id AS user_id, u.username, u.display_name, u.role, pm.level FROM project_members pm
                                    JOIN users u ON u.id = pm.member_id WHERE pm.project_id = ? AND u.disabled = 0 ORDER BY u.username');
        $st->execute([$pid]);
        return ['members' => $st->fetchAll()];
    }

    /** People who should receive messages about a project (owner, admins and members with access), with bot chats. */
    public static function audience(int $owner, ?string $projectId = null): array
    {
        $st = Db::pdo()->prepare('SELECT id, owner_id, role, bale_chat_id, telegram_chat_id FROM users
                                   WHERE (id = ? OR owner_id = ?) AND disabled = 0');
        $st->execute([$owner, $owner]);
        $out = [];
        foreach ($st->fetchAll() as $u) {
            if ($projectId !== null && $u['owner_id'] !== null && $u['role'] !== 'admin'
                && !isset(self::levels((int)$u['id'])[$projectId])) {
                continue;
            }
            $out[] = $u;
        }
        return $out;
    }
}
