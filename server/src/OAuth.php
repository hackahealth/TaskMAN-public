<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * OAuth 2.1 authorization server for MCP connectors (Gemini, claude.ai, ChatGPT, ...):
 *  - metadata:  /.well-known/oauth-protected-resource, /.well-known/oauth-authorization-server
 *  - dynamic client registration (RFC 7591): POST /oauth/register
 *  - authorization code + PKCE (S256): GET/POST /oauth/authorize (login + consent page)
 *  - token endpoint: POST /oauth/token (authorization_code, refresh_token)
 * Every connection becomes an agent with its own revocable token (visible in the app's AI page).
 */
final class OAuth
{
    private const CODE_TTL_MS = 5 * 60 * 1000;
    private const ACCESS_TTL_MS = 30 * 24 * 3600 * 1000;

    public static function protectedResource(string $base): array
    {
        return [
            'resource' => $base . '/mcp',
            'authorization_servers' => [$base],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ['taskman'],
            'resource_name' => 'TaskMAN',
        ];
    }

    public static function serverMetadata(string $base): array
    {
        return [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => ['taskman'],
        ];
    }

    // ---------------- client registration ----------------

    public static function register(array $b): array
    {
        $uris = $b['redirect_uris'] ?? [];
        if (!is_array($uris) || !$uris) {
            throw new OAuthError('invalid_redirect_uri', 'redirect_uris required');
        }
        foreach ($uris as $u) {
            if (!is_string($u) || !self::redirectAllowed($u)) {
                throw new OAuthError('invalid_redirect_uri', 'redirect URIs must be https (or http on localhost)');
            }
        }
        $name = mb_substr(trim((string)($b['client_name'] ?? '')) ?: 'AI connector', 0, 64);
        $id = 'tm_' . bin2hex(random_bytes(12));
        $secret = null;
        $method = (string)($b['token_endpoint_auth_method'] ?? 'none');
        if ($method !== 'none') {
            $secret = bin2hex(random_bytes(24));
            $method = $method === 'client_secret_basic' ? 'client_secret_basic' : 'client_secret_post';
        }
        $now = Auth::now();
        Db::pdo()->prepare('INSERT INTO oauth_clients (client_id, secret_hash, name, redirect_uris, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $secret ? hash('sha256', $secret) : null, $name, json_encode(array_values($uris)), $now]);
        $out = [
            'client_id' => $id,
            'client_id_issued_at' => intdiv($now, 1000),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
        ];
        if ($secret) {
            $out['client_secret'] = $secret;
            $out['client_secret_expires_at'] = 0;
        }
        return $out;
    }

    /** Manually created client (for connectors that ask for a client ID + secret). Any https redirect. */
    public static function createManualClient(Actor $a, array $b): array
    {
        $a->require('admin');
        $name = mb_substr(trim((string)($b['name'] ?? '')) ?: 'AI connector', 0, 64);
        $id = 'tm_' . bin2hex(random_bytes(12));
        $secret = bin2hex(random_bytes(24));
        Db::pdo()->prepare('INSERT INTO oauth_clients (client_id, secret_hash, name, redirect_uris, user_id, created_at)
                            VALUES (?, ?, ?, NULL, ?, ?)')
            ->execute([$id, hash('sha256', $secret), $name, $a->userId, Auth::now()]);
        History::log($a, null, null, 'agent_token', "OAuth client: $name");
        return ['client_id' => $id, 'client_secret' => $secret, 'name' => $name];
    }

    private static function redirectAllowed(string $u): bool
    {
        $p = parse_url($u);
        if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['fragment'])) {
            return false;
        }
        if ($p['scheme'] === 'https') {
            return true;
        }
        return $p['scheme'] === 'http' && in_array($p['host'], ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private static function client(string $id): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM oauth_clients WHERE client_id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    private static function redirectValid(array $client, string $uri): bool
    {
        if ($client['redirect_uris'] === null) {
            return self::redirectAllowed($uri) && str_starts_with($uri, 'https://');
        }
        return in_array($uri, json_decode((string)$client['redirect_uris'], true) ?: [], true);
    }

    // ---------------- authorization (login + consent page) ----------------

    public static function authorize(string $base): never
    {
        $in = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
        $clientId = (string)($in['client_id'] ?? '');
        $redirect = (string)($in['redirect_uri'] ?? '');
        $client = $clientId !== '' ? self::client($clientId) : null;
        if (!$client) {
            self::page('خطا', '<p class="bad">این برنامه شناخته‌شده نیست (client_id نامعتبر).</p>');
        }
        if ($redirect === '') {
            $list = $client['redirect_uris'] ? json_decode($client['redirect_uris'], true) : [];
            $redirect = count($list) === 1 ? $list[0] : '';
        }
        if (!self::redirectValid($client, $redirect)) {
            self::page('خطا', '<p class="bad">آدرس بازگشت (redirect_uri) برای این برنامه مجاز نیست.</p>');
        }
        $state = (string)($in['state'] ?? '');
        if (($in['response_type'] ?? '') !== 'code') {
            self::bounce($redirect, ['error' => 'unsupported_response_type', 'state' => $state]);
        }
        $challenge = (string)($in['code_challenge'] ?? '');
        $method = (string)($in['code_challenge_method'] ?? 'S256');
        if ($challenge === '' && $client['secret_hash'] === null) {
            self::bounce($redirect, ['error' => 'invalid_request', 'error_description' => 'PKCE required', 'state' => $state]);
        }
        if ($challenge !== '' && $method !== 'S256') {
            self::bounce($redirect, ['error' => 'invalid_request', 'error_description' => 'only S256 is supported', 'state' => $state]);
        }

        $params = ['client_id' => $clientId, 'redirect_uri' => $redirect, 'state' => $state,
            'code_challenge' => $challenge, 'response_type' => 'code'];
        $csrf = hash_hmac('sha256', json_encode($params), Migrate::secret());
        $error = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
                self::page('خطا', '<p class="bad">درخواست نامعتبر؛ دوباره از برنامهٔ هوش مصنوعی شروع کنید.</p>');
            }
            if (($_POST['decision'] ?? '') === 'deny') {
                self::bounce($redirect, ['error' => 'access_denied', 'state' => $state]);
            }
            try {
                $uid = Auth::checkPassword((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
                [$owner, $member] = Members::principal($uid);
                $scopes = empty($_POST['write']) ? 'read' : 'read,write';
                $code = bin2hex(random_bytes(32));
                Db::pdo()->prepare('INSERT INTO oauth_codes (code_hash, client_id, user_id, member_id, redirect_uri, code_challenge, scopes, expires_at)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([hash('sha256', $code), $clientId, $owner, $member, $redirect, $challenge, $scopes,
                        Auth::now() + self::CODE_TTL_MS]);
                self::bounce($redirect, ['code' => $code, 'state' => $state]);
            } catch (HttpError $e) {
                $error = $e->status === 429 ? 'تعداد تلاش‌های ناموفق زیاد بود؛ ۱۵ دقیقهٔ دیگر امتحان کنید.' : 'نام کاربری یا رمز عبور اشتباه است.';
            }
        }

        $host = (string)parse_url($redirect, PHP_URL_HOST);
        $hidden = '';
        foreach ($params + ['csrf' => $csrf] as $k => $v) {
            $hidden .= '<input type="hidden" name="' . self::h($k) . '" value="' . self::h((string)$v) . '">';
        }
        self::page('اتصال به TaskMAN',
            '<p><b>' . self::h($client['name']) . '</b> می‌خواهد به پروژه‌ها، تسک‌ها و حافظهٔ TaskMAN شما دسترسی داشته باشد.</p>'
            . '<p class="note">بعد از تأیید به <span class="ltr">' . self::h($host) . '</span> برمی‌گردید. '
            . 'این اتصال را هر وقت بخواهید از بخش «هوش مصنوعی» در اپ باطل کنید.</p>'
            . ($error ? '<p class="bad">' . self::h($error) . '</p>' : '')
            . '<form method="post">' . $hidden
            . '<label>نام کاربری</label><input name="username" autocomplete="username" required autofocus>'
            . '<label>رمز عبور</label><input type="password" name="password" autocomplete="current-password" required>'
            . '<label class="chk"><input type="checkbox" name="write" value="1" checked> اجازهٔ تغییر (ساخت و ویرایش تسک، حافظه، فایل)</label>'
            . '<button type="submit" name="decision" value="allow">ورود و اجازه</button> '
            . '<button type="submit" name="decision" value="deny" class="sec" formnovalidate>رد</button>'
            . '</form>');
    }

    private static function bounce(string $redirect, array $q): never
    {
        $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
        header('Location: ' . $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($q));
        exit;
    }

    // ---------------- token endpoint ----------------

    public static function token(): array
    {
        $in = $_POST;
        if (!$in) {
            $raw = json_decode(file_get_contents('php://input') ?: '', true);
            $in = is_array($raw) ? $raw : [];
        }
        // client authentication: basic header or post body
        $clientId = (string)($in['client_id'] ?? '');
        $secret = (string)($in['client_secret'] ?? '');
        $basic = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Basic\s+(.+)$/i', $basic, $m)) {
            [$bid, $bsec] = array_pad(explode(':', (string)base64_decode($m[1]), 2), 2, '');
            $clientId = urldecode($bid);
            $secret = urldecode($bsec);
        }
        $client = $clientId !== '' ? self::client($clientId) : null;
        if (!$client) {
            throw new OAuthError('invalid_client', 'unknown client', 401);
        }
        if ($client['secret_hash'] !== null && !hash_equals($client['secret_hash'], hash('sha256', $secret))) {
            throw new OAuthError('invalid_client', 'bad client secret', 401);
        }

        $grant = (string)($in['grant_type'] ?? '');
        $pdo = Db::pdo();
        if ($grant === 'authorization_code') {
            $st = $pdo->prepare('SELECT * FROM oauth_codes WHERE code_hash = ?');
            $st->execute([hash('sha256', (string)($in['code'] ?? ''))]);
            $c = $st->fetch();
            $pdo->prepare('DELETE FROM oauth_codes WHERE code_hash = ? OR expires_at < ?')
                ->execute([hash('sha256', (string)($in['code'] ?? '')), Auth::now()]);
            if (!$c || (int)$c['expires_at'] < Auth::now() || $c['client_id'] !== $clientId) {
                throw new OAuthError('invalid_grant', 'code invalid or expired');
            }
            if (isset($in['redirect_uri']) && $in['redirect_uri'] !== $c['redirect_uri']) {
                throw new OAuthError('invalid_grant', 'redirect_uri mismatch');
            }
            if ($c['code_challenge'] !== '') {
                $verifier = (string)($in['code_verifier'] ?? '');
                $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
                if ($verifier === '' || !hash_equals($c['code_challenge'], $calc)) {
                    throw new OAuthError('invalid_grant', 'PKCE verification failed');
                }
            }
            $uid = (int)$c['user_id'];
            $member = $c['member_id'] === null ? null : (int)$c['member_id'];
            $agentName = $client['name'];
            if ($member !== null) {
                $st = $pdo->prepare('SELECT username FROM users WHERE id = ?');
                $st->execute([$member]);
                $agentName = mb_substr($client['name'] . ' (' . $st->fetchColumn() . ')', 0, 64);
            }
            $agentId = Auth::agentId($uid, $agentName, self::kind($client['name']));
            return self::issue($uid, $agentId, $clientId, $c['scopes'], null, $member);
        }
        if ($grant === 'refresh_token') {
            $hash = hash('sha256', (string)($in['refresh_token'] ?? ''));
            $st = $pdo->prepare('SELECT * FROM oauth_refresh WHERE token_hash = ?');
            $st->execute([$hash]);
            $r = $st->fetch();
            if (!$r || $r['client_id'] !== $clientId) {
                throw new OAuthError('invalid_grant', 'refresh token invalid');
            }
            $pdo->prepare('DELETE FROM oauth_refresh WHERE token_hash = ?')->execute([$hash]);
            if ($r['access_id']) {
                $pdo->prepare('UPDATE api_tokens SET revoked = 1 WHERE id = ?')->execute([$r['access_id']]);
            }
            return self::issue((int)$r['user_id'], (int)$r['agent_id'], $clientId, $r['scopes'], null,
                $r['member_id'] === null ? null : (int)$r['member_id']);
        }
        throw new OAuthError('unsupported_grant_type', 'use authorization_code or refresh_token');
    }

    private static function issue(int $uid, int $agentId, string $clientId, string $scopes, ?array $pids, ?int $member = null): array
    {
        $now = Auth::now();
        $accessId = 0;
        $access = Auth::issueToken($uid, $agentId, 'OAuth', explode(',', $scopes), $pids, $now + self::ACCESS_TTL_MS, $accessId);
        if ($member !== null) {
            Db::pdo()->prepare('UPDATE api_tokens SET member_id = ? WHERE id = ?')->execute([$member, $accessId]);
        }
        $refresh = bin2hex(random_bytes(32));
        Db::pdo()->prepare('INSERT INTO oauth_refresh (token_hash, client_id, user_id, agent_id, member_id, scopes, access_id, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $refresh), $clientId, $uid, $agentId, $member, $scopes, $accessId, $now]);
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => intdiv(self::ACCESS_TTL_MS, 1000),
            'refresh_token' => $refresh,
            'scope' => 'taskman',
        ];
    }

    private static function kind(string $name): string
    {
        $n = strtolower($name);
        return match (true) {
            str_contains($n, 'claude') => 'claude',
            str_contains($n, 'gemini') || str_contains($n, 'google') => 'gemini',
            str_contains($n, 'gpt') || str_contains($n, 'openai') => 'gpt',
            default => 'other',
        };
    }

    // ---------------- html ----------------

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private static function page(string $title, string $body): never
    {
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' https: http://localhost:* http://127.0.0.1:*");
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>TaskMAN</title><style>body{font-family:Tahoma,sans-serif;background:#eef3f1;margin:0;padding:24px 16px;color:#1d2b27}'
            . '.box{max-width:440px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 4px 18px #0001}'
            . 'h1{font-size:20px;color:#2E6B5E;margin:0 0 12px}label{display:block;margin:12px 0 4px;font-size:14px}'
            . 'input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #c9d6d2;border-radius:8px;font-size:15px;direction:ltr}'
            . '.chk{display:flex;gap:8px;align-items:center}.chk input{width:auto}'
            . 'button{margin-top:18px;background:#2E6B5E;color:#fff;border:0;border-radius:8px;padding:12px 20px;font-size:15px;cursor:pointer}'
            . 'button.sec{background:#e5ecea;color:#1d2b27}.bad{color:#b3261e}.note{background:#f6f9f8;border-radius:8px;padding:10px;font-size:13px;line-height:1.8}'
            . '.ltr{direction:ltr;unicode-bidi:embed;font-family:monospace}</style></head><body><div class="box"><h1>'
            . self::h($title) . '</h1>' . $body . '</div></body></html>';
        exit;
    }
}
