<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Outgoing e-mail (SMTP, settings «smtp») and SMS (settings «sms», an HTTP gateway URL with {to} and {text}).
 * Used by the client portal: one-time codes, sign-in links, «new documents issued», «your comments were answered».
 */
final class Smtp
{
    public static function configured(int $uid): bool
    {
        $c = (array)Settings::get($uid, 'smtp');
        return trim((string)($c['host'] ?? '')) !== '' && trim((string)($c['from_email'] ?? '')) !== '';
    }

    public static function smsConfigured(int $uid): bool
    {
        return trim((string)(((array)Settings::get($uid, 'sms'))['url'] ?? '')) !== '';
    }

    /** Sends one message. Returns null on success, else the error. */
    public static function send(int $uid, string $to, string $subject, string $text, ?string $html = null, ?string $fromName = null): ?string
    {
        $c = (array)Settings::get($uid, 'smtp');
        if (!self::configured($uid)) {
            return 'e-mail is not set up';
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return 'invalid address';
        }
        $host = trim((string)$c['host']);
        $port = (int)($c['port'] ?? 587) ?: 587;
        $secure = (string)($c['secure'] ?? ($port === 465 ? 'ssl' : 'tls'));
        $from = trim((string)$c['from_email']);
        $name = $fromName ?? trim((string)($c['from_name'] ?? ''));
        $ctx = stream_context_create(['ssl' => ['verify_peer' => !empty($c['verify'] ?? true), 'verify_peer_name' => !empty($c['verify'] ?? true),
            'SNI_enabled' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15,
            STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) {
            return "cannot connect to $host:$port ($es)";
        }
        stream_set_timeout($s, 20);
        try {
            self::expect($s, 220);
            $me = preg_replace('/[^A-Za-z0-9.-]/', '', (string)parse_url(Http::$baseUrl ?: 'http://localhost', PHP_URL_HOST)) ?: 'localhost';
            self::cmd($s, "EHLO $me", 250);
            if ($secure === 'tls') {
                self::cmd($s, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return 'STARTTLS failed';
                }
                self::cmd($s, "EHLO $me", 250);
            }
            if (trim((string)($c['user'] ?? '')) !== '') {
                self::cmd($s, 'AUTH LOGIN', 334);
                self::cmd($s, base64_encode((string)$c['user']), 334);
                self::cmd($s, base64_encode((string)($c['pass'] ?? '')), 235);
            }
            self::cmd($s, "MAIL FROM:<$from>", 250);
            self::cmd($s, "RCPT TO:<$to>", [250, 251]);
            self::cmd($s, 'DATA', 354);
            $enc = fn(string $v) => '=?UTF-8?B?' . base64_encode($v) . '?=';
            $b = 'b' . bin2hex(random_bytes(8));
            $head = [
                'Date: ' . date('r'),
                'From: ' . ($name !== '' ? $enc($name) . " <$from>" : $from),
                "To: <$to>",
                'Subject: ' . $enc($subject),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (explode('@', $from)[1] ?? $me) . '>',
                'MIME-Version: 1.0',
            ];
            if ($html !== null) {
                $head[] = "Content-Type: multipart/alternative; boundary=\"$b\"";
                $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($text)) . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\n"
                    . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
            } else {
                $head[] = 'Content-Type: text/plain; charset=UTF-8';
                $head[] = 'Content-Transfer-Encoding: base64';
                $body = chunk_split(base64_encode($text));
            }
            fwrite($s, implode("\r\n", $head) . "\r\n\r\n" . $body . "\r\n.\r\n");
            self::expect($s, 250);
            fwrite($s, "QUIT\r\n");
            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        } finally {
            fclose($s);
        }
    }

    /** @param int|list<int> $want */
    private static function cmd($s, string $line, int|array $want): void
    {
        fwrite($s, $line . "\r\n");
        self::expect($s, $want);
    }

    /** @param int|list<int> $want */
    private static function expect($s, int|array $want): void
    {
        $resp = '';
        while (($l = fgets($s, 1024)) !== false) {
            $resp .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') {
                break;
            }
        }
        $code = (int)substr($resp, 0, 3);
        if (!in_array($code, (array)$want, true)) {
            throw new \RuntimeException('SMTP: ' . trim($resp ?: 'no answer'));
        }
    }

    /** SMS through the gateway URL (GET, or POST with the body template). Returns null on success. */
    public static function sms(int $uid, string $to, string $text): ?string
    {
        $c = (array)Settings::get($uid, 'sms');
        $url = trim((string)($c['url'] ?? ''));
        if ($url === '') {
            return 'SMS is not set up';
        }
        $to = preg_replace('/[^0-9+]/', '', $to) ?? '';
        if ($to === '') {
            return 'no phone number';
        }
        $json = fn(string $v) => substr((string)json_encode($v, JSON_UNESCAPED_UNICODE), 1, -1);
        $fill = fn(string $tpl, string $mode) => strtr($tpl, [
            '{to}' => $mode === 'url' ? rawurlencode($to) : ($mode === 'json' ? $json($to) : $to),
            '{text}' => $mode === 'url' ? rawurlencode($text) : ($mode === 'json' ? $json($text) : $text)]);
        $body = trim((string)($c['body'] ?? ''));
        $r = ($c['method'] ?? 'GET') === 'POST'
            ? Bot::http($fill($url, 'url'), $fill($body, str_starts_with($body, '{') ? 'json' : 'url'),
                [str_starts_with($body, '{') ? 'Content-Type: application/json' : 'Content-Type: application/x-www-form-urlencoded'])
            : Bot::http($fill($url, 'url'), null);
        return $r === null ? 'SMS gateway did not answer' : null;
    }
}
