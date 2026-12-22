<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Connectors, extensions and skills, filled with THIS server's address (TaskMAN runs on any domain).
 * The templates in integrations/ hold the placeholder {{TASKMAN_URL}}; nothing in them names a fixed server.
 *   GET /api/integrations                 list (JSON) with download links
 *   GET /api/integrations/{name}          the file, with the address of the server it was downloaded from
 *   ?server=https://…                     another public address (e.g. the relay) instead of this one
 *   GET /api/integrations/claude-desktop.js   the code of the desktop extension alone: an installed extension updates
 *                                         itself with it (2.4); the local runner does the same with its zip
 * Contains no secrets (keys are entered by the user when installing), so no login is needed.
 */
final class Integrations
{
    public const PLACEHOLDER = '{{TASKMAN_URL}}';

    private const FILES = [
        'claude-desktop.mcpb' => ['dir' => 'claude-desktop-extension', 'title' => 'افزونهٔ Claude Desktop (آپلود فایل از کامپیوتر)'],
        'claude-skill.zip' => ['dir' => 'skills/claude/taskman', 'prefix' => 'taskman/', 'title' => 'اسکیل Claude (claude.ai / Claude Code)'],
        'local-model-skill.zip' => ['dir' => 'skills/local-model/taskman', 'prefix' => 'taskman/', 'title' => 'اسکیل مدل‌های محلی (HTTP API)'],
        'gemini-cli-extension.zip' => ['dir' => 'gemini-cli-extension', 'prefix' => 'taskman/', 'title' => 'افزونهٔ Gemini CLI'],
        'gemini-gem.md' => ['file' => 'gemini-gem/GEM-INSTRUCTIONS.md', 'type' => 'text/markdown', 'title' => 'دستور Gem جمنای'],
        'local-runner.zip' => ['dir' => 'local-runner', 'prefix' => 'taskman-runner/', 'title' => 'اجراکنندهٔ مدل محلی (ویندوز)'],
        'relay-worker.js' => ['file' => 'relay/worker.js', 'type' => 'application/javascript', 'title' => 'رلهٔ Cloudflare'],
    ];

    private static function root(): string
    {
        foreach ([dirname(__DIR__) . '/integrations', dirname(__DIR__, 2) . '/integrations'] as $d) {
            if (is_dir($d)) {
                return $d;
            }
        }
        throw new HttpError(404, 'integration files are not on this server (update the server package)');
    }

    /** Address written into the files: ?server=, else the address this request came to. */
    public static function server(): string
    {
        $s = rtrim(trim((string)($_GET['server'] ?? '')), '/');
        if ($s !== '') {
            if (!preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $s)) {
                throw new HttpError(400, 'server must be an http(s) address, e.g. https://task.example.com');
            }
            return $s;
        }
        return rtrim(Http::$baseUrl, '/');
    }

    /** Browser page with the download links (JSON for ?format=json or Accept: application/json). */
    public static function index(): never
    {
        $l = self::list();
        if (($_GET['format'] ?? '') === 'json' || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            Http::json($l);
        }
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($l['files'] as $f) {
            $rows .= '<li><a href="' . $h($f['url']) . '">' . $h($f['title']) . '</a> <small dir="ltr">' . $h($f['name']) . '</small></li>';
        }
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'");
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>افزونه‌های TaskMAN</title><style>body{font-family:Tahoma,sans-serif;max-width:640px;margin:32px auto;padding:0 16px;'
            . 'background:#eef3f1;color:#1d2b27}.c{background:#fff;border-radius:12px;padding:20px 24px;box-shadow:0 2px 10px #0001}'
            . 'li{margin:10px 0}code,input{direction:ltr}input{width:100%;padding:8px;box-sizing:border-box}small{color:#6b7b77}</style></head>'
            . '<body><div class="c"><h2>افزونه‌ها، کانکتورها و اسکیل‌های TaskMAN</h2>'
            . '<p>همهٔ فایل‌ها با آدرس این سرور ساخته می‌شوند: <code>' . $h($l['server']) . '</code><br>MCP: <code>' . $h($l['mcp_url']) . '</code></p>'
            . '<ul>' . $rows . '</ul>'
            . '<form method="get"><label>آدرس دیگر (مثلاً رله یا دامنهٔ دیگر):</label><input name="server" placeholder="https://…" value="'
            . $h($_GET['server'] ?? '') . '"><br><br><button>ساخت با این آدرس</button></form>'
            . '<p><small>کلید ایجنت (توکن) داخل فایل‌ها نیست؛ هنگام نصب پرسیده می‌شود.</small></p></div></body></html>';
        exit;
    }

    public static function list(): array
    {
        $server = self::server();
        $q = isset($_GET['server']) ? '?server=' . rawurlencode($server) : '';
        $out = [];
        foreach (self::FILES as $name => $f) {
            $out[] = ['name' => $name, 'title' => $f['title'], 'version' => ClientVersion::of($name),
                'url' => rtrim(Http::$baseUrl, '/') . '/api/integrations/' . $name . $q];
        }
        $out[] = ['name' => 'TaskMAN-Storage.exe', 'title' => 'برنامهٔ ذخیره‌سازی روی کامپیوتر (ویندوز)',
            'url' => rtrim(Http::$baseUrl, '/') . '/downloads/TaskMAN-Storage.exe'];
        return ['server' => $server, 'mcp_url' => $server . '/mcp', 'files' => $out];
    }

    public static function download(string $name): never
    {
        if ($name === 'claude-desktop.js') {
            $path = self::root() . '/claude-desktop-extension/server/index.js';
            if (!is_file($path)) {
                throw new HttpError(404, 'missing on server: claude-desktop-extension');
            }
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: no-store');
            echo self::fill((string)file_get_contents($path), self::server(), 'claude-desktop.mcpb');
            exit;
        }
        $f = self::FILES[$name] ?? throw new HttpError(404, 'unknown integration: ' . $name);
        $root = self::root();
        $server = self::server();
        if (isset($f['file'])) {
            $path = $root . '/' . $f['file'];
            if (!is_file($path)) {
                throw new HttpError(404, 'missing on server: ' . $f['file']);
            }
            header('Content-Type: ' . $f['type'] . '; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            echo self::fill((string)file_get_contents($path), $server, $name);
            exit;
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new HttpError(501, 'the PHP zip extension is not enabled on this host');
        }
        $dir = $root . '/' . $f['dir'];
        if (!is_dir($dir)) {
            throw new HttpError(404, 'missing on server: ' . $f['dir']);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tmi');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr((string)$file, strlen($dir) + 1));
            if (preg_match('#(^|/)(node_modules|\.git)/|(^|/)(token\.txt|config\.json|runner\.log)$#', $rel)) {
                continue;
            }
            $data = (string)file_get_contents((string)$file);
            if ($name === 'claude-desktop.mcpb' && $rel === 'manifest.json') {
                $m = json_decode($data, true);
                $m['user_config']['server_url']['default'] = $server;
                $data = json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (preg_match('/\.(md|json|js|ps1|txt|example)$/', $rel)) {
                $data = self::fill($data, $server, $name);
            }
            $zip->addFromString(($f['prefix'] ?? '') . $rel, $data);
        }
        $zip->close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    private static function fill(string $text, string $server, string $name = ''): string
    {
        return str_replace([self::PLACEHOLDER, ClientVersion::PLACEHOLDER], [$server, ClientVersion::of($name)], $text);
    }

    /** Template files of every integration: name => [relative path => absolute path] (for ClientVersion). */
    public static function sources(): array
    {
        $root = self::root();
        $out = [];
        foreach (self::FILES as $name => $f) {
            $files = [];
            if (isset($f['file'])) {
                if (is_file($root . '/' . $f['file'])) {
                    $files[$f['file']] = $root . '/' . $f['file'];
                }
            } elseif (is_dir($root . '/' . $f['dir'])) {
                $dir = $root . '/' . $f['dir'];
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    $rel = str_replace('\\', '/', substr((string)$file, strlen($dir) + 1));
                    if (!preg_match('#(^|/)(node_modules|\.git)/|(^|/)(token\.txt|config\.json|runner\.log)$#', $rel)) {
                        $files[$rel] = (string)$file;
                    }
                }
                ksort($files);
            }
            $out[$name] = $files;
        }
        return $out;
    }
}
