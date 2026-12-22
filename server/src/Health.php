<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * System health for the owner/admin: GET /api/health → {checks:[{id,label,status:ok|warn|error,detail,at}], summary}.
 * Every check is cheap and bounded (bot webhook info: 5 s timeout); a failing check never breaks the page.
 */
final class Health
{
    public const REQUIRED_EXT = ['pdo_mysql', 'mbstring', 'curl', 'openssl', 'json', 'zip', 'fileinfo'];
    public const OPTIONAL_EXT = ['intl', 'gd', 'sodium'];

    public static function allowed(Actor $a): bool
    {
        return $a->isAdmin() || ($a->isAgent() && $a->can('admin') && $a->projectIds === null);
    }

    public static function report(Actor $a): array
    {
        if (!self::allowed($a)) {
            throw new HttpError(403, 'only the workspace owner or an admin can see system health');
        }
        $owner = $a->userId;
        $checks = [];
        foreach (['cron', 'bots', 'mail', 'storages', 'reminders', 'schema', 'php', 'disk', 'errors', 'app', 'update', 'gcal'] as $fn) {
            try {
                foreach (self::$fn($owner) as $c) {
                    $checks[] = $c;
                }
            } catch (\Throwable $e) {
                $checks[] = self::c($fn, $fn, 'error', 'بررسی ناموفق: ' . $e->getMessage());
            }
        }
        $sum = ['ok' => 0, 'warn' => 0, 'error' => 0];
        foreach ($checks as $c) {
            $sum[$c['status']]++;
        }
        return ['checks' => $checks, 'summary' => $sum, 'status' => $sum['error'] ? 'error' : ($sum['warn'] ? 'warn' : 'ok'),
            'at' => Auth::now()];
    }

    private static function c(string $id, string $label, string $status, string $detail, ?int $at = null, array $extra = []): array
    {
        return ['id' => $id, 'label' => $label, 'status' => $status, 'detail' => $detail, 'at' => $at] + $extra;
    }

    private static function ago(?int $ms): string
    {
        if (!$ms) {
            return 'هرگز';
        }
        $m = intdiv(max(0, Auth::now() - $ms), 60000);
        if ($m < 1) {
            return 'همین حالا';
        }
        if ($m < 60) {
            return Jalali::digits((string)$m) . ' دقیقه پیش';
        }
        if ($m < 2880) {
            return Jalali::digits((string)intdiv($m, 60)) . ' ساعت پیش';
        }
        return Jalali::digits((string)intdiv($m, 1440)) . ' روز پیش';
    }

    private static function meta(string $k): ?string
    {
        $st = Db::pdo()->prepare('SELECT v FROM meta WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    private static function cron(int $owner): array
    {
        $last = (int)(self::meta('cron_last') ?? 0) ?: null;
        $age = $last ? Auth::now() - $last : PHP_INT_MAX;
        $status = $age < 15 * 60000 ? 'ok' : ($age < 2 * 3600000 ? 'warn' : 'error');
        return [self::c('cron', 'کارهای زمان‌بندی‌شده (cron)', $status, 'آخرین اجرا: ' . self::ago($last)
            . ($status !== 'ok' ? ' — خط cron را در هاست هر ۵ دقیقه تنظیم کنید: ' . Http::$baseUrl . '/api/cron?key=…' : ''), $last)];
    }

    private static function bots(int $owner): array
    {
        $out = [];
        foreach (Bot::PLATFORMS as $p) {
            $label = $p === 'bale' ? 'ربات بله' : 'ربات تلگرام';
            $cfg = (array)Settings::get($owner, $p);
            if ((string)($cfg['token'] ?? '') === '') {
                $out[] = self::c("bot_$p", $label, 'ok', 'تنظیم نشده (خاموش)');
                continue;
            }
            $r = Bot::api($owner, $p, 'getWebhookInfo', [], 5);
            if (!($r['ok'] ?? false)) {
                $out[] = self::c("bot_$p", $label, 'error', 'پاسخی از ' . ($p === 'bale' ? 'بله' : 'تلگرام') . ' نیامد (توکن یا اتصال را بررسی کنید)');
                continue;
            }
            $info = (array)($r['result'] ?? []);
            $url = (string)($info['url'] ?? '');
            $errAt = isset($info['last_error_date']) ? (int)$info['last_error_date'] * 1000 : null;
            $pending = (int)($info['pending_update_count'] ?? 0);
            if ($url === '') {
                $out[] = self::c("bot_$p", $label, 'warn', 'وب‌هوک ثبت نشده: در تنظیمات «راه‌اندازی ربات» را بزنید');
            } elseif ($url !== Bot::webhookUrl($p, $owner)) {
                $out[] = self::c("bot_$p", $label, 'warn', 'وب‌هوک به نشانی دیگری اشاره می‌کند؛ دوباره راه‌اندازی کنید', null, ['webhook' => $url]);
            } elseif ($errAt && $errAt > Auth::now() - 3600000) {
                $out[] = self::c("bot_$p", $label, 'warn', 'خطای اخیر وب‌هوک: ' . (string)($info['last_error_message'] ?? ''), $errAt);
            } elseif ($pending > 20) {
                $out[] = self::c("bot_$p", $label, 'warn', 'پیام‌های در صف: ' . Jalali::digits((string)$pending));
            } else {
                $out[] = self::c("bot_$p", $label, 'ok', 'وب‌هوک فعال است', null, ['pending' => $pending]);
            }
        }
        return $out;
    }

    private static function mail(int $owner): array
    {
        $out = [];
        $m = (array)Settings::get($owner, 'mail');
        if (empty($m['enabled'])) {
            $out[] = self::c('mail_imap', 'خواندن ایمیل (IMAP)', 'ok', 'خاموش');
        } else {
            $last = (int)($m['last_check'] ?? 0) ?: null;
            $res = (string)($m['last_result'] ?? '');
            $bad = str_starts_with($res, 'خطا');
            $old = !$last || $last < Auth::now() - 3600000;
            $out[] = self::c('mail_imap', 'خواندن ایمیل (IMAP)', $bad ? 'error' : ($old ? 'warn' : 'ok'),
                'آخرین بررسی: ' . self::ago($last) . ($res !== '' ? " — $res" : ''), $last);
        }
        $out[] = self::c('mail_smtp', 'ارسال ایمیل (SMTP)', 'ok', Smtp::configured($owner) ? 'تنظیم شده' : 'تنظیم نشده');
        return $out;
    }

    private static function storages(int $owner): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM storages WHERE user_id = ? AND deleted = 0 ORDER BY id');
        $st->execute([$owner]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $label = 'محل نگهداری: ' . $r['name'];
            if ($r['kind'] === 'agent') {
                $seen = $r['agent_seen'] === null ? null : (int)$r['agent_seen'];
                if ($r['agent_key'] === null) {
                    $out[] = self::c('storage_' . $r['id'], $label, 'warn', 'برنامهٔ ویندوز هنوز جفت نشده');
                } else {
                    $online = StorageAgent::online($r);
                    $out[] = self::c('storage_' . $r['id'], $label, $online ? 'ok' : ($seen && $seen > Auth::now() - 86400000 ? 'warn' : 'error'),
                        'برنامهٔ ویندوز: ' . ($online ? 'آنلاین' : 'آفلاین') . ' — آخرین تماس: ' . self::ago($seen), $seen);
                }
                continue;
            }
            $lastOk = $r['last_ok'] === null ? null : (int)$r['last_ok'];
            $out[] = self::c('storage_' . $r['id'], $label, $r['status'] === 'error' ? 'error' : 'ok',
                $r['status'] === 'error' ? 'خطا: ' . (string)$r['last_error'] : 'سالم — آخرین موفقیت: ' . self::ago($lastOk), $lastOk);
        }
        $p = Db::pdo()->prepare('SELECT COUNT(*) FROM file_versions v JOIN files f ON f.id = v.file_id WHERE f.user_id = ? AND v.move_to IS NOT NULL');
        $p->execute([$owner]);
        $pending = (int)$p->fetchColumn();
        $out[] = self::c('storage_queue', 'صف انتقال فایل‌ها', $pending > 200 ? 'warn' : 'ok', 'در انتظار انتقال: ' . Jalali::digits((string)$pending));
        return $out;
    }

    private static function reminders(int $owner): array
    {
        $n = Reminders::backlog($owner);
        return [self::c('reminders', 'صف یادآوری‌ها', $n === 0 ? 'ok' : ($n < 20 ? 'warn' : 'error'),
            $n === 0 ? 'یادآوری عقب‌افتاده‌ای نیست' : 'یادآوری‌های موعدرسیده و ارسال‌نشده: ' . Jalali::digits((string)$n), null, ['count' => $n])];
    }

    public static function expectedSchema(): int
    {
        return (int)(new \ReflectionClassConstant(Migrate::class, 'VERSION'))->getValue();
    }

    private static function schema(int $owner): array
    {
        $have = (int)(self::meta('schema_version') ?? 0);
        $want = self::expectedSchema();
        return [self::c('schema', 'نسخهٔ پایگاه داده', $have === $want ? 'ok' : 'error',
            'نسخهٔ فعلی ' . Jalali::digits((string)$have) . '، مورد انتظار ' . Jalali::digits((string)$want), null,
            ['have' => $have, 'expected' => $want])];
    }

    private static function php(int $owner): array
    {
        $missing = array_values(array_filter(self::REQUIRED_EXT, fn ($e) => !extension_loaded($e)));
        $optional = array_values(array_filter(self::OPTIONAL_EXT, fn ($e) => !extension_loaded($e)));
        $okVer = version_compare(PHP_VERSION, '8.1.0', '>=');
        $status = !$okVer || $missing ? 'error' : ($optional ? 'warn' : 'ok');
        $d = 'PHP ' . PHP_VERSION . ($missing ? ' — افزونه‌های لازم نصب نیست: ' . implode(', ', $missing) : '')
            . ($optional ? ' — افزونه‌های اختیاری نیست: ' . implode(', ', $optional) : '');
        return [self::c('php', 'PHP و افزونه‌ها', $status, $d, null, ['version' => PHP_VERSION, 'missing' => $missing, 'optional_missing' => $optional])];
    }

    private static function disk(int $owner): array
    {
        $dir = rtrim((string)Config::get('storage_dir'), '/');
        $free = $dir !== '' && is_dir($dir) ? @disk_free_space($dir) : false;
        if ($free === false) {
            return [self::c('disk', 'فضای دیسک', 'warn', 'پوشهٔ ذخیره در دسترس نیست')];
        }
        $gb = $free / 1073741824;
        return [self::c('disk', 'فضای دیسک', $gb < 0.2 ? 'error' : ($gb < 1 ? 'warn' : 'ok'),
            'فضای آزاد: ' . Jalali::digits(number_format($gb, 1)) . ' گیگابایت', null, ['free_bytes' => (int)$free])];
    }

    private static function errors(int $owner): array
    {
        $log = (string)(Config::get('error_log') ?: ini_get('error_log') ?: '');
        if ($log === '' || !is_file($log) || !is_readable($log)) {
            return [self::c('errors', 'خطاهای اخیر PHP', 'ok', 'فایل لاگ تنظیم نشده', null, ['lines' => []])];
        }
        $size = filesize($log) ?: 0;
        $fh = fopen($log, 'rb');
        fseek($fh, max(0, $size - 16384));
        $tail = (string)stream_get_contents($fh);
        fclose($fh);
        $lines = array_slice(array_values(array_filter(explode("\n", $tail), fn ($l) => trim($l) !== '')), -20);
        $lines = array_map(fn ($l) => mb_substr(preg_replace('/(key|token|pass(word)?|secret)=\S+/i', '$1=…', $l) ?? $l, 0, 300), $lines);
        $mtime = (int)filemtime($log) * 1000;
        $recent = $lines && $mtime > Auth::now() - 86400000;
        $fatal = (bool)array_filter($lines, fn ($l) => stripos($l, 'fatal') !== false);
        return [self::c('errors', 'خطاهای اخیر PHP', $recent ? ($fatal ? 'error' : 'warn') : 'ok',
            $lines ? Jalali::digits((string)count($lines)) . ' خط آخر لاگ — آخرین تغییر: ' . self::ago($mtime) : 'لاگ خالی است', $mtime, ['lines' => $lines])];
    }

    private static function app(int $owner): array
    {
        $i = AppUpdate::info();
        return [self::c('app', 'نسخهٔ منتشرشدهٔ اپ اندروید', $i['available'] ? 'ok' : 'warn',
            $i['available'] ? 'نسخهٔ ' . $i['version'] . ' (build ' . $i['build'] . ')' : 'فایل APK روی سرور نیست', null,
            ['version' => $i['version'] ?? null, 'build' => $i['build'] ?? null])];
    }

    private static function update(int $owner): array
    {
        $st = ServerUpdate::status(new Actor($owner, null, 'health', [], null));
        $l = $st['latest'];
        if ($st['available']) {
            return [self::c('update', 'به‌روزرسانی سرور', 'warn', 'نسخهٔ ' . $l['version'] . ' منتشر شده (فعلی: ' . $st['current']
                . ') — تنظیمات ← به‌روزرسانی سرور', $st['checked_at'], ['latest' => $l['version'], 'current' => $st['current']])];
        }
        return [self::c('update', 'به‌روزرسانی سرور', $st['error'] ? 'warn' : 'ok', $st['error'] ? 'بررسی گیت‌هاب ناموفق: ' . $st['error']
            : ($st['checked_at'] ? 'سرور به‌روز است (' . $st['current'] . ')' : 'هنوز بررسی نشده'), $st['checked_at'], ['current' => $st['current']])];
    }

    private static function gcal(int $owner): array
    {
        $g = GoogleCalendar::health($owner);
        if (!$g['enabled']) {
            return [self::c('gcal', 'تقویم گوگل', 'ok', 'خاموش')];
        }
        return [self::c('gcal', 'تقویم گوگل', $g['retry'] > 10 ? 'warn' : 'ok', 'افراد متصل: ' . Jalali::digits((string)$g['connected'])
            . ($g['retry'] ? ' — در انتظار تلاش دوباره: ' . Jalali::digits((string)$g['retry']) : ''), null, $g)];
    }

    /** Short text for the bot's /health. */
    public static function text(Actor $a): string
    {
        $r = self::report($a);
        $icon = ['ok' => '✅', 'warn' => '⚠️', 'error' => '⛔'];
        $lines = ['🩺 سلامت سیستم'];
        foreach ($r['checks'] as $c) {
            $lines[] = $icon[$c['status']] . ' ' . $c['label'] . ': ' . mb_substr($c['detail'], 0, 160);
        }
        return implode("\n", $lines);
    }
}
