<?php

declare(strict_types=1);

namespace TaskMan;

/** Private, version-bound, revocable preview tickets. No office file leaves this server. */
final class Preview
{
    public static function create(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $v = FileStore::versionRow($f, isset($in['version']) ? (int)$in['version'] : null);
        $token = Http::bearer();
        if (!$token) {
            throw new HttpError(400, 'preview tickets require a session token');
        }
        $id = bin2hex(random_bytes(24));
        $now = Auth::now();
        Db::pdo()->prepare('DELETE FROM preview_tickets WHERE expires_at<?')->execute([$now]);
        Db::pdo()->prepare('INSERT INTO preview_tickets (id,token_hash,file_id,version_no,expires_at) VALUES (?,?,?,?,?)')->execute([$id,hash('sha256', $token),$f['id'],$v['version_no'],$now + 300000]);
        return ['preview_url' => rtrim(Http::$baseUrl, '/').'/api/preview/'.$id,'version' => (int)$v['version_no'],'expires_in_seconds' => 300];
    }
    public static function serve(string $ticket): never
    {
        $q = Db::pdo()->prepare('SELECT * FROM preview_tickets WHERE id=? AND expires_at>?');
        $q->execute([$ticket,Auth::now()]);
        $t = $q->fetch();
        if (!$t) {
            throw new HttpError(410, 'preview expired; reopen it');
        }
        $a = Auth::actor(false, $t['token_hash']);
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, ['file_id' => $t['file_id']]);
        $v = FileStore::versionRow($f, (int)$t['version_no']);
        $src = Blobs::path($a->userId, $v);
        $ext = strtolower(pathinfo($f['path'], PATHINFO_EXTENSION));
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'self'; form-action 'none'");
        header('Cache-Control: no-store');
        if ($ext === 'pdf') {
            self::inline($src, 'application/pdf', basename($f['path']));
        }
        if (in_array($ext, ['jpg','jpeg','png','gif','webp'], true)) {
            self::inline($src, FileStore::guessMime($f['path'], (string)file_get_contents($src, false, null, 0, 100)), basename($f['path']));
        }
        if (in_array($ext, ['xlsx','xlsm'], true)) {
            self::sheet($src);
        }
        if ($ext === 'docx' && ($_GET['format'] ?? '') !== 'pdf') {
            self::word($src);
        }
        if (in_array($ext, ['doc','docx','odt','rtf','xls','ods','ppt','pptx'], true)) {
            $pdf = self::convert($src, $ext, $v['sha256']);
            self::inline($pdf, 'application/pdf', basename($f['path']).'.pdf');
        }
        $text = TextIndex::extract($src, $f['path'], (string)$v['mime']);
        if ($text === null) {
            throw new HttpError(415, 'این نوع فایل پیش‌نمایش ندارد؛ دانلود همچنان در دسترس است.');
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><pre dir="auto" style="white-space:pre-wrap">'.htmlspecialchars(mb_substr($text, 0, 500000), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</pre>';
        exit;
    }
    private static function inline(string $path, string $mime, string $name): never
    {
        header('Content-Type: '.$mime);
        header("Content-Disposition: inline; filename*=UTF-8''".rawurlencode($name));
        $size = filesize($path);
        $start = 0;
        $end = $size - 1;
        header('Accept-Ranges: bytes');
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] === '') {
                $start = max(0, $size - (int)$m[2]);
            } else {
                $start = (int)$m[1];
            }
            if ($m[1] !== '' && $m[2] !== '') {
                $end = min($end, (int)$m[2]);
            }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Length: '.($end - $start + 1));
        $h = fopen($path, 'rb');
        fseek($h, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($h)) {
            $b = fread($h, min(65536, $remaining));
            echo $b;
            $remaining -= strlen($b);
        }fclose($h);
        exit;
    }
    public static function convert(string $src, string $ext, string $sha): string
    {
        $base = Storage::privateDir(rtrim((string)Config::get('storage_dir'), '/').'/previews');
        $dest = $base.'/'.$sha.'.pdf';
        if (is_file($dest)) {
            return $dest;
        }
        if (!function_exists('proc_open')) {
            throw new HttpError(503, 'تبدیل پیش‌نمایش روی سرور فعال نیست. LibreOffice را نصب کنید.');
        }
        $dir = Storage::privateDir($base.'/'.bin2hex(random_bytes(12)));
        copy($src, $dir.'/source.'.$ext);
        $cmd = ['libreoffice','-env:UserInstallation=file://'.$dir.'/profile','--headless','--nologo','--nodefault','--norestore','--convert-to','pdf','--outdir',$dir,$dir.'/source.'.$ext];
        $proc = proc_open($cmd, [0 => ['pipe','r'],1 => ['file',$dir.'/convert.log','a'],2 => ['file',$dir.'/convert.log','a']], $pipes);
        if (!is_resource($proc)) {
            throw new HttpError(503, 'LibreOffice is required for office previews');
        }fclose($pipes[0]);
        $until = microtime(true) + 45;
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }usleep(100000);
        } while (microtime(true) < $until);
        if ($status['running']) {
            proc_terminate($proc, 9);
        }proc_close($proc);
        $ok = is_file($dir.'/source.pdf');
        if ($ok) {
            rename($dir.'/source.pdf', $dest);
        }
        self::removeDir($dir);
        if (!$ok) {
            throw new HttpError(503, 'پیش‌نمایش ساخته نشد؛ فایل ممکن است رمزدار یا خراب باشد، یا LibreOffice نصب نباشد.');
        }return $dest;
    }
    private static function removeDir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            if ($f->isDir()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }@rmdir($dir);
    }
    private static function word(string $src): never
    {
        $z = new \ZipArchive();
        if ($z->open($src) !== true) {
            throw new HttpError(415, 'invalid document');
        }
        $stat = $z->statName('word/document.xml');
        if (!$stat || $stat['size'] > 20000000) {
            throw new HttpError(413, 'document is too large for preview');
        }
        $dom = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($z->getFromName('word/document.xml'), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        if (!$ok || $dom->doctype) {
            throw new HttpError(415, 'invalid document XML');
        }
        $escape = fn ($s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $render = function ($node) use (&$render, $escape): string {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                return '';
            }
            $name = $node->localName;
            if (in_array($name, ['pPr','rPr','sectPr','tblPr','tcPr','trPr'], true)) {
                return '';
            }
            if ($name === 't') {
                return $escape($node->textContent);
            }
            if ($name === 'tab') {
                return '&emsp;';
            }if ($name === 'br') {
                return '<br>';
            }
            $inner = '';
            foreach ($node->childNodes as $child) {
                $inner .= $render($child);
            }
            $tag = match($name) {
                'p' => 'p','tbl' => 'table','tr' => 'tr','tc' => 'td',default => 'span'
            };
            if ($name === 'r') {
                foreach ($node->childNodes as $child) {
                    if ($child->localName === 'rPr') {
                        foreach ($child->childNodes as $prop) {
                            if ($prop->localName === 'b') {
                                $inner = '<strong>'.$inner.'</strong>';
                            }if ($prop->localName === 'i') {
                                $inner = '<em>'.$inner.'</em>';
                            }
                        }
                    }
                }
            }
            return '<'.$tag.' dir="auto">'.$inner.'</'.$tag.'>';
        };
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><style>body{font-family:sans-serif;margin:2em;line-height:1.8;background:#eee}article{background:white;padding:2em;max-width:900px;margin:auto}table{border-collapse:collapse;width:100%}td{border:1px solid #bbb;padding:6px}</style><p dir="rtl">پیش‌نمایش محتوای ورد؛ برای صفحه‌بندی دقیق، نمای PDF را انتخاب کنید.</p><article>';
        foreach ($dom->getElementsByTagNameNS('*', 'body') as $body) {
            foreach ($body->childNodes as $node) {
                echo $render($node);
            }
        }
        echo '</article>';
        $z->close();
        exit;
    }

    private static function sheet(string $src): never
    {
        $z = new \ZipArchive();
        if ($z->open($src) !== true) {
            throw new HttpError(415, 'invalid workbook');
        }
        $expanded = 0;
        for ($i = 0;$i < $z->numFiles;$i++) {
            $stat = $z->statIndex($i);
            $expanded += $stat['size'];
            if ($stat['size'] > 20000000 || $expanded > 100000000 || $i > 20000) {
                throw new HttpError(413, 'workbook is too large for preview');
            }
        }
        $shared = [];
        $xml = $z->getFromName('xl/sharedStrings.xml') ?: '';
        if (preg_match_all('#<si\b[^>]*>(.*?)</si>#s', $xml, $m)) {
            foreach ($m[1] as $s) {
                $shared[] = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        $rels = [];
        if (preg_match_all('#<Relationship\b([^>]+)/?>#s', $z->getFromName('xl/_rels/workbook.xml.rels') ?: '', $m)) {
            foreach ($m[1] as $attrs) {
                preg_match('/Id="([^"]+)"/', $attrs, $id);
                preg_match('/Target="([^"]+)"/', $attrs, $target);
                if (isset($id[1],$target[1])) {
                    $rels[$id[1]] = str_starts_with($target[1], '/') ? ltrim($target[1], '/') : 'xl/'.$target[1];
                }
            }
        }
        $sheets = [];
        if (preg_match_all('#<sheet\b([^>]+)/?>#s', $z->getFromName('xl/workbook.xml') ?: '', $m)) {
            foreach ($m[1] as $attrs) {
                preg_match('/name="([^"]+)"/', $attrs, $name);
                preg_match('/r:id="([^"]+)"/', $attrs, $id);
                if (isset($name[1],$id[1],$rels[$id[1]])) {
                    $sheets[] = ['name' => html_entity_decode($name[1], ENT_QUOTES | ENT_XML1, 'UTF-8'),'path' => $rels[$id[1]]];
                }
            }
        }
        $pick = max(0, min(count($sheets) - 1, (int)($_GET['sheet'] ?? 0)));
        $sheet = $sheets[$pick] ?? null;
        if (!$sheet) {
            throw new HttpError(415, 'no worksheets');
        }
        $esc = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><style>body{font-family:sans-serif}td,th{border:1px solid #ddd;padding:5px;min-width:70px}table{border-collapse:collapse}nav{position:sticky;top:0;background:white;padding:12px}a{margin:8px}</style><nav>';
        foreach ($sheets as $i => $s) {
            echo '<a href="?sheet='.$i.'">'.$esc($s['name']).'</a>';
        }echo '</nav><p dir="rtl">نمای داده‌ها؛ فرمول‌ها اجرا نمی‌شوند. قالب‌بندی و نمودارها ممکن است نمایش داده نشوند.</p><table>';
        $body = $z->getFromName($sheet['path']) ?: '';
        $count = 0;
        if (preg_match_all('#<row\b[^>]*>(.*?)</row>#s', $body, $rows)) {
            foreach ($rows[1] as $row) {
                if (++$count > 5000) {
                    break;
                }echo '<tr>';
                $col = 0;
                if (preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $row, $cells, PREG_SET_ORDER)) {
                    foreach ($cells as $c) {
                        preg_match('/\br="([A-Z]+)\d+"/', $c[1], $ref);
                        $n = 0;
                        foreach (str_split($ref[1] ?? 'A') as $ch) {
                            $n = $n * 26 + ord($ch) - 64;
                        }$n = min(1000, $n);
                        while (++$col < $n) {
                            echo '<td></td>';
                        }
                        $x = $c[2] ?? '';
                        preg_match('#<v>(.*?)</v>#s', $x, $v);
                        $value = $v[1] ?? strip_tags($x);
                        if (str_contains($c[1], 't="s"')) {
                            $value = $shared[(int)$value] ?? '';
                        }echo '<td dir="auto">'.$esc(html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8')).'</td>';
                    }
                }
                echo '</tr>';
            }
        }
        echo '</table>';
        if ($count > 5000) {
            echo '<p>نمایش به ۵۰۰۰ ردیف محدود شده است.</p>';
        }$z->close();
        exit;
    }
}
