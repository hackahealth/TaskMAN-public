<?php

declare(strict_types=1);

namespace TaskMan;

final class Auth
{
    public static function now(): int
    {
        return (int)floor(microtime(true) * 1000);
    }

    public static function setup(array $b): array
    {
        $key = (string)Config::get('setup_key');
        if ($key === '' || !hash_equals($key, (string)($b['setup_key'] ?? ''))) {
            throw new HttpError(403, 'setup disabled or wrong setup_key');
        }
        if ((int)Db::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
            throw new HttpError(403, 'setup already done');
        }
        $u = trim((string)($b['username'] ?? ''));
        $p = (string)($b['password'] ?? '');
        if ($u === '' || strlen($p) < 8) {
            throw new HttpError(400, 'username required, password min 8 chars');
        }
        $st = Db::pdo()->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)');
        $st->execute([$u, password_hash($p, PASSWORD_DEFAULT), self::now()]);
        return ['ok' => true];
    }

    /** Max failed logins per IP within the window, then the IP is blocked until the window passes. */
    private const MAX_FAILS = 8;
    private const FAIL_WINDOW_MS = 15 * 60 * 1000;
    /** App login tokens expire after this much inactivity (agent tokens are revoked manually). */
    private const SESSION_IDLE_MS = 60 * 24 * 3600 * 1000;

    private static function ip(): string
    {
        return substr(Http::$relayClientIp ?? (string)($_SERVER['REMOTE_ADDR'] ?? '0'), 0, 45);
    }

    /** Brute-force guard for code checks (same window as passwords). */
    public static function throttle(string $what): void
    {
        $pdo = Db::pdo();
        $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([self::now() - self::FAIL_WINDOW_MS]);
        $c = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
        $c->execute([self::ip()]);
        if ((int)$c->fetchColumn() >= self::MAX_FAILS) {
            throw new HttpError(429, "too many attempts ($what); try again in 15 minutes");
        }
    }

    public static function failed(string $what): void
    {
        Db::pdo()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([self::ip(), self::now()]);
        usleep(300000);
    }

    public static function login(array $b): array
    {
        $uid = self::checkPassword((string)($b['username'] ?? ''), (string)($b['password'] ?? ''));
        [$owner, $member, $role] = Members::principal($uid);
        $token = self::issueToken(
            $owner,
            null,
            substr((string)($b['device'] ?? 'app'), 0, 128),
            $role === 'member' ? ['read', 'write'] : ['read', 'write', 'admin'],
            null,
            null,
            $tid
        );
        if ($member !== null) {
            Db::pdo()->prepare('UPDATE api_tokens SET member_id = ? WHERE id = ?')->execute([$member, $tid]);
        }
        return ['token' => $token, 'role' => $role];
    }

    /** Verifies a username/password with brute-force protection. Returns the user id. */
    public static function checkPassword(string $username, string $password): int
    {
        $pdo = Db::pdo();
        $now = self::now();
        $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([$now - self::FAIL_WINDOW_MS]);
        $c = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
        $c->execute([self::ip()]);
        if ((int)$c->fetchColumn() >= self::MAX_FAILS) {
            throw new HttpError(429, 'too many failed logins, try again in 15 minutes');
        }
        $st = $pdo->prepare('SELECT id, password_hash, disabled FROM users WHERE username = ?');
        $st->execute([$username]);
        $row = $st->fetch();
        if (!$row || !password_verify($password, $row['password_hash']) || (int)$row['disabled'] === 1) {
            $pdo->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([self::ip(), $now]);
            usleep(500000);
            throw new HttpError(401, 'wrong username or password');
        }
        $pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([self::ip()]);
        return (int)$row['id'];
    }

    /** @param list<string> $scopes @param list<string>|null $projectIds */
    public static function issueToken(
        int $uid,
        ?int $agentId,
        string $label,
        array $scopes,
        ?array $projectIds,
        ?int $expiresAt = null,
        ?int &$id = null
    ): string {
        $token = bin2hex(random_bytes(32));
        $now = self::now();
        Db::pdo()->prepare('INSERT INTO api_tokens (token_hash, user_id, agent_id, label, scopes, project_ids, created_at, last_used, expires_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $token), $uid, $agentId, $label, implode(',', $scopes),
                $projectIds === null ? null : json_encode(array_values($projectIds)), $now, $now, $expiresAt]);
        $id = (int)Db::pdo()->lastInsertId();
        return $token;
    }

    /** Finds or creates the agent row for a name. */
    public static function agentId(int $uid, string $name, string $kind = 'other'): int
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT id FROM agents WHERE user_id = ? AND name = ?');
        $st->execute([$uid, $name]);
        $id = $st->fetchColumn();
        if ($id !== false) {
            return (int)$id;
        }
        $pdo->prepare('INSERT INTO agents (user_id, name, kind, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$uid, $name, $kind, self::now()]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * @param bool $allowQueryToken accept ?token=... (read-only tokens only) for plain links given to
     *                              models that can only open URLs.
     */
    public static function actor(bool $allowQueryToken = false, ?string $trustedTokenHash = null): Actor
    {
        $t = Http::bearer();
        $fromQuery = false;
        if ($t === null && $allowQueryToken && preg_match('/^[a-f0-9]{64}$/', (string)($_GET['token'] ?? ''))) {
            $t = (string)$_GET['token'];
            $fromQuery = true;
        }
        if ($t === null && $trustedTokenHash === null) {
            throw new HttpError(401, 'missing token (Authorization: Bearer ...)');
        }
        $st = Db::pdo()->prepare(
            'SELECT t.id, t.user_id, t.agent_id, t.member_id, t.scopes, t.project_ids, t.last_used, t.expires_at, u.username,
                    a.name AS agent_name, a.access_scopes, a.access_projects
               FROM api_tokens t JOIN users u ON u.id = t.user_id LEFT JOIN agents a ON a.id = t.agent_id
              WHERE t.token_hash = ? AND t.revoked = 0'
        );
        $st->execute([$trustedTokenHash ?? hash('sha256', $t)]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(401, 'invalid or revoked token');
        }
        $now = self::now();
        if ($r['expires_at'] !== null && (int)$r['expires_at'] < $now) {
            throw new HttpError(401, 'token expired');
        }
        if ($r['agent_id'] === null && (int)$r['last_used'] < $now - self::SESSION_IDLE_MS) {
            Db::pdo()->prepare('UPDATE api_tokens SET revoked = 1 WHERE id = ?')->execute([$r['id']]);
            throw new HttpError(401, 'session expired, log in again');
        }
        Db::pdo()->prepare('UPDATE api_tokens SET last_used = ? WHERE id = ?')->execute([$now, $r['id']]);
        if ($r['agent_id'] !== null) {
            Db::pdo()->prepare('UPDATE agents SET last_seen = ? WHERE id = ?')->execute([$now, $r['agent_id']]);
        }
        if ($fromQuery && $r['scopes'] !== 'read') {
            throw new HttpError(403, 'only read-only tokens may be used in a URL');
        }
        $pids = $r['project_ids'] ? json_decode($r['project_ids'], true) : null;
        $scopes = (string)$r['scopes'];
        // access the user set for this AI connection wins over what the token was issued with
        if ($r['agent_id'] !== null && ($r['access_scopes'] ?? null) !== null) {
            $scopes = implode(',', array_intersect(explode(',', $scopes), explode(',', (string)$r['access_scopes'])));
        }
        if ($r['agent_id'] !== null && ($r['access_projects'] ?? null) !== null) {
            $liveProjects = $r['access_projects'] === '*' ? null : json_decode((string)$r['access_projects'], true);
            $pids = $liveProjects === null ? $pids : ($pids === null ? $liveProjects : array_values(array_intersect($pids, $liveProjects)));
        }
        if ($fromQuery && $scopes !== 'read') {
            throw new HttpError(403, 'only read-only tokens may be used in a URL');
        }
        $actor = self::build(
            (int)$r['user_id'],
            $r['agent_id'] === null ? null : (int)$r['agent_id'],
            $r['agent_id'] === null ? (string)$r['username'] : (string)$r['agent_name'],
            array_values(array_filter(explode(',', $scopes))),
            is_array($pids) ? $pids : null,
            $r['member_id'] === null ? null : (int)$r['member_id']
        );
        if ($actor->agentId !== null) {
            Policy::agent($actor, $actor->agentId);
        }
        return $actor;
    }

    /** Actor for an owner (or a member of the owner's workspace), with the member's live project access. */
    public static function build(int $owner, ?int $agentId, string $name, array $scopes, ?array $pids, ?int $member): Actor
    {
        if ($agentId !== null) {
            $q = Db::pdo()->prepare('SELECT access_scopes,access_projects FROM agents WHERE id=? AND user_id=?');
            $q->execute([$agentId,$owner]);
            $agent = $q->fetch();
            if (!$agent) {
                throw new HttpError(401, 'AI connection was removed');
            }
            if ($agent['access_scopes'] !== null) {
                $scopes = array_values(array_intersect($scopes, explode(',', $agent['access_scopes'])));
            }
            if ($agent['access_projects'] !== null && $agent['access_projects'] !== '*') {
                $live = json_decode($agent['access_projects'], true) ?: [];
                $pids = $pids === null ? $live : array_values(array_intersect($pids, $live));
            }
        }
        $actor = self::buildActor($owner, $agentId, $name, $scopes, $pids, $member);
        if ($agentId !== null) {
            Policy::agent($actor, $agentId);
        }
        return $actor;
    }

    private static function buildActor(int $owner, ?int $agentId, string $name, array $scopes, ?array $pids, ?int $member): Actor
    {
        if ($member === null) {
            return new Actor($owner, $agentId, $name, $scopes, $pids);
        }
        $st = Db::pdo()->prepare('SELECT username, role, disabled FROM users WHERE id = ? AND owner_id = ?');
        $st->execute([$member, $owner]);
        $m = $st->fetch();
        if (!$m || (int)$m['disabled'] === 1) {
            throw new HttpError(401, 'this user is disabled');
        }
        if ($agentId === null) {
            $name = (string)$m['username'];
        }
        if ($m['role'] === 'admin') {
            return new Actor($owner, $agentId, $name, $scopes, $pids, $member, 'admin');
        }
        $levels = Members::levels($member);
        $allowed = array_keys($levels);
        $restricted = $pids !== null;
        $pids = $pids === null ? $allowed : array_values(array_intersect($pids, $allowed));
        return new Actor($owner, $agentId, $name, array_values(array_diff($scopes, ['admin'])), $pids, $member, 'member', $levels,
            $restricted);
    }

    /** Actor for a person (users.id) acting through a channel such as a bot. */
    public static function forPerson(int $uid, string $via = ''): Actor
    {
        [$owner, $member, $role] = Members::principal($uid);
        $st = Db::pdo()->prepare('SELECT username FROM users WHERE id = ?');
        $st->execute([$uid]);
        $name = (string)$st->fetchColumn() . ($via !== '' ? " via $via" : '');
        $a = self::build($owner, null, $name, $role === 'member' ? ['read', 'write'] : ['read', 'write', 'admin'], null, $member);
        return $a->withName(mb_substr($name, 0, 64));
    }

    public static function logout(): array
    {
        $t = Http::bearer();
        if ($t !== null) {
            Db::pdo()->prepare('UPDATE api_tokens SET revoked = 1 WHERE token_hash = ?')->execute([hash('sha256', $t)]);
        }
        return ['ok' => true];
    }

    // ---------------- agent management (admin scope = the human user) ----------------

    public static function listAgents(Actor $a): array
    {
        $a->require('admin');
        $st = Db::pdo()->prepare('SELECT id, name, kind, model, first_name, last_name, title, name_en, title_en, initials, created_at,
                                         last_seen, access_scopes, access_projects FROM agents WHERE user_id = ? ORDER BY id');
        $st->execute([$a->userId]);
        $agents = $st->fetchAll();
        $ts = Db::pdo()->prepare('SELECT id, agent_id, label, scopes, project_ids, revoked, created_at, last_used, expires_at
                                    FROM api_tokens WHERE user_id = ? AND agent_id IS NOT NULL ORDER BY id');
        $ts->execute([$a->userId]);
        $byAgent = [];
        $now = self::now();
        foreach ($ts->fetchAll() as $t) {
            $t['project_ids'] = $t['project_ids'] ? json_decode($t['project_ids'], true) : null;
            $expired = $t['expires_at'] !== null && (int)$t['expires_at'] < $now;
            // OAuth access tokens are re-issued every hour: show only the live one, not the trail of old ones
            if (($t['label'] === 'OAuth' || $t['label'] === 'sandbox') && ((int)$t['revoked'] === 1 || $expired)) {
                continue;
            }
            $byAgent[$t['agent_id']][] = $t;
        }
        foreach ($agents as &$ag) {
            $ag['tokens'] = $byAgent[$ag['id']] ?? [];
            // effective access: what the user set, else the newest live token's
            $live = array_values(array_filter($ag['tokens'], fn ($t) => (int)$t['revoked'] === 0));
            $last = $live ? $live[count($live) - 1] : null;
            $ag['scopes'] = $ag['access_scopes'] !== null ? explode(',', (string)$ag['access_scopes'])
                : ($last ? explode(',', (string)$last['scopes']) : []);
            $ag['project_ids'] = $ag['access_projects'] !== null
                ? ($ag['access_projects'] === '*' ? null : json_decode((string)$ag['access_projects'], true))
                : ($last['project_ids'] ?? null);
            $ag['access_set'] = $ag['access_scopes'] !== null || $ag['access_projects'] !== null;
            unset($ag['access_scopes'], $ag['access_projects']);
        }
        return ['agents' => $agents];
    }

    /**
     * POST /api/agents/{id}/access {scopes: [read, write, admin], project_ids: null (all) | [ids]}: the access of an AI
     * connection. Applies at once to every token it has — API keys, OAuth connections (whose tokens are re-issued every
     * hour) and sandbox tokens — because it is kept on the AI, not on a token.
     */
    public static function setAgentAccess(Actor $a, int $agentId, array $b): array
    {
        $a->require('admin');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only the user changes what an AI may do');
        }
        $st = Db::pdo()->prepare('SELECT id, name FROM agents WHERE id = ? AND user_id = ?');
        $st->execute([$agentId, $a->userId]);
        $ag = $st->fetch();
        if (!$ag) {
            throw new HttpError(404, 'AI not found');
        }
        $scopes = array_values(array_intersect(['read', 'write', 'admin'], (array)($b['scopes'] ?? ['read'])));
        if (!in_array('read', $scopes, true)) {
            array_unshift($scopes, 'read');
        }
        $pids = '*';
        if (array_key_exists('project_ids', $b) && is_array($b['project_ids'])) {
            $list = array_values(array_unique(array_filter(array_map('strval', $b['project_ids']), [Sync::class, 'validId'])));
            $own = Db::pdo()->prepare('SELECT id FROM projects WHERE user_id = ? AND deleted = 0');
            $own->execute([$a->userId]);
            $pids = json_encode(array_values(array_intersect($list, $own->fetchAll(\PDO::FETCH_COLUMN))));
        }
        Db::pdo()->prepare('UPDATE agents SET access_scopes = ?, access_projects = ? WHERE id = ?')
            ->execute([implode(',', $scopes), $pids, $agentId]);
        History::log($a, null, null, 'agent_access', $ag['name'] . ': ' . implode(',', $scopes)
            . ($pids === '*' ? '' : ' (' . count(json_decode($pids, true)) . ' projects)'));
        return ['ok' => true, 'agent_id' => $agentId, 'scopes' => $scopes, 'project_ids' => $pids === '*' ? null : json_decode($pids, true)];
    }

    /** Creates an agent (or reuses one with the same name) and returns a new token for it — shown once. */
    public static function createAgentToken(Actor $a, array $b): array
    {
        $a->require('admin');
        $name = trim((string)($b['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new HttpError(400, 'name required (max 64 chars)');
        }
        $kind = in_array($b['kind'] ?? '', ['claude', 'gpt', 'gemini', 'local', 'other'], true) ? $b['kind'] : 'other';
        $scopes = array_values(array_intersect((array)($b['scopes'] ?? ['read', 'write']), ['read', 'write']));
        if (!$scopes) {
            $scopes = ['read'];
        }
        $pids = isset($b['project_ids']) && is_array($b['project_ids'])
            ? array_values(array_filter($b['project_ids'], [Sync::class, 'validId'])) : null;

        $agentId = self::agentId($a->userId, $name, $kind);
        $token = self::issueToken($a->userId, (int)$agentId, (string)($b['label'] ?? $name), $scopes, $pids);
        History::log($a, null, null, 'agent_token', "$name: " . implode(',', $scopes));
        return ['agent_id' => (int)$agentId, 'token' => $token, 'scopes' => $scopes, 'project_ids' => $pids];
    }

    public static function revokeToken(Actor $a, int $tokenId): array
    {
        $a->require('admin');
        $st = Db::pdo()->prepare('UPDATE api_tokens SET revoked = 1 WHERE id = ? AND user_id = ?');
        $st->execute([$tokenId, $a->userId]);
        if ($st->rowCount() === 0) {
            throw new HttpError(404, 'token not found');
        }
        // An OAuth connection is cut off completely: its refresh token goes too.
        Db::pdo()->prepare('DELETE FROM oauth_refresh WHERE access_id = ? AND user_id = ?')->execute([$tokenId, $a->userId]);
        return ['ok' => true];
    }
}
