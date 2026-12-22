<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Android app updates. The app follows its server: it offers an update when the APK published for this server's
 * version has a higher build than its own.
 *  1. The server package carries public/downloads/TaskMAN.apk and version.json ({"version", "build", "notes", "sha256"}):
 *     the app downloads from its own server first.
 *  2. When the server has no APK for its own version (or an older one), the APK of the same version is taken from the
 *     public GitHub release (ServerUpdate::releaseOf), checked with that release's SHA256SUMS.txt.
 * fallback_url is the GitHub copy when the server has its own: the app uses it if the download from the server fails.
 */
final class AppUpdate
{
    public static function info(): array
    {
        $dir = dirname(__DIR__) . '/public/downloads';
        $sv = ServerUpdate::current();
        $out = ['available' => false, 'server_version' => Guide::SERVER_VERSION, 'server_build' => $sv[3]];
        $v = is_file("$dir/version.json") ? json_decode((string)file_get_contents("$dir/version.json"), true) : null;
        $own = null;
        if (is_array($v) && is_file("$dir/TaskMAN.apk")) {
            $own = ['version' => (string)($v['version'] ?? ''), 'build' => (int)($v['build'] ?? 0),
                'notes' => (string)($v['notes'] ?? ''), 'size' => (int)filesize("$dir/TaskMAN.apk"),
                'sha256' => (string)($v['sha256'] ?? hash_file('sha256', "$dir/TaskMAN.apk")),
                'apk_url' => Http::$baseUrl . '/downloads/TaskMAN.apk', 'source' => 'server'];
        }
        $gh = null;
        $ownIsCurrent = $own && ($sv[3] === null || $own['build'] >= $sv[3]);
        if (!$ownIsCurrent || self::wantFallback()) {
            $gh = self::fromGithub();
        }
        if ($own && ($ownIsCurrent || !$gh || $gh['build'] <= $own['build'])) {
            $out = ['available' => true] + $own + $out;
            if ($gh && $gh['build'] >= $own['build']) {
                $out['fallback_url'] = $gh['apk_url'];
                $out['fallback_sha256'] = $gh['sha256'];
            }
            return $out;
        }
        if ($gh) {
            return ['available' => true] + $gh + $out;
        }
        return $out;
    }

    /** GitHub lookups only when the network allows them (config 'update_check' => false turns them off). */
    private static function wantFallback(): bool
    {
        try {
            return Config::get('update_check') !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function fromGithub(): ?array
    {
        if (!self::wantFallback()) {
            return null;
        }
        $rel = ServerUpdate::releaseOf(Guide::SERVER_VERSION);
        $apk = $rel['assets']['apk'] ?? null;
        if (!$apk || ($rel['v'][3] ?? null) === null) {
            return null;
        }
        return ['version' => "{$rel['v'][0]}.{$rel['v'][1]}.{$rel['v'][2]}", 'build' => (int)$rel['v'][3],
            'notes' => mb_substr((string)$rel['notes'], 0, 3000), 'size' => (int)$apk['size'],
            'sha256' => (string)($rel['sums'][$apk['name']] ?? ''), 'apk_url' => $apk['url'], 'source' => 'github'];
    }
}
