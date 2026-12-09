<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2 get_file_content: the file itself inside the MCP answer — no download link, no other domain to reach.
 *  - text files: the text (pieces by offset)
 *  - PDF: text of the chosen pages; as_image renders pages as images (needs poppler)
 *  - images: an MCP image block (scaled down when large, if GD is there)
 *  - docx / xlsx / pptx / eml / dxf: the extracted text (pieces)
 *  - any file: mode "bytes" gives base64 pieces (chunk_index / total_chunks) with the SHA-256 of the file and of the piece
 * Answers carry "_mcp_blocks": Mcp turns them into image / resource content blocks; REST callers get the same data as JSON.
 */
final class FileContent
{
    private const IMAGE_EXT = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    private const MAX_IMAGE = 3 * 1024 * 1024;
    private const DEFAULT_CHUNK = 768 * 1024;
    private const MAX_CHUNK = 3 * 1024 * 1024;
    private const TEXT_PIECE = 60000; // characters of extracted text per answer
    private const MAX_PAGES = 5;

    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $v = FileStore::versionRow($f, isset($in['version']) ? (int)$in['version'] : null);
        $abs = Blobs::path($a->userId, $v);
        $size = (int)$v['size'];
        $ext = strtolower(pathinfo((string)$f['path'], PATHINFO_EXTENSION));
        $mime = (string)($v['mime'] ?: (self::IMAGE_EXT[$ext] ?? 'application/octet-stream'));
        $mode = (string)($in['mode'] ?? 'auto');
        if (!in_array($mode, ['auto', 'text', 'image', 'bytes'], true)) {
            throw new HttpError(400, 'mode must be auto, text, image or bytes');
        }
        $head = ['file_id' => $f['id'], 'path' => $f['path'], 'version' => (int)$v['version_no'], 'latest_version' => (int)$f['version_no'],
            'size' => $size, 'mime' => $mime, 'sha256' => (string)$v['sha256']];
        if ($mode === 'bytes') {
            return $head + self::bytes($abs, $size, $mime, $in, $f, $v);
        }
        if (isset(self::IMAGE_EXT[$ext]) && $mode !== 'text') {
            return $head + self::image($abs, $size, self::IMAGE_EXT[$ext]);
        }
        if ($ext === 'pdf') {
            return $head + self::pdf($a, $abs, $f, $v, $in, $mode === 'image' || !empty($in['as_image']));
        }
        if ($mode === 'image') {
            throw new HttpError(415, 'only images and PDF pages can be returned as images');
        }
        // text or extracted text, in pieces
        $text = TextIndex::text($f['id'], (int)$v['version_no']) ?? TextIndex::extract($abs, (string)$f['path'], $mime);
        if ($text === null || trim($text) === '') {
            return $head + ['content' => null, 'text_status' => 'no_text',
                'hint' => 'This file has no extractable text. Use mode "bytes" to get the file itself in base64 pieces.'];
        }
        return $head + self::piece($text, (int)($in['offset'] ?? 0));
    }

    private static function piece(string $text, int $offset): array
    {
        $total = mb_strlen($text);
        $offset = max(0, min($offset, $total));
        $part = mb_substr($text, $offset, self::TEXT_PIECE);
        $next = $offset + mb_strlen($part);
        return ['content' => $part, 'offset' => $offset, 'characters' => $total, 'has_more' => $next < $total,
            'next_offset' => $next < $total ? $next : null];
    }

    private static function image(string $abs, int $size, string $mime): array
    {
        $bytes = (string)file_get_contents($abs);
        $scaled = false;
        if ($size > self::MAX_IMAGE) {
            if (!function_exists('imagecreatefromstring')) {
                throw new HttpError(413, 'image is larger than 3 MB and GD is not installed to scale it; use mode "bytes"');
            }
            $img = @imagecreatefromstring($bytes);
            if (!$img) {
                throw new HttpError(415, 'image could not be read');
            }
            $w = imagesx($img);
            $h = imagesy($img);
            $k = min(1.0, 2000 / max($w, $h));
            $dst = imagescale($img, max(1, (int)($w * $k)), max(1, (int)($h * $k)));
            ob_start();
            imagejpeg($dst ?: $img, null, 82);
            $bytes = (string)ob_get_clean();
            $mime = 'image/jpeg';
            $scaled = true;
        }
        return ['kind' => 'image', 'scaled' => $scaled, 'image_mime' => $mime,
            '_mcp_blocks' => [['type' => 'image', 'data' => base64_encode($bytes), 'mimeType' => $mime]]];
    }

    /** Pages "3", "2-4" or "1,3,5" (max 5 per answer). */
    private static function pages(string $spec, int $count): array
    {
        $out = [];
        foreach (explode(',', $spec) as $part) {
            if (preg_match('/^\s*(\d+)\s*-\s*(\d+)\s*$/', $part, $m)) {
                for ($p = (int)$m[1]; $p <= (int)$m[2]; $p++) {
                    $out[] = $p;
                }
            } elseif (preg_match('/^\s*(\d+)\s*$/', $part, $m)) {
                $out[] = (int)$m[1];
            }
        }
        $out = array_values(array_unique(array_filter($out, fn ($p) => $p >= 1 && ($count === 0 || $p <= $count))));
        if (count($out) > self::MAX_PAGES) {
            throw new HttpError(400, 'at most ' . self::MAX_PAGES . ' pages per call');
        }
        return $out;
    }

    private static function canExec(): bool
    {
        return function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
    }

    private static function pdf(Actor $a, string $abs, array $f, array $v, array $in, bool $asImage): array
    {
        $count = 0;
        if (self::canExec()) {
            $info = [];
            @exec('pdfinfo ' . escapeshellarg($abs) . ' 2>/dev/null', $info);
            foreach ($info as $line) {
                if (preg_match('/^Pages:\s+(\d+)/', $line, $m)) {
                    $count = (int)$m[1];
                }
            }
        }
        $pages = isset($in['pages']) ? self::pages((string)$in['pages'], $count) : [];
        if ($asImage) {
            if (!self::canExec()) {
                throw new HttpError(503, 'rendering PDF pages needs poppler (pdftoppm) on the server; use text or mode "bytes"');
            }
            $pages = $pages ?: [1];
            $blocks = [];
            $dir = sys_get_temp_dir() . '/tm-pdf-' . bin2hex(random_bytes(6));
            @mkdir($dir, 0700);
            try {
                foreach ($pages as $p) {
                    $code = 1;
                    $o = [];
                    @exec('pdftoppm -f ' . $p . ' -l ' . $p . ' -r 110 -png -singlefile ' . escapeshellarg($abs) . ' ' . escapeshellarg($dir . '/p' . $p) . ' 2>/dev/null', $o, $code);
                    $png = $dir . '/p' . $p . '.png';
                    if ($code !== 0 || !is_file($png)) {
                        throw new HttpError(503, 'pdftoppm is not available on the server');
                    }
                    $blocks[] = ['type' => 'image', 'data' => base64_encode((string)file_get_contents($png)), 'mimeType' => 'image/png'];
                    @unlink($png);
                }
            } finally {
                @rmdir($dir);
            }
            return ['kind' => 'pdf_pages', 'pages' => $pages, 'page_count' => $count ?: null, '_mcp_blocks' => $blocks];
        }
        if ($pages && self::canExec()) {
            $texts = [];
            foreach ($pages as $p) {
                $o = [];
                @exec('pdftotext -enc UTF-8 -layout -f ' . $p . ' -l ' . $p . ' ' . escapeshellarg($abs) . ' - 2>/dev/null', $o);
                $texts[] = ['page' => $p, 'text' => TextIndex::readable(implode("\n", $o)) ?? ''];
            }
            $empty = !array_filter($texts, fn ($t) => trim($t['text']) !== '');
            return ['kind' => 'pdf_text', 'page_count' => $count ?: null, 'pages' => $texts]
                + ($empty ? ['text_status' => 'no_readable_text', 'hint' => 'Scanned pages: call again with as_image=true to see them, or ocr_document.'] : []);
        }
        $text = TextIndex::text($f['id'], (int)$v['version_no']) ?? TextIndex::extract($abs, (string)$f['path'], 'application/pdf');
        if ($text === null || trim($text) === '') {
            return ['kind' => 'pdf_text', 'page_count' => $count ?: null, 'content' => null, 'text_status' => 'no_readable_text',
                'hint' => 'No text layer (scan). Call again with as_image=true and pages="1-3" to see the pages, or run ocr_document.'];
        }
        return ['kind' => 'pdf_text', 'page_count' => $count ?: null] + self::piece($text, (int)($in['offset'] ?? 0));
    }

    private static function bytes(string $abs, int $size, string $mime, array $in, array $f, array $v): array
    {
        $chunk = max(64 * 1024, min(self::MAX_CHUNK, (int)($in['chunk_size'] ?? self::DEFAULT_CHUNK)));
        $total = max(1, (int)ceil($size / $chunk));
        $i = max(0, (int)($in['chunk_index'] ?? 0));
        if ($i >= $total) {
            throw new HttpError(400, "chunk_index must be below total_chunks ($total)");
        }
        $fh = fopen($abs, 'rb');
        if (!$fh) {
            throw new HttpError(500, 'file is not readable on the server');
        }
        fseek($fh, $i * $chunk);
        $data = (string)fread($fh, $chunk);
        fclose($fh);
        $b64 = base64_encode($data);
        return ['kind' => 'bytes', 'chunk_index' => $i, 'chunk_size' => $chunk, 'total_chunks' => $total, 'chunk_bytes' => strlen($data),
            'chunk_sha256' => hash('sha256', $data), 'has_more' => $i + 1 < $total, 'next_chunk_index' => $i + 1 < $total ? $i + 1 : null,
            'content_base64' => $b64,
            'join' => 'Decode every chunk from 0 to total_chunks-1 in order and concatenate; the whole file must match sha256.'];
    }
}
