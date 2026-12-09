<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Workspace settings (per owner), edited by the owner or an admin in the app:
 *  ai_rules  which AI does which kind of work by default (unless the user assigned the task)
 *  ai_review AI work goes to "awaiting review" until a second model (or the user) approves it
 *  digest    daily report: hour (Tehran time) and channels (bale, telegram)
 *  bale / telegram   bot tokens (Telegram is reached through the relay when the server cannot reach it); api_base = own Bot API server
 *  remind    1.7: workspace default reminder offsets {default: [minutes before due]} (people may override in notify.<personId>)
 *  (1.7 keys outside this page: notify.<personId>, gcal, gcal.<personId>, gcal_retry, botlist.<personId>, digest_personal.<personId>)
 *  mail      IMAP mailbox read every few minutes: each email becomes a letter in its project
 *  letters   default days to answer an incoming letter
 *  smtp      outgoing e-mail (portal codes, sign-in links, notices to the client)
 *  sms       SMS gateway: URL (and POST body) with {to} and {text}
 *  portal    client portal: its address (e.g. https://portal.example.com), file types clients may upload, max upload size
 */
final class Settings
{
    private const DEFAULTS = [
        'ai_rules' => [],
        'ai_review' => true,
        'digest' => ['enabled' => false, 'hour' => 8, 'channels' => ['bale', 'telegram'], 'last_sent' => null],
        'bale' => ['token' => '', 'api_base' => ''],
        'telegram' => ['token' => '', 'relay_url' => '', 'api_base' => ''],
        // 1.7: default reminder offsets (minutes before due) for people who did not choose their own
        'remind' => ['default' => [1440, 60]],
        'mail' => ['enabled' => false, 'host' => '', 'port' => 993, 'ssl' => true, 'user' => '', 'pass' => '', 'folder' => 'INBOX',
            'last_check' => null, 'last_result' => null],
        'letters' => ['reply_days' => 7],
        'signer_labels' => ['author' => 'تهیه‌کننده', 'reviewer' => 'کنترل‌کننده', 'approver' => 'تأییدکننده'],
        'smtp' => ['host' => '', 'port' => 587, 'secure' => 'tls', 'user' => '', 'pass' => '', 'from_email' => '', 'from_name' => '',
            'verify' => true],
        'sms' => ['url' => '', 'method' => 'GET', 'body' => ''],
        'portal' => ['url' => '', 'title' => '', 'upload_ext' => Portal::DEFAULT_UPLOAD_EXT, 'max_upload_mb' => 50],
        'storage' => ['cache_mb' => Blobs::DEFAULT_CACHE_MB],
        // base64 file bytes inside AI tool calls (read_file encoding base64, write_file content_base64, upload_chunk).
        // Off: AIs move files with get_api_token + the file API. Voice notes (read_attachment) are not affected.
        'files' => ['allow_base64' => false],
    ];
    private const SECRET_KEYS = ['token', 'pass'];

    public static function get(int $uid, string $k): mixed
    {
        $st = Db::pdo()->prepare('SELECT v FROM settings WHERE user_id = ? AND k = ?');
        $st->execute([$uid, $k]);
        $v = $st->fetchColumn();
        $def = self::DEFAULTS[$k] ?? null;
        if ($v === false) {
            return $def;
        }
        $d = json_decode((string)$v, true);
        if (is_array($def) && is_array($d) && !array_is_list($def)) {
            return $d + $def;
        }
        return $d ?? $def;
    }

    /** AIs may send / receive file bytes as base64 in tool calls only when the user turned it on. */
    public static function requireBase64(Actor $a): void
    {
        if (!$a->isAgent()) {
            return;
        }
        $f = self::get($a->userId, 'files');
        if (!is_array($f) || empty($f['allow_base64'])) {
            throw new HttpError(403, 'base64 file transfer is turned off: call get_api_token and move the file from your code '
                . 'sandbox with the file API (GET /api/files/{file_id}/download, POST /api/files/upload or /api/upload/chunk + '
                . '/api/upload/finish). For text, read_file gives the content or the extracted text.');
        }
    }

    public static function set(int $uid, string $k, mixed $v): void
    {
        Db::pdo()->prepare('REPLACE INTO settings (user_id, k, v) VALUES (?, ?, ?)')
            ->execute([$uid, $k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
    }

    /** Merge fields into an object setting. */
    public static function patch(int $uid, string $k, array $fields): void
    {
        self::set($uid, $k, $fields + (array)self::get($uid, $k));
    }

    private static function mask(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        foreach ($v as $k => $x) {
            if (in_array($k, self::SECRET_KEYS, true) && is_string($x) && $x !== '') {
                $v[$k] = '••••' . substr($x, -4);
                $v[$k . '_set'] = true;
            }
        }
        return $v;
    }

    /** All settings for the settings page (secrets masked) plus what the page needs to show. */
    public static function all(Actor $a): array
    {
        $a->requireAdmin();
        $out = [];
        foreach (array_keys(self::DEFAULTS) as $k) {
            $out[$k] = self::mask(self::get($a->userId, $k));
        }
        $out['ai_kinds'] = Ai::KINDS;
        $out['doc_categories'] = Documents::CATEGORIES;
        $out['connected'] = Ai::connected($a);
        $out['efforts'] = Ai::EFFORTS;
        $out['cron_url'] = Http::$baseUrl . '/api/cron?key=' . Cron::key();
        $out['smtp_ready'] = Smtp::configured($a->userId);
        $out['sms_ready'] = Smtp::smsConfigured($a->userId);
        $out['portal_url'] = Portal::url($a->userId);
        $out['bot_webhooks'] = ['bale' => Bot::webhookUrl('bale', $a->userId), 'telegram' => Bot::webhookUrl('telegram', $a->userId)];
        return $out;
    }

    /** Save one or more settings. Masked secrets ("••••…") are kept as they are. */
    public static function save(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $uid = $a->userId;
        $changed = [];
        foreach (array_keys(self::DEFAULTS) as $k) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = $in[$k];
            switch ($k) {
                case 'ai_rules':
                    $v = Ai::cleanRules($a, is_array($v) ? $v : []);
                    break;
                case 'ai_review':
                    $v = !empty($v);
                    break;
                case 'files':
                    $v = ['allow_base64' => is_array($v) && !empty($v['allow_base64'])];
                    break;
                case 'digest':
                    $cur = (array)self::get($uid, 'digest');
                    $v = ['enabled' => !empty($v['enabled']), 'hour' => max(0, min(23, (int)($v['hour'] ?? 8))),
                        'channels' => array_values(array_intersect((array)($v['channels'] ?? []), ['bale', 'telegram'])),
                        'last_sent' => $cur['last_sent'] ?? null];
                    break;
                case 'smtp':
                case 'sms':
                case 'portal':
                case 'storage':
                case 'bale':
                case 'telegram':
                case 'mail':
                    if (!is_array($v)) {
                        throw new HttpError(400, "$k must be an object");
                    }
                    $cur = (array)self::get($uid, $k);
                    foreach (self::SECRET_KEYS as $s) {
                        if (isset($v[$s]) && is_string($v[$s]) && str_starts_with($v[$s], '••••')) {
                            $v[$s] = $cur[$s] ?? '';
                        }
                    }
                    $keep = array_keys(self::DEFAULTS[$k]);
                    $v = array_intersect_key($v, array_flip($keep)) + $cur;
                    if ($k === 'mail') {
                        $v['port'] = max(1, min(65535, (int)$v['port']));
                        $v['ssl'] = !empty($v['ssl']);
                        $v['enabled'] = !empty($v['enabled']);
                        $v['folder'] = trim((string)$v['folder']) ?: 'INBOX';
                    }
                    if ($k === 'smtp') {
                        $v['port'] = max(1, min(65535, (int)$v['port']));
                        $v['secure'] = in_array($v['secure'], ['ssl', 'tls', 'none'], true) ? $v['secure'] : 'tls';
                        $v['verify'] = !empty($v['verify']);
                        foreach (['host', 'user', 'from_email', 'from_name'] as $f) {
                            $v[$f] = trim((string)$v[$f]);
                        }
                        if ($v['from_email'] !== '' && !filter_var($v['from_email'], FILTER_VALIDATE_EMAIL)) {
                            throw new HttpError(400, 'from_email is not a valid e-mail address');
                        }
                    }
                    if ($k === 'sms') {
                        $v['url'] = trim((string)$v['url']);
                        $v['method'] = $v['method'] === 'POST' ? 'POST' : 'GET';
                        if ($v['url'] !== '' && !preg_match('#^https?://#i', $v['url'])) {
                            throw new HttpError(400, 'SMS url must start with http(s)://');
                        }
                    }
                    if ($k === 'portal') {
                        $v['url'] = rtrim(trim((string)$v['url']), '/');
                        if ($v['url'] !== '' && !preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $v['url'])) {
                            throw new HttpError(400, 'portal url must be like https://portal.example.com');
                        }
                        $v['upload_ext'] = Portal::cleanExt($v['upload_ext']);
                        $v['max_upload_mb'] = max(1, min(500, (int)$v['max_upload_mb']));
                        $v['title'] = mb_substr(trim((string)$v['title']), 0, 120);
                    }
                    if ($k === 'storage') {
                        $v['cache_mb'] = max(0, min(1024 * 1024, (int)$v['cache_mb']));
                    }
                    if ($k === 'bale' || $k === 'telegram') {
                        // optional own Bot API server / proxy
                        $v['api_base'] = rtrim(trim((string)($v['api_base'] ?? '')), '/');
                        if ($v['api_base'] !== '' && !preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $v['api_base'])) {
                            throw new HttpError(400, 'api_base must be an http(s) address');
                        }
                    }
                    if ($k === 'telegram') {
                        $v['relay_url'] = rtrim(trim((string)$v['relay_url']), '/');
                        if ($v['relay_url'] !== '' && !preg_match('#^https://[a-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#i', $v['relay_url'])) {
                            throw new HttpError(400, 'relay_url must be https://…');
                        }
                    }
                    break;
                case 'remind':
                    $v = ['default' => Notify::cleanOffsets(is_array($v) ? (array)($v['default'] ?? []) : [])];
                    break;
                case 'letters':
                    $v = ['reply_days' => max(0, min(90, (int)($v['reply_days'] ?? 7)))];
                    break;
                case 'signer_labels':
                    $v = array_map(fn($x) => mb_substr(trim((string)$x), 0, 32),
                        array_intersect_key(is_array($v) ? $v : [], Signers::DEFAULT_LABELS)) + Signers::DEFAULT_LABELS;
                    $v = array_map(fn($x) => $x === '' ? null : $x, $v);
                    $v = array_filter($v) + Signers::DEFAULT_LABELS;
                    break;
            }
            self::set($uid, $k, $v);
            $changed[] = $k;
        }
        if (in_array('ai_rules', $changed, true)) {
            $changed['applied_to_tasks'] = Ai::reapplyDefaults($uid);
        }
        History::log($a, null, null, 'settings', 'تنظیمات: ' . implode(', ', array_filter($changed, 'is_string')));
        return ['ok' => true, 'changed' => $changed];
    }
}
