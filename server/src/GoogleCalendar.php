<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Optional Google Calendar push — OFF by default. The admin turns it on in settings `gcal`
 * ({enabled, client_id, client_secret, api_base}); each person then connects their own Google account (OAuth2, offline
 * access, scope calendar.events). Tasks with a due date that belong to a connected person (first connected assignee,
 * else the creator) become events in that person's calendar; moving, finishing, cancelling or deleting the task updates
 * or removes the event. tasks.gcal_event_id = "<personId>:<eventId>".
 * api_base: optional https proxy in front of Google's APIs (e.g. the relay, where Google is filtered); it serves
 * {api_base}/token and {api_base}/calendar/v3/…
 * Nothing here ever breaks a task write: pushes run at the end of the request with short timeouts and failures go to a
 * retry list (settings `gcal_retry`) that Cron works through.
 */
final class GoogleCalendar
{
    private const SCOPE = 'https://www.googleapis.com/auth/calendar.events';
    private const TIMEOUT = 8;
    private static array $pending = [];
    private static array $enabled = [];
    /** Outgoing calls made in this request (tests / health). */
    public static int $calls = 0;

    // ------------------------------------------------------------------ configuration

    public static function cfg(int $owner): array
    {
        $c = Settings::get($owner, 'gcal');
        return (is_array($c) ? $c : []) + ['enabled' => false, 'client_id' => '', 'client_secret' => '', 'api_base' => ''];
    }

    public static function enabled(int $owner): bool
    {
        if (!isset(self::$enabled[$owner])) {
            $c = self::cfg($owner);
            self::$enabled[$owner] = !empty($c['enabled']) && $c['client_id'] !== '' && $c['client_secret'] !== '';
        }
        return self::$enabled[$owner];
    }

    private static function person(int $owner, int $pid): array
    {
        $p = Settings::get($owner, "gcal.$pid");
        return (is_array($p) ? $p : []) + ['enabled' => false, 'refresh_token' => '', 'calendar_id' => 'primary'];
    }

    private static function personOn(int $owner, int $pid): bool
    {
        $p = self::person($owner, $pid);
        return !empty($p['enabled']) && $p['refresh_token'] !== '';
    }

    public static function redirectUri(): string
    {
        return rtrim(Http::$baseUrl ?: (string)(Config::get('public_url') ?? ''), '/') . '/api/integrations/gcal/callback';
    }

    private static function tokenUrl(int $owner): string
    {
        $b = rtrim((string)self::cfg($owner)['api_base'], '/');
        return $b !== '' ? "$b/token" : 'https://oauth2.googleapis.com/token';
    }

    private static function apiUrl(int $owner): string
    {
        $b = rtrim((string)self::cfg($owner)['api_base'], '/');
        return ($b !== '' ? $b : 'https://www.googleapis.com') . '/calendar/v3';
    }

    /** GET /api/integrations/gcal */
    public static function status(Actor $a): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person can connect a calendar');
        }
        $c = self::cfg($a->userId);
        $p = self::person($a->userId, $a->personId());
        $ws = ['enabled' => !empty($c['enabled']), 'configured' => $c['client_id'] !== '' && $c['client_secret'] !== '',
            'redirect_uri' => self::redirectUri()];
        if ($a->isAdmin()) {
            $ws += ['client_id' => $c['client_id'], 'client_secret_set' => $c['client_secret'] !== '', 'api_base' => $c['api_base']];
        }
        return ['workspace' => $ws, 'me' => ['connected' => $p['refresh_token'] !== '', 'enabled' => !empty($p['enabled']),
            'calendar_id' => $p['calendar_id'], 'last_error' => $p['last_error'] ?? null, 'last_ok' => $p['last_ok'] ?? null]];
    }

    /** POST /api/integrations/gcal — admin: enabled/client_id/client_secret/api_base; anyone: calendar_id, disconnect. */
    public static function save(Actor $a, array $in): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person can connect a calendar');
        }
        $ws = array_intersect_key($in, array_flip(['workspace_enabled', 'client_id', 'client_secret', 'api_base']));
        if ($ws) {
            $a->requireAdmin();
            $c = self::cfg($a->userId);
            if (array_key_exists('workspace_enabled', $ws)) {
                $c['enabled'] = !empty($ws['workspace_enabled']);
            }
            if (isset($ws['client_id'])) {
                $c['client_id'] = mb_substr(trim((string)$ws['client_id']), 0, 255);
            }
            if (isset($ws['client_secret']) && !str_starts_with((string)$ws['client_secret'], '••••')) {
                $c['client_secret'] = mb_substr(trim((string)$ws['client_secret']), 0, 255);
            }
            if (isset($ws['api_base'])) {
                $b = rtrim(trim((string)$ws['api_base']), '/');
                if ($b !== '' && !preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $b)) {
                    throw new HttpError(400, 'api_base must be an http(s) address');
                }
                $c['api_base'] = $b;
            }
            Settings::set($a->userId, 'gcal', $c);
            unset(self::$enabled[$a->userId]);
        }
        $pid = $a->personId();
        $p = self::person($a->userId, $pid);
        if (!empty($in['disconnect'])) {
            $p = ['enabled' => false, 'refresh_token' => '', 'calendar_id' => 'primary'];
        }
        if (isset($in['calendar_id'])) {
            $p['calendar_id'] = mb_substr(trim((string)$in['calendar_id']), 0, 255) ?: 'primary';
        }
        if (array_key_exists('enabled', $in)) {
            $p['enabled'] = !empty($in['enabled']) && $p['refresh_token'] !== '';
        }
        Settings::set($a->userId, "gcal.$pid", $p);
        return ['ok' => true] + self::status($a);
    }

    private static function state(int $owner, int $pid): string
    {
        $d = rtrim(strtr(base64_encode(json_encode(['o' => $owner, 'p' => $pid, 't' => Auth::now()])), '+/', '-_'), '=');
        return $d . '.' . substr(hash_hmac('sha256', "gcal:$d", Migrate::secret()), 0, 32);
    }

    /** GET /api/integrations/gcal/start → {url} to open in a browser. */
    public static function start(Actor $a): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person can connect a calendar');
        }
        if (!self::enabled($a->userId)) {
            throw new HttpError(409, 'Google Calendar is turned off for this workspace (an admin enters the client id/secret first)');
        }
        $q = http_build_query(['client_id' => self::cfg($a->userId)['client_id'], 'redirect_uri' => self::redirectUri(),
            'response_type' => 'code', 'scope' => self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent',
            'state' => self::state($a->userId, $a->personId())]);
        return ['url' => "https://accounts.google.com/o/oauth2/v2/auth?$q", 'redirect_uri' => self::redirectUri()];
    }

    /** GET /api/integrations/gcal/callback?code&state — Google sends the browser here. Prints a small page. */
    public static function callback(): never
    {
        $msg = 'اتصال تقویم گوگل انجام نشد.';
        $okay = false;
        try {
            $state = (string)($_GET['state'] ?? '');
            [$d, $sig] = array_pad(explode('.', $state, 2), 2, '');
            if (!hash_equals(substr(hash_hmac('sha256', "gcal:$d", Migrate::secret()), 0, 32), $sig)) {
                throw new HttpError(400, 'bad state');
            }
            $s = json_decode((string)base64_decode(strtr($d, '-_', '+/')), true);
            if (!is_array($s) || (int)$s['t'] < Auth::now() - 15 * 60000) {
                throw new HttpError(400, 'expired');
            }
            [$owner, $pid] = [(int)$s['o'], (int)$s['p']];
            if (!empty($_GET['error'])) {
                throw new HttpError(400, (string)$_GET['error']);
            }
            if (!self::enabled($owner)) {
                throw new HttpError(409, 'disabled');
            }
            $c = self::cfg($owner);
            $r = self::call('POST', self::tokenUrl($owner), ['code' => (string)($_GET['code'] ?? ''), 'client_id' => $c['client_id'],
                'client_secret' => $c['client_secret'], 'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code'], null, true);
            if (empty($r['body']['refresh_token'])) {
                throw new HttpError(502, 'no refresh token');
            }
            $p = self::person($owner, $pid);
            $p = ['enabled' => true, 'refresh_token' => (string)$r['body']['refresh_token'],
                'access_token' => (string)($r['body']['access_token'] ?? ''), 'access_exp' => Auth::now() + 1000 * (int)($r['body']['expires_in'] ?? 0),
                'calendar_id' => $p['calendar_id'] ?: 'primary', 'connected_at' => Auth::now(), 'last_error' => null] + $p;
            Settings::set($owner, "gcal.$pid", $p);
            $msg = 'تقویم گوگل متصل شد. کارهای موعددار شما از این پس در تقویم دیده می‌شوند. این صفحه را ببندید.';
            $okay = true;
        } catch (\Throwable $e) {
            error_log('TaskMAN gcal callback: ' . $e->getMessage());
        }
        http_response_code($okay ? 200 : 400);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>TaskMAN</title><body style="font-family:Vazirmatn,Tahoma,sans-serif;padding:2em;text-align:center">'
            . '<p>' . htmlspecialchars($msg) . '</p></body></html>';
        exit;
    }

    // ------------------------------------------------------------------ HTTP

    /** @return array{status:int, body:mixed} */
    private static function call(string $method, string $url, ?array $form = null, ?string $token = null, bool $throw = false, ?array $json = null): array
    {
        self::$calls++;
        $headers = ['Accept: application/json'];
        $body = null;
        if ($form !== null) {
            $body = http_build_query($form);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif ($json !== null) {
            $body = json_encode($json, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }
        if ($token !== null) {
            $headers[] = "Authorization: Bearer $token";
        }
        $status = 0;
        $raw = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => self::TIMEOUT, CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if ($throw && ($status < 200 || $status >= 300)) {
            throw new HttpError(502, "Google answered $status");
        }
        return ['status' => $status, 'body' => $d];
    }

    private static function accessToken(int $owner, int $pid): ?string
    {
        $p = self::person($owner, $pid);
        if (!empty($p['access_token']) && (int)($p['access_exp'] ?? 0) > Auth::now() + 60000) {
            return (string)$p['access_token'];
        }
        $c = self::cfg($owner);
        $r = self::call('POST', self::tokenUrl($owner), ['refresh_token' => $p['refresh_token'], 'client_id' => $c['client_id'],
            'client_secret' => $c['client_secret'], 'grant_type' => 'refresh_token']);
        if (empty($r['body']['access_token'])) {
            if (($r['body']['error'] ?? '') === 'invalid_grant') {
                $p['enabled'] = false; // revoked by the person in Google: stop trying
            }
            $p['last_error'] = 'token: ' . ($r['body']['error'] ?? $r['status']);
            Settings::set($owner, "gcal.$pid", $p);
            return null;
        }
        $p['access_token'] = (string)$r['body']['access_token'];
        $p['access_exp'] = Auth::now() + 1000 * (int)($r['body']['expires_in'] ?? 3000);
        Settings::set($owner, "gcal.$pid", $p);
        return $p['access_token'];
    }

    // ------------------------------------------------------------------ push

    /** Bring one task's event in line. Returns false when it should be retried. */
    public static function syncTask(int $owner, string $taskId): bool
    {
        if (!self::enabled($owner)) {
            return true;
        }
        $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
        $st->execute([$taskId, $owner]);
        $t = $st->fetch();
        if (!$t) {
            return true;
        }
        [$curPid, $curEvent] = array_pad(explode(':', (string)$t['gcal_event_id'], 2), 2, '');
        $curPid = (int)$curPid;
        $want = null;
        $live = (int)$t['deleted'] === 0 && !empty($t['due_at']) && !in_array($t['status'], ['done', 'cancelled'], true);
        if ($live) {
            foreach (Notify::owners($t) as $pid) {
                if (self::personOn($owner, $pid)) {
                    $want = $pid;
                    break;
                }
            }
        }
        $ok = true;
        if ($curEvent !== '' && $curPid !== $want) {
            if (self::personOn($owner, $curPid) && ($tok = self::accessToken($owner, $curPid))) {
                $cal = rawurlencode((string)self::person($owner, $curPid)['calendar_id']);
                $r = self::call('DELETE', self::apiUrl($owner) . "/calendars/$cal/events/" . rawurlencode($curEvent), null, $tok);
                $ok = in_array($r['status'], [200, 204, 404, 410], true);
            }
            if ($ok) {
                self::setEvent($taskId, null);
                $curEvent = '';
            }
        }
        if ($want !== null) {
            $tok = self::accessToken($owner, $want);
            if ($tok === null) {
                return false;
            }
            $due = (int)$t['due_at'];
            $len = max(30, (int)($t['estimate_min'] ?? 0)) * 60000;
            $ev = ['summary' => (string)$t['title'],
                'description' => trim((string)$t['description'] . "\n\n" . Notify::taskUrl($taskId)),
                'start' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', intdiv($due - $len, 1000))],
                'end' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', intdiv($due, 1000))],
                'source' => ['title' => 'TaskMAN', 'url' => Notify::taskUrl($taskId)]];
            $cal = rawurlencode((string)self::person($owner, $want)['calendar_id']);
            $base = self::apiUrl($owner) . "/calendars/$cal/events";
            $r = $curEvent !== '' ? self::call('PATCH', "$base/" . rawurlencode($curEvent), null, $tok, false, $ev) : ['status' => 404];
            if ($r['status'] === 404 || $r['status'] === 410) {
                $r = self::call('POST', $base, null, $tok, false, $ev);
            }
            $p = self::person($owner, $want);
            if ($r['status'] >= 200 && $r['status'] < 300 && !empty($r['body']['id'])) {
                self::setEvent($taskId, $want . ':' . $r['body']['id']);
                $p['last_ok'] = Auth::now();
                $p['last_error'] = null;
                Settings::set($owner, "gcal.$want", $p);
            } else {
                $p['last_error'] = 'event: ' . $r['status'];
                Settings::set($owner, "gcal.$want", $p);
                return false;
            }
        }
        return $ok;
    }

    /** Server-managed column; not a user change, so no rev bump. */
    private static function setEvent(string $taskId, ?string $v): void
    {
        Db::pdo()->prepare('UPDATE tasks SET gcal_event_id = ? WHERE id = ?')->execute([$v, $taskId]);
    }

    private static function queue(int $owner, string $taskId): void
    {
        if (!self::enabled($owner)) {
            return; // off: no work, no network
        }
        if (!self::$pending) {
            register_shutdown_function([self::class, 'flush']);
        }
        self::$pending["$owner|$taskId"] = [$owner, $taskId];
    }

    public static function flush(): void
    {
        foreach (self::$pending as $k => [$owner, $taskId]) {
            unset(self::$pending[$k]);
            try {
                if (!self::syncTask($owner, $taskId)) {
                    self::retryLater($owner, $taskId);
                }
            } catch (\Throwable $e) {
                error_log('TaskMAN gcal: ' . $e->getMessage());
                self::retryLater($owner, $taskId);
            }
        }
    }

    private static function retryLater(int $owner, string $taskId): void
    {
        $q = (array)(Settings::get($owner, 'gcal_retry') ?? []);
        $q[$taskId] = ((int)($q[$taskId] ?? 0)) + 1;
        if ($q[$taskId] > 20) {
            unset($q[$taskId]);
        }
        Settings::set($owner, 'gcal_retry', array_slice($q, -500, null, true));
    }

    /** Cron: retry failed pushes. */
    public static function retry(int $owner): int
    {
        if (!self::enabled($owner)) {
            return 0;
        }
        $q = (array)(Settings::get($owner, 'gcal_retry') ?? []);
        if (!$q) {
            return 0;
        }
        $left = [];
        $n = 0;
        foreach (array_slice($q, 0, 50, true) as $taskId => $tries) {
            try {
                if (self::syncTask($owner, (string)$taskId)) {
                    $n++;
                    continue;
                }
            } catch (\Throwable $e) {
                error_log('TaskMAN gcal retry: ' . $e->getMessage());
            }
            if ($tries < 20) {
                $left[$taskId] = $tries + 1;
            }
        }
        Settings::set($owner, 'gcal_retry', $left + array_slice($q, 50, null, true));
        return $n;
    }

    // ------------------------------------------------------------------ TaskEvents listeners

    public static function onCreated(Actor $a, array $task): void
    {
        if (!empty($task['due_at'])) {
            self::queue($a->userId, (string)$task['id']);
        }
    }

    public static function onChanged(Actor $a, array $before, array $after): void
    {
        foreach (['title', 'description', 'due_at', 'estimate_min', 'status', 'assignee_ids', 'deleted', 'created_by_id'] as $k) {
            if (($before[$k] ?? null) != ($after[$k] ?? null)) {
                if (!empty($after['due_at']) || !empty($before['gcal_event_id']) || !empty($after['gcal_event_id'])) {
                    self::queue($a->userId, (string)$after['id']);
                }
                return;
            }
        }
    }

    public static function onStatus(Actor $a, array $before, string $status): void
    {
        if (!empty($before['gcal_event_id']) || !empty($before['due_at'])) {
            self::queue($a->userId, (string)$before['id']);
        }
    }

    /** @param list<int> $newPersonIds */
    public static function onAssigned(Actor $a, array $task, array $newPersonIds): void
    {
        if (!empty($task['due_at'])) {
            self::queue($a->userId, (string)$task['id']);
        }
    }

    public static function onDeleted(Actor $a, array $task): void
    {
        if (!empty($task['gcal_event_id'])) {
            self::queue($a->userId, (string)$task['id']);
        }
    }

    /** Health: is it on, how many people connected, how many pushes waiting. */
    public static function health(int $owner): array
    {
        $c = self::cfg($owner);
        $st = Db::pdo()->prepare("SELECT COUNT(*) FROM settings WHERE user_id = ? AND k LIKE 'gcal.%' AND v LIKE '%\"refresh_token\":\"_%'");
        $st->execute([$owner]);
        return ['enabled' => self::enabled($owner), 'switched_on' => !empty($c['enabled']), 'connected' => (int)$st->fetchColumn(),
            'retry' => count((array)(Settings::get($owner, 'gcal_retry') ?? []))];
    }
}
