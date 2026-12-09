<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Android app updates from this server: the server package carries public/downloads/TaskMAN.apk and version.json
 * ({"version": "1.2.0", "build": 4, "notes": "…"}). The app compares the build with its own and offers the update.
 */
final class AppUpdate
{
    public static function info(): array
    {
        $dir = dirname(__DIR__) . '/public/downloads';
        $v = is_file("$dir/version.json") ? json_decode((string)file_get_contents("$dir/version.json"), true) : null;
        if (!is_array($v) || !is_file("$dir/TaskMAN.apk")) {
            return ['available' => false];
        }
        return ['available' => true, 'version' => (string)($v['version'] ?? ''), 'build' => (int)($v['build'] ?? 0),
            'notes' => (string)($v['notes'] ?? ''), 'size' => (int)filesize("$dir/TaskMAN.apk"),
            'sha256' => (string)($v['sha256'] ?? hash_file('sha256', "$dir/TaskMAN.apk")), 'apk_url' => Http::$baseUrl . '/downloads/TaskMAN.apk'];
    }
}
