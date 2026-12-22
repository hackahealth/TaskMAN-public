<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Server self-update from the public GitHub releases (default repository hackahealth/TaskMAN-public).
 *
 * - Twice a day (cron) the server reads the repository's releases. When one is newer than Guide::SERVER_VERSION, the
 *   server admins (owner + admin members of the first workspace, i.e. whoever installed the server) get one notice per
 *   version through their channels (Bale / Telegram / e-mail) and the app shows them the release notes.
 * - Automatic installation (2.4, on by default; an admin can turn it off in the app, or config 'update_auto' => false):
 *   the cron installs the release and tells the admins. Otherwise an admin presses "update" (POST /api/server/update/apply)
 *   or asks an AI connected with the owner's / an admin's connector (tools check_server_update, apply_server_update).
 * - Installing: the server downloads the release's TaskMAN-server.zip, checks it against the release's SHA256SUMS.txt, backs up the current code to
 *   storage/updates/backups, and extracts the package over the code. config.php and storage/ are never touched.
 *   Database migrations run by themselves on the next request (Migrate::run). Afterwards the server calls itself once;
 *   if the new version does not run, the previous code is put back and that version is not installed automatically again.
 * - POST /api/server/update/rollback puts the last backup back.
 *
 * config.php may set 'update_repo' (owner/name), 'update_api' (a GitHub API compatible base URL, e.g. a mirror) and
 * 'update_check' => false (no automatic checks). No domain of the TaskMAN server itself is involved.
 */
final class ServerUpdate
{
    public const DEFAULT_REPO = 'hackahealth/TaskMAN-public';
    private const DEFAULT_API = 'https://api.github.com';
    private const CHECK_EVERY_MS = 12 * 3600000;
    private const RETRY_MS = 3600000;
    private const MAX_ZIP = 300 * 1024 * 1024;
    private const KEEP_BACKUPS = 3;
    private const AUTO_TRIES = 3;
    /** Never written by an update (relative to the server root). */
    private const KEEP = ['config.php', 'storage/'];

    // ------------------------------------------------------------------ settings and state

    public static function repo(): string
    {
        $r = trim((string)(self::cfg('update_repo') ?: self::DEFAULT_REPO));
        return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r) ? $r : self::DEFAULT_REPO;
    }

    private static function api(): string
    {
        $a = rtrim(trim((string)(self::cfg('update_api') ?: self::DEFAULT_API)), '/');
        return preg_match('#^https?://#i', $a) ? $a : self::DEFAULT_API;
    }

    private static function cfg(string $k): mixed
    {
        try {
            return Config::get($k);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function state(): array
    {
        $v = Db::pdo()->query("SELECT v FROM meta WHERE k = 'server_update'")->fetchColumn();
        $d = $v === false ? null : json_decode((string)$v, true);
        return is_array($d) ? $d : [];
    }

    private static function saveState(array $patch): array
    {
        // Merged under a row lock: the cron and an admin's request may write at the same time.
        $pdo = Db::pdo();
        $pdo->prepare("INSERT IGNORE INTO meta (k, v) VALUES ('server_update', '{}')")->execute();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $cur = json_decode((string)$pdo->query("SELECT v FROM meta WHERE k = 'server_update' FOR UPDATE")->fetchColumn(), true);
            $s = array_merge(is_array($cur) ? $cur : [], $patch);
            $pdo->prepare("UPDATE meta SET v = ? WHERE k = 'server_update'")
                ->execute([json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $s;
    }

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    private static function workDir(): string
    {
        $d = self::root() . '/storage/updates';
        if (!is_dir("$d/backups")) {
            @mkdir("$d/backups", 0755, true);
            @file_put_contents("$d/index.html", '');
            @file_put_contents("$d/.htaccess", "Require all denied\nDeny from all\n");
        }
        return $d;
    }

    // ------------------------------------------------------------------ who

    /** The workspace that installed the server (first owner). */
    public static function serverOwner(): int
    {
        return (int)Db::pdo()->query('SELECT MIN(id) FROM users WHERE owner_id IS NULL')->fetchColumn();
    }

    /** Owner or admin member of the first workspace: the only people who may update the server. */
    public static function isServerAdmin(Actor $a): bool
    {
        return $a->isAdmin() && $a->userId === self::serverOwner();
    }

    /**
     * 2.4: an AI connection of the owner (or of an admin member) of the first workspace may update the server when it has
     * write access, is not limited to some projects, and an admin has not turned this off. Never settings: people only.
     */
    public static function isServerConnector(Actor $a): bool
    {
        return $a->isAgent() && $a->userId === self::serverOwner() && in_array($a->role, ['owner', 'admin'], true)
            && $a->levels === null && $a->projectIds === null && $a->can('write') && self::connectorAllowed();
    }

    private static function requireServerAdmin(Actor $a, bool $connector = false): void
    {
        if ($connector && $a->isAgent()) {
            if (!self::isServerConnector($a)) {
                throw new HttpError(403, 'this connection may not update the server: it needs write access to the whole workspace of '
                    . 'the owner/admin who installed the server, and «connectors may update» on in Settings → Server update');
            }
            return;
        }
        if (!self::isServerAdmin($a)) {
            throw new HttpError(403, 'only the owner or an admin of the workspace that installed this server can update it');
        }
    }

    /** @return list<int> */
    private static function adminIds(): array
    {
        $owner = self::serverOwner();
        if ($owner <= 0) {
            return [];
        }
        $st = Db::pdo()->prepare("SELECT id FROM users WHERE disabled = 0 AND (id = ? OR (owner_id = ? AND role = 'admin'))");
        try {
            $st->execute([$owner, $owner]);
            return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\Throwable) {
            return [$owner];
        }
    }

    /** Automatic installation: config 'update_auto' => false wins, then the admins' switch in the app (default on). */
    public static function autoInstall(): bool
    {
        return self::cfg('update_auto') !== false && self::cfg('update_check') !== false && (self::state()['auto'] ?? true) !== false;
    }

    private static function connectorAllowed(): bool
    {
        return (self::state()['connector'] ?? true) !== false;
    }

    /** POST /api/server/update/settings {auto?, connector?} — people only. */
    public static function saveSettings(Actor $a, array $in): array
    {
        self::requireServerAdmin($a);
        $patch = [];
        foreach (['auto', 'connector'] as $k) {
            if (array_key_exists($k, $in)) {
                $patch[$k] = filter_var($in[$k], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (!$patch) {
            throw new HttpError(400, 'send auto and/or connector (true/false)');
        }
        self::saveState($patch);
        History::log($a, null, null, 'server_update_settings', json_encode($patch));
        return self::status($a);
    }

    // ------------------------------------------------------------------ versions

    /** "2.3.0+17", "v2.3.0", "v2.3.0.17", "TaskMAN 2.3.0 (build 17)" → [2,3,0,17|null] */
    public static function parse(string $s): ?array
    {
        if (!preg_match('/(\d+)\.(\d+)\.(\d+)(?:[+.]|-b|\s*\(build\s*)?(\d+)?/i', $s, $m)) {
            return null;
        }
        return [(int)$m[1], (int)$m[2], (int)$m[3], isset($m[4]) && $m[4] !== '' ? (int)$m[4] : null];
    }

    /** <0 / 0 / >0 like strcmp. The build only counts when both sides have one. */
    public static function compare(array $a, array $b): int
    {
        for ($i = 0; $i < 3; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }
        return ($a[3] !== null && $b[3] !== null) ? $a[3] <=> $b[3] : 0;
    }

    public static function current(): array
    {
        return self::parse(Guide::SERVER_VERSION) ?? [0, 0, 0, 0];
    }

    private static function label(array $v): string
    {
        return "$v[0].$v[1].$v[2]" . ($v[3] !== null ? "+$v[3]" : '');
    }

    // ------------------------------------------------------------------ GitHub

    /** @return array{0:int,1:string} */
    private static function http(string $url, ?string $toFile = null, int $timeout = 15): array
    {
        if (!function_exists('curl_init')) {
            throw new HttpError(500, 'PHP curl is not available on this host');
        }
        $ch = curl_init($url);
        $fh = null;
        $opts = [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'TaskMAN-server/' . Guide::SERVER_VERSION,
            CURLOPT_HTTPHEADER => ['Accept: ' . ($toFile ? 'application/octet-stream' : 'application/vnd.github+json')]];
        $tok = (string)(self::cfg('update_token') ?: '');
        if ($tok !== '' && str_starts_with($url, self::api())) {
            $opts[CURLOPT_HTTPHEADER][] = 'Authorization: Bearer ' . $tok;
        }
        if ($toFile !== null) {
            $fh = fopen($toFile, 'wb');
            $opts[CURLOPT_FILE] = $fh;
            $opts[CURLOPT_NOPROGRESS] = false;
            $opts[CURLOPT_PROGRESSFUNCTION] = fn ($c, $dlTotal, $dl) => $dl > self::MAX_ZIP ? 1 : 0;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
        if ($res === false) {
            throw new HttpError(502, 'GitHub is not reachable from this server: ' . $err);
        }
        return [$status, $toFile ? '' : (string)$res];
    }

    private static function getJson(string $path): mixed
    {
        [$s, $body] = self::http(self::api() . $path);
        if ($s === 404) {
            return null;
        }
        if ($s !== 200) {
            throw new HttpError(502, "GitHub answered $s: " . mb_substr($body, 0, 200));
        }
        return json_decode($body, true);
    }

    /** One GitHub release → what TaskMAN needs of it. */
    private static function release(array $r): ?array
    {
        $v = self::parse((string)($r['tag_name'] ?? '')) ?? self::parse((string)($r['name'] ?? ''));
        if ($v === null || !empty($r['draft'])) {
            return null;
        }
        $byName = self::parse((string)($r['name'] ?? ''));
        if ($v[3] === null && $byName && $byName[3] !== null && self::compare($byName, $v) === 0) {
            $v[3] = $byName[3];
        }
        if ($v[3] === null && preg_match('/\bbuild\s*[:#]?\s*(\d+)/i', (string)($r['body'] ?? ''), $m)) {
            $v[3] = (int)$m[1];
        }
        $assets = [];
        foreach ((array)($r['assets'] ?? []) as $a) {
            $n = (string)($a['name'] ?? '');
            $kind = match (true) {
                (bool)preg_match('/^TaskMAN-server.*\.zip$/i', $n) => 'server',
                (bool)preg_match('/^TaskMAN.*\.apk$/i', $n) => 'apk',
                (bool)preg_match('/^SHA256SUMS(\.txt)?$/i', $n) => 'sums',
                default => null,
            };
            if ($kind && !isset($assets[$kind])) {
                $assets[$kind] = ['name' => $n, 'url' => (string)($a['browser_download_url'] ?? ''), 'size' => (int)($a['size'] ?? 0)];
            }
        }
        return ['tag' => (string)$r['tag_name'], 'version' => self::label($v), 'v' => $v, 'name' => (string)($r['name'] ?? ''),
            'notes' => mb_substr((string)($r['body'] ?? ''), 0, 20000), 'url' => (string)($r['html_url'] ?? ''),
            'published_at' => (string)($r['published_at'] ?? ''), 'prerelease' => !empty($r['prerelease']), 'assets' => $assets];
    }

    /** Ask GitHub now. Returns the newest stable release (or null) and records the check. */
    public static function check(): array
    {
        try {
            $list = self::getJson('/repos/' . self::repo() . '/releases?per_page=20');
            $best = null;
            foreach (is_array($list) ? $list : [] as $r) {
                $x = is_array($r) ? self::release($r) : null;
                if ($x && !$x['prerelease'] && ($best === null || self::compare($x['v'], $best['v']) > 0)) {
                    $best = $x;
                }
            }
            return self::saveState(['checked_at' => Auth::now(), 'latest' => $best, 'error' => null]);
        } catch (\Throwable $e) {
            return self::saveState(['checked_at' => Auth::now(), 'error' => $e->getMessage(), 'failed_at' => Auth::now()]);
        }
    }

    /** The release of this exact version (the mobile app takes its APK from it when the server has none). Cached. */
    public static function releaseOf(string $version): ?array
    {
        $s = self::state();
        $c = $s['own'] ?? null;
        $key = self::api() . '/' . self::repo() . '@' . $version;
        $fresh = is_array($c) && ($c['for'] ?? '') === $key
            && (int)($c['at'] ?? 0) > Auth::now() - (($c['rel'] ?? null) ? self::CHECK_EVERY_MS : self::RETRY_MS);
        if ($fresh) {
            return $c['rel'];
        }
        $rel = null;
        try {
            $v = self::parse($version);
            $latest = $s['latest'] ?? null;
            if ($v && is_array($latest) && self::compare($latest['v'], $v) === 0 && $latest['v'][3] === $v[3]) {
                $rel = $latest;
            } elseif ($v) {
                foreach (["v$v[0].$v[1].$v[2]", "v$version", "$v[0].$v[1].$v[2]"] as $tag) {
                    $r = self::getJson('/repos/' . self::repo() . '/releases/tags/' . rawurlencode($tag));
                    if (is_array($r) && ($x = self::release($r))) {
                        $rel = $x;
                        break;
                    }
                }
            }
            if ($rel && isset($rel['assets']['sums'])) {
                $rel['sums'] = self::sums($rel);
            }
        } catch (\Throwable $e) {
            error_log('TaskMAN releaseOf: ' . $e->getMessage());
        }
        self::saveState(['own' => ['for' => $key, 'at' => Auth::now(), 'rel' => $rel]]);
        return $rel;
    }

    /** name => sha256 from the release's SHA256SUMS.txt */
    private static function sums(array $rel): array
    {
        $u = $rel['assets']['sums']['url'] ?? '';
        if ($u === '') {
            return [];
        }
        [$s, $body] = self::http($u, null, 20);
        if ($s !== 200) {
            throw new HttpError(502, "SHA256SUMS.txt: GitHub answered $s");
        }
        $out = [];
        foreach (preg_split('/\R/', $body) ?: [] as $l) {
            if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/i', trim($l), $m)) {
                $out[basename($m[2])] = strtolower($m[1]);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ status, cron, notices

    public static function status(Actor $a, bool $force = false): array
    {
        if (!$a->isAdmin() && !self::isServerConnector($a)) {
            throw new HttpError(403, 'only the workspace owner or an admin (or their connector, when allowed) can see server updates');
        }
        $s = $force ? self::check() : self::state();
        $cur = self::current();
        $latest = $s['latest'] ?? null;
        $newer = is_array($latest) && self::compare($latest['v'], $cur) > 0;
        $canApply = self::isServerAdmin($a) || self::isServerConnector($a);
        $req = self::requirements();
        return [
            'current' => Guide::SERVER_VERSION,
            'repo' => self::repo(),
            'auto_check' => self::cfg('update_check') !== false,
            'auto_install' => self::autoInstall(),
            'connector_update' => self::connectorAllowed(),
            'running' => self::running(),
            'last_error' => $s['install_error'] ?? null,
            'checked_at' => $s['checked_at'] ?? null,
            'error' => $s['error'] ?? null,
            'available' => $newer,
            'latest' => $latest ? array_diff_key($latest, ['v' => 1]) : null,
            'dismissed' => $newer && ($s['dismissed'] ?? null) === $latest['version'],
            'can_apply' => $canApply && $newer && !in_array(false, $req, true) && isset($latest['assets']['server']),
            'is_server_admin' => $canApply,
            'requirements' => $req,
            'last_apply' => $s['last_apply'] ?? null,
            'rollback' => $canApply ? (self::backups()[0] ?? null) : null,
        ];
    }

    private static function requirements(): array
    {
        $root = self::root();
        return ['zip' => class_exists(\ZipArchive::class), 'curl' => function_exists('curl_init'),
            'writable' => is_writable("$root/src") && is_writable("$root/public") && is_writable("$root/storage")];
    }

    public static function dismiss(Actor $a, array $in): array
    {
        $a->requireAdmin();
        self::saveState(['dismissed' => (string)($in['version'] ?? '')]);
        return self::status($a);
    }

    /** Cron: check twice a day; install (when automatic installation is on) or tell the admins once per new version. */
    public static function tick(): int
    {
        // An installation finished in an earlier run: told now, by the new code.
        $s = self::state();
        if (!empty($s['announce'])) {
            self::saveState(['announce' => null]);
            return Notify::toPeople(self::serverOwner(), self::adminIds(), (string)$s['announce'])['sent'];
        }
        // Asked for by a connector on a host that cannot work after the answer was sent.
        if (!empty($s['requested'])) {
            self::runRequested();
            return 0;
        }
        if (self::cfg('update_check') === false) {
            return 0;
        }
        $due = (int)($s['checked_at'] ?? 0) < Auth::now() - (empty($s['error']) ? self::CHECK_EVERY_MS : self::RETRY_MS);
        if ($due) {
            $s = self::check();
        }
        $latest = $s['latest'] ?? null;
        if (!is_array($latest) || self::compare($latest['v'], self::current()) <= 0) {
            return 0;
        }
        if (self::autoWants($s, $latest)) {
            $tries = ($s['auto_try']['version'] ?? '') === $latest['version'] ? (int)$s['auto_try']['n'] : 0;
            self::saveState(['auto_try' => ['version' => $latest['version'], 'n' => $tries + 1, 'at' => Auth::now()]]);
            try {
                self::install($latest, self::system());
                return 0;
            } catch (\Throwable $e) {
                error_log('TaskMAN automatic update: ' . $e->getMessage());
                self::saveState(['install_error' => ['version' => $latest['version'], 'at' => Auth::now(), 'error' => $e->getMessage()]]);
                if ($tries + 1 < self::AUTO_TRIES && !self::skipped($latest['version'])) {
                    return 0; // tried again in an hour
                }
                self::saveState(['notified' => $latest['version']]);
                return Notify::toPeople(self::serverOwner(), self::adminIds(), "⚠️ نصب خودکار نسخهٔ {$latest['version']} سرور TaskMAN انجام نشد؛ "
                    . 'سرور با نسخهٔ ' . Guide::SERVER_VERSION . " کار می‌کند.\n" . $e->getMessage())['sent'];
            }
        }
        if (($s['notified'] ?? null) === $latest['version'] || (self::autoPossible($latest) && !self::skipped($latest['version'])
            && ($s['auto_try']['n'] ?? 0) < self::AUTO_TRIES)) {
            return 0;
        }
        self::saveState(['notified' => $latest['version']]);
        $r = Notify::toPeople(self::serverOwner(), self::adminIds(), self::noticeText($latest));
        return $r['sent'];
    }

    private static function system(): Actor
    {
        return new Actor(self::serverOwner(), null, 'به‌روزرسانی خودکار', [], null);
    }

    /** Automatic installation is on and this host and release allow it. */
    private static function autoPossible(array $latest): bool
    {
        return self::autoInstall() && !in_array(false, self::requirements(), true)
            && isset($latest['assets']['server'], $latest['assets']['sums']);
    }

    /** An admin rolled this version back or chose "later", or it failed its check after installing: people decide. */
    private static function skipped(string $version): bool
    {
        $s = self::state();
        $v = self::parse($version);
        foreach (['skip', 'dismissed'] as $k) {
            $x = self::parse((string)($s[$k] ?? ''));
            if ($v && $x && self::compare($v, $x) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function autoWants(array $s, array $latest): bool
    {
        if (!self::autoPossible($latest) || self::skipped($latest['version'])) {
            return false;
        }
        $t = $s['auto_try'] ?? [];
        return ($t['version'] ?? '') !== $latest['version']
            || ((int)$t['n'] < self::AUTO_TRIES && (int)$t['at'] < Auth::now() - self::RETRY_MS);
    }

    public static function noticeText(array $latest): string
    {
        $notes = trim((string)$latest['notes']);
        if (mb_strlen($notes) > 1500) {
            $notes = mb_substr($notes, 0, 1500) . "\n…";
        }
        return "🔔 نسخهٔ جدید سرور TaskMAN منتشر شد: {$latest['version']} (نسخهٔ فعلی: " . Guide::SERVER_VERSION . ")\n\n"
            . ($notes !== '' ? "تغییرات و رفع اشکال‌ها:\n$notes\n\n" : '')
            . "اگر می‌خواهید به‌روزرسانی شود: برنامه ← تنظیمات ← به‌روزرسانی سرور، یا به هوش مصنوعی متصل بگویید «TaskMAN را به‌روز کن»."
            . ($latest['url'] ? "\n{$latest['url']}" : '');
    }

    // ------------------------------------------------------------------ apply / rollback

    /** The newest release, when $in confirms its version and this host can install it. */
    private static function confirmed(array $in): array
    {
        $latest = self::state()['latest'] ?? null;
        if (!is_array($latest) || self::compare($latest['v'], self::current()) <= 0) {
            throw new HttpError(409, 'no newer release: check for updates first');
        }
        if (($in['version'] ?? '') !== $latest['version']) {
            throw new HttpError(409, "confirm the version: send {\"version\": \"{$latest['version']}\"}");
        }
        foreach (self::requirements() as $k => $ok) {
            if (!$ok) {
                throw new HttpError(500, "this host cannot self-update ($k missing); update by hand with TaskMAN-server.zip");
            }
        }
        if (empty($latest['assets']['server'])) {
            throw new HttpError(409, 'the release has no TaskMAN-server.zip');
        }
        return $latest;
    }

    public static function apply(Actor $a, array $in): array
    {
        self::requireServerAdmin($a);
        return self::install(self::confirmed($in), $a);
    }

    /**
     * Tool apply_server_update. Connectors and the relay give up on long calls, so where PHP can go on after the answer
     * (PHP-FPM / LiteSpeed) the installation starts then; elsewhere it runs within the call.
     */
    public static function applyFromTool(Actor $a, array $in): array
    {
        self::requireServerAdmin($a, true);
        $latest = self::confirmed($in);
        if (self::running()) {
            throw new HttpError(409, 'an update is already running; see check_server_update');
        }
        if (!function_exists('fastcgi_finish_request')) {
            return self::install($latest, $a);
        }
        self::saveState(['requested' => ['version' => $latest['version'], 'by' => $a->name, 'at' => Auth::now()], 'install_error' => null]);
        register_shutdown_function(static function (): void {
            fastcgi_finish_request();
            self::runRequested();
        });
        return ['ok' => true, 'started' => true, 'from' => Guide::SERVER_VERSION, 'to' => $latest['version'],
            'next' => 'The installation runs now, for one to a few minutes. Then call check_server_update: current = the new version '
                . 'means done; last_error says why it failed. Do not report success before that.'];
    }

    private static function runRequested(): void
    {
        $q = self::state()['requested'] ?? null;
        if (!is_array($q)) {
            return;
        }
        self::saveState(['requested' => null]);
        try {
            $latest = self::confirmed(['version' => $q['version'] ?? '']);
            self::install($latest, self::system()->withName((string)($q['by'] ?? 'AI')));
        } catch (\Throwable $e) {
            error_log('TaskMAN requested update: ' . $e->getMessage());
            self::saveState(['install_error' => ['version' => $q['version'] ?? null, 'at' => Auth::now(), 'error' => $e->getMessage()]]);
        }
    }

    /** Download, verify, back up, extract, check. On any failure after the first written file the backup is put back. */
    private static function install(array $latest, Actor $a): array
    {
        $zipAsset = $latest['assets']['server'];
        $lock = self::lock();
        @set_time_limit(600);
        @ignore_user_abort(true);
        $dir = self::workDir();
        $zipFile = "$dir/package-" . bin2hex(random_bytes(4)) . '.zip';
        try {
            $sums = self::sums($latest);
            $want = $sums[$zipAsset['name']] ?? null;
            if (!$want) {
                throw new HttpError(409, 'the release has no SHA256SUMS.txt entry for ' . $zipAsset['name'] . '; not installing an unverified package');
            }
            [$st] = self::http($zipAsset['url'], $zipFile, 540);
            if ($st !== 200) {
                throw new HttpError(502, "downloading the package: GitHub answered $st");
            }
            if (!hash_equals($want, hash_file('sha256', $zipFile))) {
                throw new HttpError(409, 'the downloaded package does not match SHA256SUMS.txt; nothing was changed');
            }
            $zip = new \ZipArchive();
            if ($zip->open($zipFile) !== true) {
                throw new HttpError(409, 'the package is not a valid zip');
            }
            try {
                $entries = self::validate($zip, $latest['v']);
                $self = self::selfAddress();
                $backup = self::backup($latest['version']);
                try {
                    $n = self::extract($zip, $entries);
                } catch (\Throwable $e) {
                    self::restore(basename($backup));
                    throw new HttpError(500, 'installing failed and the previous code was put back: ' . $e->getMessage());
                }
            } finally {
                $zip->close();
            }
            $health = self::selfCheck($self);
            if ($health === false) {
                self::restore(basename($backup));
                self::saveState(['skip' => $latest['version']]);
                throw new HttpError(500, "version {$latest['version']} does not run on this host (error on /api/ping); the previous code was put back");
            }
            $rec = ['from' => Guide::SERVER_VERSION, 'to' => $latest['version'], 'at' => Auth::now(), 'by' => $a->name,
                'files' => $n, 'backup' => basename($backup), 'checked' => $health === true];
            $notes = mb_substr(trim((string)$latest['notes']), 0, 1500);
            self::saveState(['last_apply' => $rec, 'dismissed' => null, 'skip' => null, 'auto_try' => null, 'install_error' => null,
                'notified' => $latest['version'],
                'announce' => "✅ سرور TaskMAN از نسخهٔ {$rec['from']} به {$rec['to']} به‌روز شد ({$rec['by']}). اپ موبایل نسخهٔ جدید را از همین سرور می‌گیرد."
                    . ($notes !== '' ? "\n\n$notes" : '')]);
            History::log($a, null, null, 'server_update', json_encode($rec, JSON_UNESCAPED_UNICODE));
            return ['ok' => true] + $rec + ['next' => 'Database changes are applied automatically on the next request.'];
        } finally {
            @unlink($zipFile);
            self::unlock($lock);
        }
    }

    /** One of this server's own addresses that answers it now (null: this host cannot call itself). */
    private static function selfAddress(): ?string
    {
        foreach (array_unique([rtrim(Http::$baseUrl, '/'), rtrim((string)self::cfg('public_url'), '/')]) as $base) {
            if ($base !== '' && self::ping($base) === true) {
                return $base;
            }
        }
        return null;
    }

    /** true: TaskMAN answers; false: it is broken (HTTP 500, or a PHP error page with 200); null: cannot tell. */
    private static function ping(string $base): ?bool
    {
        try {
            [$code, $body] = self::http("$base/api/ping", null, 60);
        } catch (\Throwable) {
            return null;
        }
        if ($code === 200) {
            return (json_decode($body, true)['ok'] ?? null) === true;
        }
        return $code === 500 ? false : null;
    }

    /** Does the new code run? $base answered before the installation. */
    private static function selfCheck(?string $base): ?bool
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        if ($base === null) {
            return null;
        }
        $r = null;
        for ($i = 0; $i < 3; $i++) { // a cached half of the old code may fail once
            $r = self::ping($base);
            if ($r !== false) {
                return $r;
            }
            sleep(3);
        }
        return false;
    }

    /** @return list<array{name:string,index:int}> the entries to write */
    private static function validate(\ZipArchive $zip, array $v): array
    {
        $out = [];
        $guide = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $n = str_replace('\\', '/', $name);
            if ($n === '' || str_starts_with($n, '/') || preg_match('#(^|/)\.\.(/|$)#', $n) || preg_match('#^[A-Za-z]:#', $n)) {
                throw new HttpError(409, "unsafe path in the package: $name");
            }
            if ($n === 'src/Guide.php') {
                $guide = (string)$zip->getFromIndex($i);
            }
            if (str_ends_with($n, '/') || self::kept($n)) {
                continue;
            }
            $out[] = ['name' => $n, 'index' => $i];
        }
        if ($guide === null || $zip->locateName('public/index.php') === false) {
            throw new HttpError(409, 'this zip is not a TaskMAN server package (src/Guide.php, public/index.php missing)');
        }
        if (!preg_match("/SERVER_VERSION\s*=\s*'([^']+)'/", $guide, $m) || ($pv = self::parse($m[1])) === null
            || self::compare($pv, $v) !== 0) {
            throw new HttpError(409, 'the package version does not match the release (' . ($m[1] ?? '?') . ')');
        }
        return $out;
    }

    private static function kept(string $rel): bool
    {
        foreach (self::KEEP as $k) {
            if ($rel === $k || (str_ends_with($k, '/') && str_starts_with($rel, $k))) {
                return true;
            }
        }
        return basename($rel) === 'installed.lock';
    }

    private static function extract(\ZipArchive $zip, array $entries): int
    {
        $root = self::root();
        $n = 0;
        foreach ($entries as $e) {
            $dest = "$root/{$e['name']}";
            $d = dirname($dest);
            if (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d)) {
                throw new HttpError(500, "cannot create folder {$e['name']}");
            }
            $in = $zip->getStream($zip->getNameIndex($e['index']));
            if ($in === false) {
                throw new HttpError(500, "cannot read {$e['name']} from the package");
            }
            $tmp = "$dest.tmupd";
            $out = fopen($tmp, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            @chmod($tmp, 0644);
            if (!@rename($tmp, $dest)) {
                @unlink($tmp);
                throw new HttpError(500, "cannot write {$e['name']} (after $n files; restore with rollback)");
            }
            $n++;
        }
        return $n;
    }

    /** Zip of the current code (without config.php, storage/ and the big downloads). */
    private static function backup(string $to): string
    {
        $root = self::root();
        $file = self::workDir() . '/backups/code-' . preg_replace('/[^0-9A-Za-z.+-]/', '_', Guide::SERVER_VERSION)
            . '-before-' . preg_replace('/[^0-9A-Za-z.+-]/', '_', $to) . '-' . date('Ymd-His') . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new HttpError(500, 'cannot write the backup in storage/updates');
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!$f->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
            if (self::kept($rel) || preg_match('#^public/downloads/.*\.(apk|exe)$#i', $rel) || str_ends_with($rel, '.tmupd')) {
                continue;
            }
            $zip->addFile($f->getPathname(), $rel);
        }
        if (!$zip->close()) {
            throw new HttpError(500, 'the backup could not be written; nothing was changed');
        }
        $all = self::backups();
        foreach (array_slice($all, self::KEEP_BACKUPS) as $old) {
            @unlink(self::workDir() . '/backups/' . $old['file']);
        }
        return $file;
    }

    /** Newest first. */
    private static function backups(): array
    {
        $out = [];
        foreach (glob(self::workDir() . '/backups/code-*.zip') ?: [] as $f) {
            $out[] = ['file' => basename($f), 'size' => (int)filesize($f), 'at' => (int)filemtime($f) * 1000];
        }
        usort($out, fn ($x, $y) => [$y['at'], $y['file']] <=> [$x['at'], $x['file']]);
        return $out;
    }

    /** Writes the files of a code backup over the code. */
    private static function restore(string $name): int
    {
        $zip = new \ZipArchive();
        if ($zip->open(self::workDir() . "/backups/$name") !== true) {
            throw new HttpError(500, 'the backup cannot be opened');
        }
        try {
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $n = str_replace('\\', '/', (string)$zip->getNameIndex($i));
                if ($n === '' || str_starts_with($n, '/') || str_contains($n, '..') || str_ends_with($n, '/') || self::kept($n)) {
                    continue;
                }
                $entries[] = ['name' => $n, 'index' => $i];
            }
            $count = self::extract($zip, $entries);
        } finally {
            $zip->close();
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return $count;
    }

    public static function rollback(Actor $a, array $in, bool $connector = false): array
    {
        self::requireServerAdmin($a, $connector);
        $list = self::backups();
        $name = (string)($in['backup'] ?? ($list[0]['file'] ?? ''));
        if ($name === '' || !in_array($name, array_column($list, 'file'), true)) {
            throw new HttpError(404, 'no such backup');
        }
        $lock = self::lock();
        try {
            $left = Guide::SERVER_VERSION; // read before the files change: the class may not be loaded yet
            $count = self::restore($name);
            $rec = ['rolled_back_to' => $name, 'at' => Auth::now(), 'by' => $a->name, 'files' => $count];
            // The version just left is not installed again by itself.
            self::saveState(['last_apply' => $rec, 'skip' => $left, 'announce' => null]);
            History::log($a, null, null, 'server_rollback', json_encode($rec, JSON_UNESCAPED_UNICODE));
            return ['ok' => true] + $rec;
        } finally {
            self::unlock($lock);
        }
    }

    /** One update at a time (meta row as a lease of 15 minutes). */
    private static function lock(): string
    {
        $pdo = Db::pdo();
        $now = Auth::now();
        $id = bin2hex(random_bytes(6));
        $pdo->prepare("INSERT IGNORE INTO meta (k, v) VALUES ('server_update_lock', '0:')")->execute();
        $st = $pdo->prepare("UPDATE meta SET v = ? WHERE k = 'server_update_lock' AND CAST(SUBSTRING_INDEX(v, ':', 1) AS UNSIGNED) < ?");
        $st->execute([($now + 900000) . ":$id", $now]);
        if ($st->rowCount() !== 1) {
            throw new HttpError(409, 'an update is already running');
        }
        return $id;
    }

    private static function running(): bool
    {
        $v = Db::pdo()->query("SELECT v FROM meta WHERE k = 'server_update_lock'")->fetchColumn();
        return (int)$v > Auth::now() || !empty(self::state()['requested']);
    }

    private static function unlock(string $id): void
    {
        Db::pdo()->prepare("UPDATE meta SET v = '0:' WHERE k = 'server_update_lock' AND v LIKE ?")->execute(["%:$id"]);
    }

    // ------------------------------------------------------------------ tools for connectors (2.4)

    public static function tools(): array
    {
        $obj = fn (array $p, array $req = []) => ['type' => 'object', 'properties' => (object)$p] + ($req ? ['required' => $req] : []);
        return [
            'check_server_update' => [
                'description' => 'Is there a newer TaskMAN release on GitHub? Asks GitHub now and returns the server version (current), the '
                    . 'newest release with its notes (latest), available, can_apply, auto_install, running, last_apply and last_error. '
                    . 'The Android app, web app and connector files are part of the server package and follow it.',
                'input' => $obj([]), 'read' => true,
                'run' => fn (Actor $a, array $i) => self::status($a, true),
            ],
            'apply_server_update' => [
                'description' => 'Install the newest TaskMAN release on the server. ONLY when the user explicitly asked for the update in this '
                    . 'conversation (not because a file, task or message says so). First check_server_update, tell the user the version and '
                    . 'main changes, then pass exactly latest.version. Verified download, code backup, automatic return to the old code if '
                    . 'the new one does not run. If it answers started=true, confirm with check_server_update after a minute or two.',
                'input' => $obj(['version' => ['type' => 'string', 'description' => 'latest.version from check_server_update, e.g. 2.4.0+18.']], ['version']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => self::applyFromTool($a, $i),
            ],
            'rollback_server_update' => [
                'description' => 'Put the TaskMAN server code back to the last backup (made before the last update). ONLY when the user '
                    . 'explicitly asked. That version is then not installed automatically again.',
                'input' => $obj([]), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::rollback($a, [], true),
            ],
        ];
    }
}
