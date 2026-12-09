<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * E-mail → letters. Reads new messages from an IMAP mailbox (built-in client, no PHP extension needed), finds the
 * project from its code / client code / name in the subject or body, and stores the e-mail (.eml) as an incoming
 * letter with its attachments, a reply date and an AI task for a reply draft. Unmatched e-mails go to the Inbox.
 */
final class Mail
{
    private const MAX_PER_RUN = 25;

    /** @var resource|null */
    private $sock = null;
    private int $tag = 0;

    // ------------------------------------------------------------ IMAP

    private function connect(array $c): void
    {
        $host = (string)$c['host'];
        $port = (int)$c['port'];
        $uri = (!empty($c['ssl']) ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client($uri, $errno, $err, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) {
            throw new HttpError(502, "cannot connect to $host:$port ($err)");
        }
        stream_set_timeout($s, 30);
        $this->sock = $s;
        $greet = (string)fgets($s);
        if (!str_starts_with($greet, '* OK')) {
            throw new HttpError(502, 'mail server did not greet: ' . trim($greet));
        }
        $this->cmd('LOGIN ' . self::q((string)$c['user']) . ' ' . self::q((string)$c['pass']));
        $this->cmd('SELECT ' . self::q((string)($c['folder'] ?: 'INBOX')));
    }

    private static function q(string $s): string
    {
        return '"' . addcslashes($s, "\"\\") . '"';
    }

    /** Sends a command; returns the untagged lines and literals. Throws on NO/BAD. */
    private function cmd(string $command): array
    {
        $tag = 'T' . (++$this->tag);
        fwrite($this->sock, "$tag $command\r\n");
        $lines = [];
        while (true) {
            $line = fgets($this->sock);
            if ($line === false) {
                throw new HttpError(502, 'mail server closed the connection');
            }
            // Literal {n}: read exactly n bytes.
            if (preg_match('/\{(\d+)\}\r\n$/', $line, $m)) {
                $n = (int)$m[1];
                $data = '';
                while (strlen($data) < $n) {
                    $chunk = fread($this->sock, min(65536, $n - strlen($data)));
                    if ($chunk === false || $chunk === '') {
                        throw new HttpError(502, 'mail read failed');
                    }
                    $data .= $chunk;
                }
                $lines[] = ['literal' => $data, 'head' => $line];
                continue;
            }
            if (str_starts_with($line, "$tag ")) {
                if (!preg_match("/^$tag OK/", $line)) {
                    throw new HttpError(502, 'mail: ' . trim(substr($line, strlen($tag) + 1)));
                }
                return $lines;
            }
            $lines[] = $line;
        }
    }

    private function close(): void
    {
        if ($this->sock) {
            try {
                $this->cmd('LOGOUT');
            } catch (\Throwable) {
            }
            fclose($this->sock);
            $this->sock = null;
        }
    }

    /** Test a mailbox (settings page). */
    public static function test(Actor $a): array
    {
        $a->requireAdmin();
        $c = (array)Settings::get($a->userId, 'mail');
        $m = new self();
        try {
            $m->connect($c);
            $r = $m->cmd('UID SEARCH UNSEEN');
            $unseen = 0;
            foreach ($r as $l) {
                if (is_string($l) && str_starts_with($l, '* SEARCH')) {
                    $unseen = count(array_filter(explode(' ', trim(substr($l, 8)))));
                }
            }
            return ['ok' => true, 'unseen' => $unseen];
        } finally {
            $m->close();
        }
    }

    /** Read new messages for one workspace. */
    public static function poll(int $owner): array
    {
        $c = (array)Settings::get($owner, 'mail');
        if (empty($c['host']) || empty($c['user'])) {
            return ['skipped' => 'mailbox not configured'];
        }
        $a = Auth::forPerson($owner, 'ایمیل');
        $m = new self();
        $done = ['letters' => 0, 'inbox' => 0, 'skipped' => 0];
        try {
            $m->connect($c);
            $uids = [];
            foreach ($m->cmd('UID SEARCH UNSEEN') as $l) {
                if (is_string($l) && str_starts_with($l, '* SEARCH')) {
                    $uids = array_map('intval', array_filter(explode(' ', trim(substr($l, 8)))));
                }
            }
            foreach (array_slice($uids, 0, self::MAX_PER_RUN) as $uid) {
                $raw = '';
                foreach ($m->cmd("UID FETCH $uid BODY.PEEK[]") as $l) {
                    if (is_array($l)) {
                        $raw = $l['literal'];
                    }
                }
                if ($raw === '') {
                    continue;
                }
                $r = self::intake($a, $raw);
                $done[$r]++;
                $m->cmd("UID STORE $uid +FLAGS (\\Seen)");
            }
        } finally {
            $m->close();
        }
        $summary = sprintf('%d نامه، %d به صندوق ورودی', $done['letters'], $done['inbox']);
        Settings::patch($owner, 'mail', ['last_check' => Auth::now(), 'last_result' => $summary]);
        return $done;
    }

    public static function checkNow(Actor $a): array
    {
        $a->requireAdmin();
        return self::poll($a->userId);
    }

    // ------------------------------------------------------------ MIME

    /** @return array{subject:string, from:string, from_email:string, date:?int, message_id:string, text:string, attachments:list<array{name:string,data:string,mime:string}>} */
    public static function parse(string $raw): array
    {
        [$head, $body] = self::split($raw);
        $h = self::headers($head);
        $out = ['subject' => self::decodeHeader($h['subject'] ?? ''), 'from' => self::decodeHeader($h['from'] ?? ''),
            'from_email' => '', 'date' => isset($h['date']) ? (strtotime($h['date']) ?: null) : null,
            'message_id' => trim($h['message-id'] ?? ''), 'text' => '', 'html' => '', 'attachments' => []];
        if (preg_match('/<([^>]+@[^>]+)>/', $out['from'], $m) || preg_match('/([\w.+-]+@[\w.-]+)/', $out['from'], $m)) {
            $out['from_email'] = strtolower($m[1]);
        }
        self::walk($h, $body, $out, 0);
        if ($out['text'] === '' && $out['html'] !== '') {
            $out['text'] = trim(html_entity_decode(strip_tags(preg_replace(['#<br\s*/?>#i', '#</p>#i'], "\n", $out['html']) ?? ''),
                ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        unset($out['html']);
        $out['date'] = $out['date'] === null ? null : $out['date'] * 1000;
        return $out;
    }

    private static function split(string $raw): array
    {
        $p = preg_split("/\r?\n\r?\n/", $raw, 2);
        return [$p[0] ?? '', $p[1] ?? ''];
    }

    private static function headers(string $head): array
    {
        $head = preg_replace("/\r?\n[ \t]+/", ' ', $head) ?? $head;
        $h = [];
        foreach (preg_split("/\r?\n/", $head) ?: [] as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] ??= trim($v);
            }
        }
        return $h;
    }

    private static function param(string $header, string $name): ?string
    {
        if (preg_match('/' . $name . '\*?=(?:"([^"]*)"|([^;\s]*))/i', $header, $m)) {
            $v = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
            if (preg_match("/^([\w-]+)''(.*)$/", $v, $e)) {
                $v = (string)mb_convert_encoding(rawurldecode($e[2]), 'UTF-8', $e[1]);
            }
            return self::decodeHeader($v);
        }
        return null;
    }

    public static function decodeHeader(string $s): string
    {
        if (!str_contains($s, '=?')) {
            return trim($s);
        }
        $out = preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=\s*/', function ($m) {
            $data = strtoupper($m[2]) === 'B' ? base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
            return (string)@mb_convert_encoding((string)$data, 'UTF-8', $m[1]);
        }, $s);
        return trim((string)$out);
    }

    private static function walk(array $h, string $body, array &$out, int $depth): void
    {
        $type = strtolower($h['content-type'] ?? 'text/plain');
        if ($depth < 8 && str_starts_with($type, 'multipart/') && ($b = self::param($h['content-type'], 'boundary'))) {
            $parts = explode('--' . $b, $body);
            array_shift($parts);
            foreach ($parts as $part) {
                if (str_starts_with($part, '--')) {
                    break;
                }
                [$ph, $pb] = self::split(ltrim($part, "\r\n"));
                self::walk(self::headers($ph), $pb, $out, $depth + 1);
            }
            return;
        }
        $enc = strtolower(trim($h['content-transfer-encoding'] ?? ''));
        $data = match ($enc) {
            'base64' => (string)base64_decode(preg_replace('/\s+/', '', $body) ?? ''),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
        $disp = strtolower($h['content-disposition'] ?? '');
        $name = self::param($h['content-disposition'] ?? '', 'filename') ?? self::param($h['content-type'] ?? '', 'name');
        if ($name !== null || str_starts_with($disp, 'attachment') || !str_starts_with($type, 'text/')) {
            if ($data !== '' && count($out['attachments']) < 30) {
                $out['attachments'][] = ['name' => $name ?: 'attachment-' . (count($out['attachments']) + 1),
                    'data' => $data, 'mime' => strtok($type, ';') ?: 'application/octet-stream'];
            }
            return;
        }
        $cs = self::param($h['content-type'] ?? '', 'charset') ?? 'UTF-8';
        if (strtoupper($cs) !== 'UTF-8') {
            $data = (string)@mb_convert_encoding($data, 'UTF-8', $cs);
        }
        if (str_starts_with($type, 'text/html')) {
            $out['html'] .= $data;
        } elseif ($out['text'] === '') {
            $out['text'] = trim($data);
        }
    }

    // ------------------------------------------------------------ intake

    /** Store one e-mail: 'letters' (in a project), 'inbox' or 'skipped' (seen before). */
    public static function intake(Actor $a, string $raw): string
    {
        $msg = self::parse($raw);
        $hash = hash('sha256', $msg['message_id'] !== '' ? $msg['message_id'] : $raw);
        $pdo = Db::pdo();
        $st = $pdo->prepare('INSERT IGNORE INTO mail_seen (hash, user_id, created_at) VALUES (?, ?, ?)');
        $st->execute([$hash, $a->userId, Auth::now()]);
        if ($st->rowCount() === 0) {
            return 'skipped';
        }
        $subject = $msg['subject'] !== '' ? $msg['subject'] : '(بدون موضوع)';
        $pid = self::projectFor($a, $subject . "\n" . mb_substr($msg['text'], 0, 5000), $msg['from_email']);
        $date = $msg['date'] ?? Auth::now();
        $day = date('Y-m-d', intdiv($date, 1000));
        $safe = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', ' ', mb_substr($subject, 0, 80)) ?? 'email');
        if ($pid !== null) {
            $base = "letters/in/$day $safe";
            $res = FileStore::store($a, $pid, "$base.eml", $raw, 'message/rfc822', 'ایمیل از ' . $msg['from']);
            $days = (int)(((array)Settings::get($a->userId, 'letters'))['reply_days'] ?? 7);
            Documents::setInfo($a, ['file_id' => $res['file_id'], 'category' => 'letter', 'direction' => 'in', 'party' => mb_substr($msg['from'], 0, 255),
                'doc_date' => $date, 'doc_title' => mb_substr($subject, 0, 255), 'letter_state' => 'open',
                'reply_due' => $days > 0 ? Auth::now() + $days * 86400000 : null, 'note' => 'دریافت از ایمیل']);
            foreach ($msg['attachments'] as $att) {
                $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', ' ', $att['name']) ?? 'file');
                try {
                    FileStore::store($a, $pid, "$base/$name", $att['data'], $att['mime'], "پیوست ایمیل «{$subject}»");
                } catch (HttpError) {
                    // a blocked type (e.g. .php) is skipped
                }
            }
            return 'letters';
        }
        $tid = Tasks::create($a, ['title' => 'ایمیل: ' . mb_substr($subject, 0, 200),
            'description' => "از: {$msg['from']}\nتاریخ: $day\n\n" . mb_substr($msg['text'], 0, 20000)])['task_id'];
        Sync::serverUpdate('tasks', $tid, ['source' => 'email', 'source_ref' => mb_substr($msg['from_email'], 0, 255)]);
        foreach ($msg['attachments'] as $att) {
            $tmp = tempnam(sys_get_temp_dir(), 'tme');
            file_put_contents($tmp, $att['data']);
            try {
                Attachments::saveFile($a, $tmp, $att['name'], ['task_id' => $tid], $att['mime']);
            } catch (HttpError) {
            } finally {
                @unlink($tmp);
            }
        }
        return 'inbox';
    }

    /** Project whose code, client code or name appears in the e-mail, or whose letters came from the same sender. */
    private static function projectFor(Actor $a, string $text, string $fromEmail): ?string
    {
        $norm = mb_strtolower(Search::normalize($text));
        $best = null;
        $bestScore = 0;
        foreach (Projects::list($a) as $p) {
            $score = 0;
            foreach (['code' => 5, 'client_code' => 5, 'name' => 3] as $k => $w) {
                $v = mb_strtolower(Search::normalize((string)($p[$k] ?? '')));
                if (mb_strlen($v) >= 3 && str_contains($norm, $v)) {
                    $score += $w;
                }
            }
            if ($score > $bestScore) {
                $best = $p['id'];
                $bestScore = $score;
            }
        }
        if ($best === null && $fromEmail !== '') {
            $st = Db::pdo()->prepare("SELECT project_id FROM files WHERE user_id = ? AND category = 'letter' AND direction = 'in'
                                         AND deleted = 0 AND party LIKE ? ORDER BY updated_at DESC LIMIT 1");
            $st->execute([$a->userId, '%' . addcslashes($fromEmail, '%_\\') . '%']);
            $best = $st->fetchColumn() ?: null;
        }
        return $best;
    }
}
