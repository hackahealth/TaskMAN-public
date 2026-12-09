<?php
// Only for local testing with `php -S`: serve existing static files, route everything else to index.php.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = __DIR__ . $path;
$portalHost = str_starts_with(strtolower((string)($_SERVER['HTTP_HOST'] ?? '')), 'portal.');
if (!$portalHost && $path !== '/' && is_file($file)) {
    if (str_ends_with($file, '.wasm')) {
        header('Content-Type: application/wasm');
        readfile($file);
        return true;
    }
    return false;
}
if (!$portalHost && is_dir($file) && is_file(rtrim($file, '/') . '/index.html')) {
    readfile(rtrim($file, '/') . '/index.html');
    return true;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__ . '/index.php';
