<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Sign-in for portal users (client / consultant people): e-mail + password, a one-time code by e-mail or SMS, or a
 * one-time sign-in link. Portal sessions live in their own table: they never open the app, the API or MCP.
 */
final class PortalAuth
{
    private const SESSION_MS = 30 * 24 * 3600 * 1000;
    private const IDLE_MS = 14 * 24 * 3600 * 1000;
    private const CODE_MS = 10 * 60 * 1000;
    private const LINK_MS = 30 * 60 * 1000;
    public const INVITE_MS = 7 * 24 * 3600 * 1000;
    private const MAX_FAILS = 8;
    private const FAIL_WINDOW_MS = 15 * 60 * 1000;

    private static function ip(): string
    {
        return substr(Http::$relayClientIp ?? (string)($_SERVER['REMOTE_ADDR'] ?? '0'), 0, 45);
    }

    private static function owner(): int
    {
        return (int)(Db::pdo()->query('SELECT MIN(id) FROM users WHERE owner_id IS NULL')->fetchColumn() ?: 0);
    }

    /** For the sign-in page: the company name and which sign-in ways are available. */
    public static function info(): array
    {
        $uid = self::owner();
        $c = (array)Settings::get($uid, 'portal');
        return ['title' => trim((string)($c['title'] ?? '')) ?: 'درگاه اسناد', 'email_codes' => Smtp::configured($uid),
            'sms_codes' => Smtp::smsConfigured($uid)];
    }

    private static function throttle(): void
    {
        $pdo = Db::pdo();
        $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([Auth::now() - self::FAIL_WINDOW_MS]);
        $c = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
        $c->execute([self::ip()]);
        if ((int)$c->fetchColumn() >= self::MAX_FAILS) {
            throw new HttpError(429, 'تلاش‌های زیاد؛ ۱۵ دقیقه بعد دوباره امتحان کنید.');
        }
    }

    private static function fail(string $msg): never
    {
        Db::pdo()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([self::ip(), Auth::now()]);
        usleep(400000);
        throw new HttpError(401, $msg);
    }

    private static function byEmail(string $email): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM portal_users WHERE email = ? AND disabled = 0');
        $st->execute([mb_strtolower(trim($email))]);
        return $st->fetch() ?: null;
    }

    private static function session(array $pu): array
    {
        $t = bin2hex(random_bytes(32));
        $now = Auth::now();
        $pdo = Db::pdo();
        $pdo->prepare('INSERT INTO portal_sessions (token_hash, portal_user_id, ip, created_at, last_used, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $t), $pu['id'], self::ip(), $now, $now, $now + self::SESSION_MS]);
        $pdo->prepare('UPDATE portal_users SET last_login = ? WHERE id = ?')->execute([$now, $pu['id']]);
        $pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([self::ip()]);
        Portal::log((int)$pu['user_id'], null, (int)$pu['id'], 'login');
        return ['session' => $t, 'name' => Portal::personName($pu), 'must_set_password' => $pu['password_hash'] === null];
    }

    public static function login(array $b): array
    {
        self::throttle();
        $pu = self::byEmail((string)($b['email'] ?? ''));
        if (!$pu || $pu['password_hash'] === null || !password_verify((string)($b['password'] ?? ''), $pu['password_hash'])) {
            self::fail('ایمیل یا رمز درست نیست.');
        }
        return self::session($pu);
    }

    private static function codeHash(int $puid, string $code): string
    {
        return hash_hmac('sha256', $puid . ':' . $code, Migrate::secret());
    }

    /** One-time code (6 digits) by e-mail (with a sign-in link) or SMS. Answers the same whether the address exists or not. */
    public static function requestCode(array $b): array
    {
        self::throttle();
        $channel = ($b['channel'] ?? 'email') === 'sms' ? 'sms' : 'email';
        $pu = self::byEmail((string)($b['email'] ?? ''));
        $out = ['sent' => true, 'channel' => $channel];
        if (!$pu) {
            usleep(300000);
            return $out;
        }
        $pdo = Db::pdo();
        $now = Auth::now();
        $st = $pdo->prepare('SELECT COUNT(*) FROM portal_codes WHERE portal_user_id = ? AND created_at > ? AND kind IN (\'code\', \'link\')');
        $st->execute([$pu['id'], $now - 3600 * 1000]);
        if ((int)$st->fetchColumn() >= 10) {
            throw new HttpError(429, 'کدهای زیادی خواسته‌اید؛ یک ساعت بعد دوباره امتحان کنید.');
        }
        $uid = (int)$pu['user_id'];
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $title = self::info()['title'];
        if ($channel === 'sms') {
            if (trim((string)$pu['phone']) === '' || !Smtp::smsConfigured($uid)) {
                throw new HttpError(400, 'ارسال پیامک برای این حساب ممکن نیست؛ از ایمیل یا رمز استفاده کنید.');
            }
            $err = Smtp::sms($uid, (string)$pu['phone'], "کد ورود $title: $code");
        } else {
            if (!Smtp::configured($uid)) {
                throw new HttpError(400, 'ارسال ایمیل فعلاً ممکن نیست؛ با رمز وارد شوید.');
            }
            $link = self::newKey($pu, 'link', self::LINK_MS);
            $url = Portal::url($uid) . '/#link=' . $link;
            $err = Smtp::send($uid, (string)$pu['email'], "کد ورود $title",
                "کد ورود شما: $code\n(تا ۱۰ دقیقه معتبر است)\n\nیا با این پیوند وارد شوید:\n$url\n",
                self::mailHtml($title, '<p>کد ورود شما:</p><p style="font-size:28px;letter-spacing:6px;font-weight:bold">' . $code
                    . '</p><p>تا ۱۰ دقیقه معتبر است.</p><p><a href="' . htmlspecialchars($url) . '">ورود با یک کلیک</a></p>'));
        }
        if ($err !== null) {
            error_log('TaskMAN portal code: ' . $err);
            throw new HttpError(502, 'ارسال کد انجام نشد؛ کمی بعد دوباره امتحان کنید.');
        }
        $pdo->prepare('INSERT INTO portal_codes (portal_user_id, kind, code_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$pu['id'], 'code', self::codeHash((int)$pu['id'], $code), $now + self::CODE_MS, $now]);
        return $out;
    }

    public static function verify(array $b): array
    {
        self::throttle();
        $pu = self::byEmail((string)($b['email'] ?? ''));
        $code = preg_replace('/\D/', '', strtr((string)($b['code'] ?? ''), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']));
        if (!$pu) {
            self::fail('کد درست نیست یا منقضی شده است.');
        }
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT * FROM portal_codes WHERE portal_user_id = ? AND kind = 'code' AND used_at IS NULL AND expires_at > ?
                              ORDER BY id DESC LIMIT 1");
        $st->execute([$pu['id'], Auth::now()]);
        $c = $st->fetch();
        if (!$c || (int)$c['tries'] >= 5 || !hash_equals($c['code_hash'], self::codeHash((int)$pu['id'], (string)$code))) {
            if ($c) {
                $pdo->prepare('UPDATE portal_codes SET tries = tries + 1 WHERE id = ?')->execute([$c['id']]);
            }
            self::fail('کد درست نیست یا منقضی شده است.');
        }
        $pdo->prepare('UPDATE portal_codes SET used_at = ? WHERE id = ?')->execute([Auth::now(), $c['id']]);
        return self::session($pu);
    }

    /** A one-time key (sign-in link or invitation). Returns the key; only its hash is stored. */
    public static function newKey(array $pu, string $kind, int $ttl): string
    {
        $k = bin2hex(random_bytes(24));
        $now = Auth::now();
        Db::pdo()->prepare('INSERT INTO portal_codes (portal_user_id, kind, code_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$pu['id'], $kind, hash('sha256', $k), $now + $ttl, $now]);
        return $k;
    }

    public static function useLink(array $b): array
    {
        self::throttle();
        $k = (string)($b['key'] ?? '');
        if (!preg_match('/^[a-f0-9]{48}$/', $k)) {
            self::fail('این پیوند معتبر نیست.');
        }
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT c.id AS code_id, u.* FROM portal_codes c JOIN portal_users u ON u.id = c.portal_user_id
                              WHERE c.code_hash = ? AND c.kind IN ('link', 'invite') AND c.used_at IS NULL AND c.expires_at > ?
                                AND u.disabled = 0");
        $st->execute([hash('sha256', $k), Auth::now()]);
        $r = $st->fetch();
        if (!$r) {
            self::fail('این پیوند معتبر نیست یا منقضی شده است.');
        }
        $pdo->prepare('UPDATE portal_codes SET used_at = ? WHERE id = ?')->execute([Auth::now(), $r['code_id']]);
        unset($r['code_id']);
        return self::session($r);
    }

    public static function logout(): array
    {
        $t = Http::bearer();
        if ($t !== null) {
            Db::pdo()->prepare('DELETE FROM portal_sessions WHERE token_hash = ?')->execute([hash('sha256', $t)]);
        }
        return ['ok' => true];
    }

    public static function setPassword(array $pu, array $b): array
    {
        $p = (string)($b['password'] ?? '');
        if (mb_strlen($p) < 10) {
            throw new HttpError(400, 'رمز باید دست‌کم ۱۰ حرف باشد.');
        }
        Db::pdo()->prepare('UPDATE portal_users SET password_hash = ? WHERE id = ?')->execute([password_hash($p, PASSWORD_DEFAULT), $pu['id']]);
        return ['ok' => true];
    }

    /** The signed-in portal user (row of portal_users). */
    public static function user(): array
    {
        $t = Http::bearer();
        if ($t === null) {
            throw new HttpError(401, 'لطفاً وارد شوید.');
        }
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT s.last_used, s.expires_at, u.* FROM portal_sessions s JOIN portal_users u ON u.id = s.portal_user_id
                              WHERE s.token_hash = ?');
        $st->execute([hash('sha256', $t)]);
        $r = $st->fetch();
        $now = Auth::now();
        if (!$r || (int)$r['disabled'] === 1 || (int)$r['expires_at'] < $now || (int)$r['last_used'] < $now - self::IDLE_MS) {
            if ($r) {
                $pdo->prepare('DELETE FROM portal_sessions WHERE token_hash = ?')->execute([hash('sha256', $t)]);
            }
            throw new HttpError(401, 'لطفاً دوباره وارد شوید.');
        }
        if ((int)$r['last_used'] < $now - 60000) {
            $pdo->prepare('UPDATE portal_sessions SET last_used = ? WHERE token_hash = ?')->execute([$now, hash('sha256', $t)]);
        }
        unset($r['last_used'], $r['expires_at']);
        return $r;
    }

    /** The user's access to a project (role, disciplines) or 403/404. */
    public static function access(array $pu, string $pid): array
    {
        $st = Db::pdo()->prepare('SELECT a.role, a.disciplines, a.sections, p.* FROM portal_access a JOIN projects p ON p.id = a.project_id
                                   WHERE a.portal_user_id = ? AND a.project_id = ? AND p.user_id = ? AND p.deleted = 0');
        $st->execute([$pu['id'], $pid, $pu['user_id']]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(404, 'پروژه پیدا نشد.');
        }
        $d = json_decode((string)($r['disciplines'] ?? ''), true);
        $r['disciplines'] = is_array($d) && $d ? array_values(array_map('strval', $d)) : null;
        return $r;
    }

    public static function mailHtml(string $title, string $body): string
    {
        return '<!doctype html><html lang="fa" dir="rtl"><body style="font-family:Tahoma,sans-serif;background:#f4f5f7;padding:24px">'
            . '<div style="max-width:560px;margin:auto;background:#fff;border-radius:12px;padding:24px;line-height:1.9">'
            . '<h2 style="margin-top:0">' . htmlspecialchars($title) . '</h2>' . $body . '</div></body></html>';
    }
}
