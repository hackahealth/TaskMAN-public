<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Notices to people (not AIs): assignment, done/blocked, @mentions, reminders, the personal morning digest.
 * Each person chooses channels in settings `notify.<personId>` (stored under the workspace owner):
 *   {"channels":["bale","telegram","email","app"], "email":"", "digest":true, "digest_time":"08:00",
 *    "timezone":"Asia/Tehran", "remind_default":[1440,60]|null}
 * bale / telegram need a linked chat (users.bale_chat_id / telegram_chat_id); email needs the workspace SMTP settings;
 * "app" notices are read by the apps from sync (nothing is sent from here).
 */
final class Notify
{
    public const CHANNELS = ['bale', 'telegram', 'email', 'app'];
    public const DEFAULT_OFFSETS = [1440, 60];
    private const DEFAULTS = ['channels' => self::CHANNELS, 'email' => '', 'digest' => true, 'digest_time' => '08:00',
        'timezone' => Jalali::TZ, 'remind_default' => null];

    /** Recorded sends (tests / health): channel => count, for this request. */
    public static array $sent = [];
    /** Notices raised inside a write are sent after it (at the end of the request), never holding the write up. */
    private static array $queue = [];

    /** Run $f now, or at the end of the request when a database transaction is open. */
    public static function later(callable $f): void
    {
        if (!Db::pdo()->inTransaction()) {
            $f();
            return;
        }
        if (!self::$queue) {
            register_shutdown_function([self::class, 'flush']);
        }
        self::$queue[] = $f;
    }

    public static function flush(): void
    {
        while ($f = array_shift(self::$queue)) {
            try {
                $f();
            } catch (\Throwable $e) {
                error_log('TaskMAN notify: ' . $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------ preferences

    public static function prefs(int $owner, int $personId): array
    {
        $v = Settings::get($owner, "notify.$personId");
        return (is_array($v) ? $v : []) + self::DEFAULTS;
    }

    /** Reminder offsets (minutes before due) a person uses when the task has none. */
    public static function defaultOffsets(int $owner, int $personId): array
    {
        $p = self::prefs($owner, $personId)['remind_default'];
        if (is_array($p)) {
            return self::cleanOffsets($p);
        }
        $w = Settings::get($owner, 'remind');
        return is_array($w) && isset($w['default']) && is_array($w['default']) ? self::cleanOffsets($w['default']) : self::DEFAULT_OFFSETS;
    }

    /** @return list<int> minutes, 0..60 days, unique, descending */
    public static function cleanOffsets(array $v): array
    {
        $out = [];
        foreach ($v as $x) {
            if (!is_numeric($x) || (int)$x < 0 || (int)$x > 86400) {
                throw new HttpError(400, 'remind_offsets must be minutes before the due time (0..86400)');
            }
            $out[(int)$x] = true;
        }
        $out = array_keys($out);
        rsort($out);
        return array_slice($out, 0, 10);
    }

    /** GET /api/settings/notify */
    public static function getSettings(Actor $a): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person has notification settings');
        }
        $pid = $a->personId();
        $st = Db::pdo()->prepare('SELECT bale_chat_id, telegram_chat_id FROM users WHERE id = ?');
        $st->execute([$pid]);
        $u = $st->fetch() ?: [];
        $w = Settings::get($a->userId, 'remind');
        return ['person_id' => $pid, 'settings' => self::prefs($a->userId, $pid),
            'effective_remind_default' => self::defaultOffsets($a->userId, $pid),
            'workspace_remind_default' => is_array($w) && isset($w['default']) ? $w['default'] : self::DEFAULT_OFFSETS,
            'linked' => ['bale' => !empty($u['bale_chat_id']), 'telegram' => !empty($u['telegram_chat_id'])],
            'email_ready' => Smtp::configured($a->userId), 'channels' => self::CHANNELS];
    }

    /** POST /api/settings/notify — the person's own settings; an admin may also set the workspace default offsets. */
    public static function saveSettings(Actor $a, array $in): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person has notification settings');
        }
        $pid = $a->personId();
        $cur = self::prefs($a->userId, $pid);
        $v = $cur;
        if (array_key_exists('channels', $in)) {
            $v['channels'] = array_values(array_intersect(self::CHANNELS, (array)$in['channels']));
        }
        if (array_key_exists('email', $in)) {
            $e = trim((string)$in['email']);
            if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) {
                throw new HttpError(400, 'email is not a valid e-mail address');
            }
            $v['email'] = $e;
        }
        if (array_key_exists('digest', $in)) {
            $v['digest'] = !empty($in['digest']);
        }
        if (array_key_exists('digest_time', $in)) {
            if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', (string)$in['digest_time'], $m)) {
                throw new HttpError(400, 'digest_time must be HH:MM');
            }
            $v['digest_time'] = sprintf('%02d:%02d', $m[1], $m[2]);
        }
        if (array_key_exists('timezone', $in)) {
            $tz = (string)$in['timezone'];
            if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                throw new HttpError(400, 'unknown timezone');
            }
            $v['timezone'] = $tz;
        }
        if (array_key_exists('remind_default', $in)) {
            $v['remind_default'] = $in['remind_default'] === null ? null : self::cleanOffsets((array)$in['remind_default']);
        }
        Settings::set($a->userId, "notify.$pid", array_intersect_key($v, self::DEFAULTS));
        if (array_key_exists('workspace_remind_default', $in)) {
            $a->requireAdmin();
            Settings::set($a->userId, 'remind', ['default' => self::cleanOffsets((array)$in['workspace_remind_default'])]);
        }
        return ['ok' => true] + self::getSettings($a);
    }

    // ------------------------------------------------------------------ sending

    /** Buttons under a task notice: done, one day later, open in the app. */
    public static function taskButtons(string $taskId): array
    {
        return [[
            ['text' => 'انجام شد', 'callback_data' => "d:$taskId"],
            ['text' => 'یک روز بعد', 'callback_data' => "s:$taskId"],
            ['text' => 'باز کن', 'url' => self::taskUrl($taskId)],
        ]];
    }

    public static function taskUrl(string $taskId): string
    {
        return rtrim(Http::$baseUrl ?: (string)(Config::get('public_url') ?? ''), '/') . "/app#/task/$taskId";
    }

    /**
     * Send a notice to people of the workspace through their chosen channels.
     * @param list<int> $personIds
     * @return array{sent:int, people:array<int,list<string>>}
     */
    public static function toPeople(int $owner, array $personIds, string $text, ?string $taskId = null, array $buttons = []): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $personIds), fn ($x) => $x > 0)));
        $out = ['sent' => 0, 'people' => []];
        if (!$ids) {
            return $out;
        }
        if ($taskId !== null && !$buttons) {
            $buttons = self::taskButtons($taskId);
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = Db::pdo()->prepare("SELECT id, bale_chat_id, telegram_chat_id FROM users WHERE id IN ($in) AND (id = ? OR owner_id = ?)
                                    AND disabled = 0");
        $st->execute([...$ids, $owner, $owner]);
        foreach ($st->fetchAll() as $u) {
            $pid = (int)$u['id'];
            $p = self::prefs($owner, $pid);
            $used = [];
            foreach (['bale', 'telegram'] as $ch) {
                $chat = $u[$ch . '_chat_id'] ?? null;
                if ($chat && in_array($ch, (array)$p['channels'], true)) {
                    try {
                        if (Bot::sendButtons($owner, $ch, (string)$chat, $text, $buttons)) {
                            $used[] = $ch;
                        }
                    } catch (\Throwable $e) {
                        error_log("TaskMAN notify $ch: " . $e->getMessage());
                    }
                }
            }
            if (in_array('email', (array)$p['channels'], true) && $p['email'] !== '' && Smtp::configured($owner)) {
                $body = $text . ($taskId ? "\n\n" . self::taskUrl($taskId) : '');
                $subject = 'TaskMAN: ' . mb_substr(trim(strtok($text, "\n") ?: $text), 0, 80);
                try {
                    if (Smtp::send($owner, (string)$p['email'], $subject, $body) === null) {
                        $used[] = 'email';
                    }
                } catch (\Throwable $e) {
                    error_log('TaskMAN notify email: ' . $e->getMessage());
                }
            }
            foreach ($used as $ch) {
                self::$sent[$ch] = (self::$sent[$ch] ?? 0) + 1;
            }
            $out['people'][$pid] = $used;
            $out['sent'] += count($used);
        }
        return $out;
    }

    // ------------------------------------------------------------------ who sees what

    /** @return list<int> */
    public static function ids(mixed $json): array
    {
        $v = is_array($json) ? $json : json_decode((string)$json, true);
        return is_array($v) ? array_values(array_unique(array_filter(array_map('intval', $v), fn ($x) => $x > 0))) : [];
    }

    /** Can this caller see the task (1.7 rules, read side)? */
    public static function visible(Actor $a, array $t): bool
    {
        if ($t['project_id'] !== null) {
            return $a->canProject($t['project_id']);
        }
        if ($a->isAgent()) {
            return $a->projectIds === null;
        }
        if ($a->isAdmin()) {
            return true;
        }
        return self::involved($a->personId(), $t) || (($t['kind'] ?? 'inbox') !== 'inbox' && ($t['visibility'] ?? 'private') === 'team');
    }

    /** Creator, assignee or watcher. */
    public static function involved(int $personId, array $t): bool
    {
        return (int)($t['created_by_id'] ?? 0) === $personId || in_array($personId, self::ids($t['assignee_ids'] ?? null), true)
            || in_array($personId, self::ids($t['watcher_ids'] ?? null), true);
    }

    /** Can a person (users.id) of the workspace see the task? */
    public static function personCanSee(int $owner, int $personId, array $t): bool
    {
        if ($personId === $owner) {
            return true;
        }
        $st = Db::pdo()->prepare('SELECT role, disabled FROM users WHERE id = ? AND owner_id = ?');
        $st->execute([$personId, $owner]);
        $u = $st->fetch();
        if (!$u || (int)$u['disabled'] === 1) {
            return false;
        }
        if ($u['role'] === 'admin') {
            return true;
        }
        if ($t['project_id'] !== null) {
            return isset(Members::levels($personId)[$t['project_id']]);
        }
        return self::involved($personId, $t) || (($t['kind'] ?? 'inbox') !== 'inbox' && ($t['visibility'] ?? 'private') === 'team');
    }

    /** People a task "belongs to": assignees, else the creator, else the owner. @return list<int> */
    public static function owners(array $t): array
    {
        $ids = self::ids($t['assignee_ids'] ?? null);
        if ($ids) {
            return $ids;
        }
        return [(int)($t['created_by_id'] ?: $t['user_id'])];
    }

    private static function projectName(?string $pid): ?string
    {
        if ($pid === null) {
            return null;
        }
        $st = Db::pdo()->prepare('SELECT name FROM projects WHERE id = ?');
        $st->execute([$pid]);
        $n = $st->fetchColumn();
        return $n === false ? null : (string)$n;
    }

    /** "«title» [project] — موعد: …" */
    public static function line(array $t): string
    {
        $p = self::projectName($t['project_id'] ?? null);
        return '«' . $t['title'] . '»' . ($p ? " [$p]" : '')
            . (!empty($t['due_at']) ? ' — موعد: ' . Jalali::format((int)$t['due_at'], true) : '');
    }

    private static function by(Actor $a): string
    {
        return preg_replace('/ via .*$/u', '', $a->name) ?? $a->name;
    }

    // ------------------------------------------------------------------ TaskEvents listeners

    /** @param list<int> $newPersonIds */
    public static function onAssigned(Actor $a, array $task, array $newPersonIds): void
    {
        $to = array_values(array_diff(array_map('intval', $newPersonIds), $a->isAgent() ? [] : [$a->personId()]));
        if ($to) {
            $text = "📌 کار جدید برای شما از طرف " . self::by($a) . ":\n" . self::line($task);
            self::later(fn () => self::toPeople($a->userId, $to, $text, (string)$task['id']));
        }
    }

    public static function onStatus(Actor $a, array $before, string $status): void
    {
        if (!in_array($status, ['done', 'blocked'], true) || ($before['status'] ?? '') === $status) {
            return;
        }
        $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ?');
        $st->execute([$before['id']]);
        $t = $st->fetch() ?: $before;
        $to = array_merge([(int)($t['created_by_id'] ?? 0), (int)($t['assigned_by_id'] ?? 0)], self::ids($t['watcher_ids'] ?? null));
        if ($status === 'done' && ($t['assign_mode'] ?? 'first') === 'all') {
            $to = array_merge($to, self::ids($t['assignee_ids'] ?? null));
        }
        $to = array_values(array_diff(array_unique(array_filter($to)), $a->isAgent() ? [] : [$a->personId()]));
        if (!$to) {
            return;
        }
        $text = $status === 'done'
            ? '✅ انجام شد (' . self::by($a) . '): ' . self::line($t)
            : '⛔ متوقف شد (' . self::by($a) . '): ' . self::line($t) . (!empty($t['blocked_reason']) ? "\nدلیل: " . $t['blocked_reason'] : '');
        $buttons = $status === 'done' ? [[['text' => 'باز کن', 'url' => self::taskUrl((string)$t['id'])]]] : [];
        self::later(fn () => self::toPeople($a->userId, $to, $text, $status === 'done' ? null : (string)$t['id'], $buttons));
    }

    /**
     * @mentions in a task comment: "@username" of a workspace person who can see the task gets a notice.
     * Returns the person ids notified.
     * @return list<int>
     */
    public static function mentions(int $owner, string $taskId, string $body, ?int $authorId = null): array
    {
        if (!preg_match_all('/(?<![\w@])@([\p{L}\p{N}_.\-]{2,64})/u', $body, $m)) {
            return [];
        }
        $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$taskId, $owner]);
        $t = $st->fetch();
        if (!$t) {
            return [];
        }
        $names = array_unique(array_map(fn ($x) => mb_strtolower(rtrim($x, '.-')), $m[1]));
        $q = Db::pdo()->prepare('SELECT id, username FROM users WHERE (id = ? OR owner_id = ?) AND disabled = 0');
        $q->execute([$owner, $owner]);
        $to = [];
        $author = 'یک نفر';
        foreach ($q->fetchAll() as $u) {
            if ((int)$u['id'] === $authorId) {
                $author = (string)$u['username'];
                continue;
            }
            if (in_array(mb_strtolower((string)$u['username']), $names, true) && self::personCanSee($owner, (int)$u['id'], $t)) {
                $to[] = (int)$u['id'];
            }
        }
        if ($to) {
            $text = "💬 $author از شما نام برد در " . self::line($t) . ":\n" . mb_substr($body, 0, 500);
            self::later(fn () => self::toPeople($owner, $to, $text, $taskId));
        }
        return $to;
    }
}
