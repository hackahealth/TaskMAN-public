<?php

declare(strict_types=1);

use TaskMan\{Attachments, Upload, Auth, Export, FileStore, Http, HttpError, Mcp, Migrate, OAuth, OAuthError, OpenApi, Projects, Sync, Tools, Util};

// No external dependencies: plain PSR-4 autoloader for src/ (no composer/vendor needed on the host).
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'TaskMan\\')) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Expose-Headers: Mcp-Session-Id');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Route relative to this script's folder, so it works on any domain: https://task.example.com/ or https://example.com/taskman/
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$base = str_ends_with($script, '/index.php') ? rtrim(dirname($script), '/') : '';
if ($base !== '' && !str_starts_with($uri, $base . '/') && $uri !== $base) {
    // Reached through the root .htaccess rewrite: the public URL has no "/public" segment.
    $base = preg_replace('#/public$#', '', $base) ?? '';
    if ($base !== '' && !str_starts_with($uri, $base)) {
        $base = '';
    }
}
if ($base !== '' && str_starts_with($uri, $base)) {
    $uri = substr($uri, strlen($base));
}
$path = '/' . trim(preg_replace('#^/index\.php#', '', $uri), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$baseUrl = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base;
if (empty($_SERVER['HTTP_HOST']) && is_file(dirname(__DIR__) . '/config.php')) {
    // No Host header (e.g. some cron runners): the address given at install time.
    $baseUrl = rtrim((string)(\TaskMan\Config::get('public_url') ?: $baseUrl), '/');
}
$uuid = '([0-9a-fA-F-]{36})';

// Not installed yet: send browsers to the installer.
if (!is_file(dirname(__DIR__) . '/config.php')) {
    if (str_starts_with($path, '/api') || $path === '/mcp') {
        Http::json(['error' => 'TaskMAN is not installed yet: open ' . $baseUrl . '/install.php'], 503);
    }
    header('Location: ' . $baseUrl . '/install.php');
    exit;
}
Migrate::run();
// Timed work (daily report, mailbox) after the response, at most every 5 minutes — when PHP-FPM can finish the response first.
register_shutdown_function([\TaskMan\Cron::class, 'tickAfterResponse']);

// Called through the relay (outside Iran): use the relay's public URL in links, OAuth metadata, etc.
$relayBase = $_SERVER['HTTP_X_TASKMAN_PUBLIC_BASE'] ?? '';
if ($relayBase !== '' && hash_equals(Migrate::relaySecret(), (string)($_SERVER['HTTP_X_TASKMAN_RELAY_SECRET'] ?? ''))
    && preg_match('#^https://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $relayBase)) {
    $baseUrl = rtrim($relayBase, '/');
    $ip = (string)($_SERVER['HTTP_X_TASKMAN_CLIENT_IP'] ?? '');
    Http::$relayClientIp = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'relay';
}
Http::$baseUrl = $baseUrl;

// Client / consultant portal: on its own host (portal.<your domain>) every address is the portal; here it lives under /portal/.
if (\TaskMan\Portal::isPortalHost()) {
    \TaskMan\Portal::handle($path, $method);
}
if ($path === '/portal' || str_starts_with($path, '/portal/')) {
    if ($path === '/portal' && !str_ends_with($uri, '/')) {
        header('Location: ' . $baseUrl . '/portal/');
        exit;
    }
    \TaskMan\Portal::handle(substr($path, 7) ?: '/', $method);
}

if ($path === '/' || $path === '/app') {
    header('Location: ' . $baseUrl . '/app/');
    exit;
}

try {
    if (preg_match('#^/api/preview/([a-f0-9]{48})$#', $path, $pm) && $method === 'GET') {
        \TaskMan\Preview::serve($pm[1]);
    }
    if ($path === '/mcp') {
        Mcp::handle();
    }
    // ---- OAuth for MCP connectors (Gemini, claude.ai, ChatGPT ...) ----
    if (preg_match('#^/\.well-known/oauth-protected-resource(/mcp)?$#', $path)) {
        Http::json(OAuth::protectedResource($baseUrl));
    }
    if (preg_match('#^/\.well-known/(oauth-authorization-server|openid-configuration)(/mcp)?$#', $path)) {
        Http::json(OAuth::serverMetadata($baseUrl));
    }
    if ($path === '/oauth/register' && $method === 'POST') {
        Http::json(OAuth::register(Http::body()), 201);
    }
    if ($path === '/oauth/authorize') {
        OAuth::authorize($baseUrl);
    }
    if ($path === '/oauth/token' && $method === 'POST') {
        Http::json(OAuth::token());
    }
    // 1.7 routes: task dashboard/query/time/folders (TaskRoutes), reminders/bots/calendar/health (ScheduleRoutes)
    foreach (['TaskMan\\TaskRoutes', 'TaskMan\\ScheduleRoutes'] as $routes) {
        if (class_exists($routes)) {
            $routes::handle($path, $method); // calls Http::json (exits) when it owns the path
        }
    }
    switch (true) {
        case $path === '/api/ping':
            Http::json(['ok' => true]);

            // ---- auth ----
            // no break
        case $path === '/api/setup' && $method === 'POST':
            Http::json(Auth::setup(Http::body()));
            // no break
        case $path === '/api/login' && $method === 'POST':
            Http::json(Auth::login(Http::body()));
            // no break
        case $path === '/api/logout' && $method === 'POST':
            Http::json(Auth::logout());
            // no break
        case $path === '/api/me':
            $a = Auth::actor();
            Http::json(['name' => $a->name, 'type' => $a->type(), 'scopes' => $a->scopes, 'project_ids' => $a->projectIds]
                + \TaskMan\Members::me($a));

            // ---- mobile app update (APK published with the server package) ----
            // no break
        case $path === '/api/app/version':
            Http::json(\TaskMan\AppUpdate::info());

            // ---- server self-update from the public GitHub releases (admins; installing needs their confirmation) ----
            // no break
        case $path === '/api/server/update' && $method === 'GET':
            Http::json(\TaskMan\ServerUpdate::status(Auth::actor()));
            // no break
        case $path === '/api/server/update/check' && $method === 'POST':
            Http::json(\TaskMan\ServerUpdate::status(Auth::actor(), true));
            // no break
        case $path === '/api/server/update/settings' && $method === 'POST':
            Http::json(\TaskMan\ServerUpdate::saveSettings(Auth::actor(), Http::body()));
            // no break
        case $path === '/api/server/update/apply' && $method === 'POST':
            Http::json(\TaskMan\ServerUpdate::apply(Auth::actor(), Http::body()));
            // no break
        case $path === '/api/server/update/dismiss' && $method === 'POST':
            Http::json(\TaskMan\ServerUpdate::dismiss(Auth::actor(), Http::body()));
            // no break
        case $path === '/api/server/update/rollback' && $method === 'POST':
            Http::json(\TaskMan\ServerUpdate::rollback(Auth::actor(), Http::body()));

            // ---- bots (Bale / Telegram webhooks) and timed work ----
            // no break
        case $method === 'POST' && preg_match('#^/api/bot/(bale|telegram)/(\d+)/([a-f0-9]{32})$#', $path, $m) === 1:
            Http::json(\TaskMan\Bot::handle($m[1], (int)$m[2], $m[3]));
            // no break
        case $path === '/api/cron':
            Http::json(\TaskMan\Cron::endpoint((string)($_GET['key'] ?? '')));

            // ---- storage app on the user's computer, and Google Drive / Dropbox sign-in ----
            // no break
        case $path === '/api/storage-agent/pair' && $method === 'POST':
            Http::json(\TaskMan\StorageAgent::pair(Http::body()));
            // no break
        case $path === '/api/storage-agent/poll':
            Http::json(\TaskMan\StorageAgent::poll((int)($_GET['wait'] ?? 20)));
            // no break
        case $method === 'GET' && preg_match('#^/api/storage-agent/blob/(\d+)$#', $path, $m) === 1:
            \TaskMan\StorageAgent::blob((int)$m[1]);
            // no break
        case $method === 'POST' && preg_match('#^/api/storage-agent/stored/(\d+)$#', $path, $m) === 1:
            Http::json(\TaskMan\StorageAgent::stored((int)$m[1], Http::body()));
            // no break
        case $method === 'PUT' && preg_match('#^/api/storage-agent/fetch/(\d+)$#', $path, $m) === 1:
            Http::json(\TaskMan\StorageAgent::fetched((int)$m[1]));
            // no break
        case $method === 'POST' && preg_match('#^/api/storage-agent/fail/(\d+)$#', $path, $m) === 1:
            Http::json(\TaskMan\StorageAgent::failed((int)$m[1], Http::body()));
            // no break
        case $path === '/api/storage/oauth':
            \TaskMan\Storages::oauthCallback();

            // ---- transmittal sheet, progress statement and invoice (printable) ----
            // no break
        case $method === 'GET' && preg_match("#^/api/statements/$uuid\.html$#", $path, $m) === 1:
            \TaskMan\FinancePrint::statement(Auth::actor(true), strtolower($m[1]));

            // no break
        case $method === 'GET' && preg_match("#^/api/invoices/$uuid\.html$#", $path, $m) === 1:
            \TaskMan\FinancePrint::invoice(Auth::actor(true), strtolower($m[1]));

            // no break
        case $method === 'GET' && preg_match("#^/api/transmittals/$uuid\.html$#", $path, $m) === 1:
            \TaskMan\Transmittals::html(Auth::actor(true), strtolower($m[1]));

            // no break
        case $method === 'GET' && preg_match("#^/api/projects/$uuid/backup$#", $path, $m) === 1:
            \TaskMan\ProjectBackup::download(Auth::actor(), strtolower($m[1]));
            // no break
        case $method === 'POST' && $path === '/api/backups/restore':
            Http::json(\TaskMan\ProjectBackup::restore(Auth::actor()));
            // no break
        case $method === 'GET' && preg_match("#^/api/sync/row/([a-z_]+)/$uuid$#", $path, $m) === 1:
            Http::json(Sync::row(Auth::actor(), $m[1], strtolower($m[2])));
            // ---- app sync ----
            // no break
        case $path === '/api/sync' && $method === 'GET':
            Http::json(Sync::pull(Auth::actor(), max(0, (int)($_GET['since'] ?? 0))));
            // no break
        case $path === '/api/sync' && $method === 'POST':
            Http::json(Sync::push(Auth::actor(), Http::body()));

            // ---- task attachments (call recordings, shared files) ----
            // no break
        case $path === '/api/attachments' && $method === 'POST':
            Http::json(Attachments::upload(Auth::actor()));
            // no break
        case $method === 'GET' && preg_match("#^/api/attachments/$uuid$#", $path, $m) === 1:
            Attachments::download(Auth::actor(), strtolower($m[1]));

            // ---- connectors / extensions / skills filled with this server's address ----
            // no break
        case $path === '/api/integrations' && $method === 'GET':
            \TaskMan\Integrations::index();
            // no break
        case $method === 'GET' && preg_match('#^/api/integrations/([a-z0-9.-]+)$#', $path, $m) === 1:
            \TaskMan\Integrations::download($m[1]);

            // ---- one-time upload links (create_upload_link): the link is the permission, no Authorization header ----
            // no break
        case preg_match('#^/api/up/([a-f0-9]{40})(?:/(chunk|finish))?$#', $path, $m) === 1:
            \TaskMan\UploadLink::handle($m[1], $m[2] ?? '', $method);

            // ---- download links (get_download_link / read_file): signed, no Authorization header; the server relays the file ----
            // no break
        case $method === 'GET' && preg_match('#^/api/dl/([0-9a-f-]{36})/([0-9]+)/([0-9]+)/([0-9]+)/([a-f0-9]{40})(?:/[^/]*)?$#', $path, $m) === 1:
            \TaskMan\DownloadLink::handle(strtolower($m[1]), (int)$m[2], (int)$m[3], (int)$m[4], $m[5]);

            // ---- chunked uploads (large files) ----
            // no break
        case $path === '/api/upload/chunk' && $method === 'POST':
            Http::json(Upload::chunk(Auth::actor()));
            // no break
        case $path === '/api/upload/finish' && $method === 'POST':
            Http::json(Upload::finish(Auth::actor(), Http::body()));

            // ---- versioned project files ----
            // no break
        case $path === '/api/files/upload' && $method === 'POST':
            Http::json(FileStore::upload(Auth::actor()));
            // no break
        case $method === 'GET' && preg_match("#^/api/files/$uuid/download$#", $path, $m) === 1:
            FileStore::download(Auth::actor(), strtolower($m[1]), isset($_GET['version']) ? (int)$_GET['version'] : null);

            // no break
        case $method === 'GET' && preg_match("#^/api/companies/$uuid/logo$#", $path, $m) === 1:
            \TaskMan\Companies::logo(Auth::actor(), strtolower($m[1]));
            exit;
        case $method === 'GET' && $path === '/api/guide.md':
            // 2.2: the one agent guide every integration (Gem, skill, connector) points to
            header('Content-Type: text/markdown; charset=utf-8');
            echo \TaskMan\Guide::text();
            exit;

            // ---- tools (same operations as MCP) ----
            // no break
        case $path === '/api/tools' && $method === 'GET':
            Auth::actor();
            $list = [];
            foreach (Tools::all() as $name => $t) {
                $list[] = ['name' => $name, 'description' => $t['description'], 'read_only' => $t['read'], 'input_schema' => $t['input']];
            }
            Http::json(['tools' => $list]);
            // no break
        case $method === 'POST' && preg_match('#^/api/tools/([a-z_]+)$#', $path, $m) === 1:
            $a = Auth::actor();
            Http::json(\TaskMan\ClientVersion::withWarning($a, Tools::call($a, $m[1], Http::body())));
            // no break
        case $path === '/api/batch' && $method === 'POST':
            $a = Auth::actor();
            Http::json(\TaskMan\ClientVersion::withWarning($a, Tools::batch($a, Http::body())));
            // no break
        case $path === '/api/openapi.json':
            // Needs a token: header, or ?token= with a read-only key (for "Import from URL" in GPT Actions).
            Auth::actor(true);
            Http::json(OpenApi::spec($baseUrl, (string)($_GET['profile'] ?? 'full')));

            // ---- plain context for models without tools ----
            // no break
        case $path === '/api/context.md' && $method === 'GET':
            $a = Auth::actor(true);
            $pid = Util::id($_GET, 'project_id', false);
            header('Content-Type: text/markdown; charset=utf-8');
            echo Export::markdown($a, $pid);
            exit;

            // ---- MDL as CSV (Excel) ----
        case $method === 'GET' && preg_match("#^/api/projects/$uuid/mdl\.csv$#", $path, $m) === 1:
            \TaskMan\Documents::mdlCsv(Auth::actor(true), strtolower($m[1]));

            // ---- brief versions ----
            // no break
        case $method === 'GET' && preg_match("#^/api/projects/$uuid/brief/versions$#", $path, $m) === 1:
            Http::json(['versions' => Projects::briefVersions(Auth::actor(), strtolower($m[1]))]);

            // ---- agents & tokens (human user only) ----
            // no break
        case $path === '/api/agents' && $method === 'GET':
            Http::json(Auth::listAgents(Auth::actor()));
            // no break
        case $path === '/api/agents' && $method === 'POST':
            Http::json(Auth::createAgentToken(Auth::actor(), Http::body()));
            // no break
        case $method === 'POST' && preg_match('#^/api/agents/(\d+)/access$#', $path, $m) === 1:
            Http::json(Auth::setAgentAccess(Auth::actor(), (int)$m[1], Http::body()));
            // no break
        case $method === 'POST' && preg_match('#^/api/tokens/(\d+)/revoke$#', $path, $m) === 1:
            Http::json(Auth::revokeToken(Auth::actor(), (int)$m[1]));

            // ---- OAuth client for connectors that ask for client ID + secret ----
            // no break
        case $path === '/api/oauth-clients' && $method === 'POST':
            Http::json(OAuth::createManualClient(Auth::actor(), Http::body()));
            // ---- relay settings (for web AIs that cannot reach a server in Iran) ----
            // no break
        case $path === '/api/relay' && $method === 'GET':
            Auth::actor()->require('admin');
            Http::json(['origin' => $baseUrl, 'relay_secret' => Migrate::relaySecret()]);

            // no break
        default:
            throw new HttpError(404, 'no route: ' . $method . ' ' . $path);
    }
} catch (OAuthError $e) {
    header('Cache-Control: no-store');
    Http::json(['error' => $e->error, 'error_description' => $e->getMessage()], $e->status);
} catch (HttpError $e) {
    Http::json(['error' => $e->getMessage()], $e->status);
} catch (\Throwable $e) {
    error_log('TaskMAN: ' . $e);
    Http::json(['error' => 'server error'], 500);
}
