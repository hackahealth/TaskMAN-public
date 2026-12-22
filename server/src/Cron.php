<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Timed work: the morning report, reading the mailbox and (1.7) reminders, recurring tasks, personal morning digests
 * and Google Calendar retries.
 * Runs from a cron line on the host (DirectAdmin → Cron Jobs: curl -s "<cron_url>" every 5 minutes) and, as a fallback,
 * after normal requests at most every 5 minutes (only where PHP can finish the response first, e.g. PHP-FPM).
 */
final class Cron
{
    private const TICK_MS = 5 * 60000;
    private const MAIL_EVERY_MS = 10 * 60000;

    public static function key(): string
    {
        return substr(hash_hmac('sha256', 'cron', Migrate::secret()), 0, 32);
    }

    /** Called at the end of a request (shutdown): runs when due, after the response was sent. */
    public static function tickAfterResponse(): void
    {
        if (!function_exists('fastcgi_finish_request')) {
            return;
        }
        try {
            if (!self::claim()) {
                return;
            }
            fastcgi_finish_request();
            self::runAll();
        } catch (\Throwable $e) {
            error_log('TaskMAN cron: ' . $e->getMessage());
        }
    }

    /** Only one run per 5 minutes across all requests. */
    private static function claim(bool $force = false): bool
    {
        $pdo = Db::pdo();
        $now = Auth::now();
        $pdo->prepare("INSERT IGNORE INTO meta (k, v) VALUES ('cron_last', '0')")->execute();
        $st = $pdo->prepare("UPDATE meta SET v = ? WHERE k = 'cron_last' AND CAST(v AS UNSIGNED) < ?");
        $st->execute([(string)$now, $force ? $now : $now - self::TICK_MS]);
        return $st->rowCount() === 1;
    }

    /** GET /api/cron?key=… */
    public static function endpoint(string $key): array
    {
        if (!hash_equals(self::key(), $key)) {
            throw new HttpError(403, 'wrong cron key');
        }
        if (!self::claim(isset($_GET['force']))) {
            return ['ok' => true, 'skipped' => 'ran less than 5 minutes ago'];
        }
        return ['ok' => true] + self::runAll();
    }

    public static function runAll(): array
    {
        @set_time_limit(240);
        $out = ['digests' => 0, 'mail' => [], 'recurrence' => 0, 'reminders' => 0, 'personal_digests' => 0, 'gcal' => 0];
        $owners = Db::pdo()->query('SELECT id FROM users WHERE owner_id IS NULL AND disabled = 0')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($owners as $owner) {
            $owner = (int)$owner;
            try {
                $out['digests'] += self::digestIfDue($owner);
            } catch (\Throwable $e) {
                error_log('TaskMAN digest: ' . $e->getMessage());
            }
            // 1.7: recurring tasks (safety net), reminders, personal morning digests, Google Calendar retries
            foreach (['recurrence' => fn () => Recurrence::sweep($owner), 'reminders' => fn () => Reminders::run($owner),
                'personal_digests' => fn () => Digest::sendPersonalDue($owner), 'gcal' => fn () => GoogleCalendar::retry($owner),
                'ai_jobs' => fn () => AiEngine::tick($owner)] as $k => $job) {
                try {
                    $out[$k] = ($out[$k] ?? 0) + $job();
                } catch (\Throwable $e) {
                    error_log("TaskMAN cron $k: " . $e->getMessage());
                }
            }
            try {
                $out['storage'][$owner] = Blobs::pump($owner, max(10.0, 90.0 / max(1, count($owners))));
            } catch (\Throwable $e) {
                error_log('TaskMAN storage: ' . $e->getMessage());
            }
            $mail = (array)Settings::get($owner, 'mail');
            if (!empty($mail['enabled']) && (int)($mail['last_check'] ?? 0) < Auth::now() - self::MAIL_EVERY_MS) {
                try {
                    $out['mail'][$owner] = Mail::poll($owner);
                } catch (\Throwable $e) {
                    Settings::patch($owner, 'mail', ['last_check' => Auth::now(), 'last_result' => 'خطا: ' . $e->getMessage()]);
                    $out['mail'][$owner] = ['error' => $e->getMessage()];
                }
            }
        }
        // Once per server (not per workspace): is there a newer release on GitHub? Installs it (automatic installation on) or tells the admins.
        try {
            $out['server_update'] = ServerUpdate::tick();
        } catch (\Throwable $e) {
            error_log('TaskMAN server update check: ' . $e->getMessage());
        }
        return $out;
    }

    private static function digestIfDue(int $owner): int
    {
        $cfg = (array)Settings::get($owner, 'digest');
        if (empty($cfg['enabled'])) {
            return 0;
        }
        $tz = new \DateTimeZone('Asia/Tehran');
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        if (($cfg['last_sent'] ?? null) === $today || (int)$now->format('G') < (int)($cfg['hour'] ?? 8)) {
            return 0;
        }
        Settings::patch($owner, 'digest', ['last_sent' => $today]);
        return Digest::sendAll($owner);
    }
}
