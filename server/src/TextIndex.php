<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Text of every file version (for search inside documents, revision diffs and questions about a project).
 * Plain text formats are read as they are; DOCX / XLSX / PPTX / ODT through their XML; PDF with pdftotext when the
 * host has it, otherwise with a simple built-in reader; e-mails (.eml) by their text part. Text is stored normalized
 * (Persian letter variants, digits) so a LIKE search finds every spelling.
 */
final class TextIndex
{
    private const MAX_CHARS = 1_000_000;
    private const MAX_FILE = 40 * 1024 * 1024;
    private const TEXT_EXT = ['txt', 'md', 'csv', 'tsv', 'json', 'xml', 'html', 'htm', 'log', 'ini', 'yaml', 'yml', 'sql', 'php',
        'js', 'ts', 'dart', 'py', 'java', 'c', 'cpp', 'h', 'cs', 'css', 'svg', 'tex', 'rtf'];

    public static function index(Actor $a, string $fileId, string $projectId, int $version, string $abs, string $path, ?string $mime): void
    {
        $text = self::extract($abs, $path, (string)$mime);
        // An empty row marks "checked, no readable text" so re-indexing does not try again.
        $text = $text === null ? '' : implode("\n", array_filter(array_map([Search::class, 'normalize'], preg_split('/\R/u', $text) ?: []), 'strlen'));
        $text = mb_substr($text, 0, self::MAX_CHARS);
        Db::pdo()->prepare('REPLACE INTO file_text (file_id, version_no, user_id, project_id, chars, body, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$fileId, $version, $a->userId, $projectId, mb_strlen($text), $text, Auth::now()]);
    }

    public static function text(string $fileId, int $version): ?string
    {
        $st = Db::pdo()->prepare('SELECT body FROM file_text WHERE file_id = ? AND version_no = ?');
        $st->execute([$fileId, $version]);
        $t = $st->fetchColumn();
        return $t === false ? null : (string)$t;
    }

    /** Text of a stored file; null when the format is not readable. */
    public static function extract(string $abs, string $path, string $mime = ''): ?string
    {
        if (!is_file($abs) || filesize($abs) > self::MAX_FILE) {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        try {
            return match (true) {
                $ext === 'dxf' => self::dxf($abs), // CAD data is not text: only the drawing's TEXT / MTEXT labels
                in_array($ext, ['dwg', 'step', 'stp', 'igs', 'iges', 'stl', 'ifc'], true) => null,
                in_array($ext, self::TEXT_EXT, true) || str_starts_with($mime, 'text/') => self::plain($abs, $ext),
                in_array($ext, ['docx', 'docm', 'dotx'], true) => self::zipXml($abs, '#^word/(document|header\d*|footer\d*|footnotes)\.xml$#'),
                in_array($ext, ['xlsx', 'xlsm'], true) => self::xlsx($abs),
                in_array($ext, ['pptx', 'ppsx'], true) => self::zipXml($abs, '#^ppt/slides/slide\d+\.xml$#'),
                in_array($ext, ['odt', 'ods', 'odp'], true) => self::zipXml($abs, '#^content\.xml$#'),
                $ext === 'pdf' => self::readable(self::pdf($abs)),
                $ext === 'eml' => self::eml($abs),
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    private static function plain(string $abs, string $ext): ?string
    {
        $s = (string)file_get_contents($abs, false, null, 0, 8 * 1024 * 1024);
        if (str_contains($s, "\0")) {
            return null;
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = (string)mb_convert_encoding($s, 'UTF-8', 'Windows-1256');
        }
        if (in_array($ext, ['html', 'htm', 'xml', 'svg'], true)) {
            $s = html_entity_decode(strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#si', ' ', $s) ?? $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $s;
    }

    private static function zipXml(string $abs, string $pattern): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        $z = new \ZipArchive();
        if ($z->open($abs) !== true) {
            return null;
        }
        $names = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if (preg_match($pattern, $n)) {
                $names[] = $n;
            }
        }
        natsort($names);
        $out = [];
        foreach ($names as $n) {
            $out[] = self::xmlText((string)$z->getFromName($n));
        }
        $z->close();
        return implode("\n", $out);
    }

    /** Paragraph / row / cell boundaries become line breaks and tabs, then the tags go. */
    private static function xmlText(string $xml): string
    {
        $xml = preg_replace('#</(w:p|a:p|text:p|text:h|w:tr|table:table-row)>#', "\n", $xml) ?? $xml;
        $xml = preg_replace('#<(w:tab|w:br|text:tab|text:line-break)[^>]*/>#', ' ', $xml) ?? $xml;
        $xml = preg_replace('#</(w:tc|table:table-cell)>#', "\t", $xml) ?? $xml;
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function xlsx(string $abs): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        $z = new \ZipArchive();
        if ($z->open($abs) !== true) {
            return null;
        }
        $shared = [];
        $ss = $z->getFromName('xl/sharedStrings.xml');
        if ($ss !== false && preg_match_all('#<si>(.*?)</si>#s', $ss, $m)) {
            foreach ($m[1] as $si) {
                $shared[] = html_entity_decode(strip_tags($si), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        $out = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if (!preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)) {
                continue;
            }
            $x = (string)$z->getFromName($n);
            if (!preg_match_all('#<row[^>]*>(.*?)</row>#s', $x, $rows)) {
                continue;
            }
            foreach ($rows[1] as $row) {
                $cells = [];
                if (preg_match_all('#<c([^>]*)>(.*?)</c>#s', $row, $cs, PREG_SET_ORDER)) {
                    foreach ($cs as $c) {
                        $v = preg_match('#<v>(.*?)</v>#s', $c[2], $vm) ? $vm[1] : strip_tags($c[2]);
                        $cells[] = str_contains($c[1], 't="s"') ? ($shared[(int)$v] ?? '') : html_entity_decode($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                }
                $out[] = implode("\t", $cells);
            }
        }
        $z->close();
        return implode("\n", $out);
    }

    private static function pdf(string $abs): ?string
    {
        if (function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
            $out = [];
            $code = 1;
            @exec('pdftotext -enc UTF-8 -layout ' . escapeshellarg($abs) . ' - 2>/dev/null', $out, $code);
            if ($code === 0 && $out) {
                return implode("\n", $out);
            }
        }
        return self::pdfBuiltIn((string)file_get_contents($abs));
    }

    /**
     * Keeps only text a person can read. Lines of raw bytes (control characters, font glyph codes, Latin-1 noise that a
     * PDF without a text layer gives) are dropped; null when nothing readable is left, so the file is marked "no text"
     * (read_file then says OCR is needed) instead of filling search results with garbage.
     */
    public static function readable(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = mb_scrub($text, 'UTF-8');
        $keep = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            $len = mb_strlen($line);
            $good = preg_match_all('/[\p{L}\p{N} \t.,:;!?()\[\]\/\-+=%#&*"\'«»،؛؟٪\x{200C}-\x{200F}\x{202A}-\x{202E}]/u', $line);
            $latin1 = preg_match_all('/[\x{00A0}-\x{00FF}]/u', $line);
            $letters = preg_match_all('/[\p{L}\p{N}]/u', $line);
            if ($good / $len >= 0.85 && $latin1 / $len <= 0.15 && $letters >= min(2, $len)) {
                $keep[] = $line;
            }
        }
        $out = implode("\n", $keep);
        $letters = preg_match_all('/[\p{L}\p{N}]/u', $out);
        if ($letters < 20) { // a scan or glyph codes, not text
            return null;
        }
        return $out;
    }

    /** Text labels of a DXF drawing (TEXT, MTEXT, ATTRIB, ATTDEF values), without coordinates and other CAD data. */
    private static function dxf(string $abs): ?string
    {
        $h = fopen($abs, 'rb');
        if (!$h) {
            return null;
        }
        $out = [];
        $entity = '';
        $mtext = '';
        while (($code = fgets($h)) !== false) {
            $value = fgets($h);
            if ($value === false) {
                break;
            }
            $code = trim($code);
            $value = rtrim($value, "\r\n");
            if ($code === '0') {
                if ($mtext !== '') {
                    $out[] = self::dxfText($mtext);
                    $mtext = '';
                }
                $entity = trim($value);
                continue;
            }
            if (!in_array($entity, ['TEXT', 'MTEXT', 'ATTRIB', 'ATTDEF'], true)) {
                continue;
            }
            if ($entity === 'MTEXT' && ($code === '1' || $code === '3')) {
                $mtext .= $value; // long MTEXT comes in 250-character pieces (3 … 3, 1)
            } elseif ($code === '1') {
                $out[] = self::dxfText($value);
            }
        }
        fclose($h);
        if ($mtext !== '') {
            $out[] = self::dxfText($mtext);
        }
        $text = trim(implode("\n", array_filter($out, fn ($l) => trim($l) !== '')));
        if ($text === '') {
            return null;
        }
        return mb_check_encoding($text, 'UTF-8') ? $text : (string)mb_convert_encoding($text, 'UTF-8', 'Windows-1256');
    }

    private static function dxfText(string $s): string
    {
        $s = (string)preg_replace_callback('/\\\\U\+([0-9A-Fa-f]{4})/', fn ($m) => mb_chr(hexdec($m[1]), 'UTF-8') ?: '', $s);
        $s = str_replace(['\\P', '\\~'], ["\n", ' '], $s);
        $s = (string)preg_replace('/\\\\[ACcFfHhQTWp][^;\\\\]*;/', '', $s); // font, height, width, colour … codes
        $s = (string)preg_replace('/\\\\[LlOoKk]/', '', $s);
        $s = str_replace(['{', '}', '%%c', '%%d', '%%p'], ['', '', 'Ø', '°', '±'], $s);
        return trim($s);
    }

    /** Text operators (Tj, TJ, ', ") from the page streams; good enough for text PDFs with simple fonts. */
    private static function pdfBuiltIn(string $pdf): ?string
    {
        if (!preg_match_all('#stream\r?\n(.*?)\r?\nendstream#s', $pdf, $m)) {
            return null;
        }
        $parts = [];
        foreach ($m[1] as $raw) {
            $data = @gzuncompress($raw);
            if ($data === false) {
                $data = @gzinflate($raw);
            }
            if ($data === false) {
                $data = $raw;
            }
            if (!str_contains($data, 'BT')) {
                continue;
            }
            if (preg_match_all('#BT(.*?)ET#s', $data, $bt)) {
                foreach ($bt[1] as $block) {
                    $line = '';
                    if (preg_match_all('#\((?:\\\\.|[^\\\\)])*\)|\[(.*?)\]\s*TJ|T\*|Td|TD#s', $block, $ops)) {
                        foreach ($ops[0] as $op) {
                            if ($op === 'T*' || $op === 'Td' || $op === 'TD') {
                                $line .= ' ';
                            } elseif ($op[0] === '(') {
                                $line .= self::pdfString(substr($op, 1, -1));
                            } elseif (preg_match_all('#\((?:\\\\.|[^\\\\)])*\)#s', $op, $ss)) {
                                foreach ($ss[0] as $sx) {
                                    $line .= self::pdfString(substr($sx, 1, -1));
                                }
                            }
                        }
                    }
                    $parts[] = $line;
                }
            }
        }
        $text = trim(implode("\n", $parts));
        if ($text === '' || !mb_check_encoding($text, 'UTF-8')) {
            $text = (string)mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }
        return $text === '' ? null : $text;
    }

    private static function pdfString(string $s): string
    {
        return preg_replace_callback('#\\\\([nrtbf()\\\\]|[0-7]{1,3})#', function ($m) {
            return match ($m[1]) {
                'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => '', 'f' => '', '(' => '(', ')' => ')', '\\' => '\\',
                default => chr(octdec($m[1]) & 0xff),
            };
        }, $s) ?? $s;
    }

    private static function eml(string $abs): ?string
    {
        $msg = Mail::parse((string)file_get_contents($abs, false, null, 0, 10 * 1024 * 1024));
        return "از: {$msg['from']}\nموضوع: {$msg['subject']}\n\n" . $msg['text'];
    }

    // ------------------------------------------------------------ search and re-index

    /** Files whose latest version contains every term, with a short snippet around the first hit. */
    public static function search(Actor $a, array $terms, ?string $pid, int $limit, ?bool &$hasMore = null): array
    {
        $hasMore = false;
        if (!$terms) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        $where = ['t.user_id = ?', 'f.deleted = 0'];
        $args = [$a->userId];
        foreach ($terms as $term) {
            $where[] = 't.body LIKE ?';
            $args[] = '%' . addcslashes($term, '%_\\') . '%';
        }
        if ($pid !== null) {
            $where[] = 't.project_id = ?';
            $args[] = $pid;
        }
        $st = Db::pdo()->prepare('SELECT f.id, f.project_id, f.path, f.category, f.doc_code, f.doc_title, f.revision, f.version_no,
                                         t.body FROM file_text t JOIN files f ON f.id = t.file_id AND f.version_no = t.version_no
                                   WHERE ' . implode(' AND ', $where) . ' ORDER BY f.updated_at DESC LIMIT ' . ($limit + 1));
        $st->execute($args);
        $out = [];
        $candidates = $st->fetchAll();
        $hasMore = count($candidates) > $limit;
        foreach (array_slice($candidates, 0, $limit) as $r) {
            if (!$a->canProject($r['project_id'])) {
                continue;
            }
            if (strtolower(pathinfo((string)$r['path'], PATHINFO_EXTENSION)) === 'pdf' && self::readable((string)$r['body']) === null) {
                continue; // indexed before the readability check: raw bytes, not text (re-index with recheck: ["pdf"])
            }
            $r['snippet'] = self::snippet((string)$r['body'], $terms[0]);
            $r['hits'] = mb_substr_count(mb_strtolower((string)$r['body']), mb_strtolower($terms[0]));
            unset($r['body']);
            $out[] = $r;
        }
        return $out;
    }

    public static function snippet(string $body, string $term, int $width = 220): string
    {
        $pos = mb_stripos($body, $term);
        if ($pos === false) {
            return mb_substr($body, 0, $width);
        }
        $start = max(0, $pos - intdiv($width, 3));
        $s = mb_substr($body, $start, $width);
        return ($start > 0 ? '… ' : '') . trim(preg_replace('/\s+/u', ' ', $s) ?? $s) . ' …';
    }

    /** Index files that have no text yet (after an upgrade): up to `limit` per call. */
    public static function reindex(Actor $a, array $in): array
    {
        $a->require('write');
        $limit = max(1, min(500, (int)($in['limit'] ?? 200)));
        $pid = Util::id($in, 'project_id', false);
        // recheck: ["pdf", "dxf"] re-reads files of these types that were indexed before (e.g. raw PDF bytes) once.
        $recheck = array_values(array_intersect(array_map('strtolower', (array)($in['recheck'] ?? [])), ['pdf', 'dxf']));
        $args = [$a->userId];
        $todo = 'NOT EXISTS (SELECT 1 FROM file_text t WHERE t.file_id = f.id AND t.version_no = f.version_no)';
        if ($recheck) {
            $after = (int)($in['checked_before'] ?? Auth::now());
            $ors = [];
            foreach ($recheck as $ext) {
                $ors[] = 'f.path LIKE ?';
                $args[] = '%.' . $ext;
            }
            $todo = "($todo OR ((" . implode(' OR ', $ors) . ') AND EXISTS (SELECT 1 FROM file_text t WHERE t.file_id = f.id
                      AND t.version_no = f.version_no AND t.created_at < ?)))';
            $args[] = $after;
        }
        if ($pid) {
            $args[] = $pid;
        }
        $sql = 'SELECT f.id, f.project_id, f.path, f.version_no, v.* FROM files f
                  JOIN file_versions v ON v.file_id = f.id AND v.version_no = f.version_no
                 WHERE f.user_id = ? AND f.deleted = 0 AND f.version_no > 0 AND ' . $todo
            . ($pid ? ' AND f.project_id = ?' : '') . " LIMIT $limit";
        $st = Db::pdo()->prepare($sql);
        $st->execute($args);
        $started = Auth::now();
        $done = 0;
        $skipped = 0;
        $end = microtime(true) + 40;
        $rows = $st->fetchAll();
        foreach ($rows as $r) {
            if (!$a->canProject($r['project_id'])) {
                continue;
            }
            if (microtime(true) > $end) {
                break;
            }
            try {
                $abs = Blobs::path($a->userId, $r); // fetched from wherever the project keeps it when not cached here
            } catch (HttpError) {
                $skipped++;
                continue;
            }
            self::index($a, $r['file_id'], $r['project_id'], (int)$r['version_no'], $abs, $r['path'], $r['mime']);
            $done++;
        }
        return ['checked' => count($rows), 'indexed' => $done, 'unavailable_now' => $skipped, 'more' => count($rows) === $limit]
            + ($recheck ? ['recheck' => $recheck, 'checked_before' => $after ?? $started,
                'next_call' => 'call again with the same recheck and checked_before until more=false'] : []);
    }
}
