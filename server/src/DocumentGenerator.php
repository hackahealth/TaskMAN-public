<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Letters and documents generated from structured fields and the project standard (fonts, page, margins, language,
 * letter numbering, logos, optional DOCX template with {{field}} placeholders). Missing required fields never get made
 * up: the output is a draft with a visible "missing" marker and the list of what is missing. Every generation keeps a
 * manifest (standard version, fields, sources with exact versions) so the result can be traced and reproduced.
 */
final class DocumentGenerator
{
    public const SQL = 'CREATE TABLE IF NOT EXISTS doc_generations (
  id               CHAR(36) PRIMARY KEY,
  user_id          INT NOT NULL,
  project_id       CHAR(36) NOT NULL,
  file_id          CHAR(36) NOT NULL,
  version_no       INT NOT NULL,
  kind             VARCHAR(16) NOT NULL,
  standard_version INT NOT NULL,
  fields           MEDIUMTEXT NOT NULL,
  missing          TEXT NULL,
  sources          TEXT NULL,
  warnings         TEXT NULL,
  author           VARCHAR(64) NOT NULL,
  created_at       BIGINT NOT NULL,
  INDEX (file_id),
  INDEX (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private const REQUIRED = ['letter' => ['to', 'subject', 'body'], 'document' => ['doc_code', 'title', 'sections']];
    private const LABELS = [
        'fa' => ['number' => 'شماره', 'date' => 'تاریخ', 'to' => 'به', 'cc' => 'رونوشت', 'subject' => 'موضوع', 'reference' => 'عطف',
            'attachments' => 'پیوست‌ها', 'code' => 'کد مدرک', 'revision' => 'ویرایش', 'rev_table' => 'جدول ویرایش‌ها',
            'rev_date' => 'تاریخ', 'rev_desc' => 'شرح', 'rev_by' => 'تهیه', 'missing' => 'مقدار ندارد', 'draft' => 'پیش‌نویس'],
        'en' => ['number' => 'No.', 'date' => 'Date', 'to' => 'To', 'cc' => 'Cc', 'subject' => 'Subject', 'reference' => 'Ref.',
            'attachments' => 'Attachments', 'code' => 'Document code', 'revision' => 'Revision', 'rev_table' => 'Revision history',
            'rev_date' => 'Date', 'rev_desc' => 'Description', 'rev_by' => 'By', 'missing' => 'MISSING', 'draft' => 'DRAFT'],
    ];

    public static function generate(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $a->requireLevel($pid, 'editor');
        $kind = (string)($in['kind'] ?? 'letter');
        if (!isset(self::REQUIRED[$kind])) {
            throw new HttpError(400, 'kind must be letter or document');
        }
        $format = (string)($in['format'] ?? 'docx');
        if (!in_array($format, ['docx', 'pdf'], true)) {
            throw new HttpError(400, 'format must be docx or pdf');
        }
        $fields = $in['fields'] ?? [];
        if (!is_array($fields) || ($fields && array_is_list($fields))) {
            throw new HttpError(400, 'fields must be an object');
        }
        $std = ProjectStandards::get($a, ['project_id' => $pid] + (isset($in['standard_version']) ? ['version'=>(int)$in['standard_version']] : []));
        $s = $std['data'] ?? [];
        $lang = in_array($in['language'] ?? null, ['fa', 'en'], true) ? $in['language'] : (($s['language'] ?? 'fa') === 'en' ? 'en' : 'fa');
        $sources = self::sources($a, $pid, $in['sources'] ?? []);
        return Atomic::run($a->userId, function () use ($a, $p, $pid, $kind, $format, $fields, $std, $s, $lang, $sources, $in) {
            $warnings = [];
            if ((int)$std['version'] === 0) $warnings[] = 'No project standard is configured; defaults are not an approved project standard.';
            if ($kind === 'letter' && empty($fields['number'])) {
                $fields['number'] = self::reserveNumber($a, $p, $s);
            }
            $fields['date'] ??= date('Y-m-d');
            $missing = [];
            foreach (self::REQUIRED[$kind] as $k) {
                if (!isset($fields[$k]) || $fields[$k] === '' || $fields[$k] === []) {
                    $missing[] = $k;
                }
            }
            $fonts = ['fa' => (string)($s['font']['fa'] ?? 'Vazirmatn'), 'en' => (string)($s['font']['en'] ?? 'Calibri')];
            foreach (array_unique([...array_values($fonts), ...(!empty($s['font']['formula']) ? [(string)$s['font']['formula']] : [])]) as $font) {
                if (!self::fontInstalled($font)) {
                    $warnings[] = "font \"$font\" is not installed on the server: the DOCX names it (Word uses it where installed); a PDF made here would use another font";
                }
            }
            if ($format === 'pdf' && !empty($s['qa']['require_installed_fonts']) && $warnings) {
                throw new HttpError(409, 'PDF requires configured fonts installed on this server; see project standard qa.require_installed_fonts');
            }
            $template = $s['templates'][$kind] ?? null;
            if ($template) {
                $templateId = is_array($template) ? (string)($template['file_id']??'') : (string)$template;
                $tf = FileStore::resolve($a,['file_id'=>$templateId]);
                $tv = FileStore::versionRow($tf,is_array($template) && isset($template['version'])?(int)$template['version']:null);
                $sources[] = ['file_id'=>$tf['id'],'path'=>$tf['path'],'version'=>(int)$tv['version_no'],'role'=>'template','sha256'=>$tv['sha256']];
                [$docx, $tw] = self::fromTemplate($a, $pid, $templateId, $fields, $missing, $lang, (int)$tv['version_no']);
                $warnings = [...$warnings, ...$tw];
            } else {
                $docx = self::build($a, $p, $kind, $fields, $missing, $s, $lang, $fonts);
            }
            $base = $kind === 'letter' ? (string)$fields['number'] : (string)($fields['doc_code'] ?? 'document');
            $name = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $base) ?: $kind;
            $path = Util::str($in, 'path', 500) ?? ('generated/' . $name . ($missing ? '-draft' : '') . '.' . $format);
            $bytes = $docx;
            if ($format === 'pdf') {
                $tmp = tempnam(sys_get_temp_dir(), 'tmgen');
                file_put_contents($tmp, $docx);
                try {
                    $bytes = (string)file_get_contents(Preview::convert($tmp, 'docx', hash('sha256', $docx)));
                } finally {
                    @unlink($tmp);
                }
            }
            $saved = FileStore::store($a, $pid, $path, $bytes, null, ($missing ? 'draft: missing ' . implode(', ', $missing) : 'generated')
                . " from standard v{$std['version']}");
            $info = ['file_id' => $saved['file_id'], 'category' => $kind === 'letter' ? 'letter' : 'document', 'doc_lang' => $lang,
                'doc_status' => 'draft'];
            if ($kind === 'letter') {
                $info += ['direction' => 'out', 'doc_code' => (string)$fields['number'], 'doc_title' => (string)($fields['subject'] ?? ''),
                    'party' => is_string($fields['to'] ?? null) ? $fields['to'] : null, 'letter_state' => null];
            } else {
                $info += ['doc_title' => (string)($fields['title'] ?? '')] + (!empty($fields['doc_code']) ? ['doc_code' => (string)$fields['doc_code']] : [])
                    + (!empty($fields['revision']) ? ['revision' => (string)$fields['revision']] : []);
            }
            Documents::setInfo($a, array_filter($info, fn ($v) => $v !== null && $v !== ''));
            $id = Sync::uuid();
            Db::pdo()->prepare('INSERT INTO doc_generations (id, user_id, project_id, file_id, version_no, kind, standard_version, fields, missing,
                                sources, warnings, author, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $a->userId, $pid, $saved['file_id'], $saved['version'], $kind, (int)$std['version'],
                    json_encode($fields, JSON_UNESCAPED_UNICODE), json_encode($missing), json_encode($sources, JSON_UNESCAPED_UNICODE),
                    json_encode($warnings, JSON_UNESCAPED_UNICODE), $a->name, Auth::now()]);
            History::log($a, $pid, null, 'document_generated', "$path v{$saved['version']}" . ($missing ? ' (draft, missing: ' . implode(', ', $missing) . ')' : ''));
            return ['file_id' => $saved['file_id'], 'path' => $path, 'version' => $saved['version'], 'draft' => (bool)$missing,
                'missing' => $missing, 'warnings' => $warnings, 'number' => $fields['number'] ?? null, 'generation_id' => $id,
                'standard_version' => (int)$std['version'], 'sha256'=>$saved['sha256'], 'qa_required'=>!empty($s['qa']['required']), 'needs_visual_review'=>true];
        });
    }

    /** The manifest of a generated file version: standard version, fields, sources and warnings. */
    public static function manifest(Actor $a, array $in): array
    {
        $a->require('read');
        $f = FileStore::resolve($a, $in);
        $st = Db::pdo()->prepare('SELECT * FROM doc_generations WHERE file_id = ? AND user_id = ? ORDER BY version_no DESC');
        $st->execute([$f['id'], $a->userId]);
        return ['generations' => array_map(function ($r) use ($a, $f) {
            foreach (['fields', 'missing', 'sources', 'warnings'] as $k) {
                $r[$k] = json_decode((string)$r[$k], true);
            }
            $r['version_no'] = (int)$r['version_no'];
            $r['standard_version'] = (int)$r['standard_version'];
            $v = FileStore::versionRow($f,$r['version_no']);
            $r['sha256'] = $v['sha256'];
            $r['source_hashes'] = array_map(function ($source) use ($a) {
                try {
                    $sf = FileStore::resolve($a,['file_id'=>$source['file_id']]);
                    $sv = FileStore::versionRow($sf,(int)$source['version']);
                    return ['file_id'=>$sf['id'],'version'=>(int)$sv['version_no'],'sha256'=>$sv['sha256']];
                } catch (HttpError $e) {
                    return ['file_id'=>$source['file_id'],'version'=>$source['version'],'unavailable'=>true];
                }
            }, $r['sources']??[]);
            $r['standard'] = $r['standard_version'] === 0 ? [] : ProjectStandards::get($a,['project_id'=>$f['project_id'],'version'=>$r['standard_version']])['data']??[];
            $r['qa'] = DocumentQa::get($a,['file_id'=>$f['id'],'version'=>$r['version_no']]);
            return Util::withTime($r);
        }, $st->fetchAll())];
    }

    private static function sources(Actor $a, string $pid, mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, 50) : [] as $s) {
            $f = FileStore::resolve($a, ['file_id' => $s['file_id'] ?? null]);
            if ($f['project_id'] !== $pid) {
                throw new HttpError(403, 'a source belongs to another project');
            }
            $v = (int)($s['version'] ?? $f['version_no']);
            if ($v < 1 || $v > (int)$f['version_no']) {
                throw new HttpError(404, 'source version not found: ' . $f['path']);
            }
            $vr = FileStore::versionRow($f,$v);
            $out[] = ['file_id' => $f['id'], 'path' => $f['path'], 'version' => $v];
        }
        return $out;
    }

    /** Next letter number by the standard's pattern, e.g. "{code}-L-{seq:000}"; reserved even when the letter stays a draft. */
    private static function reserveNumber(Actor $a, array $p, array $s): string
    {
        $key = 'letterseq:' . $p['id'];
        $seq = (int)(Settings::get($a->userId, $key) ?? 0) + 1;
        Settings::set($a->userId, $key, $seq);
        $pattern = (string)($s['letter']['number_pattern'] ?? '{code}-L-{seq:000}');
        return preg_replace_callback('/\{(\w+)(?::(0+))?\}/', function ($m) use ($p, $seq) {
            return match ($m[1]) {
                'seq' => str_pad((string)$seq, strlen($m[2] ?? '') ?: 1, '0', STR_PAD_LEFT),
                'code' => (string)($p['code'] ?: strtoupper(substr($p['id'], 0, 6))),
                'year' => date('Y'),
                default => $m[0],
            };
        }, $pattern) ?? (string)$seq;
    }

    private static function fontInstalled(string $font): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $out = [];
        @exec('fc-list : family 2>/dev/null', $out);
        foreach ($out as $l) {
            foreach (explode(',', $l) as $fam) {
                if (strcasecmp(trim($fam), $font) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------------------------ DOCX

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function para(string $text, bool $rtl, array $o = []): string
    {
        $ppr = (in_array($o['style']??'', ['Title','Heading1','Heading2'],true) ? '<w:keepNext/>' : '') . ($rtl ? '<w:bidi/>' : '') . (isset($o['align']) ? '<w:jc w:val="' . $o['align'] . '"/>' : '')
            . (isset($o['style']) ? '<w:pStyle w:val="' . $o['style'] . '"/>' : '');
        $rpr = ($rtl ? '<w:rtl/>' : '') . (!empty($o['bold']) ? '<w:b/><w:bCs/>' : '') . (!empty($o['color']) ? '<w:color w:val="' . $o['color'] . '"/>' : '');
        $runs = [];
        foreach (explode("\n", $text) as $i => $line) {
            $runs[] = ($i ? '<w:r><w:br/></w:r>' : '') . '<w:r><w:rPr>' . $rpr . '</w:rPr><w:t xml:space="preserve">' . self::x($line) . '</w:t></w:r>';
        }
        return '<w:p><w:pPr>' . $ppr . '</w:pPr>' . implode('', $runs) . '</w:p>';
    }

    private static function value(array $fields, string $k, array $missing, array $L): string
    {
        if (in_array($k, $missing, true)) {
            return '[' . $L['missing'] . ': ' . $k . ']';
        }
        $v = $fields[$k] ?? '';
        return is_array($v) ? implode('، ', array_map('strval', $v)) : (string)$v;
    }

    private static function table(array $rows, bool $rtl, bool $header = true): string
    {
        $out = '<w:tbl><w:tblPr>' . ($rtl ? '<w:bidiVisual/>' : '') . '<w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'
            . implode('', array_map(fn ($b) => "<w:$b w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"808080\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV']))
            . '</w:tblBorders></w:tblPr>';
        foreach ($rows as $i => $row) {
            $out .= '<w:tr><w:trPr><w:cantSplit/>' . ($header && $i === 0 ? '<w:tblHeader/>' : '') . '</w:trPr>';
            foreach ($row as $cell) {
                $out .= '<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/></w:tcPr>' . self::para((string)$cell, $rtl, ['bold' => $header && $i === 0, 'style'=>'TableText']) . '</w:tc>';
            }
            $out .= '</w:tr>';
        }
        return $out . '</w:tbl>' . self::para('', $rtl);
    }

    private static function build(Actor $a, array $p, string $kind, array $fields, array $missing, array $s, string $lang, array $fonts): string
    {
        $rtl = $lang === 'fa';
        $L = self::LABELS[$lang];
        $body = '';
        if ($missing) {
            $body .= self::para($L['draft'] . ' — ' . $L['missing'] . ': ' . implode(', ', $missing), $rtl, ['bold' => true, 'color' => 'C00000', 'align' => 'center']);
        }
        $body .= self::para((string)($lang === 'en' && !empty($p['name_en']) ? $p['name_en'] : $p['name']), $rtl, ['style' => 'Title', 'align' => 'center']);
        $sign = Signers::forKind($a->userId, $p['id'], $kind === 'letter' ? 'letter' : 'document');
        if ($kind === 'letter') {
            $rows = [[$L['number'], self::value($fields, 'number', $missing, $L)], [$L['date'], self::value($fields, 'date', $missing, $L)]];
            if (!empty($fields['reference'])) {
                $rows[] = [$L['reference'], self::value($fields, 'reference', $missing, $L)];
            }
            $body .= self::table($rows, $rtl, false);
            $body .= self::para($L['to'] . ': ' . self::value($fields, 'to', $missing, $L), $rtl, ['bold' => true]);
            $body .= self::para($L['subject'] . ': ' . self::value($fields, 'subject', $missing, $L), $rtl, ['bold' => true]);
            foreach (preg_split('/\R/u', self::value($fields, 'body', $missing, $L)) ?: [] as $line) {
                $body .= self::para($line, $rtl, ['align' => 'both']);
            }
            $body .= self::para(Signers::signatureBlock($a->userId, $sign, $lang), $rtl, ['align' => $rtl ? 'left' : 'right']);
            if (!empty($fields['attachments'])) {
                $body .= self::para($L['attachments'] . ': ' . self::value($fields, 'attachments', $missing, $L), $rtl);
            }
            if (!empty($fields['cc'])) {
                $body .= self::para($L['cc'] . ': ' . self::value($fields, 'cc', $missing, $L), $rtl);
            }
        } else {
            $body .= self::para(self::value($fields, 'title', $missing, $L), $rtl, ['style' => 'Heading1', 'align' => 'center']);
            $body .= self::table([[$L['code'], self::value($fields, 'doc_code', $missing, $L)], [$L['revision'], (string)($fields['revision'] ?? '00')],
                [$L['date'], self::value($fields, 'date', $missing, $L)]], $rtl, false);
            $revs = is_array($fields['revisions'] ?? null) ? $fields['revisions'] : [];
            if ($revs) {
                $body .= self::para($L['rev_table'], $rtl, ['style' => 'Heading2']);
                $rows = [[$L['revision'], $L['rev_date'], $L['rev_desc'], $L['rev_by']]];
                foreach ($revs as $r) {
                    $rows[] = [(string)($r['rev'] ?? ''), (string)($r['date'] ?? ''), (string)($r['description'] ?? ''), (string)($r['by'] ?? '')];
                }
                $body .= self::table($rows, $rtl);
            }
            if (in_array('sections', $missing, true)) {
                $body .= self::para('[' . $L['missing'] . ': sections]', $rtl, ['color' => 'C00000']);
            }
            foreach (is_array($fields['sections'] ?? null) ? $fields['sections'] : [] as $sec) {
                $body .= self::para((string)($sec['heading'] ?? ''), $rtl, ['style' => 'Heading2']);
                foreach (preg_split('/\R/u', (string)($sec['body'] ?? '')) ?: [] as $line) {
                    $body .= self::para($line, $rtl, ['align' => 'both']);
                }
            }
            $body .= self::para(Signers::signatureBlock($a->userId, $sign, $lang), $rtl);
        }
        $page = $s['page'] ?? [];
        [$w, $h] = strtoupper((string)($page['size'] ?? 'A4')) === 'LETTER' ? [12240, 15840] : [11906, 16838];
        $m = (int)round(((float)($page['margin_mm'] ?? 20)) * 56.7);
        $logos = self::logos($a, $p['id'], $s, $rtl);
        $sect = '<w:sectPr><w:footerReference w:type="default" r:id="rIdFooter"/>' . ($logos['header'] ? '<w:headerReference w:type="default" r:id="rIdHeader"/>' : '')
            . "<w:pgSz w:w=\"$w\" w:h=\"$h\"/><w:pgMar w:top=\"$m\" w:right=\"$m\" w:bottom=\"$m\" w:left=\"$m\" w:header=\"400\" w:footer=\"400\" w:gutter=\"0\"/>"
            . ($rtl ? '<w:bidi/>' : '') . '</w:sectPr>';
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';
        $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . $ns . '><w:body>' . $body . $sect . '</w:body></w:document>';
        $size = (int)round(((float)($s['font']['size'] ?? 11)) * 2);
        $heading = (int)round(((float)($s['font']['heading_size'] ?? ($size/2+3))) * 2);
        $tableSize = (int)round(((float)($s['font']['table_size'] ?? ($size/2))) * 2);
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="' . self::x($fonts['en']) . '" w:hAnsi="' . self::x($fonts['en']) . '" w:cs="' . self::x($fonts['fa']) . '"/>'
            . "<w:sz w:val=\"$size\"/><w:szCs w:val=\"$size\"/>" . ($rtl ? '<w:lang w:val="en-US" w:bidi="fa-IR"/>' : '') . '</w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="300" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:rPr><w:b/><w:bCs/><w:sz w:val="' . ($size + 8) . '"/><w:szCs w:val="' . ($size + 8) . '"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:rPr><w:b/><w:bCs/><w:sz w:val="' . $heading . '"/><w:szCs w:val="' . $heading . '"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:rPr><w:b/><w:bCs/><w:sz w:val="' . ($size + 2) . '"/><w:szCs w:val="' . ($size + 2) . '"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="TableText"><w:name w:val="Table Text"/><w:basedOn w:val="Normal"/><w:rPr><w:sz w:val="'.$tableSize.'"/><w:szCs w:val="'.$tableSize.'"/></w:rPr></w:style>'
            . '</w:styles>';
        $tmp = tempnam(sys_get_temp_dir(), 'tmdocx');
        $z = new \ZipArchive();
        $z->open($tmp, \ZipArchive::OVERWRITE);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/><Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
            . '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            . ($logos['header'] ? '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>' : '')
            . '</Types>';
        $z->addFromString('[Content_Types].xml', $ct);
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $rels = '<Relationship Id="rIdFooter" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>'
            . '<Relationship Id="rIdSettings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            . '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        if ($logos['header']) {
            $rels .= '<Relationship Id="rIdHeader" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/>';
            $z->addFromString('word/header1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr ' . $ns . '>' . $logos['header'] . '</w:hdr>');
            $hrels = '';
            foreach ($logos['media'] as $rid => [$name, $bytes]) {
                $z->addFromString('word/media/' . $name, $bytes);
                $hrels .= "<Relationship Id=\"$rid\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/image\" Target=\"media/$name\"/>";
            }
            $z->addFromString('word/_rels/header1.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $hrels . '</Relationships>');
        }
        $z->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
        $z->addFromString('word/document.xml', $doc);
        $z->addFromString('word/styles.xml', $styles);
        $z->addFromString('word/footer1.xml', '<?xml version="1.0" encoding="UTF-8"?><w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:t>'.self::x((string)($fields['doc_code']??$fields['number']??'')).' · </w:t></w:r><w:fldSimple w:instr="PAGE"/><w:r><w:t> / </w:t></w:r><w:fldSimple w:instr="NUMPAGES"/></w:p></w:ftr>');
        $z->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8"?><w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"><w:updateFields w:val="true"/><m:mathPr><m:mathFont m:val="'.self::x((string)($s['font']['formula']??'Cambria Math')).'"/></m:mathPr></w:settings>');
        $z->close();
        $bytes = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }

    /** Header with the logos of the parties (project files given in standard.logos as {party: file_id}). */
    private static function logos(Actor $a, string $pid, array $s, bool $rtl): array
    {
        $cells = [];
        $media = [];
        $n = 0;
        foreach (['client', 'consultant', 'contractor'] as $party) {
            $fid = $s['logos'][$party] ?? null;
            if (!is_string($fid) || !Sync::validId($fid)) {
                // 2.2: the logo of the party's company in the company bank
                $bank = Companies::partyLogo($a->userId, $pid, $party);
                $info = $bank ? @getimagesizefromstring($bank[0]) : false;
                if ($bank && $info && in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
                    $bytes = $bank[0];
                    goto place;
                }
                continue;
            }
            try {
                $f = FileStore::resolve($a, ['file_id' => $fid]);
                if ($f['project_id'] !== $pid) {
                    continue;
                }
                $v = FileStore::versionRow($f, null);
                $bytes = (string)file_get_contents(Blobs::path($a->userId, $v));
                $info = @getimagesizefromstring($bytes);
            } catch (\Throwable) {
                continue;
            }
            if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
                continue;
            }
            place:
            $n++;
            $rid = 'rIdLogo' . $n;
            $ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpeg';
            $media[$rid] = ["logo$n.$ext", $bytes];
            $hEmu = 600000;
            $wEmu = (int)round($hEmu * $info[0] / max(1, $info[1]));
            $cells[] = '<w:r><w:drawing><wp:inline><wp:extent cx="' . $wEmu . '" cy="' . $hEmu . '"/><wp:docPr id="' . $n . '" name="logo' . $n . '"/>'
                . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="' . $n . '" name="logo' . $n . '"/><pic:cNvPicPr/></pic:nvPicPr>'
                . '<pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $wEmu . '" cy="' . $hEmu . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r><w:r><w:t xml:space="preserve">   </w:t></w:r>';
        }
        return ['header' => $cells ? '<w:p><w:pPr>' . ($rtl ? '<w:bidi/>' : '') . '<w:jc w:val="center"/></w:pPr>' . implode('', $cells) . '</w:p>' : '', 'media' => $media];
    }

    /** A project DOCX template with {{field}} placeholders. A placeholder split by Word into several runs is reported, not guessed. */
    private static function fromTemplate(Actor $a, string $pid, string $fileId, array $fields, array $missing, string $lang, ?int $version = null): array
    {
        $f = FileStore::resolve($a, ['file_id' => $fileId]);
        if ($f['project_id'] !== $pid || strtolower(pathinfo($f['path'], PATHINFO_EXTENSION)) !== 'docx') {
            throw new HttpError(422, 'the template must be a .docx file of this project');
        }
        $src = Blobs::path($a->userId, FileStore::versionRow($f, $version));
        $tmp = tempnam(sys_get_temp_dir(), 'tmtpl');
        copy($src, $tmp);
        $z = new \ZipArchive();
        if ($z->open($tmp) !== true || ($xml = $z->getFromName('word/document.xml')) === false) {
            @unlink($tmp);
            throw new HttpError(422, 'the template is not a valid DOCX');
        }
        $L = self::LABELS[$lang];
        $warnings = [];
        $plain = strip_tags($xml);
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $plain, $all);
        foreach (array_unique($all[1]) as $k) {
            if (!str_contains($xml, '{{' . $k . '}}')) {
                $warnings[] = "template placeholder {{" . $k . "}} is split by formatting; retype it in one piece";
                continue;
            }
            $val = self::value($fields, $k, $missing, $L);
            if (!array_key_exists($k, $fields) && !in_array($k, $missing, true)) {
                $val = '[' . $L['missing'] . ': ' . $k . ']';
                $warnings[] = "no value for template field $k";
            }
            $xml = str_replace('{{' . $k . '}}', self::x($val), $xml);
        }
        $z->addFromString('word/document.xml', $xml);
        $z->close();
        $bytes = (string)file_get_contents($tmp);
        @unlink($tmp);
        return [$bytes, $warnings];
    }
}
