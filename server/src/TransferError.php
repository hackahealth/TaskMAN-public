<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2: file-transfer failures say WHERE and WHAT failed (dns / connect / timeout / tls / http_401 …), the stage
 * (server-fetch, relay, agent-runtime) and a correlation id that is also in the server log — never the query string of a
 * signed link, a token or file content. An AI's own sandbox network problem is not a TaskMAN failure.
 */
final class TransferError
{
    public static function curl(int $errno, string $err, string $host, string $stage): HttpError
    {
        $kind = match (true) {
            in_array($errno, [6], true) => 'dns',
            in_array($errno, [5], true) => 'proxy_dns',
            in_array($errno, [7], true) => 'connect',
            in_array($errno, [28], true) => 'timeout',
            in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true) => 'tls',
            in_array($errno, [52, 56], true) => 'connection_dropped',
            in_array($errno, [47], true) => 'redirects',
            default => 'network',
        };
        return self::make(502, $kind, $host, $stage, "curl $errno: " . self::scrub($err));
    }

    public static function http(int $code, string $host, string $stage): HttpError
    {
        $kind = match (true) {
            $code === 401 => 'http_401_unauthorized',
            $code === 403 => 'http_403_forbidden_or_expired_link',
            $code === 404 => 'http_404_not_found',
            $code === 410 => 'http_410_link_expired',
            $code >= 500 => 'http_' . $code . '_source_server_error',
            default => 'http_' . $code,
        };
        return self::make(502, $kind, $host, $stage, "HTTP $code");
    }

    public static function make(int $status, string $kind, string $host, string $stage, string $detail): HttpError
    {
        $cid = bin2hex(random_bytes(6));
        $hint = match (true) {
            in_array($kind, ['dns', 'proxy_dns'], true) => 'the host name could not be resolved from the TaskMAN server',
            $kind === 'connect' => 'the TaskMAN server could not open a connection to the host',
            $kind === 'timeout' => 'the host did not answer in time (one retry was made)',
            $kind === 'tls' => 'secure connection (certificate / TLS) failed',
            str_starts_with($kind, 'http_401') || str_starts_with($kind, 'http_403') => 'the link needs a login or has expired: make a new link',
            str_starts_with($kind, 'http_404') || str_starts_with($kind, 'http_410') => 'the link is wrong or expired',
            default => 'the transfer failed',
        };
        error_log("TaskMAN transfer [$cid] stage=$stage kind=$kind host=$host $detail");
        return new HttpError($status, "transfer failed: kind=$kind stage=$stage host=$host correlation_id=$cid — $hint. ($detail)");
    }

    /** Drop anything that looks like a query string, a bearer token or a long secret from an error text. */
    public static function scrub(string $s): string
    {
        $s = preg_replace('#\?[^\s"\']*#', '?…', $s) ?? $s;
        $s = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1…', $s) ?? $s;
        return preg_replace('/[A-Za-z0-9_\-]{40,}/', '…', $s) ?? $s;
    }
}
