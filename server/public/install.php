<?php

declare(strict_types=1);
/**
 * TaskMAN web installer.
 * Asks only for MySQL details, then: checks requirements, creates tables, writes config.php,
 * creates the admin account (random password, shown once) and locks itself.
 */

ini_set('display_errors', '0');
$root = dirname(__DIR__);
$configFile = $root . '/config.php';
$lockFile = $root . '/storage/installed.lock';
$schemaFile = $root . '/sql/schema.sql';

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/**
 * Where uploaded files live. Preferred: outside the website root (not reachable from the web at all).
 * Fallback: a folder with a random name inside storage/ (protected by .htaccess and unguessable).
 */
function chooseStorage(string $root): string
{
    $outside = dirname($root) . '/taskman_data_' . bin2hex(random_bytes(6));
    if (is_writable(dirname($root)) && @mkdir($outside, 0750, true)) {
        return $outside;
    }
    $inside = $root . '/storage/data_' . bin2hex(random_bytes(16));
    if (!@mkdir($inside, 0750, true) && !is_dir($inside)) {
        throw new RuntimeException('ساخت پوشهٔ ذخیرهٔ فایل‌ها ممکن نشد؛ دسترسی پوشهٔ storage را ۷۵۵ کنید.');
    }
    return $inside;
}

/** True when private files are reachable from the web (host ignores .htaccess). */
function htaccessIgnored(string $base): bool
{
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true], 'ssl' => ['verify_peer' => false]]);
    $r = @file_get_contents($base . '/sql/schema.sql', false, $ctx);
    return is_string($r) && str_contains($r, 'CREATE TABLE');
}

function baseUrl(): string
{
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $dir = rtrim(preg_replace('#/(public/)?install\.php$#', '', $uri) ?? '', '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

function page(string $title, string $body): never
{
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>نصب TaskMAN</title><style>'
        . 'body{font-family:Tahoma,Vazirmatn,sans-serif;background:#eef3f1;margin:0;padding:24px 16px;color:#1d2b27}'
        . '.box{max-width:560px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 4px 18px #0001}'
        . 'h1{font-size:20px;margin:0 0 16px;color:#2E6B5E}label{display:block;margin:12px 0 4px;font-size:14px}'
        . 'input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #c9d6d2;border-radius:8px;font-size:15px;direction:ltr}'
        . 'button,.btn{display:inline-block;margin-top:18px;background:#2E6B5E;color:#fff;border:0;border-radius:8px;padding:12px 20px;font-size:15px;cursor:pointer;text-decoration:none}'
        . '.ok{color:#1b7a3d}.bad{color:#b3261e}.note{background:#f6f9f8;border-radius:8px;padding:12px;font-size:13px;line-height:1.9}'
        . 'code,.ltr{direction:ltr;unicode-bidi:embed;font-family:monospace;background:#f1f4f3;padding:2px 6px;border-radius:4px}'
        . 'table{width:100%;border-collapse:collapse;font-size:14px}td{padding:6px 4px;border-bottom:1px solid #eee}'
        . '.cred{font-size:17px;font-weight:bold}</style></head><body><div class="box"><h1>' . h($title) . '</h1>'
        . $body . '</div></body></html>';
    exit;
}

// ---------- already installed: behave as if this file did not exist ----------
if (is_file($lockFile) || is_file($configFile)) {
    @unlink(__FILE__);
    http_response_code(404);
    exit;
}

// ---------- requirements ----------
$checks = [
    'PHP نسخهٔ ۸.۱ یا بالاتر (فعلی: ' . PHP_VERSION . ')' => version_compare(PHP_VERSION, '8.1.0', '>='),
    'افزونهٔ pdo_mysql' => extension_loaded('pdo_mysql'),
    'افزونهٔ mbstring' => extension_loaded('mbstring'),
    'افزونهٔ json' => extension_loaded('json'),
    'افزونهٔ ZIP (پیش‌نمایش Office و پشتیبان)' => extension_loaded('zip'),
    'افزونهٔ DOM (پیش‌نمایش Word)' => extension_loaded('dom'),
    'افزونهٔ cURL (اتصال مدل و ذخیره‌سازی)' => extension_loaded('curl'),
    'فایل sql/schema.sql' => is_file($schemaFile),
];
$checks['پوشهٔ storage قابل نوشتن'] = is_writable($root . '/storage');
$canWriteConfig = is_writable($root) || (is_file($configFile) && is_writable($configFile));
$checks['امکان ساخت config.php'] = $canWriteConfig;

$rows = '';
$fatal = false;
foreach ($checks as $label => $ok) {
    $rows .= '<tr><td>' . h($label) . '</td><td class="' . ($ok ? 'ok">✔' : 'bad">✘') . '</td></tr>';
    if (!$ok && $label !== 'امکان ساخت config.php') {
        $fatal = true;
    }
}
if ($fatal) {
    page('پیش‌نیازها کامل نیست', '<table>' . $rows . '</table><p class="note">از پنل هاست (Select PHP Version) نسخهٔ PHP را ۸.۱ یا بالاتر کنید '
        . 'و افزونه‌های لازم را فعال کنید. دسترسی پوشهٔ <code>storage</code> را ۷۵۵ بگذارید. بعد این صفحه را دوباره باز کنید.</p>');
}

// ---------- form ----------
$err = '';
$v = ['url' => baseUrl(), 'host' => 'localhost', 'port' => '3306', 'name' => '', 'user' => '', 'pass' => ''];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach ($v as $k => $_) {
        $v[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $v['pass'] = (string)($_POST['pass'] ?? '');
    try {
        $v['url'] = rtrim($v['url'], '/');
        if (!preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $v['url'])) {
            throw new RuntimeException('آدرس سرور را کامل وارد کنید، مثلاً https://task.example.com');
        }
        if ($v['name'] === '' || $v['user'] === '') {
            throw new RuntimeException('نام دیتابیس و نام کاربری دیتابیس را وارد کنید.');
        }
        $dsnNoDb = "mysql:host={$v['host']};port=" . (int)$v['port'] . ';charset=utf8mb4';
        $dsn = $dsnNoDb . ';dbname=' . $v['name'];
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10];
        try {
            $pdo = new PDO($dsn, $v['user'], $v['pass'], $opts);
        } catch (PDOException $e) {
            // The database may not exist yet: try to create it (works when the user has the privilege).
            try {
                $tmp = new PDO($dsnNoDb, $v['user'], $v['pass'], $opts);
                $tmp->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $v['name']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $pdo = new PDO($dsn, $v['user'], $v['pass'], $opts);
            } catch (PDOException) {
                throw new RuntimeException('اتصال به دیتابیس ممکن نشد: ' . $e->getMessage());
            }
        }

        // tables
        $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($schemaFile)) ?? '';
        foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
            $pdo->exec($stmt);
        }

        // admin account (only when there is no user yet)
        $adminUser = null;
        $adminPass = null;
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
            $adminUser = 'admin';
            $adminPass = substr(strtr(base64_encode(random_bytes(12)), '+/=', 'xyz'), 0, 14);
            $pdo->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)')
                ->execute([$adminUser, password_hash($adminPass, PASSWORD_DEFAULT), (int)(microtime(true) * 1000)]);
        }

        // private storage for uploads + versioned files
        $storage = chooseStorage($root);
        @file_put_contents($storage . '/.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents($storage . '/index.html', '');

        // config.php
        $config = "<?php\n// Generated by install.php on " . date('Y-m-d H:i') . "\nreturn " . var_export([
            'db' => ['dsn' => $dsn, 'user' => $v['user'], 'pass' => $v['pass']],
            'public_url' => $v['url'],
            'storage_dir' => $storage,
            'max_upload_mb' => 100,
            'setup_key' => '',
        ], true) . ";\n";
        $wroteConfig = @file_put_contents($configFile, $config) !== false;
        @chmod($configFile, 0640);

        @file_put_contents($lockFile, date('c'));
        $deleted = @unlink(__FILE__);

        $base = $v['url'];
        $body = '<p class="ok">✔ نصب با موفقیت انجام شد.</p>';
        if (htaccessIgnored($base)) {
            $body .= '<p class="bad">⚠ هاست شما فایل‌های .htaccess را اجرا نمی‌کند. در پنل هاست، Document Root این دامنه را '
                . 'روی پوشهٔ <code>public</code> تنظیم کنید تا فایل‌های داخلی از وب دیده نشوند.</p>';
        }
        if ($adminPass !== null) {
            $body .= '<div class="note">اطلاعات ورود شما (<b>همین حالا جایی ذخیره کنید</b>؛ دوباره نمایش داده نمی‌شود):<br>'
                . 'نام کاربری: <span class="ltr cred">' . h($adminUser) . '</span><br>'
                . 'رمز عبور: <span class="ltr cred">' . h($adminPass) . '</span></div>';
        } else {
            $body .= '<div class="note">کاربر از قبل وجود داشت؛ با همان نام کاربری و رمز قبلی وارد شوید.</div>';
        }
        if (!$wroteConfig) {
            $body .= '<p class="bad">ساخت خودکار config.php ممکن نشد. این متن را در فایل <code>config.php</code> (کنار پوشهٔ public) ذخیره کنید:</p>'
                . '<textarea style="width:100%;height:180px;direction:ltr">' . h($config) . '</textarea>';
        }
        $body .= '<table>'
            . '<tr><td>وب‌اپ</td><td class="ltr"><a href="' . h($base) . '/app/">' . h($base) . '/app/</a></td></tr>'
            . '<tr><td>آدرس سرور در اپ اندروید</td><td class="ltr">' . h($base) . '</td></tr>'
            . '<tr><td>MCP</td><td class="ltr">' . h($base) . '/mcp</td></tr>'
            . '<tr><td>API</td><td class="ltr">' . h($base) . '/api/openapi.json</td></tr>'
            . '<tr><td>افزونه‌ها، کانکتورها و اسکیل‌ها (با همین آدرس)</td><td class="ltr"><a href="' . h($base) . '/api/integrations">'
            . h($base) . '/api/integrations</a></td></tr></table>';
        if (!$deleted) {
            $body .= '<p class="note">برای امنیت بیشتر فایل <code>public/install.php</code> را از هاست حذف کنید (نصب دوباره هم قفل شده است).</p>';
        }
        $body .= '<a class="btn" href="' . h($base) . '/app/">ورود به TaskMAN</a>';
        page('نصب کامل شد', $body);
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

$f = fn (string $k, string $label, string $type = 'text', string $hint = '') =>
    '<label>' . h($label) . ($hint ? ' <small style="color:#6b7b77">' . h($hint) . '</small>' : '') . '</label>'
    . '<input type="' . $type . '" name="' . $k . '" value="' . h($v[$k]) . '"' . (in_array($k, ['url', 'name', 'user'], true) ? ' required' : '') . ($k === 'url' ? ' dir="ltr"' : '') . '>';

page(
    'نصب TaskMAN',
    '<table>' . $rows . '</table>'
    . ($err ? '<p class="bad">' . h($err) . '</p>' : '')
    . '<p class="note">در پنل هاست (cPanel / DirectAdmin ← MySQL Databases) یک دیتابیس و یک کاربر بسازید، '
    . 'کاربر را با همهٔ دسترسی‌ها به دیتابیس اضافه کنید و اطلاعاتش را این‌جا وارد کنید.</p>'
    . '<form method="post">'
    . $f('url', 'آدرس سرور TaskMAN', 'text', 'همان آدرسی که برنامه، کانکتورها و اسکیل‌ها به آن وصل می‌شوند، مثلاً https://task.example.com')
    . $f('name', 'نام دیتابیس', 'text', 'مثلاً myhost_taskman')
    . $f('user', 'نام کاربری دیتابیس')
    . $f('pass', 'رمز عبور دیتابیس', 'password')
    . $f('host', 'آدرس سرور دیتابیس', 'text', 'معمولاً localhost')
    . $f('port', 'پورت', 'text', 'معمولاً 3306')
    . '<button type="submit">نصب</button></form>'
);
