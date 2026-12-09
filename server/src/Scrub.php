<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Cleans the metadata of a file before it leaves through the portal: Office files (docx/xlsx/pptx …) get the
 * document's preparer as author / last editor and the company as company, comment and tracked-change authors are
 * replaced by the preparer; PDF Author / Creator / Producer and XMP creator fields that name an AI or a tool are
 * blanked (same length, so the file stays valid). The stored file is never changed.
 */
final class Scrub
{
    private const AI_WORDS = ['claude', 'anthropic', 'openai', 'chatgpt', 'gpt', 'gemini', 'bard', 'copilot', 'llama', 'mistral',
        'deepseek', 'grok', 'qwen', 'perplexity', 'cohere', 'taskman', 'python-docx', 'openpyxl', 'reportlab', 'docx4j', 'ollama'];
    private const OFFICE = ['docx', 'docm', 'dotx', 'xlsx', 'xlsm', 'pptx', 'pptm'];

    /** Words that must not reach the outside: AI / tool words and the names of this workspace's AI connections. */
    public static function suspectWords(int $uid): array
    {
        $st = Db::pdo()->prepare('SELECT name, model FROM agents WHERE user_id = ?');
        $st->execute([$uid]);
        $w = self::AI_WORDS;
        foreach ($st->fetchAll() as $a) {
            foreach ([$a['name'], $a['model']] as $x) {
                if (is_string($x) && mb_strlen(trim($x)) >= 3) {
                    $w[] = mb_strtolower(trim($x));
                }
            }
        }
        return array_values(array_unique($w));
    }

    /** Returns a path to a cleaned temporary copy, or $src itself when nothing needs cleaning. */
    public static function copy(string $src, string $ext, ?string $author, ?string $company, array $suspect): string
    {
        try {
            if (in_array($ext, self::OFFICE, true) && class_exists(\ZipArchive::class)) {
                return self::office($src, (string)$author, (string)$company, $suspect);
            }
            if ($ext === 'pdf') {
                return self::pdf($src, $suspect);
            }
        } catch (\Throwable $e) {
            error_log('TaskMAN scrub: ' . $e->getMessage());
        }
        return $src;
    }

    private static function office(string $src, string $author, string $company, array $suspect): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tmo');
        copy($src, $tmp);
        $z = new \ZipArchive();
        if ($z->open($tmp) !== true) {
            @unlink($tmp);
            return $src;
        }
        $x = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $core = $z->getFromName('docProps/core.xml');
        if ($core !== false) {
            foreach (['dc:creator', 'cp:lastModifiedBy'] as $tag) {
                $core = preg_replace("#<$tag(\s[^>]*)?>.*?</$tag>|<$tag(\s[^>]*)?/>#s", "<$tag>" . $x($author) . "</$tag>", $core) ?? $core;
            }
            $z->addFromString('docProps/core.xml', $core);
        }
        $app = $z->getFromName('docProps/app.xml');
        if ($app !== false) {
            $app = preg_replace('#<Company>.*?</Company>|<Company/>#s', '<Company>' . $x($company) . '</Company>', $app) ?? $app;
            $app = preg_replace_callback('#<(Application|Manager)>(.*?)</\1>#s',
                fn($m) => self::hasSuspect($m[2], $suspect) ? "<{$m[1]}>Microsoft Office</{$m[1]}>" : $m[0], $app) ?? $app;
            $z->addFromString('docProps/app.xml', $app);
        }
        // Comment and tracked-change authors (w:author / w:initials), Excel comment authors, PowerPoint comment authors.
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if (!preg_match('#^(word/.*\.xml|xl/comments\d*\.xml|xl/threadedComments/.*\.xml|xl/persons/.*\.xml|ppt/commentAuthors\.xml)$#', $n)) {
                continue;
            }
            $c = $z->getFromIndex($i);
            if ($c === false) {
                continue;
            }
            $new = preg_replace('#\bw:author="[^"]*"#', 'w:author="' . $x($author) . '"', $c) ?? $c;
            $new = preg_replace('#\bw:initials="[^"]*"#', 'w:initials=""', $new) ?? $new;
            $new = preg_replace('#<author>.*?</author>#s', '<author>' . $x($author) . '</author>', $new) ?? $new;
            $new = preg_replace('#\b(displayName|name)="([^"]*)"#', '$1="' . $x($author) . '"', $n === 'ppt/commentAuthors.xml'
                || str_starts_with($n, 'xl/persons/') ? $new : '') ?: $new;
            if ($new !== $c) {
                $z->addFromString($n, $new);
            }
        }
        $z->close();
        return $tmp;
    }

    private static function hasSuspect(string $s, array $suspect): bool
    {
        $l = mb_strtolower($s);
        foreach ($suspect as $w) {
            if ($w !== '' && str_contains($l, $w)) {
                return true;
            }
        }
        return false;
    }

    private static function pdf(string $src, array $suspect): string
    {
        $size = (int)filesize($src);
        if ($size <= 0 || $size > 200 * 1024 * 1024) {
            return $src;
        }
        $b = (string)file_get_contents($src);
        $blank = fn(string $s) => str_repeat(' ', strlen($s));
        $n = 0;
        // Info dictionary: /Author (…) always, /Creator /Producer when they name an AI or a tool. Same length = xref stays valid.
        $out = preg_replace_callback('#/(Author|Creator|Producer)(\s*)(\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>)#',
            function ($m) use ($blank, $suspect, &$n) {
                $val = $m[3];
                $inner = substr($val, 1, -1);
                $plain = $val[0] === '<' ? (string)@hex2bin(preg_replace('/[^0-9A-Fa-f]/', '', $inner) ?? '') : $inner;
                if ($m[1] !== 'Author' && !self::hasSuspect(str_replace("\0", '', $plain), $suspect)) {
                    return $m[0];
                }
                $n++;
                return '/' . $m[1] . $m[2] . $val[0] . ($val[0] === '<' ? preg_replace('/[0-9A-Fa-f]/', '0', $inner) : $blank($inner)) . substr($val, -1);
            }, $b) ?? $b;
        // XMP: <dc:creator>…</dc:creator> always, <xmp:CreatorTool> / <pdf:Producer> when they name an AI or a tool.
        $out = preg_replace_callback('#<(dc:creator|xmp:CreatorTool|pdf:Producer|pdf:Author)>(.*?)</\1>#s',
            function ($m) use ($blank, $suspect, &$n) {
                if (!in_array($m[1], ['dc:creator', 'pdf:Author'], true) && !self::hasSuspect($m[2], $suspect)) {
                    return $m[0];
                }
                $n++;
                $inner = preg_replace_callback('#(^|>)([^<]*)#', fn($t) => $t[1] . $blank($t[2]), $m[2]) ?? $m[2];
                return "<{$m[1]}>$inner</{$m[1]}>";
            }, $out) ?? $out;
        if ($n === 0 || strlen($out) !== strlen($b)) {
            return $src;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tmp');
        file_put_contents($tmp, $out);
        return $tmp;
    }
}
