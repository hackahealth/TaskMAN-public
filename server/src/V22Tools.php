<?php

declare(strict_types=1);

namespace TaskMan;

/** Tools added in 2.2 (besides the memory and company tools). */
final class V22Tools
{
    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $obj = fn (array $p, array $req = []) => ['type' => 'object', 'properties' => (object)$p] + ($req ? ['required' => $req] : []);
        $ref = ['file_id' => $s('string', 'File UUID.'), 'project_id' => $s('string', 'Project UUID (with path).'), 'path' => $s('string', 'File path in the project (with project_id).')];
        return [
            'get_file_content' => [
                'description' => 'Read a project file DIRECTLY in this answer — no download link, no other domain. Text files and '
                    . 'docx/xlsx/pptx/eml: the text (pieces: offset/next_offset). PDF: text, or pages="2-4" for those pages, '
                    . 'as_image=true to SEE pages as images (scans, drawings). Images: shown as an image. mode="bytes": the '
                    . 'file itself as base64 pieces (chunk_index 0…total_chunks-1, check sha256) for any size.',
                'input' => $obj($ref + [
                    'version' => $s('integer', 'Version (default latest).'),
                    'mode' => $s('string', 'auto (default), text, image or bytes.', ['enum' => ['auto', 'text', 'image', 'bytes']]),
                    'pages' => $s('string', 'PDF pages, e.g. "3", "2-4", "1,5" (max 5).'),
                    'as_image' => $s('boolean', 'PDF: render the pages as images.'),
                    'offset' => $s('integer', 'Text: continue from next_offset.'),
                    'chunk_index' => $s('integer', 'bytes: piece number (from 0).'),
                    'chunk_size' => $s('integer', 'bytes: piece size in bytes (default 786432, max 3145728).'),
                ]), 'read' => true,
                'run' => fn (Actor $a, array $i) => FileContent::get($a, $i),
            ],
            'check_document_sync' => [
                'description' => 'Check that every coded document of a project agrees in the MDL (code, revision, status, version), '
                    . 'the MDR (last event) and project memory (one current fact per document). repair=true fixes what is behind. '
                    . 'Every issue / revision / transmittal already updates all four automatically.',
                'input' => $obj(['project_id' => $s('string', 'Project UUID.'), 'repair' => $s('boolean', 'Fix the mismatches.')], ['project_id']),
                'read' => true,
                'run' => fn (Actor $a, array $i) => DocSync::check($a, $i),
            ],
            'import_attachment' => [
                'description' => 'Save a file the user attached in the chat (ChatGPT, or any AI that gives a download link for an '
                    . 'attachment) into TaskMAN — no manual upload. The server downloads it and stores it as a versioned project '
                    . 'file (project_id, path) or a task attachment (target "attachment" + task_id), deduplicated by SHA-256. '
                    . 'In ChatGPT pass the attachment itself as "file".',
                'input' => $obj([
                    'file' => $s('object', 'The attached file: {download_url, file_id, name?, mime_type?} (ChatGPT fills it).', ['properties' => (object)[
                        'download_url' => $s('string', 'Temporary download URL of the attachment.'), 'file_id' => $s('string', 'Attachment id.'),
                        'name' => $s('string', 'File name.'), 'mime_type' => $s('string', 'MIME type.')]]),
                    'project_id' => $s('string', 'Project UUID (for a project file).'),
                    'path' => $s('string', 'Path or folder/ inside the project (default: the file name).'),
                    'name' => $s('string', 'File name if the attachment has none.'),
                    'target' => $s('string', 'file (default) or attachment.', ['enum' => ['file', 'attachment']]),
                    'task_id' => $s('string', 'Task UUID (for target attachment).'),
                    'message' => $s('string', 'What this file is.'),
                    'sha256' => $s('string', 'Optional SHA-256 to verify.'),
                ], ['file']), 'read' => false,
                'meta' => ['openai/fileParams' => ['file']],
                'run' => function (Actor $a, array $i) {
                    $f = is_array($i['file'] ?? null) ? $i['file'] : (is_string($i['file'] ?? null) ? ['download_url' => $i['file']] : []);
                    $url = (string)($f['download_url'] ?? $f['url'] ?? '');
                    if ($url === '') {
                        throw new HttpError(400, 'file.download_url is missing: this AI did not pass the attachment. Use create_upload_link so the user can pick the file.');
                    }
                    $name = (string)($i['name'] ?? $f['name'] ?? $f['file_name'] ?? '');
                    $r = Upload::fromUrl($a, ['url' => $url, 'name' => $name] + array_intersect_key($i, array_flip(['project_id', 'path', 'target', 'task_id', 'message', 'sha256'])));
                    unset($r['source_url']); // signed links are not echoed back
                    return $r + ['imported_from' => 'chat attachment' . (!empty($f['file_id']) ? ' ' . mb_substr((string)$f['file_id'], 0, 64) : '')];
                },
            ],
        ];
    }
}
