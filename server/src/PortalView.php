<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * The only source of data for the portal. Every answer is built here from a whitelist of fields: codes, titles,
 * revisions, stage, the signer names the owner chose, issued files, transmittals and comment sheets. Nothing about
 * AIs, models, tokens, tasks, memory, history or internal comments is ever read into an answer.
 */
final class PortalView
{
    private const LINK_MS = 15 * 60 * 1000;

    private static function date(mixed $ms): ?string
    {
        return $ms ? date('Y-m-d', intdiv((int)$ms, 1000)) : null;
    }


    public static function sign(string $what, int $exp): string
    {
        return substr(hash_hmac('sha256', $what . '|' . $exp, Migrate::secret()), 0, 40);
    }

    private static function brand(array $project): array
    {
        $b = Portal::config($project)['brand'];
        $logo = null;
        if (!empty($b['logo_file_id'])) {
            $logo = 'api/projects/' . $project['id'] . '/logo?k=' . self::sign('logo:' . $project['id'], 0);
        }
        return ['company' => $b['company'], 'phone' => $b['phone'], 'email' => $b['email'], 'address' => $b['address'],
            'website' => $b['website'], 'logo' => $logo];
    }

    private static function visible(array $acc, array $doc): bool
    {
        return $acc['disciplines'] === null || in_array((string)($doc['discipline'] ?? ''), $acc['disciplines'], true);
    }

    private static function canComment(array $acc): bool
    {
        return in_array($acc['role'], ['reviewer', 'approver'], true);
    }

    private static function orgs(int $uid): array
    {
        $st = Db::pdo()->prepare('SELECT id, name, kind FROM portal_orgs WHERE user_id = ?');
        $st->execute([$uid]);
        $out = [];
        foreach ($st->fetchAll() as $o) {
            $out[(int)$o['id']] = $o;
        }
        return $out;
    }

    // ------------------------------------------------------------ who am I

    public static function me(array $pu): array
    {
        $uid = (int)$pu['user_id'];
        $org = $pu['org_id'] ? (self::orgs($uid)[(int)$pu['org_id']] ?? null) : null;
        $st = Db::pdo()->prepare('SELECT a.role, p.* FROM portal_access a JOIN projects p ON p.id = a.project_id
                                   WHERE a.portal_user_id = ? AND p.user_id = ? AND p.deleted = 0 ORDER BY p.name');
        $st->execute([$pu['id'], $uid]);
        $projects = [];
        foreach ($st->fetchAll() as $p) {
            $projects[] = ['id' => $p['id'], 'name' => $p['name'], 'code' => $p['code'], 'client' => $p['client_name'],
                'role' => $p['role'], 'role_label' => Portal::ROLES[$p['role']] ?? $p['role'], 'brand' => self::brand($p)];
        }
        return ['name' => Portal::personName($pu), 'email' => $pu['email'], 'title' => $pu['title'],
            'organization' => $org ? ['name' => $org['name'], 'kind' => Portal::ORG_KINDS[$org['kind']] ?? $org['kind']] : null,
            'has_password' => $pu['password_hash'] !== null, 'projects' => $projects, 'portal' => PortalAuth::info()['title']];
    }

    public static function project(array $pu, string $pid): array
    {
        $acc = PortalAuth::access($pu, $pid);
        $uid = (int)$pu['user_id'];
        $cfg = Portal::config($acc);
        $docs = array_filter(Portal::mdlDocs($uid, $pid), fn($d) => self::visible($acc, $d));
        $rel = Portal::latestReleases($uid, $pid);
        $st = Db::pdo()->prepare("SELECT COUNT(*) FROM portal_sheets WHERE user_id = ? AND project_id = ? AND status = 'submitted'");
        $st->execute([$uid, $pid]);
        return [
            'id' => $acc['id'], 'name' => $acc['name'], 'code' => $acc['code'], 'client' => $acc['client_name'],
            'role' => $acc['role'], 'role_label' => Portal::ROLES[$acc['role']] ?? $acc['role'], 'can_comment' => self::canComment($acc),
            'sections' => PortalContracts::sections($acc), 'brand' => self::brand($acc),
            'review_codes' => array_map(fn($c) => ['code' => $c['code'], 'label' => $c['label']], $cfg['review_codes']),
            'labels' => Signers::labels($uid), 'stages' => Portal::STAGES,
            'counts' => ['documents' => count($docs), 'issued' => count(array_filter($docs, fn($d) => isset($rel[$d['id']]))),
                'awaiting_reply' => (int)$st->fetchColumn()],
            'uploads' => ['types' => $cfg['uploads']['any'] ? null : array_values(array_unique(array_merge(
                (array)(((array)Settings::get($uid, 'portal'))['upload_ext'] ?? Portal::DEFAULT_UPLOAD_EXT), (array)$cfg['uploads']['extra_ext']))),
                'max_mb' => (int)(((array)Settings::get($uid, 'portal'))['max_upload_mb'] ?? 50)],
        ];
    }

    // ------------------------------------------------------------ MDL / MDR

    public static function documents(array $pu, string $pid): array
    {
        $acc = PortalAuth::access($pu, $pid);
        $uid = (int)$pu['user_id'];
        $cfg = Portal::config($acc);
        $docs = array_values(array_filter(Portal::mdlDocs($uid, $pid), fn($d) => self::visible($acc, $d)));
        $stages = Portal::stages($uid, $pid, $docs, $cfg);
        $names = Signers::namesForProject($uid, $pid, $docs);
        $rel = Portal::latestReleases($uid, $pid);
        $count = [];
        $st = Db::pdo()->prepare('SELECT file_id, COUNT(*) AS n FROM portal_releases WHERE user_id = ? AND project_id = ? AND withdrawn = 0
                                   GROUP BY file_id');
        $st->execute([$uid, $pid]);
        foreach ($st->fetchAll() as $r) {
            $count[$r['file_id']] = (int)$r['n'];
        }
        $out = [];
        foreach ($docs as $d) {
            $r = $rel[$d['id']] ?? null;
            $out[] = self::docRow($d, $stages[$d['id']], $names[$d['id']] ?? [], $r) + ['issues' => $count[$d['id']] ?? 0];
        }
        $disc = array_values(array_unique(array_filter(array_map(fn($d) => $d['discipline'], $docs))));
        sort($disc);
        return ['documents' => $out, 'labels' => Signers::labels($uid), 'disciplines' => $disc,
            'by_stage' => array_count_values(array_map(fn($d) => $d['stage']['key'], $out))];
    }

    private static function docRow(array $d, array $stage, array $names, ?array $rel): array
    {
        return [
            'id' => $d['id'], 'code' => $d['doc_code'], 'client_code' => $d['client_doc_code'],
            'title' => $d['doc_title'] ?: pathinfo((string)$d['path'], PATHINFO_FILENAME), 'discipline' => $d['discipline'],
            'revision' => $rel ? $rel['revision'] : $d['revision'], 'stage' => $stage,
            'signers' => ['author' => $names['author'] ?? null, 'reviewer' => $names['reviewer'] ?? null, 'approver' => $names['approver'] ?? null],
            'planned' => self::date($d['planned_at']),
            'last_issue' => $rel ? ['id' => $rel['id'], 'revision' => $rel['revision'], 'date' => self::date($rel['released_at']),
                'transmittal' => $rel['transmittal_no']] : null,
        ];
    }

    private static function fileFor(array $pu, string $fid): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$fid, $pu['user_id']]);
        $f = $st->fetch();
        if (!$f) {
            throw new HttpError(404, 'سند پیدا نشد.');
        }
        $acc = PortalAuth::access($pu, $f['project_id']);
        $inMdl = array_filter(Portal::mdlDocs((int)$pu['user_id'], $f['project_id']), fn($d) => $d['id'] === $fid);
        if (!$inMdl || !self::visible($acc, $f)) {
            throw new HttpError(404, 'سند پیدا نشد.');
        }
        return [$f, $acc];
    }

    public static function document(array $pu, string $fid): array
    {
        [$f, $acc] = self::fileFor($pu, $fid);
        $uid = (int)$pu['user_id'];
        $cfg = Portal::config($acc);
        $stage = Portal::stages($uid, $f['project_id'], [$f], $cfg)[$f['id']];
        $names = Signers::namesForProject($uid, $f['project_id'], [$f])[$f['id']] ?? [];
        $st = Db::pdo()->prepare('SELECT r.*, v.size, v.mime FROM portal_releases r
                                    JOIN file_versions v ON v.file_id = r.file_id AND v.version_no = r.version_no
                                   WHERE r.file_id = ? AND r.user_id = ? AND r.withdrawn = 0 ORDER BY r.released_at DESC, r.version_no DESC');
        $st->execute([$fid, $uid]);
        $rels = $st->fetchAll();
        $releases = array_map(fn($r) => ['id' => $r['id'], 'revision' => $r['revision'], 'date' => self::date($r['released_at']),
            'transmittal' => $r['transmittal_no'], 'purpose' => Transmittals::PURPOSES[$r['purpose'] ?? ''] ?? null,
            'note' => $r['note'], 'file_name' => self::fileName($f, $r), 'size' => (int)$r['size']], $rels);
        $sheets = self::sheetRows($uid, $f['project_id'], $cfg, 'AND s.file_id = ?', [$fid]);
        return ['document' => self::docRow($f, $stage, $names, $rels[0] ?? null), 'labels' => Signers::labels($uid),
            'issues' => $releases, 'sheets' => $sheets, 'can_comment' => self::canComment($acc) && $rels !== [],
            'review_codes' => array_map(fn($c) => ['code' => $c['code'], 'label' => $c['label']], $cfg['review_codes'])];
    }

    private static function fileName(array $f, array $rel): string
    {
        $ext = strtolower(pathinfo((string)$f['path'], PATHINFO_EXTENSION));
        $base = $f['doc_code'] ?: ($f['doc_title'] ?: pathinfo((string)$f['path'], PATHINFO_FILENAME));
        $base = trim(preg_replace('/[\/\\\\:*?"<>|]+/u', '-', (string)$base) ?? 'document');
        return $base . ($rel['revision'] !== null && $rel['revision'] !== '' ? '_Rev' . $rel['revision'] : '') . ($ext !== '' ? ".$ext" : '');
    }

    /** MDR as the outside world sees it: issues, comment sheets, decisions, replies (newest first). */
    public static function history(array $pu, string $pid): array
    {
        $acc = PortalAuth::access($pu, $pid);
        $uid = (int)$pu['user_id'];
        $cfg = Portal::config($acc);
        $docs = [];
        foreach (Portal::mdlDocs($uid, $pid) as $d) {
            if (self::visible($acc, $d)) {
                $docs[$d['id']] = $d;
            }
        }
        $ev = [];
        $st = Db::pdo()->prepare('SELECT * FROM portal_releases WHERE user_id = ? AND project_id = ? AND withdrawn = 0');
        $st->execute([$uid, $pid]);
        foreach ($st->fetchAll() as $r) {
            if (isset($docs[$r['file_id']])) {
                $d = $docs[$r['file_id']];
                $ev[] = ['at' => (int)$r['released_at'], 'date' => self::date($r['released_at']), 'type' => 'issue',
                    'document' => ['id' => $d['id'], 'code' => $d['doc_code'], 'title' => $d['doc_title']], 'revision' => $r['revision'],
                    'text' => 'ارسال ریویژن ' . ($r['revision'] ?? '—') . ($r['transmittal_no'] ? ' با ترنسمیتال ' . $r['transmittal_no'] : '')
                        . (($p = Transmittals::PURPOSES[$r['purpose'] ?? ''] ?? null) ? " ($p)" : '')];
            }
        }
        $orgs = self::orgs($uid);
        $st = Db::pdo()->prepare('SELECT s.*, r.revision, u.first_name, u.last_name, u.email FROM portal_sheets s
                                    JOIN portal_releases r ON r.id = s.release_id JOIN portal_users u ON u.id = s.portal_user_id
                                   WHERE s.user_id = ? AND s.project_id = ?');
        $st->execute([$uid, $pid]);
        foreach ($st->fetchAll() as $s) {
            if (!isset($docs[$s['file_id']])) {
                continue;
            }
            $d = $docs[$s['file_id']];
            $who = Portal::personName($s) . (isset($orgs[(int)$s['org_id']]) ? ' (' . $orgs[(int)$s['org_id']]['name'] . ')' : '');
            $c = Portal::codeOf($cfg, $s['decision']);
            $doc = ['id' => $d['id'], 'code' => $d['doc_code'], 'title' => $d['doc_title']];
            $ev[] = ['at' => (int)$s['created_at'], 'date' => self::date($s['created_at']), 'type' => 'comments', 'document' => $doc,
                'revision' => $s['revision'], 'text' => 'کامنت‌شیت از ' . $who . ($c ? ' — کد ' . $c['code'] . ' (' . $c['label'] . ')' : '')];
            if ($s['replied_at']) {
                $ev[] = ['at' => (int)$s['replied_at'], 'date' => self::date($s['replied_at']), 'type' => 'reply', 'document' => $doc,
                    'revision' => $s['revision'], 'text' => 'پاسخ به کامنت‌شیت ' . $who];
            }
        }
        usort($ev, fn($x, $y) => $y['at'] <=> $x['at']);
        return ['events' => array_map(function ($e) {
            unset($e['at']);
            return $e;
        }, array_slice($ev, 0, 1000))];
    }

    // ------------------------------------------------------------ transmittals

    private static function publishedTransmittals(int $uid, string $pid): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM transmittals WHERE user_id = ? AND project_id = ? AND portal_at IS NOT NULL
                                   ORDER BY created_at DESC');
        $st->execute([$uid, $pid]);
        return $st->fetchAll();
    }

    /** Items of a transmittal the user may see, with the release to download. */
    private static function items(array $pu, array $acc, array $t): array
    {
        $uid = (int)$pu['user_id'];
        $docs = [];
        foreach (Portal::mdlDocs($uid, $t['project_id']) as $d) {
            $docs[$d['id']] = $d;
        }
        $st = Db::pdo()->prepare('SELECT id, file_id, version_no FROM portal_releases WHERE transmittal_id = ? AND withdrawn = 0');
        $st->execute([$t['id']]);
        $rel = [];
        foreach ($st->fetchAll() as $r) {
            $rel[$r['file_id'] . ':' . $r['version_no']] = $r['id'];
        }
        $out = [];
        foreach (json_decode((string)$t['items'], true) ?: [] as $it) {
            $d = $docs[$it['file_id']] ?? ['discipline' => null];
            if (!self::visible($acc, $d)) {
                continue;
            }
            $out[] = ['document_id' => isset($docs[$it['file_id']]) ? $it['file_id'] : null, 'code' => $it['doc_code'] ?? null,
                'client_code' => $it['client_doc_code'] ?? null, 'title' => $it['title'] ?? null, 'revision' => $it['revision'] ?? null,
                'issue_id' => $rel[$it['file_id'] . ':' . (int)($it['version'] ?? 0)] ?? null,
                'author' => $it['signers']['author'] ?? null, 'approver' => $it['signers']['approver'] ?? null];
        }
        return $out;
    }

    public static function transmittals(array $pu, string $pid): array
    {
        $acc = PortalAuth::access($pu, $pid);
        $out = [];
        foreach (self::publishedTransmittals((int)$pu['user_id'], $pid) as $t) {
            $items = self::items($pu, $acc, $t);
            if (!$items) {
                continue;
            }
            $out[] = ['id' => $t['id'], 'number' => $t['number'], 'date' => self::date($t['created_at']), 'to' => $t['to_party'],
                'subject' => $t['subject'], 'purpose' => Transmittals::PURPOSES[$t['purpose']] ?? $t['purpose'], 'documents' => count($items)];
        }
        return ['transmittals' => $out];
    }

    private static function transmittalRow(array $pu, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM transmittals WHERE id = ? AND user_id = ? AND portal_at IS NOT NULL');
        $st->execute([$id, $pu['user_id']]);
        $t = $st->fetch();
        if (!$t) {
            throw new HttpError(404, 'ترنسمیتال پیدا نشد.');
        }
        return [$t, PortalAuth::access($pu, $t['project_id'])];
    }

    public static function transmittal(array $pu, string $id): array
    {
        [$t, $acc] = self::transmittalRow($pu, $id);
        $sig = json_decode((string)($t['signers'] ?? ''), true) ?: [];
        return ['id' => $t['id'], 'number' => $t['number'], 'date' => self::date($t['created_at']), 'to' => $t['to_party'] ?: $acc['client_name'],
            'subject' => $t['subject'], 'purpose' => Transmittals::PURPOSES[$t['purpose']] ?? $t['purpose'], 'note' => $t['note'],
            'signers' => array_map(fn($s) => is_array($s) ? ['name' => $s['name'] ?? null, 'title' => $s['title'] ?? null] : null,
                array_intersect_key($sig, array_flip(Signers::ROLES))),
            'labels' => Signers::labels((int)$pu['user_id']), 'items' => self::items($pu, $acc, $t)];
    }

    public static function sheetLink(array $pu, string $id): array
    {
        self::transmittalRow($pu, $id);
        $exp = Auth::now() + self::LINK_MS;
        return ['url' => "api/transmittals/$id/sheet?u={$pu['id']}&e=$exp&s=" . self::sign("tr:$id:{$pu['id']}", $exp)];
    }

    /** Printable transmittal sheet (signed link: opens in a new tab without the session header). */
    public static function transmittalSheet(string $id): never
    {
        $pu = self::signedUser("tr:$id");
        $t = self::transmittal($pu, $id);
        [$row, $acc] = self::transmittalRow($pu, $id);
        $b = self::brand($acc);
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $lb = $t['labels'];
        $rows = '';
        foreach ($t['items'] as $n => $it) {
            $rows .= '<tr><td>' . ($n + 1) . '</td><td dir="ltr">' . $h($it['code'] ?: '—') . '</td><td dir="ltr">' . $h($it['client_code'])
                . '</td><td>' . $h($it['title']) . '</td><td dir="ltr">' . $h($it['revision'] ?: '—') . '</td><td>' . $h($it['author'])
                . '</td><td>' . $h($it['approver']) . '</td></tr>';
        }
        $boxes = '';
        foreach (Signers::ROLES as $r) {
            $s = $t['signers'][$r] ?? null;
            if ($s && ($s['name'] ?? '') !== '') {
                $boxes .= '<div><b>' . $h($lb[$r]) . ':</b><br>' . $h($s['name']) . ($s['title'] ? '<br><small>' . $h($s['title']) . '</small>' : '')
                    . '<br><br>امضا:</div>';
            }
        }
        $logo = $b['logo'] ? '<img src="../../../' . $h($b['logo']) . '" style="max-height:64px">' : '';
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'");
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>' . $h($t['number']) . '</title>'
            . '<style>body{font-family:Vazirmatn,Tahoma,sans-serif;margin:32px;color:#111}h1{font-size:20px;margin:0 0 4px}'
            . 'table{border-collapse:collapse;width:100%;margin-top:16px}td,th{border:1px solid #999;padding:6px 8px;font-size:13px;text-align:right}'
            . 'th{background:#eee}.meta td{border:none;padding:3px 0}.sign{margin-top:48px;display:flex;gap:80px}.head{display:flex;'
            . 'justify-content:space-between;align-items:center;border-bottom:2px solid #333;padding-bottom:8px;margin-bottom:12px}'
            . '@media print{button{display:none}}</style></head><body><button onclick="print()">چاپ / ذخیره PDF</button>'
            . '<div class="head"><div><b>' . $h($b['company']) . '</b><br><small>' . $h(implode(' · ', array_filter([$b['phone'], $b['email']])))
            . '</small></div>' . $logo . '</div>'
            . '<h1>ترنسمیتال ' . $h($t['number']) . '</h1><table class="meta">'
            . '<tr><td>پروژه: ' . $h($acc['name']) . ($acc['code'] ? ' (' . $h($acc['code']) . ')' : '') . '</td>'
            . '<td>تاریخ: <span dir="ltr">' . $h($t['date']) . '</span></td></tr>'
            . '<tr><td>به: ' . $h($t['to'] ?: '—') . '</td><td>هدف: ' . $h($t['purpose']) . '</td></tr>'
            . ($t['subject'] ? '<tr><td colspan="2">موضوع: ' . $h($t['subject']) . '</td></tr>' : '')
            . '</table><table><tr><th>#</th><th>کد سند</th><th>کد کارفرما</th><th>عنوان</th><th>ریویژن</th><th>' . $h($lb['author'])
            . '</th><th>' . $h($lb['approver']) . '</th></tr>' . $rows . '</table>' . ($t['note'] ? '<p>' . nl2br($h($t['note'])) . '</p>' : '')
            . '<div class="sign">' . ($boxes ?: '<div>ارسال‌کننده:<br><br>امضا:</div>') . '<div><b>تحویل‌گیرنده:</b><br><br><br>امضا:</div></div>'
            . '</body></html>';
        exit;
    }

    // ------------------------------------------------------------ files

    public static function downloadLink(array $pu, string $rid): array
    {
        $r = self::release($pu, $rid);
        $exp = Auth::now() + self::LINK_MS;
        return ['url' => "api/file/{$r['id']}?u={$pu['id']}&e=$exp&s=" . self::sign("f:{$r['id']}:{$pu['id']}", $exp)];
    }

    private static function release(array $pu, string $rid): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM portal_releases WHERE id = ? AND user_id = ? AND withdrawn = 0');
        $st->execute([$rid, $pu['user_id']]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(404, 'فایل پیدا نشد.');
        }
        self::fileFor($pu, $r['file_id']);
        return $r;
    }

    /** The portal user of a signed link (u, e, s), still active and with access. */
    public static function signedUser(string $what): array
    {
        $uid = (int)($_GET['u'] ?? 0);
        $exp = (int)($_GET['e'] ?? 0);
        if ($exp < Auth::now() || !hash_equals(self::sign("$what:$uid", $exp), (string)($_GET['s'] ?? ''))) {
            throw new HttpError(403, 'این پیوند منقضی شده است؛ دوباره از درگاه باز کنید.');
        }
        $st = Db::pdo()->prepare('SELECT * FROM portal_users WHERE id = ? AND disabled = 0');
        $st->execute([$uid]);
        $pu = $st->fetch();
        if (!$pu) {
            throw new HttpError(403, 'دسترسی ندارید.');
        }
        return $pu;
    }

    public static function download(string $rid): never
    {
        $pu = self::signedUser("f:$rid");
        $r = self::release($pu, $rid);
        [$f] = self::fileFor($pu, $r['file_id']);
        $st = Db::pdo()->prepare('SELECT * FROM file_versions WHERE file_id = ? AND version_no = ?');
        $st->execute([$r['file_id'], $r['version_no']]);
        $v = $st->fetch();
        if (!$v) {
            throw new HttpError(404, 'فایل پیدا نشد.');
        }
        $uid = (int)$pu['user_id'];
        $src = Blobs::path($uid, $v);
        $names = Signers::namesForProject($uid, $f['project_id'], [$f])[$f['id']] ?? [];
        $p = Portal::projectRow($uid, $f['project_id']) ?? [];
        $clean = Scrub::copy($src, strtolower(pathinfo((string)$f['path'], PATHINFO_EXTENSION)), $names['author'] ?? null,
            Portal::config($p)['brand']['company'] ?? null, Scrub::suspectWords($uid));
        Portal::log($uid, $f['project_id'], (int)$pu['id'], 'download', $f['id'], self::fileName($f, $r));
        if ($clean !== $src) {
            register_shutdown_function(fn() => @unlink($clean));
        }
        header_remove('Cache-Control');
        header('Cache-Control: private, no-store');
        Http::sendFile($clean, self::fileName($f, $r), (string)$v['mime']);
    }

    public static function logo(string $pid, string $k): never
    {
        if (!hash_equals(self::sign("logo:$pid", 0), $k)) {
            throw new HttpError(404, 'not found');
        }
        $st = Db::pdo()->prepare('SELECT * FROM projects WHERE id = ? AND deleted = 0');
        $st->execute([$pid]);
        $p = $st->fetch();
        $fid = $p ? (Portal::config($p)['brand']['logo_file_id'] ?? null) : null;
        $st = Db::pdo()->prepare('SELECT v.* FROM files f JOIN file_versions v ON v.file_id = f.id AND v.version_no = f.version_no
                                   WHERE f.id = ? AND f.user_id = ? AND f.deleted = 0');
        $st->execute([(string)$fid, $p['user_id'] ?? 0]);
        $v = $st->fetch();
        if (!$v || !preg_match('#^image/(png|jpeg|gif|webp)$#', (string)$v['mime'])) {
            throw new HttpError(404, 'not found');
        }
        header_remove('Cache-Control');
        header('Cache-Control: public, max-age=3600');
        header('Content-Type: ' . $v['mime']);
        readfile(Blobs::path((int)$p['user_id'], $v));
        exit;
    }

    // ------------------------------------------------------------ comment sheets

    /** Sheets as the portal shows them (replies only once the owner published them). */
    public static function sheetRows(int $uid, string $pid, array $cfg, string $extra = '', array $args = []): array
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT s.*, r.revision, f.doc_code, f.doc_title, f.discipline, u.first_name, u.last_name, u.email
                               FROM portal_sheets s JOIN portal_releases r ON r.id = s.release_id JOIN files f ON f.id = s.file_id
                               JOIN portal_users u ON u.id = s.portal_user_id
                              WHERE s.user_id = ? AND s.project_id = ? $extra ORDER BY s.created_at DESC LIMIT 500");
        $st->execute([$uid, $pid, ...$args]);
        $sheets = $st->fetchAll();
        if (!$sheets) {
            return [];
        }
        $orgs = self::orgs($uid);
        $ids = array_column($sheets, 'id');
        $st = $pdo->prepare('SELECT * FROM portal_sheet_items WHERE sheet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY n');
        $st->execute($ids);
        $items = [];
        foreach ($st->fetchAll() as $i) {
            $items[$i['sheet_id']][] = $i;
        }
        $authors = [];
        $replyStatus = ['accepted' => 'پذیرفته شد', 'explained' => 'توضیح', 'not_accepted' => 'پذیرفته نشد'];
        $out = [];
        foreach ($sheets as $s) {
            $pub = $s['replied_at'] !== null;
            if (!isset($authors[$s['file_id']])) {
                $authors[$s['file_id']] = Signers::namesForProject($uid, $pid, [['id' => $s['file_id'], 'category' => 'document']])[$s['file_id']]['author'] ?? null;
            }
            $c = Portal::codeOf($cfg, $s['decision']);
            $org = $orgs[(int)$s['org_id']] ?? null;
            $out[] = [
                'id' => $s['id'], 'document' => ['id' => $s['file_id'], 'code' => $s['doc_code'], 'title' => $s['doc_title']],
                'discipline' => $s['discipline'], 'revision' => $s['revision'], 'date' => self::date($s['created_at']),
                'by' => Portal::personName($s), 'organization' => $org['name'] ?? null,
                'decision' => $c ? ['code' => $c['code'], 'label' => $c['label']] : ($s['decision'] ? ['code' => $s['decision'], 'label' => null] : null),
                'note' => $s['note'],
                'attachment' => $s['attach_name'] ? ['name' => $s['attach_name'], 'size' => (int)$s['attach_size'],
                    'state' => ['ok' => 'دریافت شد', 'held' => 'در انتظار تأیید نوع فایل', 'rejected' => 'پذیرفته نشد'][$s['attach_state'] ?? 'ok'] ?? null] : null,
                'status' => $pub ? 'پاسخ داده شد' : 'در حال بررسی',
                'answered' => $pub, 'reply_date' => self::date($s['replied_at']), 'reply_note' => $pub ? $s['reply_note'] : null,
                'reply_by' => $pub ? $authors[$s['file_id']] : null,
                'items' => array_map(fn($i) => ['n' => (int)$i['n'], 'location' => $i['location'], 'text' => $i['body'], 'code' => $i['code'],
                    'reply' => $pub ? $i['reply'] : null, 'reply_status' => $pub ? ($replyStatus[$i['reply_status'] ?? ''] ?? null) : null,
                    'reply_revision' => $pub ? $i['reply_rev'] : null], $items[$s['id']] ?? []),
            ];
        }
        return $out;
    }

    public static function sheets(array $pu, string $pid): array
    {
        $acc = PortalAuth::access($pu, $pid);
        $rows = self::sheetRows((int)$pu['user_id'], $pid, Portal::config($acc));
        return ['sheets' => array_values(array_filter($rows, fn($s) => self::visible($acc, $s)))];
    }

    /**
     * A comment sheet on the latest issue of a document (or issue_id): rows (location, text, code), the review code
     * (decision), a note, and/or an uploaded file (multipart: field "data" = the JSON, field "file").
     */
    public static function submitSheet(array $pu, string $fid): array
    {
        [$f, $acc] = self::fileFor($pu, $fid);
        if (!self::canComment($acc)) {
            throw new HttpError(403, 'ثبت کامنت برای نقش شما در این پروژه فعال نیست.');
        }
        $uid = (int)$pu['user_id'];
        $pid = $f['project_id'];
        $cfg = Portal::config($acc);
        $isForm = str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/');
        $in = $isForm ? (json_decode((string)($_POST['data'] ?? '{}'), true) ?: []) : Http::body();
        $upload = $isForm ? ($_FILES['file'] ?? null) : null;
        if ($upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $upload = null;
        }
        $rels = Portal::latestReleases($uid, $pid);
        $rel = $rels[$fid] ?? null;
        if (!empty($in['issue_id'])) {
            $rel = self::release($pu, (string)$in['issue_id']);
        }
        if (!$rel || $rel['file_id'] !== $fid) {
            throw new HttpError(400, 'این سند هنوز ارسال نشده است.');
        }
        $items = [];
        foreach (array_slice(is_array($in['items'] ?? null) ? $in['items'] : [], 0, 500) as $it) {
            $body = trim((string)($it['text'] ?? $it['body'] ?? ''));
            if ($body === '') {
                continue;
            }
            $items[] = ['location' => mb_substr(trim((string)($it['location'] ?? '')), 0, 255) ?: null, 'body' => mb_substr($body, 0, 10000),
                'code' => mb_substr(trim((string)($it['code'] ?? '')), 0, 16) ?: null];
        }
        $decision = trim((string)($in['decision'] ?? ''));
        $code = null;
        if ($decision !== '') {
            $code = Portal::codeOf($cfg, $decision);
            if (!$code) {
                throw new HttpError(400, 'کد بازبینی نامعتبر است.');
            }
        }
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 5000) ?: null;
        if (!$items && !$upload && $code === null && $note === null) {
            throw new HttpError(400, 'دست‌کم یک ردیف کامنت، یک فایل یا کد بازبینی لازم است.');
        }
        $org = $pu['org_id'] ? (self::orgs($uid)[(int)$pu['org_id']] ?? null) : null;
        $who = Portal::personName($pu) . ($org ? ' (' . $org['name'] . ')' : '');
        $actor = Portal::actor($uid, 'درگاه: ' . $who);
        $pdo = Db::pdo();
        $now = Auth::now();
        $sid = Sync::uuid();

        // The uploaded file: an allowed type goes into the project files; any other type waits for the owner's approval.
        $att = ['id' => null, 'name' => null, 'size' => null, 'state' => null, 'held' => null];
        if ($upload) {
            if (($upload['error'] ?? 0) !== UPLOAD_ERR_OK) {
                throw new HttpError(400, 'ارسال فایل انجام نشد.');
            }
            $name = mb_substr(basename(str_replace('\\', '/', (string)$upload['name'])), 0, 200);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (Portal::blockedExt($ext)) {
                throw new HttpError(415, 'این نوع فایل پذیرفته نمی‌شود.');
            }
            $max = (int)(((array)Settings::get($uid, 'portal'))['max_upload_mb'] ?? 50) * 1024 * 1024;
            if ((int)$upload['size'] > $max) {
                throw new HttpError(413, 'فایل بزرگ‌تر از حد مجاز است.');
            }
            $att['name'] = $name;
            $att['size'] = (int)$upload['size'];
            if (Portal::uploadAllowed($uid, $acc, $ext)) {
                $att['id'] = self::storeSheetFile($actor, $pid, $f, $org, $name, (string)$upload['tmp_name'], $rel);
                $att['state'] = 'ok';
            } else {
                $dir = Storage::privateDir(rtrim((string)Config::get('storage_dir'), '/') . '/portal_held');
                $att['held'] = $sid . '.bin';
                if (!move_uploaded_file((string)$upload['tmp_name'], "$dir/{$att['held']}") && !@rename((string)$upload['tmp_name'], "$dir/{$att['held']}")) {
                    throw new HttpError(500, 'ذخیرهٔ فایل انجام نشد.');
                }
                $att['state'] = 'held';
            }
        }
        $pdo->prepare('INSERT INTO portal_sheets (id, user_id, project_id, file_id, release_id, portal_user_id, org_id, decision, note,
                            attach_file_id, attach_name, attach_size, attach_state, held_path, status, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$sid, $uid, $pid, $fid, $rel['id'], $pu['id'], $pu['org_id'], $code['code'] ?? null, $note, $att['id'], $att['name'],
                $att['size'], $att['state'], $att['held'], 'submitted', $now, $now]);
        PortalAdmin::addItems($actor, $sid, $f, $rel, $who, $items);
        // In the document's register (MDR) and status: the review code decides (approved / commented / rejected).
        $info = ['file_id' => $fid, 'note' => 'کامنت‌شیت ' . $who . ' بر ریویژن ' . ($rel['revision'] ?? '—')
            . ($code ? ' — کد ' . $code['code'] . ' (' . $code['label'] . ')' : '') . ($items ? ' — ' . count($items) . ' ردیف' : '')];
        if ($code && ($status = Portal::statusFor($code['effect'])) !== null && $status !== $f['doc_status']) {
            $info['doc_status'] = $status;
        }
        Documents::setInfo($actor, $info);
        if ($code) {
            DocRevisions::fromPortal($uid, $pid, $fid, $rel, $code, $note, $att['id'], $who);
        }
        $name = $f['doc_code'] ?: ($f['doc_title'] ?: $f['path']);
        Ai::spawnTask($actor, $pid, 'client_comments', "پاسخ به کامنت‌شیت: $name Rev " . ($rel['revision'] ?? '—'),
            "از درگاه کارفرما/مشاور برای سند «{$name}» ریویژن " . ($rel['revision'] ?? '—') . " کامنت‌شیت رسیده است: $who"
            . ($code ? " — کد {$code['code']} ({$code['label']})" : '') . ".\n\n"
            . "1. portal_overview با project_id=$pid (بخش sheets) را بخوان؛ شناسهٔ کامنت‌شیت: $sid.\n"
            . ($att['id'] ? "2. فایل کامنت‌شیت (file_id={$att['id']}) را بخوان و اگر ردیف‌ها در فرم نیامده، با portal_add_sheet_items ردیف‌ها را ثبت کن.\n" : '')
            . '3. برای هر ردیف پاسخ پیشنهادی (پذیرفته و اصلاح در ریویژن بعد / توضیح) بنویس و با portal_save_reply ذخیره کن (بدون publish).'
            . "\n4. complete_task. کاربر پاسخ‌ها را می‌بیند، ویرایش و منتشر می‌کند. هرگز نام هوش مصنوعی یا مدل را در پاسخ ننویس.",
            $fid, 2);
        Portal::log($uid, $pid, (int)$pu['id'], 'sheet', $fid, ($code['code'] ?? '') . ' ' . count($items) . ' rows' . ($att['name'] ? ' + ' . $att['name'] : ''));
        $p = Portal::projectRow($uid, $pid) ?? ['name' => ''];
        Portal::notifyTeam($uid, "📥 کامنت‌شیت از درگاه\nپروژه: {$p['name']}\nسند: $name Rev " . ($rel['revision'] ?? '—') . "\nاز: $who"
            . ($code ? "\nکد: {$code['code']} ({$code['label']})" : '') . ($items ? "\n" . count($items) . ' ردیف' : '')
            . ($att['state'] === 'held' ? "\n⚠️ فایل با پسوند مجاز نیست و منتظر تأیید شماست." : ''));
        return ['ok' => true, 'sheet_id' => $sid, 'rows' => count($items),
            'attachment' => $att['state'] === null ? null : ['ok' => 'دریافت شد', 'held' => 'در انتظار تأیید نوع فایل'][$att['state']]];
    }

    /** Stores a client's comment-sheet file next to the document's files (_portal/comment-sheets/…). */
    public static function storeSheetFile(Actor $actor, string $pid, array $f, ?array $org, string $name, string $tmp, array $rel): string
    {
        $folder = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)($f['doc_code'] ?: substr($f['id'], 0, 8)));
        $path = "_portal/comment-sheets/$folder/" . date('Ymd-His') . '_Rev' . ($rel['revision'] ?? '') . '_'
            . preg_replace('/[\/\\\\]+/', '-', ($org['name'] ?? 'client') . '_' . $name);
        $r = FileStore::storeFile($actor, $pid, $path, $tmp, null, 'کامنت‌شیت ' . ($org['name'] ?? '') . ' برای ' . ($f['doc_code'] ?? ''));
        Sync::serverUpdate('files', $r['file_id'], ['category' => 'other', 'party' => $org['name'] ?? null]);
        return $r['file_id'];
    }
}
