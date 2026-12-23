<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Client / consultant portal: people outside the team (client, consultant) sign in on a separate address
 * (e.g. https://portal.example.com), download the documents the owner issued (every revision, any file type), see the
 * MDL / MDR with the stage of each document and the names of its preparer / checker / approver, read the
 * transmittals, and send comment sheets (online form or an uploaded file) with a review code.
 *
 * What they see is built only by PortalView from a whitelist of fields: never an AI, a model, tokens, tasks,
 * memory, history, internal comments or anything else of the team.
 */
final class Portal
{
    public const ROLES = ['viewer' => 'بیننده', 'reviewer' => 'بازبین', 'approver' => 'تأییدکننده'];
    public const ORG_KINDS = ['client' => 'کارفرما', 'consultant' => 'مشاور', 'other' => 'سایر'];
    /** What a review code does to the document (the codes and their words differ per client and are set per project). */
    public const EFFECTS = ['approved' => 'تأیید', 'approved_with_comments' => 'تأیید با اعمال نظرات', 'revise' => 'اصلاح و ارسال مجدد',
        'rejected' => 'رد', 'info' => 'جهت اطلاع / بدون نظر'];
    private const EFFECT_STATUS = ['approved' => 'approved', 'approved_with_comments' => 'commented', 'revise' => 'commented',
        'rejected' => 'rejected'];
    public const STAGES = [
        'planned' => 'برنامه‌ریزی‌شده', 'writing' => 'در حال تهیه', 'written' => 'تهیه شد', 'internal_review' => 'در حال کنترل',
        'internal_approved' => 'تأیید داخلی', 'sent' => 'ارسال شد — در انتظار نظر', 'commented' => 'نظر داده شد',
        'revising' => 'در حال بازنگری', 'rejected' => 'رد شد', 'reviewed' => 'بررسی شد', 'approved' => 'تأیید شد',
    ];
    public const DEFAULT_UPLOAD_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'dwg', 'dxf', 'jpg', 'jpeg', 'png', 'zip', 'rar', 'txt'];
    private const BLOCKED_EXT = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'cgi', 'pl', 'htaccess', 'exe', 'bat', 'cmd',
        'sh', 'js', 'html', 'htm', 'svg'];

    // ------------------------------------------------------------ address

    /** The portal's public address: the setting, else /portal on this server. */
    public static function url(int $uid): string
    {
        $u = (string)(((array)Settings::get($uid, 'portal'))['url'] ?? '');
        return $u !== '' ? $u : rtrim(Http::$baseUrl, '/') . '/portal';
    }

    /** True when this request came to the portal's own host (portal.* or the host of the portal setting). */
    public static function isPortalHost(): bool
    {
        $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '')) ?? '');
        if ($host === '') {
            return false;
        }
        if (str_starts_with($host, 'portal.')) {
            return true;
        }
        try {
            $st = Db::pdo()->query("SELECT v FROM settings WHERE k = 'portal'");
            foreach ($st->fetchAll() as $r) {
                $url = (string)((json_decode((string)$r['v'], true) ?: [])['url'] ?? '');
                $h = strtolower((string)parse_url($url, PHP_URL_HOST));
                // Only a portal of its own (no path): https://docs.example.com — not https://task.example.com/portal.
                if ($h !== '' && $h === $host && trim((string)parse_url($url, PHP_URL_PATH), '/') === '') {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    /** @return list<string> */
    public static function cleanExt(mixed $v): array
    {
        $list = is_array($v) ? $v : preg_split('/[\s,،]+/u', (string)$v);
        $out = [];
        foreach ((array)$list as $e) {
            $e = strtolower(trim(ltrim((string)$e, '.')));
            if ($e !== '' && preg_match('/^[a-z0-9]{1,10}$/', $e) && !in_array($e, self::BLOCKED_EXT, true)) {
                $out[] = $e;
            }
        }
        return array_values(array_unique($out));
    }

    public static function blockedExt(string $ext): bool
    {
        return in_array(strtolower($ext), self::BLOCKED_EXT, true);
    }

    // ------------------------------------------------------------ per-project setup

    /** Portal setup of a project: review codes, brand (company name, logo, phone, e-mail, address), upload rules. */
    public static function config(array $project): array
    {
        $c = json_decode((string)($project['portal'] ?? ''), true);
        $c = is_array($c) ? $c : [];
        return [
            'review_codes' => array_values(array_filter((array)($c['review_codes'] ?? []), 'is_array')),
            'brand' => (array)($c['brand'] ?? []) + ['company' => null, 'logo_file_id' => null, 'phone' => null, 'email' => null,
                    'address' => null, 'website' => null],
            'uploads' => (array)($c['uploads'] ?? []) + ['extra_ext' => [], 'any' => false],
            'updated_at' => $c['updated_at'] ?? null,
        ];
    }

    public static function projectRow(int $uid, string $pid): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM projects WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$pid, $uid]);
        return $st->fetch() ?: null;
    }

    /** What still has to be asked of the user for a project: review_codes, brand. */
    public static function missingSetup(array $project): array
    {
        $c = self::config($project);
        $m = [];
        if (!$c['review_codes']) {
            $m[] = 'review_codes';
        }
        if (trim((string)($c['brand']['company'] ?? '')) === '') {
            $m[] = 'brand';
        }
        return $m;
    }

    /** Clean review codes: [{code, label, effect}]. */
    public static function cleanCodes(mixed $v): array
    {
        $out = [];
        foreach (array_slice(is_array($v) ? $v : [], 0, 20) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $code = mb_substr(trim((string)($c['code'] ?? '')), 0, 16);
            $effect = (string)($c['effect'] ?? '');
            if ($code === '' || !isset(self::EFFECTS[$effect])) {
                throw new HttpError(400, 'each review code needs code and effect (' . implode(', ', array_keys(self::EFFECTS)) . ')');
            }
            $out[$code] = ['code' => $code, 'label' => mb_substr(trim((string)($c['label'] ?? '')), 0, 100) ?: self::EFFECTS[$effect],
                'effect' => $effect];
        }
        return array_values($out);
    }

    public static function codeOf(array $config, ?string $code): ?array
    {
        foreach ($config['review_codes'] as $c) {
            if ($code !== null && (string)$c['code'] === $code) {
                return $c;
            }
        }
        return null;
    }

    /** Document status inside TaskMAN for a review code's effect (null = unchanged). */
    public static function statusFor(string $effect): ?string
    {
        return self::EFFECT_STATUS[$effect] ?? null;
    }

    /** May a client upload this file type to this project? */
    public static function uploadAllowed(int $uid, array $project, string $ext): bool
    {
        $ext = strtolower($ext);
        if ($ext === '' || self::blockedExt($ext)) {
            return false;
        }
        $c = self::config($project);
        if (!empty($c['uploads']['any'])) {
            return true;
        }
        $global = (array)(((array)Settings::get($uid, 'portal'))['upload_ext'] ?? self::DEFAULT_UPLOAD_EXT);
        return in_array($ext, $global, true) || in_array($ext, (array)$c['uploads']['extra_ext'], true);
    }

    // ------------------------------------------------------------ shared helpers

    /** An actor standing for the owner, used when a portal user's action changes TaskMAN data. */
    public static function actor(int $uid, string $label): Actor
    {
        return new Actor($uid, null, mb_substr($label, 0, 64), ['read', 'write'], null);
    }

    public static function personName(array $pu): string
    {
        $n = trim(trim((string)($pu['first_name'] ?? '')) . ' ' . trim((string)($pu['last_name'] ?? '')));
        return $n !== '' ? $n : (string)$pu['email'];
    }

    public static function log(int $uid, ?string $pid, ?int $puid, string $action, ?string $fileId = null, ?string $detail = null): void
    {
        Db::pdo()->prepare('INSERT INTO portal_log (user_id, project_id, portal_user_id, action, file_id, detail, ip, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$uid, $pid, $puid, $action, $fileId, $detail === null ? null : mb_substr($detail, 0, 500),
                substr(Http::$relayClientIp ?? (string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), Auth::now()]);
    }

    /** Tell the owner and admins on their linked bots (Bale / Telegram). Never blocks. */
    public static function notifyTeam(int $uid, string $text): void
    {
        try {
            $st = Db::pdo()->prepare("SELECT bale_chat_id, telegram_chat_id FROM users
                                       WHERE (id = ? OR (owner_id = ? AND role = 'admin')) AND disabled = 0");
            $st->execute([$uid, $uid]);
            foreach ($st->fetchAll() as $u) {
                foreach (['bale', 'telegram'] as $p) {
                    if (!empty($u[$p . '_chat_id'])) {
                        Bot::send($uid, $p, (string)$u[$p . '_chat_id'], $text);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('TaskMAN portal notify: ' . $e->getMessage());
        }
    }

    /** Latest (not withdrawn) release of each file: file_id => release row. */
    public static function latestReleases(int $uid, string $pid): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM portal_releases WHERE user_id = ? AND project_id = ? AND withdrawn = 0
                                   ORDER BY released_at, version_no');
        $st->execute([$uid, $pid]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[$r['file_id']] = $r;
        }
        return $out;
    }

    /**
     * Stage of each document as the outside world sees it: planned → being written → written → in internal check →
     * approved internally → sent → commented (code) → being revised → approved by the client.
     * @param list<array> $docs files rows (id, version_no, doc_status, needs_review)
     * @return array<string, array{key:string,label:string,code:?string}>
     */
    public static function stages(int $uid, string $pid, array $docs, array $config): array
    {
        $pdo = Db::pdo();
        $rel = self::latestReleases($uid, $pid);
        $decisions = [];
        $sheets = [];
        if ($rel) {
            $st = $pdo->prepare('SELECT release_id, decision, created_at FROM portal_sheets WHERE user_id = ? AND project_id = ?
                                  ORDER BY created_at');
            $st->execute([$uid, $pid]);
            foreach ($st->fetchAll() as $s) {
                $sheets[$s['release_id']] = ($sheets[$s['release_id']] ?? 0) + 1;
                if ($s['decision'] !== null && $s['decision'] !== '') {
                    $decisions[$s['release_id']] = $s['decision'];
                }
            }
        }
        $st = $pdo->prepare("SELECT ref_file_id, MAX(review_state = 'pending') AS in_review, COUNT(*) AS n FROM tasks
                              WHERE user_id = ? AND project_id = ? AND deleted = 0 AND status <> 'done' AND ref_file_id IS NOT NULL
                              GROUP BY ref_file_id");
        $st->execute([$uid, $pid]);
        $work = [];
        foreach ($st->fetchAll() as $w) {
            $work[$w['ref_file_id']] = ['review' => (int)$w['in_review'] === 1, 'open' => (int)$w['n'] > 0];
        }
        $mk = fn(string $k, ?string $code = null, ?string $label = null) => ['key' => $k,
            'label' => self::STAGES[$k] . ($code !== null ? ' — کد ' . $code . ($label ? ' (' . $label . ')' : '') : ''), 'code' => $code];
        $out = [];
        foreach ($docs as $d) {
            $id = $d['id'];
            $r = $rel[$id] ?? null;
            $w = $work[$id] ?? ['review' => false, 'open' => false];
            if ($r) {
                $code = $decisions[$r['id']] ?? null;
                $c = self::codeOf($config, $code);
                $effect = $c['effect'] ?? null;
                $newer = (int)$d['version_no'] > (int)$r['version_no'];
                if ($effect === 'approved') {
                    $out[$id] = $mk('approved', $code, $c['label']);
                } elseif (($effect !== null && $effect !== 'info' || isset($sheets[$r['id']])) && $newer) {
                    $out[$id] = $mk('revising');
                } elseif ($effect === 'rejected') {
                    $out[$id] = $mk('rejected', $code, $c['label']);
                } elseif ($effect === 'info') {
                    $out[$id] = $mk('reviewed', $code, $c['label']);
                } elseif ($effect !== null) {
                    $out[$id] = $mk('commented', $code, $c['label']);
                } elseif (isset($sheets[$r['id']])) {
                    $out[$id] = $mk('commented');
                } else {
                    $out[$id] = $mk('sent');
                }
                continue;
            }
            $status = (string)($d['doc_status'] ?? '');
            if ((int)$d['version_no'] === 0 || $status === 'planned') {
                $out[$id] = $mk($w['open'] ? 'writing' : 'planned');
            } elseif ($w['review'] || !empty($d['needs_review'])) {
                $out[$id] = $mk('internal_review');
            } elseif ($w['open']) {
                $out[$id] = $mk('writing');
            } elseif (in_array($status, ['issued', 'approved', 'for_review', 'commented'], true)) {
                $out[$id] = $mk('internal_approved');
            } else {
                $out[$id] = $mk('written');
            }
        }
        return $out;
    }

    /** Documents of a project that belong to the MDL (same rule as Documents::mdl). */
    public static function mdlDocs(int $uid, string $pid): array
    {
        $cats = "'" . implode("','", Documents::MDL_CATEGORIES) . "'";
        $st = Db::pdo()->prepare("SELECT id, project_id, path, category, doc_code, client_doc_code, doc_title, revision, doc_status,
                                         discipline, planned_at, version_no, mime, needs_review, updated_at
                                    FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0
                                     AND (category IN ($cats) OR (doc_code IS NOT NULL AND doc_code <> '' AND category <> 'letter'))
                                   ORDER BY doc_code IS NULL, doc_code, path LIMIT 3000");
        $st->execute([$uid, $pid]);
        return $st->fetchAll();
    }

    // ------------------------------------------------------------ routing

    /** Serves the portal: $path is relative to the portal root ("/" = the page, "/api/…" = its API). */
    public static function handle(string $path, string $method): never
    {
        header('X-Robots-Tag: noindex, nofollow');
        header_remove('Access-Control-Allow-Origin');
        try {
            if ($path === '/' || $path === '' || $path === '/index.html') {
                PortalPage::render();
            }
            if (!str_starts_with($path, '/api/')) {
                PortalPage::notFound();
            }
            $p = substr($path, 4);
            $uuid = '([0-9a-fA-F-]{36})';
            switch (true) {
                case $p === '/info':
                    Http::json(PortalAuth::info());
                case $p === '/login' && $method === 'POST':
                    Http::json(PortalAuth::login(Http::body()));
                case $p === '/code' && $method === 'POST':
                    Http::json(PortalAuth::requestCode(Http::body()));
                case $p === '/verify' && $method === 'POST':
                    Http::json(PortalAuth::verify(Http::body()));
                case $p === '/link' && $method === 'POST':
                    Http::json(PortalAuth::useLink(Http::body()));
                case $p === '/logout' && $method === 'POST':
                    Http::json(PortalAuth::logout());
                case $p === '/password' && $method === 'POST':
                    Http::json(PortalAuth::setPassword(PortalAuth::user(), Http::body()));
                case $p === '/me':
                    Http::json(PortalView::me(PortalAuth::user()));
                case $method === 'GET' && preg_match("#^/projects/$uuid$#", $p, $m) === 1:
                    Http::json(PortalView::project(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/projects/$uuid/documents$#", $p, $m) === 1:
                    Http::json(PortalView::documents(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/projects/$uuid/history$#", $p, $m) === 1:
                    Http::json(PortalView::history(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/projects/$uuid/transmittals$#", $p, $m) === 1:
                    Http::json(PortalView::transmittals(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/projects/$uuid/sheets$#", $p, $m) === 1:
                    Http::json(PortalView::sheets(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/projects/$uuid/contracts$#", $p, $m) === 1:
                    Http::json(PortalContracts::overview(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/statements/$uuid$#", $p, $m) === 1:
                    Http::json(PortalContracts::statement(PortalAuth::user(), strtolower($m[1])));
                case $method === 'POST' && preg_match("#^/statements/$uuid/answer$#", $p, $m) === 1:
                    Http::json(PortalContracts::answerStatement(PortalAuth::user(), strtolower($m[1]), Http::body()));
                case $method === 'POST' && preg_match("#^/(statements|invoices)/$uuid/link$#", $p, $m) === 1:
                    Http::json(PortalContracts::link(PortalAuth::user(), $m[1], strtolower($m[2])));
                case $method === 'GET' && preg_match("#^/(statements|invoices)/$uuid/print$#", $p, $m) === 1:
                    PortalContracts::printed($m[1], strtolower($m[2]));
                case $method === 'GET' && preg_match("#^/projects/$uuid/requests$#", $p, $m) === 1:
                    Http::json(PortalContracts::requests(PortalAuth::user(), strtolower($m[1])));
                case $method === 'POST' && preg_match("#^/projects/$uuid/requests$#", $p, $m) === 1:
                    Http::json(PortalContracts::newRequest(PortalAuth::user(), strtolower($m[1]), Http::body()));
                case $method === 'POST' && preg_match("#^/requests/$uuid/answer$#", $p, $m) === 1:
                    Http::json(PortalContracts::answerRequest(PortalAuth::user(), strtolower($m[1]), Http::body()));
                case $method === 'GET' && preg_match("#^/projects/$uuid/logo$#", $p, $m) === 1:
                    PortalView::logo(strtolower($m[1]), (string)($_GET['k'] ?? ''));
                case $method === 'GET' && preg_match("#^/transmittals/$uuid$#", $p, $m) === 1:
                    Http::json(PortalView::transmittal(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/transmittals/$uuid/sheet$#", $p, $m) === 1:
                    PortalView::transmittalSheet(strtolower($m[1]));
                case $method === 'GET' && preg_match("#^/documents/$uuid$#", $p, $m) === 1:
                    Http::json(PortalView::document(PortalAuth::user(), strtolower($m[1])));
                case $method === 'POST' && preg_match("#^/documents/$uuid/sheets$#", $p, $m) === 1:
                    Http::json(PortalView::submitSheet(PortalAuth::user(), strtolower($m[1])));
                case $method === 'POST' && preg_match("#^/releases/$uuid/link$#", $p, $m) === 1:
                    Http::json(PortalView::downloadLink(PortalAuth::user(), strtolower($m[1])));
                case $method === 'POST' && preg_match("#^/transmittals/$uuid/link$#", $p, $m) === 1:
                    Http::json(PortalView::sheetLink(PortalAuth::user(), strtolower($m[1])));
                case $method === 'GET' && preg_match("#^/file/$uuid$#", $p, $m) === 1:
                    PortalView::download(strtolower($m[1]));
                default:
                    throw new HttpError(404, 'not found');
            }
        } catch (HttpError $e) {
            Http::json(['error' => self::publicError($e)], $e->status);
        } catch (\Throwable $e) {
            error_log('TaskMAN portal: ' . $e);
            Http::json(['error' => 'خطای سرور؛ دوباره تلاش کنید.'], 500);
        }
    }

    /** Errors shown to outsiders: Persian, short, nothing about the system behind. */
    private static function publicError(HttpError $e): string
    {
        $m = $e->getMessage();
        if (preg_match('/\p{Arabic}/u', $m)) {
            return $m;
        }
        return match ($e->status) {
            400 => 'درخواست نامعتبر است.',
            401 => 'لطفاً دوباره وارد شوید.',
            403 => 'به این بخش دسترسی ندارید.',
            404 => 'پیدا نشد.',
            409 => 'وضعیت تغییر کرده است؛ صفحه را تازه کنید.',
            422 => 'مقدار واردشده درست نیست.',
            413 => 'فایل بزرگ‌تر از حد مجاز است.',
            415 => 'این نوع فایل پذیرفته نمی‌شود.',
            429 => 'تلاش‌های زیاد؛ چند دقیقه بعد دوباره امتحان کنید.',
            default => 'خطا؛ دوباره تلاش کنید.',
        };
    }
}
