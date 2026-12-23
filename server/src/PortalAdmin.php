<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * The team's side of the portal (tools and app pages): portal users and their projects, per-project setup (review
 * codes, brand, upload rules), issuing documents and transmittals, comment sheets with replies (the owner publishes
 * them), files of a type that waits for approval, and who downloaded what.
 */
final class PortalAdmin
{
    private const REPLY_STATUSES = ['accepted', 'explained', 'not_accepted'];

    private static function human(Actor $a): void
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'only the user does this (it is seen by the client)');
        }
    }

    // ------------------------------------------------------------ project setup

    public static function settings(Actor $a, array $in): array
    {
        $a->require('read');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $c = Portal::config($p);
        return ['project_id' => $p['id'], 'review_codes' => $c['review_codes'], 'brand' => $c['brand'], 'uploads' => $c['uploads'],
            'missing' => Portal::missingSetup($p), 'effects' => Portal::EFFECTS, 'roles' => Portal::ROLES, 'org_kinds' => Portal::ORG_KINDS,
            'portal_url' => Portal::url($a->userId), 'smtp_ready' => Smtp::configured($a->userId), 'sms_ready' => Smtp::smsConfigured($a->userId),
            'upload_ext' => (array)(((array)Settings::get($a->userId, 'portal'))['upload_ext'] ?? Portal::DEFAULT_UPLOAD_EXT)];
    }

    public static function saveSettings(Actor $a, array $in): array
    {
        $a->require('write');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $c = Portal::config($p);
        if (array_key_exists('review_codes', $in)) {
            $c['review_codes'] = Portal::cleanCodes($in['review_codes']);
        }
        if (array_key_exists('brand', $in)) {
            $b = is_array($in['brand']) ? $in['brand'] : [];
            foreach (['company' => 255, 'phone' => 64, 'email' => 255, 'address' => 500, 'website' => 255] as $k => $max) {
                if (array_key_exists($k, $b)) {
                    $c['brand'][$k] = Util::str($b, $k, $max);
                }
            }
            if (array_key_exists('logo_file_id', $b)) {
                $fid = Util::id($b, 'logo_file_id', false);
                if ($fid !== null) {
                    $f = FileStore::resolve($a, ['file_id' => $fid]);
                    if ($f['project_id'] !== $p['id'] || !preg_match('#^image/(png|jpeg|gif|webp)$#', (string)$f['mime'])) {
                        throw new HttpError(400, 'logo must be a PNG/JPG/GIF/WebP file of this project');
                    }
                }
                $c['brand']['logo_file_id'] = $fid;
            }
            if ($c['brand']['email'] && !filter_var($c['brand']['email'], FILTER_VALIDATE_EMAIL)) {
                throw new HttpError(400, 'brand e-mail is not valid');
            }
        }
        if (array_key_exists('uploads', $in)) {
            $u = is_array($in['uploads']) ? $in['uploads'] : [];
            if (array_key_exists('extra_ext', $u)) {
                $c['uploads']['extra_ext'] = Portal::cleanExt($u['extra_ext']);
            }
            if (array_key_exists('any', $u)) {
                $c['uploads']['any'] = !empty($u['any']);
            }
        }
        $c['updated_at'] = Auth::now();
        Sync::serverUpdate('projects', $p['id'], ['portal' => json_encode($c, JSON_UNESCAPED_UNICODE)]);
        History::log($a, $p['id'], null, 'portal_setup', 'تنظیمات درگاه کارفرما: ' . implode(', ', array_intersect(['review_codes', 'brand', 'uploads'],
                array_keys($in))));
        return ['ok' => true, 'missing' => Portal::missingSetup(['portal' => json_encode($c)])];
    }

    /** Active projects whose portal setup (review codes, brand) is not asked yet: those with documents or portal users. */
    public static function missing(Actor $a): array
    {
        $st = Db::pdo()->prepare("SELECT p.* FROM projects p WHERE p.user_id = ? AND p.deleted = 0 AND p.status <> 'archived'
                                    AND (p.type = 'engineering' OR EXISTS (SELECT 1 FROM portal_access x WHERE x.project_id = p.id)
                                      OR EXISTS (SELECT 1 FROM files f WHERE f.project_id = p.id AND f.deleted = 0 AND f.doc_code IS NOT NULL
                                                   AND f.doc_code <> ''))");
        $st->execute([$a->userId]);
        $out = [];
        foreach ($st->fetchAll() as $p) {
            if ($a->canProject($p['id']) && ($m = Portal::missingSetup($p))) {
                $out[] = ['id' => $p['id'], 'name' => $p['name'], 'missing' => $m,
                    'ask' => 'از کاربر بپرس: کدهای بازبینی کارفرمای این پروژه (مثل A/B/C و معنی هر کد)، و نام شرکت، لوگو، تلفن و ایمیلی که روی درگاه و ترنسمیتال‌ها بیاید؛ بعد portal_save_settings.'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ people

    public static function users(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $pdo = Db::pdo();
        $pid = Util::id($in, 'project_id', false);
        $st = $pdo->prepare('SELECT id, name, kind FROM portal_orgs WHERE user_id = ? ORDER BY name');
        $st->execute([$a->userId]);
        $orgs = $st->fetchAll();
        $byId = array_column($orgs, null, 'id');
        $st = $pdo->prepare('SELECT * FROM portal_users WHERE user_id = ? ORDER BY first_name, last_name, email');
        $st->execute([$a->userId]);
        $users = [];
        foreach ($st->fetchAll() as $u) {
            $acc = $pdo->prepare('SELECT a.project_id, a.role, a.disciplines, a.sections, p.name FROM portal_access a JOIN projects p ON p.id = a.project_id
                                   WHERE a.portal_user_id = ? AND p.deleted = 0');
            $acc->execute([$u['id']]);
            $access = array_map(fn($r) => ['project_id' => $r['project_id'], 'project' => $r['name'], 'role' => $r['role'],
                'role_label' => Portal::ROLES[$r['role']] ?? $r['role'], 'disciplines' => json_decode((string)$r['disciplines'], true) ?: null, 'sections' => PortalContracts::sections($r)],
                $acc->fetchAll());
            if ($pid !== null && !array_filter($access, fn($x) => $x['project_id'] === $pid)) {
                continue;
            }
            $users[] = Util::withTime(['id' => (int)$u['id'], 'email' => $u['email'], 'phone' => $u['phone'], 'first_name' => $u['first_name'],
                'last_name' => $u['last_name'], 'title' => $u['title'], 'name' => Portal::personName($u),
                'organization' => $byId[$u['org_id']]['name'] ?? null, 'org_kind' => $byId[$u['org_id']]['kind'] ?? null,
                'disabled' => (bool)$u['disabled'], 'has_password' => $u['password_hash'] !== null,
                'last_login_at' => $u['last_login'] === null ? null : (int)$u['last_login'], 'access' => $access]);
        }
        return ['users' => $users, 'organizations' => $orgs, 'roles' => Portal::ROLES, 'org_kinds' => Portal::ORG_KINDS,
            'portal_url' => Portal::url($a->userId), 'smtp_ready' => Smtp::configured($a->userId)];
    }

    private static function orgId(Actor $a, ?string $name, string $kind): ?int
    {
        if ($name === null) {
            return null;
        }
        $kind = isset(Portal::ORG_KINDS[$kind]) ? $kind : 'client';
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT id FROM portal_orgs WHERE user_id = ? AND name = ?');
        $st->execute([$a->userId, $name]);
        $id = $st->fetchColumn();
        if ($id !== false) {
            $pdo->prepare('UPDATE portal_orgs SET kind = ? WHERE id = ?')->execute([$kind, $id]);
            return (int)$id;
        }
        $pdo->prepare('INSERT INTO portal_orgs (user_id, name, kind, created_at) VALUES (?, ?, ?, ?)')->execute([$a->userId, $name, $kind, Auth::now()]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * Create or edit a portal user. access = [{project_id, role (viewer|reviewer|approver), disciplines?}] replaces all
     * of their projects; or project_id + role adds / changes one. invite = true e-mails a sign-in link (always returned).
     */
    public static function saveUser(Actor $a, array $in): array
    {
        $a->requireAdmin();
        self::human($a);
        $pdo = Db::pdo();
        $now = Auth::now();
        $id = isset($in['id']) ? (int)$in['id'] : null;
        $cur = null;
        if ($id) {
            $st = $pdo->prepare('SELECT * FROM portal_users WHERE id = ? AND user_id = ?');
            $st->execute([$id, $a->userId]);
            $cur = $st->fetch() ?: throw new HttpError(404, 'portal user not found');
        }
        $f = [];
        if (array_key_exists('email', $in) || !$cur) {
            $email = mb_strtolower((string)Util::str($in, 'email', 255, true));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new HttpError(400, 'email is not valid');
            }
            $st = $pdo->prepare('SELECT id FROM portal_users WHERE email = ? AND id <> ?');
            $st->execute([$email, $id ?? 0]);
            if ($st->fetchColumn() !== false) {
                throw new HttpError(409, 'this e-mail already has a portal account');
            }
            $f['email'] = $email;
        }
        foreach (['phone' => 32, 'first_name' => 64, 'last_name' => 64, 'title' => 128] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $f[$k] = Util::str($in, $k, $max);
            }
        }
        if (array_key_exists('organization', $in)) {
            $f['org_id'] = self::orgId($a, Util::str($in, 'organization', 255), (string)($in['org_kind'] ?? 'client'));
        }
        if (array_key_exists('disabled', $in)) {
            $f['disabled'] = !empty($in['disabled']) ? 1 : 0;
        }
        if (($pw = (string)($in['password'] ?? '')) !== '') {
            if (mb_strlen($pw) < 10) {
                throw new HttpError(400, 'password: at least 10 characters');
            }
            $f['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
        }
        if ($cur) {
            if ($f) {
                $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f)));
                $pdo->prepare("UPDATE portal_users SET $sets WHERE id = ?")->execute([...array_values($f), $id]);
            }
            if (!empty($f['disabled'])) {
                $pdo->prepare('DELETE FROM portal_sessions WHERE portal_user_id = ?')->execute([$id]);
            }
        } else {
            $f += ['user_id' => $a->userId, 'created_at' => $now];
            $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($f)));
            $pdo->prepare("INSERT INTO portal_users ($cols) VALUES (" . implode(', ', array_fill(0, count($f), '?')) . ')')
                ->execute(array_values($f));
            $id = (int)$pdo->lastInsertId();
        }
        // Projects and roles.
        $acc = null;
        $old = $pdo->prepare('SELECT project_id, sections FROM portal_access WHERE portal_user_id = ?');
        $old->execute([$id]);
        $old = $old->fetchAll(\PDO::FETCH_KEY_PAIR);
        if (isset($in['access']) && is_array($in['access'])) {
            $acc = $in['access'];
            $pdo->prepare('DELETE FROM portal_access WHERE portal_user_id = ?')->execute([$id]);
        } elseif (!empty($in['project_id'])) {
            $acc = [['project_id' => $in['project_id'], 'role' => $in['role'] ?? 'viewer', 'disciplines' => $in['disciplines'] ?? null] + array_intersect_key($in, ['sections' => 1])];
        }
        foreach ((array)$acc as $x) {
            $pid = Util::id((array)$x, 'project_id');
            Projects::get($a, $pid);
            $role = (string)($x['role'] ?? 'viewer');
            if ($role === 'none') {
                $pdo->prepare('DELETE FROM portal_access WHERE portal_user_id = ? AND project_id = ?')->execute([$id, $pid]);
                continue;
            }
            if (!isset(Portal::ROLES[$role])) {
                throw new HttpError(400, 'role must be viewer, reviewer or approver (or none)');
            }
            $disc = array_values(array_filter(array_map(fn($d) => mb_substr(trim((string)$d), 0, 64), (array)($x['disciplines'] ?? []))));
            $pdo->prepare('REPLACE INTO portal_access (portal_user_id, project_id, role, disciplines, sections, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $pid, $role, $disc ? json_encode($disc, JSON_UNESCAPED_UNICODE) : null,
                    array_key_exists('sections', (array)$x) ? PortalContracts::clean($x['sections']) : ($old[$pid] ?? null), $now]);
        }
        History::log($a, null, null, 'portal_user', ($cur ? 'ویرایش' : 'تعریف') . ' کاربر درگاه: ' . ($f['email'] ?? $cur['email']));
        $out = ['ok' => true, 'portal_user_id' => $id];
        if (!$cur || !empty($in['invite'])) {
            $out += self::invite($a, ['id' => $id, 'send' => !empty($in['invite'])]);
        }
        return $out;
    }

    /** A sign-in link valid for 7 days (also for setting a password); send = e-mail it. */
    public static function testEmail(Actor $a, array $in): array
    {
        $a->requireAdmin();
        self::human($a);
        $to = trim((string)($in['to'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError(400, 'give a valid e-mail address');
        }
        $err = Smtp::send($a->userId, $to, 'Test', "This is a test e-mail.\nاین یک ایمیل آزمایشی است.");
        return $err === null ? ['ok' => true] : ['ok' => false, 'error' => $err];
    }

    public static function invite(Actor $a, array $in): array
    {
        $a->requireAdmin();
        self::human($a);
        $st = Db::pdo()->prepare('SELECT * FROM portal_users WHERE id = ? AND user_id = ?');
        $st->execute([(int)($in['id'] ?? 0), $a->userId]);
        $pu = $st->fetch() ?: throw new HttpError(404, 'portal user not found');
        $key = PortalAuth::newKey($pu, 'invite', PortalAuth::INVITE_MS);
        $url = Portal::url($a->userId) . '/#link=' . $key;
        $out = ['invite_link' => $url, 'emailed' => false];
        if (!empty($in['send'])) {
            $title = PortalAuth::info()['title'];
            $err = Smtp::send($a->userId, (string)$pu['email'], "دعوت به $title",
                'سلام ' . Portal::personName($pu) . "\nبرای دسترسی به اسناد پروژه از این پیوند وارد شوید (۷ روز معتبر است):\n$url\n",
                PortalAuth::mailHtml($title, '<p>سلام ' . htmlspecialchars(Portal::personName($pu)) . '</p><p>برای دسترسی به اسناد پروژه از '
                    . 'پیوند زیر وارد شوید و رمز خود را تعیین کنید (۷ روز معتبر است):</p><p><a href="' . htmlspecialchars($url) . '">ورود به درگاه</a></p>'));
            $out['emailed'] = $err === null;
            if ($err !== null) {
                $out['email_error'] = $err;
            }
        }
        return $out;
    }

    public static function deleteUser(Actor $a, array $in): array
    {
        $a->requireAdmin();
        self::human($a);
        $id = (int)($in['id'] ?? 0);
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT email FROM portal_users WHERE id = ? AND user_id = ?');
        $st->execute([$id, $a->userId]);
        $email = $st->fetchColumn();
        if ($email === false) {
            throw new HttpError(404, 'portal user not found');
        }
        // Keep the person for the sheets they sent: disable and remove access instead of deleting.
        $pdo->prepare('UPDATE portal_users SET disabled = 1 WHERE id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM portal_access WHERE portal_user_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM portal_sessions WHERE portal_user_id = ?')->execute([$id]);
        History::log($a, null, null, 'portal_user', 'حذف کاربر درگاه: ' . $email);
        return ['ok' => true];
    }

    // ------------------------------------------------------------ issuing

    /**
     * Issue documents on the portal: a transmittal (its documents at the versions it sent) and/or file_ids (latest
     * version, or version). notify = e-mail the project's portal users (default true).
     */
    public static function publish(Actor $a, array $in): array
    {
        $a->require('write');
        self::human($a);
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        $pdo = Db::pdo();
        $now = Auth::now();
        $want = [];
        $tr = null;
        if (!empty($in['transmittal_id'])) {
            $st = $pdo->prepare('SELECT * FROM transmittals WHERE id = ? AND user_id = ? AND project_id = ?');
            $st->execute([Util::id($in, 'transmittal_id'), $a->userId, $pid]);
            $tr = $st->fetch() ?: throw new HttpError(404, 'transmittal not found in this project');
            foreach (json_decode((string)$tr['items'], true) ?: [] as $it) {
                $want[$it['file_id']] = (int)($it['version'] ?? 0);
            }
        }
        foreach ((array)($in['file_ids'] ?? []) as $fid) {
            if (Sync::validId($fid)) {
                $want[strtolower((string)$fid)] = isset($in['version']) ? (int)$in['version'] : 0;
            }
        }
        if (!$want) {
            throw new HttpError(400, "give transmittal_id or file_ids");
        }
        // Validate every item before exposing any member of the batch.
        foreach ($want as $fid => $ver) {
            $qualityFile = FileStore::resolve($a,['file_id'=>$fid]);
            if ($qualityFile['project_id'] !== $pid) throw new HttpError(403,'document belongs to another project');
            DocumentQa::requirePassed($a,$fid,$ver ?: (int)$qualityFile['version_no']);
        }
        $done = [];
        foreach ($want as $fid => $ver) {
            $st = $pdo->prepare('SELECT * FROM files WHERE id = ? AND user_id = ? AND project_id = ? AND deleted = 0');
            $st->execute([$fid, $a->userId, $pid]);
            $f = $st->fetch();
            if (!$f || (int)$f['version_no'] === 0) {
                throw new HttpError(400, 'document not found or has no file yet: ' . $fid);
            }
            $ver = $ver ?: (int)$f['version_no'];
            $v = $pdo->prepare('SELECT revision FROM file_versions WHERE file_id = ? AND version_no = ?');
            $v->execute([$fid, $ver]);
            $vr = $v->fetch();
            if (!$vr) {
                throw new HttpError(404, "version $ver not found");
            }
            $rev = $vr['revision'] ?? ($ver === (int)$f['version_no'] ? $f['revision'] : null);
            $st = $pdo->prepare('SELECT id FROM portal_releases WHERE file_id = ? AND version_no = ?');
            $st->execute([$fid, $ver]);
            $rid = $st->fetchColumn();
            if ($rid !== false) {
                $pdo->prepare('UPDATE portal_releases SET withdrawn = 0, revision = ?, transmittal_id = COALESCE(?, transmittal_id),
                                   transmittal_no = COALESCE(?, transmittal_no), purpose = COALESCE(?, purpose), note = COALESCE(?, note)
                                WHERE id = ?')
                    ->execute([$rev, $tr['id'] ?? null, $tr['number'] ?? null, $tr['purpose'] ?? null, Util::str($in, 'note', 2000), $rid]);
            } else {
                $rid = Sync::uuid();
                $pdo->prepare('INSERT INTO portal_releases (id, user_id, project_id, file_id, version_no, revision, transmittal_id, transmittal_no,
                                    purpose, note, released_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$rid, $a->userId, $pid, $fid, $ver, $rev, $tr['id'] ?? null, $tr['number'] ?? null, $tr['purpose'] ?? null,
                        Util::str($in, 'note', 2000), $now]);
            }
            DocRevisions::published($a, ['version_no' => $ver, 'revision' => $rev] + $f, $tr);
            Documents::event($a, $f, 'portal_issue', null, 'Rev ' . ($rev ?? '—'), 'منتشر در درگاه کارفرما', $tr['number'] ?? null, $ver);
            $done[] = ['release_id' => $rid, 'file_id' => $fid, 'code' => $f['doc_code'], 'title' => $f['doc_title'], 'revision' => $rev,
                'version' => $ver, 'discipline' => $f['discipline']];
        }
        if ($tr) {
            $pdo->prepare('UPDATE transmittals SET portal_at = COALESCE(portal_at, ?) WHERE id = ?')->execute([$now, $tr['id']]);
        }
        History::log($a, $pid, null, 'portal_issue', count($done) . ' سند در درگاه کارفرما منتشر شد' . ($tr ? ' (' . $tr['number'] . ')' : ''));
        $mail = !array_key_exists('notify', $in) || !empty($in['notify']) ? self::notifyIssue($a, $p, $done, $tr) : ['emailed' => 0, 'errors' => []];
        return ['ok' => true, 'issued' => $done, 'emailed' => $mail['emailed'], 'email_errors' => $mail['errors'],
            'portal_url' => Portal::url($a->userId)];
    }

    private static function notifyIssue(Actor $a, array $p, array $done, ?array $tr): array
    {
        if (!Smtp::configured($a->userId)) {
            return ['emailed' => 0, 'errors' => ['e-mail is not set up']];
        }
        $st = Db::pdo()->prepare('SELECT u.*, a.disciplines FROM portal_access a JOIN portal_users u ON u.id = a.portal_user_id
                                   WHERE a.project_id = ? AND u.disabled = 0');
        $st->execute([$p['id']]);
        $n = 0;
        $errors = [];
        $brand = Portal::config($p)['brand'];
        $title = PortalAuth::info()['title'];
        foreach ($st->fetchAll() as $u) {
            $disc = json_decode((string)$u['disciplines'], true) ?: null;
            $mine = array_filter($done, fn($d) => $disc === null || in_array((string)$d['discipline'], $disc, true));
            if (!$mine) {
                continue;
            }
            $list = implode("\n", array_map(fn($d) => '• ' . ($d['code'] ?: '') . ' Rev ' . ($d['revision'] ?? '—') . ' — ' . ($d['title'] ?? ''), $mine));
            $html = '<ul>' . implode('', array_map(fn($d) => '<li><b dir="ltr">' . htmlspecialchars((string)$d['code']) . '</b> Rev '
                    . htmlspecialchars((string)($d['revision'] ?? '—')) . ' — ' . htmlspecialchars((string)$d['title']) . '</li>', $mine)) . '</ul>';
            $subject = 'مدارک جدید — ' . $p['name'] . ($tr ? ' — ' . $tr['number'] : '');
            $err = Smtp::send($a->userId, (string)$u['email'], $subject,
                'سلام ' . Portal::personName($u) . "\nمدارک زیر در درگاه منتشر شد:\n$list\n\n" . Portal::url($a->userId) . "\n",
                PortalAuth::mailHtml($brand['company'] ?: $title, '<p>سلام ' . htmlspecialchars(Portal::personName($u)) . '</p><p>مدارک زیر برای پروژهٔ «'
                    . htmlspecialchars((string)$p['name']) . '» منتشر شد' . ($tr ? ' (ترنسمیتال ' . htmlspecialchars((string)$tr['number']) . ')' : '')
                    . ':</p>' . $html . '<p><a href="' . htmlspecialchars(Portal::url($a->userId)) . '">ورود به درگاه</a></p>'),
                $brand['company'] ?: null);
            if ($err === null) {
                $n++;
            } else {
                $errors[] = $u['email'] . ': ' . $err;
            }
        }
        return ['emailed' => $n, 'errors' => $errors];
    }

    public static function unpublish(Actor $a, array $in): array
    {
        $a->require('write');
        self::human($a);
        $rid = Util::id($in, 'release_id');
        $st = Db::pdo()->prepare('SELECT * FROM portal_releases WHERE id = ? AND user_id = ?');
        $st->execute([$rid, $a->userId]);
        $r = $st->fetch() ?: throw new HttpError(404, 'release not found');
        Projects::get($a, $r['project_id']);
        $a->requireLevel($r['project_id'], 'manager');
        Db::pdo()->prepare('UPDATE portal_releases SET withdrawn = 1 WHERE id = ?')->execute([$rid]);
        History::log($a, $r['project_id'], null, 'portal_issue', 'برداشتن ریویژن ' . ($r['revision'] ?? '') . ' از درگاه');
        return ['ok' => true];
    }

    // ------------------------------------------------------------ comment sheets

    /** Rows of a sheet → portal_sheet_items + review comments on the document (internal, open). */
    public static function addItems(Actor $a, string $sid, array $f, array $rel, string $who, array $items): int
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT COALESCE(MAX(n), 0) FROM portal_sheet_items WHERE sheet_id = ?');
        $st->execute([$sid]);
        $n = (int)$st->fetchColumn();
        $now = Auth::now();
        foreach ($items as $it) {
            $n++;
            $cid = Sync::uuid();
            $pdo->prepare('INSERT INTO file_comments (id, user_id, file_id, version_no, author, body, status, created_at, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$cid, $a->userId, $f['id'], (int)$rel['version_no'], mb_substr($who, 0, 64),
                    "کامنت‌شیت $who — ردیف $n" . ($it['location'] ? ' (' . $it['location'] . ')' : '') . ($it['code'] ? ' [' . $it['code'] . ']' : '')
                    . ': ' . $it['body'], 'open', $now, $now]);
            $pdo->prepare('INSERT INTO portal_sheet_items (id, sheet_id, n, location, body, code, comment_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([Sync::uuid(), $sid, $n, $it['location'], $it['body'], $it['code'], $cid, $now]);
        }
        return $n;
    }

    private static function sheet(Actor $a, string $sid): array
    {
        $st = Db::pdo()->prepare('SELECT s.*, r.revision, r.version_no AS rel_version FROM portal_sheets s JOIN portal_releases r ON r.id = s.release_id
                                   WHERE s.id = ? AND s.user_id = ?');
        $st->execute([$sid, $a->userId]);
        $s = $st->fetch() ?: throw new HttpError(404, 'comment sheet not found');
        Projects::get($a, $s['project_id']);
        return $s;
    }

    /** AI or user: rows read from an uploaded comment-sheet file. They appear on the portal under the sheet. */
    public static function addSheetItems(Actor $a, array $in): array
    {
        $a->require('write');
        $s = self::sheet($a, Util::id($in, 'sheet_id'));
        $items = [];
        foreach (array_slice((array)($in['items'] ?? []), 0, 500) as $it) {
            $body = trim((string)(is_array($it) ? ($it['text'] ?? $it['body'] ?? '') : $it));
            if ($body !== '') {
                $items[] = ['location' => mb_substr(trim((string)($it['location'] ?? '')), 0, 255) ?: null, 'body' => mb_substr($body, 0, 10000),
                    'code' => mb_substr(trim((string)($it['code'] ?? '')), 0, 16) ?: null];
            }
        }
        if (!$items) {
            throw new HttpError(400, "'items' must list rows: {location, text, code}");
        }
        $f = FileStore::resolve($a, ['file_id' => $s['file_id']]);
        $who = self::who($s);
        self::addItems($a, $s['id'], $f, ['version_no' => $s['rel_version']], $who, $items);
        return ['ok' => true, 'rows' => count($items)];
    }

    private static function who(array $s): string
    {
        $st = Db::pdo()->prepare('SELECT u.first_name, u.last_name, u.email, o.name AS org FROM portal_users u LEFT JOIN portal_orgs o ON o.id = u.org_id
                                   WHERE u.id = ?');
        $st->execute([$s['portal_user_id']]);
        $u = $st->fetch() ?: ['email' => '?'];
        return Portal::personName($u) . (!empty($u['org']) ? ' (' . $u['org'] . ')' : '');
    }

    /**
     * Replies to the rows of a comment sheet: items = [{n | item_id, reply, status (accepted|explained|not_accepted),
     * revision (where it is fixed)}], reply_note. AIs save drafts; publish = true (the user) shows them on the portal and
     * e-mails the sender.
     */
    public static function saveReply(Actor $a, array $in): array
    {
        $a->require('write');
        $s = self::sheet($a, Util::id($in, 'sheet_id'));
        $pdo = Db::pdo();
        $changed = 0;
        foreach ((array)($in['items'] ?? []) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $status = $it['status'] ?? null;
            if ($status !== null && !in_array($status, self::REPLY_STATUSES, true)) {
                throw new HttpError(400, 'status must be accepted, explained or not_accepted');
            }
            $where = !empty($it['item_id']) ? 'id = ?' : 'n = ?';
            $key = !empty($it['item_id']) ? (string)$it['item_id'] : (int)($it['n'] ?? 0);
            $st = $pdo->prepare("UPDATE portal_sheet_items SET reply = ?, reply_status = ?, reply_rev = ? WHERE sheet_id = ? AND $where");
            $st->execute([Util::str($it, 'reply', 10000), $status, Util::str($it, 'revision', 16), $s['id'], $key]);
            $changed += $st->rowCount();
        }
        $f = ['updated_at' => Auth::now()];
        if (array_key_exists('reply_note', $in)) {
            $f['reply_note'] = Util::str($in, 'reply_note', 5000);
        }
        $publish = !empty($in['publish']);
        if ($publish) {
            self::human($a);
            $a->requireLevel($s['project_id'], 'manager');
            $f['replied_at'] = Auth::now();
            $f['status'] = 'answered';
        }
        $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f)));
        $pdo->prepare("UPDATE portal_sheets SET $sets WHERE id = ?")->execute([...array_values($f), $s['id']]);
        $out = ['ok' => true, 'rows_changed' => $changed, 'published' => $publish];
        if ($publish) {
            $doc = FileStore::resolve($a, ['file_id' => $s['file_id']]);
            Documents::event($a, $doc, 'portal_reply', null, null, 'پاسخ کامنت‌شیت ' . self::who($s) . ' در درگاه منتشر شد', null,
                (int)$s['rel_version']);
            History::log($a, $s['project_id'], null, 'portal_reply', 'پاسخ کامنت‌شیت ' . self::who($s) . ' — ' . ($doc['doc_code'] ?? $doc['path']));
            $st = $pdo->prepare('SELECT * FROM portal_users WHERE id = ?');
            $st->execute([$s['portal_user_id']]);
            $pu = $st->fetch();
            if ($pu && Smtp::configured($a->userId) && empty($in['no_email'])) {
                $p = Portal::projectRow($a->userId, $s['project_id']) ?? ['name' => ''];
                $title = PortalAuth::info()['title'];
                $code = (string)($doc['doc_code'] ?: $doc['doc_title']);
                $err = Smtp::send($a->userId, (string)$pu['email'], "پاسخ کامنت‌ها — $code", 'سلام ' . Portal::personName($pu)
                    . "\nپاسخ کامنت‌شیت شما برای سند $code ریویژن " . ($s['revision'] ?? '—') . " در درگاه منتشر شد.\n" . Portal::url($a->userId) . "\n",
                    PortalAuth::mailHtml(Portal::config($p)['brand']['company'] ?: $title, '<p>سلام ' . htmlspecialchars(Portal::personName($pu))
                        . '</p><p>پاسخ کامنت‌شیت شما برای سند <b dir="ltr">' . htmlspecialchars($code) . '</b> ریویژن '
                        . htmlspecialchars((string)($s['revision'] ?? '—')) . ' منتشر شد.</p><p><a href="' . htmlspecialchars(Portal::url($a->userId))
                        . '">مشاهده در درگاه</a></p>'));
                $out['emailed'] = $err === null;
            }
        }
        return $out;
    }

    /** A comment-sheet file of a type outside the allowed list: allow (store it; allow_type = accept this type from now on) or reject. */
    public static function decideUpload(Actor $a, array $in): array
    {
        $a->require('write');
        self::human($a);
        $s = self::sheet($a, Util::id($in, 'sheet_id'));
        if ($s['attach_state'] !== 'held' || !$s['held_path']) {
            throw new HttpError(400, 'this sheet has no file waiting for approval');
        }
        $held = rtrim((string)Config::get('storage_dir'), '/') . '/portal_held/' . basename((string)$s['held_path']);
        $pdo = Db::pdo();
        if (!empty($in['allow'])) {
            $f = FileStore::resolve($a, ['file_id' => $s['file_id']]);
            $org = null;
            if ($s['org_id']) {
                $st = $pdo->prepare('SELECT * FROM portal_orgs WHERE id = ?');
                $st->execute([$s['org_id']]);
                $org = $st->fetch() ?: null;
            }
            $fid = PortalView::storeSheetFile($a, $s['project_id'], $f, $org, (string)$s['attach_name'], $held,
                ['revision' => $s['revision']]);
            $pdo->prepare("UPDATE portal_sheets SET attach_state = 'ok', attach_file_id = ?, held_path = NULL, updated_at = ? WHERE id = ?")
                ->execute([$fid, Auth::now(), $s['id']]);
            if (!empty($in['allow_type'])) {
                $p = Projects::get($a, $s['project_id']);
                $c = Portal::config($p);
                $c['uploads']['extra_ext'] = Portal::cleanExt(array_merge($c['uploads']['extra_ext'],
                    [strtolower(pathinfo((string)$s['attach_name'], PATHINFO_EXTENSION))]));
                Sync::serverUpdate('projects', $p['id'], ['portal' => json_encode($c, JSON_UNESCAPED_UNICODE)]);
            }
            return ['ok' => true, 'file_id' => $fid];
        }
        @unlink($held);
        $pdo->prepare("UPDATE portal_sheets SET attach_state = 'rejected', held_path = NULL, updated_at = ? WHERE id = ?")->execute([Auth::now(), $s['id']]);
        return ['ok' => true, 'rejected' => true];
    }

    // ------------------------------------------------------------ the team's view

    /** Everything about the portal of one project for the app page: setup, people, issues, sheets (with draft replies), downloads. */
    public static function overview(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT r.*, f.doc_code, f.doc_title, f.path FROM portal_releases r JOIN files f ON f.id = r.file_id
                              WHERE r.user_id = ? AND r.project_id = ? ORDER BY r.released_at DESC LIMIT 500');
        $st->execute([$a->userId, $pid]);
        $releases = array_map(fn($r) => Util::withTime(['id' => $r['id'], 'file_id' => $r['file_id'], 'code' => $r['doc_code'],
            'title' => $r['doc_title'] ?: basename((string)$r['path']), 'revision' => $r['revision'], 'version' => (int)$r['version_no'],
            'transmittal' => $r['transmittal_no'], 'withdrawn' => (bool)$r['withdrawn'], 'released_at' => (int)$r['released_at']]), $st->fetchAll());
        $st = $pdo->prepare('SELECT s.*, r.revision, f.doc_code, f.doc_title FROM portal_sheets s JOIN portal_releases r ON r.id = s.release_id
                               JOIN files f ON f.id = s.file_id WHERE s.user_id = ? AND s.project_id = ? ORDER BY s.created_at DESC LIMIT 300');
        $st->execute([$a->userId, $pid]);
        $sheets = [];
        $cfg = Portal::config($p);
        foreach ($st->fetchAll() as $s) {
            $it = $pdo->prepare('SELECT id, n, location, body, code, reply, reply_status, reply_rev, comment_id FROM portal_sheet_items
                                  WHERE sheet_id = ? ORDER BY n');
            $it->execute([$s['id']]);
            $c = Portal::codeOf($cfg, $s['decision']);
            $sheets[] = Util::withTime(['id' => $s['id'], 'file_id' => $s['file_id'], 'code' => $s['doc_code'], 'title' => $s['doc_title'],
                'revision' => $s['revision'], 'from' => self::who($s), 'decision' => $s['decision'], 'decision_label' => $c['label'] ?? null,
                'decision_effect' => $c['effect'] ?? null, 'note' => $s['note'], 'status' => $s['status'],
                'attachment' => $s['attach_name'] ? ['name' => $s['attach_name'], 'size' => (int)$s['attach_size'], 'state' => $s['attach_state'],
                    'file_id' => $s['attach_file_id']] : null,
                'reply_note' => $s['reply_note'], 'created_at' => (int)$s['created_at'],
                'replied_at' => $s['replied_at'] === null ? null : (int)$s['replied_at'], 'items' => $it->fetchAll()]);
        }
        $st = $pdo->prepare('SELECT id, number, purpose, created_at, portal_at FROM transmittals WHERE user_id = ? AND project_id = ? ORDER BY created_at DESC');
        $st->execute([$a->userId, $pid]);
        $trs = array_map(fn($t) => Util::withTime(['id' => $t['id'], 'number' => $t['number'], 'purpose' => Transmittals::PURPOSES[$t['purpose']] ?? $t['purpose'],
            'created_at' => (int)$t['created_at'], 'portal_at' => $t['portal_at'] === null ? null : (int)$t['portal_at']]), $st->fetchAll());
        $st = $pdo->prepare('SELECT l.action, l.file_id, l.detail, l.ip, l.created_at, u.first_name, u.last_name, u.email, f.doc_code
                               FROM portal_log l LEFT JOIN portal_users u ON u.id = l.portal_user_id LEFT JOIN files f ON f.id = l.file_id
                              WHERE l.user_id = ? AND (l.project_id = ? OR (l.project_id IS NULL AND l.portal_user_id IN
                                    (SELECT portal_user_id FROM portal_access WHERE project_id = ?)))
                              ORDER BY l.created_at DESC LIMIT 200');
        $st->execute([$a->userId, $pid, $pid]);
        $log = array_map(fn($l) => Util::withTime(['action' => $l['action'], 'who' => Portal::personName($l + ['email' => $l['email'] ?? '?']),
            'code' => $l['doc_code'], 'detail' => $l['detail'], 'ip' => $l['ip'], 'created_at' => (int)$l['created_at']]), $st->fetchAll());
        $users = $a->isAdmin() ? self::users($a, ['project_id' => $pid])['users'] : [];
        return ['setup' => self::settings($a, ['project_id' => $pid]), 'users' => $users, 'releases' => $releases, 'transmittals' => $trs,
            'sheets' => $sheets, 'waiting' => count(array_filter($sheets, fn($s) => $s['status'] === 'submitted')),
            'held_files' => count(array_filter($sheets, fn($s) => ($s['attachment']['state'] ?? null) === 'held')), 'log' => $log];
    }

    /** For get_pending_work: comment sheets not answered yet (AIs draft the replies). */
    public static function waiting(Actor $a): array
    {
        $st = Db::pdo()->prepare("SELECT s.id, s.project_id, p.name AS project_name, s.file_id, f.doc_code, s.created_at
                                    FROM portal_sheets s JOIN projects p ON p.id = s.project_id JOIN files f ON f.id = s.file_id
                                   WHERE s.user_id = ? AND s.status = 'submitted' ORDER BY s.created_at LIMIT 50");
        $st->execute([$a->userId]);
        return array_values(array_map([Util::class, 'withTime'], array_filter($st->fetchAll(), fn($r) => $a->canProject($r['project_id']))));
    }
}
