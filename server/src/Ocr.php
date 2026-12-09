<?php

declare(strict_types=1);

namespace TaskMan;

final class Ocr
{
    private static function command(array $cmd, int $seconds = 60): string
    {
        if (!function_exists('proc_open')) {
            throw new HttpError(503, 'OCR tools are not installed');
        }
        $p = proc_open($cmd, [0 => ['pipe','r'],1 => ['pipe','w'],2 => ['pipe','w']], $pipes);
        if (!is_resource($p)) {
            throw new HttpError(503, 'OCR tools are not installed');
        }fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $end = microtime(true) + $seconds;
        do {
            $out .= stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $status = proc_get_status($p);
            if (!$status['running']) {
                break;
            }if (strlen($out) > 8000000) {
                break;
            }usleep(50000);
        } while (microtime(true) < $end);
        if ($status['running']) {
            proc_terminate($p, 9);
        }$out .= stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        if ($status['running'] || $status['exitcode'] !== 0) {
            throw new HttpError(503, 'OCR failed; install Poppler, Tesseract and the selected language data');
        }return $out;
    }
    public static function extract(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $a->requireLevel($f['project_id'], 'editor');
        $v = FileStore::versionRow($f, isset($in['version']) ? (int)$in['version'] : null);
        $lang = (string)($in['language'] ?? 'eng');
        if (!preg_match('/^(eng|fas|ara)(\+(eng|fas|ara))*$/', $lang)) {
            throw new HttpError(400, 'supported OCR languages: eng, fas, ara');
        }
        $first = max(1, (int)($in['first_page'] ?? 1));
        $last = max($first, min($first + 4, (int)($in['last_page'] ?? $first)));
        $src = Blobs::path($a->userId, $v);
        $dir = sys_get_temp_dir().'/tm-ocr-'.bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        $parts = [];
        try {
            $ext = strtolower(pathinfo($f['path'], PATHINFO_EXTENSION));
            if ($ext === 'pdf') {
                for ($page = $first;$page <= $last;$page++) {
                    self::command(['pdftoppm','-f',(string)$page,'-l',(string)$page,'-r','150','-png','-singlefile',$src,$dir.'/page']);
                    $parts[] = '[page '.$page."]\n".self::command(['tesseract',$dir.'/page.png','stdout','-l',$lang]);
                    @unlink($dir.'/page.png');
                }
            } elseif (in_array($ext, ['png','jpg','jpeg','tif','tiff'], true)) {
                $parts[] = self::command(['tesseract',$src,'stdout','-l',$lang]);
            } else {
                throw new HttpError(415, 'OCR supports PDF and raster images');
            }
            $text = implode("\n\n", $parts);
            if (mb_strlen(trim($text)) < 3) {
                throw new HttpError(422, 'no readable text found');
            }
            $existing = TextIndex::text($f['id'], (int)$v['version_no']);
            $text = mb_substr(($first > 1 ? $existing."\n" : '').$text, 0, 1000000);
            Db::pdo()->prepare('REPLACE INTO file_text(file_id,version_no,user_id,project_id,chars,body,created_at) VALUES (?,?,?,?,?,?,?)')->execute([$f['id'],$v['version_no'],$a->userId,$f['project_id'],mb_strlen($text),$text,Auth::now()]);
            Db::pdo()->prepare('DELETE FROM knowledge_chunks WHERE file_id=? AND version_no=?')->execute([$f['id'],$v['version_no']]);
            History::log($a, $f['project_id'], null, 'document_ocr', $f['path'].' v'.$v['version_no'].' pages '.$first.'-'.$last);
            return ['file_id' => $f['id'],'version' => (int)$v['version_no'],'first_page' => $first,'last_page' => $last,'characters' => mb_strlen($text),'note' => 'OCR text must be checked against the original page before confirming facts.'];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }@rmdir($dir);
        }
    }
}
