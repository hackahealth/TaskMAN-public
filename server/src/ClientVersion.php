<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Versions of TaskMAN's own connectors, extensions, skills and the relay (integrations/). Each file is stamped with
 * the version of its template when it is downloaded ({{TASKMAN_CLIENT_VERSION}}); the version is a hash of the
 * template, so any change to it makes earlier downloads "not the latest". Clients say what they are:
 *   header  X-TaskMAN-Client: claude-desktop.mcpb/<version>   (desktop extension, Gemini CLI, local runner, scripts)
 *   header  X-TaskMAN-Relay:  relay-worker.js/<version>       (the Cloudflare relay)
 *   tool argument "_client": "claude-skill.zip/<version>"      (skills and Gem instructions, through the model)
 * An old one keeps working; every answer then carries a warning so the model tells the user to update.
 */
final class ClientVersion
{
    public const PLACEHOLDER = '{{TASKMAN_CLIENT_VERSION}}';

    /** @var array<string,string>|null */
    private static ?array $current = null;
    private static array $toolClients = [];

    /** Latest version of every integration (name as in Integrations::FILES). */
    public static function all(): array
    {
        if (self::$current !== null) {
            return self::$current;
        }
        $out = [];
        try {
            foreach (Integrations::sources() as $name => $files) {
                $h = hash_init('sha256');
                foreach ($files as $rel => $abs) {
                    hash_update($h, $rel . "\0" . (string)@file_get_contents($abs) . "\0");
                }
                $out[$name] = substr(hash_final($h), 0, 10);
            }
        } catch (\Throwable) {
            $out = [];
        }
        return self::$current = $out;
    }

    public static function of(string $name): string
    {
        return self::all()[$name] ?? '';
    }

    /** A tool call carried "_client" (skills): remembered for this request. */
    public static function noteToolArg(mixed $v): void
    {
        if (is_string($v) && $v !== '') {
            self::$toolClients[] = $v;
        }
    }

    /** @return list<array{0:string,1:string}> [name, version] of the clients this request says it came through */
    private static function claimed(?Actor $a): array
    {
        $raw = [];
        foreach (['HTTP_X_TASKMAN_CLIENT', 'HTTP_X_TASKMAN_RELAY'] as $h) {
            foreach (explode(',', (string)($_SERVER[$h] ?? '')) as $p) {
                $raw[] = trim($p);
            }
        }
        $out = [];
        foreach (array_merge($raw, self::$toolClients) as $p) {
            if ($p === '' || !str_contains($p, '/')) {
                continue;
            }
            [$n, $v] = explode('/', $p, 2);
            $out[] = [trim($n), trim($v)];
        }
        $relaySecret = (string)($_SERVER['HTTP_X_TASKMAN_RELAY_SECRET'] ?? '');
        if ($relaySecret !== '' && ($_SERVER['HTTP_X_TASKMAN_RELAY'] ?? '') === '' && hash_equals(Migrate::relaySecret(), $relaySecret)) {
            $out[] = ['relay-worker.js', '']; // a relay from before versions were reported
        }
        if (!$out && $a !== null && $a->isAgent()) {
            // clients from before versions were reported
            if (($_SERVER['HTTP_USER_AGENT'] ?? '') === 'node' && !str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), '/mcp')) {
                $out[] = ['claude-desktop.mcpb', ''];
            } else {
                $st = Db::pdo()->prepare('SELECT client_info FROM agents WHERE id = ?');
                $st->execute([$a->agentId]);
                if (str_contains(strtolower((string)$st->fetchColumn()), 'gemini-cli')) {
                    $out[] = ['gemini-cli-extension.zip', ''];
                }
            }
        }
        return $out;
    }

    /** Warning for old clients, or null when everything is the latest (or unknown). */
    public static function warning(?Actor $a): ?string
    {
        $old = [];
        foreach (self::claimed($a) as [$name, $ver]) {
            $cur = self::of($name);
            if ($cur === '' || $ver === self::PLACEHOLDER || $ver === $cur) {
                continue; // unknown name, a copy straight from the source, or the latest
            }
            $old[$name] = $ver === '' ? 'old' : $ver;
        }
        if (!$old) {
            return null;
        }
        $list = implode(', ', array_map(fn($n, $v) => "$n ($v, latest " . self::of($n) . ')', array_keys($old), $old));
        return 'OUTDATED TaskMAN client: ' . $list . '. It still works, but tell the user (in Persian) to install the latest '
            . 'version from ' . rtrim(Http::$baseUrl, '/') . '/api/integrations — «نسخهٔ افزونه/اسکیل/کانکتور TaskMAN قدیمی است؛ '
            . 'از صفحهٔ افزونه‌ها نسخهٔ جدید را نصب کنید.»';
    }

    /** REST answers: add "_warning" (and an X-TaskMAN-Warning header) when the client is old. */
    public static function withWarning(?Actor $a, array $out): array
    {
        $w = self::warning($a);
        if ($w === null) {
            return $out;
        }
        header('X-TaskMAN-Warning: outdated-client');
        if (array_is_list($out)) {
            return $out;
        }
        return $out + ['_warning' => $w];
    }
}
