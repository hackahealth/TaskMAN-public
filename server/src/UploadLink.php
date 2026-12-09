<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * One-time upload links: for AIs connected with OAuth (claude.ai, ChatGPT, Gemini connectors, the relay).
 * Such an AI never sees its access token, so it cannot call /api/upload/* from its code sandbox, and a tool call
 * cannot carry a large file (base64 in the arguments is limited by the model's output). The tool
 * create_upload_link returns a short-lived URL that itself is the permission: the sandbox (curl / python)
 * or the user's browser sends the file there, without any Authorization header.
 *
 *   PUT  {url}?name=report.xlsx                    raw file body (whole file in one request)
 *   POST {url}  multipart file=@report.xlsx       (whole file, form upload)
 *   POST {url}/chunk?index=N                       raw body or multipart chunk=@part (large files, any order, retry freely)
 *   POST {url}/finish  {"total":N,"name":"…","size":…,"sha256":"…"}
 *   GET  {url}                                     page to pick the file in a browser;  GET {url}?info=1 → JSON status
 * The link acts as the AI / user that created it, only for the target given at creation, and only once.
 */
final class UploadLink
{
    private const DEFAULT_MIN = 120;
    private const MAX_MIN = 24 * 60;
    private const KEEP = ['target', 'project_id', 'path', 'message', 'task_id', 'attachment_id', 'name', 'mime',
        'category', 'doc_code', 'client_doc_code', 'doc_title', 'revision', 'doc_status'];

    public const SQL = 'CREATE TABLE IF NOT EXISTS upload_links (
  token_hash  CHAR(64) PRIMARY KEY,
  user_id     INT NOT NULL,
  agent_id    INT NULL,
  member_id   INT NULL,
  actor_name  VARCHAR(128) NOT NULL,
  scopes      VARCHAR(64) NOT NULL,
  project_ids TEXT NULL,
  params      TEXT NOT NULL,
  expires_at  BIGINT NOT NULL,
  used_at     BIGINT NULL,
  result      TEXT NULL,
  created_at  BIGINT NOT NULL,
  INDEX (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /** Tool create_upload_link. */
    public static function create(Actor $a, array $i): array
    {
        $a->require('write');
        $p = array_intersect_key($i, array_flip(self::KEEP));
        $p = array_filter($p, fn($v) => $v !== null && $v !== '');
        $target = (string)($p['target'] ?? 'file');
        if (!in_array($target, ['file', 'attachment'], true)) {
            throw new HttpError(400, "target must be 'file' or 'attachment'");
        }
        $p['target'] = $target;
        if ($target === 'file') {
            $projectId = (string)Util::id($p, 'project_id');
            Projects::get($a, $projectId);
            $a->requireLevel($projectId, 'editor');
        } elseif (!empty($p['task_id'])) {
            Tasks::get($a, Util::id($p, 'task_id'));
        }
        $min = max(5, min(self::MAX_MIN, (int)($i['expires_minutes'] ?? self::DEFAULT_MIN)));
        $token = bin2hex(random_bytes(20));
        $now = Auth::now();
        $pdo = Db::pdo();
        $pdo->prepare('DELETE FROM upload_links WHERE expires_at < ?')->execute([$now - 86400000]);
        $pdo->prepare('INSERT INTO upload_links (token_hash, user_id, agent_id, member_id, actor_name, scopes, project_ids, params,
                                                 expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $token), $a->userId, $a->agentId, $a->memberId, mb_substr($a->name, 0, 128),
                implode(',', $a->scopes), $a->projectIds === null ? null : json_encode(array_values($a->projectIds)),
                json_encode($p, JSON_UNESCAPED_UNICODE), $now + $min * 60000, $now]);
        $url = rtrim(Http::$baseUrl, '/') . '/api/up/' . $token;
        $name = (string)($p['name'] ?? 'FILE');
        return [
            'upload_url' => $url,
            'expires_at' => $now + $min * 60000,
            'expires_in_minutes' => $min,
            'how' => 'No Authorization header needed: the link is the permission (one file, once). '
                . 'From your code sandbox (shell / python): send the file bytes with HTTP PUT to upload_url?name=<file name>. '
                . 'Larger than ~20 MB or unstable connection: POST each 1 MB piece to upload_url/chunk?index=0,1,2… '
                . 'then POST JSON {"total":N,"name":"…","size":…,"sha256":"…"} to upload_url/finish. '
                . 'No internet in your sandbox: give upload_url to the user; opening it in a browser shows a page to pick the file.',
            'curl' => 'curl -sS --fail-with-body -T "' . $name . '" "' . $url . '?name=' . rawurlencode($name) . '"',
            'python' => "import requests, os\nf='$name'\nprint(requests.put('$url', params={'name': os.path.basename(f)}, "
                . "data=open(f,'rb'), timeout=600).text)",
            'browser' => $url,
        ];
    }

    /** /api/up/{token}[/chunk|/finish] */
    public static function handle(string $token, string $action, string $method): void
    {
        $link = self::load($token);
        if ($method === 'GET') {
            if (isset($_GET['info']) || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                Http::json(self::info($link));
            }
            self::page($link);
        }
        if ($link['used_at'] !== null) {
            throw new HttpError(410, 'this upload link was already used: ask for a new one (create_upload_link)');
        }
        if ((int)$link['expires_at'] < Auth::now()) {
            throw new HttpError(410, 'this upload link expired: ask for a new one (create_upload_link)');
        }
        $a = self::actor($link);
        $uploadId = substr($link['token_hash'], 0, 32);
        if ($action === 'chunk' && in_array($method, ['POST', 'PUT'], true)) {
            $index = (int)($_GET['index'] ?? $_POST['index'] ?? -1);
            $f = $_FILES['chunk'] ?? $_FILES['file'] ?? null;
            if ($f) {
                if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new HttpError(400, 'chunk upload failed (code ' . $f['error'] . ') — use smaller chunks');
                }
                Http::json(Upload::storePart($a, $uploadId, $index, (string)$f['tmp_name'], true));
            }
            Http::json(Upload::storePart($a, $uploadId, $index, self::rawBody($a, $uploadId), false));
        }
        if ($action === 'finish' && $method === 'POST') {
            $b = Http::body();
            $res = Upload::finish($a, ['upload_id' => $uploadId] + self::finishFields($link, $b));
            Http::json(self::done($link, $res));
        }
        if ($action === '' && in_array($method, ['PUT', 'POST'], true)) {
            $f = $_FILES['file'] ?? null;
            $name = (string)($_GET['name'] ?? $_POST['name'] ?? '');
            if ($f) {
                if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new HttpError(413, 'upload failed (code ' . $f['error'] . '): file larger than this host accepts in one '
                        . 'request — use PUT with the raw file, or upload_url/chunk + upload_url/finish');
                }
                $name = $name !== '' ? $name : (string)$f['name'];
                Upload::storePart($a, $uploadId, 0, (string)$f['tmp_name'], true);
            } else {
                Upload::storePart($a, $uploadId, 0, self::rawBody($a, $uploadId), false);
            }
            $extra = array_intersect_key($_GET + $_POST, array_flip(['size', 'sha256']));
            $res = Upload::finish($a, ['upload_id' => $uploadId] + self::finishFields($link, ['total' => 1, 'name' => $name] + $extra));
            Http::json(self::done($link, $res));
        }
        throw new HttpError(405, 'use PUT (raw file) or POST (multipart "file") on this link, or /chunk + /finish');
    }

    /** @return array<string,mixed> */
    private static function load(string $token): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM upload_links WHERE token_hash = ?');
        $st->execute([hash('sha256', $token)]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(404, 'unknown upload link');
        }
        return $r;
    }

    private static function actor(array $l): Actor
    {
        $pids = $l['project_ids'] !== null ? json_decode((string)$l['project_ids'], true) : null;
        if ($l['agent_id'] !== null) {
            $st = Db::pdo()->prepare('SELECT COUNT(*) FROM agents WHERE id = ? AND user_id = ?');
            $st->execute([$l['agent_id'], $l['user_id']]);
            if ((int)$st->fetchColumn() === 0) {
                throw new HttpError(401, 'the AI that made this link was removed');
            }
        }
        return Auth::build((int)$l['user_id'], $l['agent_id'] === null ? null : (int)$l['agent_id'], (string)$l['actor_name'],
            array_values(array_filter(explode(',', (string)$l['scopes']))), is_array($pids) ? $pids : null,
            $l['member_id'] === null ? null : (int)$l['member_id']);
    }

    /** Stream the raw request body to a temp file (no memory limit, no post_max_size for PUT). */
    private static function rawBody(Actor $a, string $uploadId): string
    {
        $tmp = Upload::workDir($a, $uploadId) . '/incoming_' . bin2hex(random_bytes(4));
        $in = fopen('php://input', 'rb');
        $out = fopen($tmp, 'wb');
        $max = (int)Config::get('max_upload_mb') * 1024 * 1024;
        $n = 0;
        while (!feof($in)) {
            $buf = fread($in, 1 << 20);
            if ($buf === false) {
                break;
            }
            $n += strlen($buf);
            if ($n > $max) {
                fclose($out);
                @unlink($tmp);
                throw new HttpError(413, 'file too large (max ' . Config::get('max_upload_mb') . ' MB)');
            }
            fwrite($out, $buf);
        }
        fclose($in);
        fclose($out);
        if ($n === 0) {
            @unlink($tmp);
            throw new HttpError(400, 'empty body: send the file bytes (curl -T file URL, or requests.put(URL, data=open(f,"rb"))); '
                . 'a POST larger than this host allows arrives empty: use PUT, or /chunk with 1 MB pieces');
        }
        return $tmp;
    }

    private static function finishFields(array $l, array $b): array
    {
        $p = json_decode((string)$l['params'], true) ?: [];
        $name = basename(str_replace('\\', '/', (string)($b['name'] ?? '')));
        if ($name === '') {
            $name = (string)($p['name'] ?? '');
        }
        if ($name === '') {
            throw new HttpError(400, "file name missing: add ?name=report.xlsx (or 'name' in finish)");
        }
        $out = $p;
        $out['name'] = $name;
        $out['total'] = (int)($b['total'] ?? 0);
        foreach (['size', 'sha256'] as $k) {
            if (isset($b[$k]) && $b[$k] !== '') {
                $out[$k] = $k === 'size' ? (int)$b[$k] : (string)$b[$k];
            }
        }
        if (!empty($b['message']) && empty($out['message'])) {
            $out['message'] = mb_substr((string)$b['message'], 0, 500);
        }
        return $out;
    }

    private static function done(array $l, array $res): array
    {
        Db::pdo()->prepare('UPDATE upload_links SET used_at = ?, result = ? WHERE token_hash = ?')
            ->execute([Auth::now(), json_encode($res, JSON_UNESCAPED_UNICODE), $l['token_hash']]);
        return ['ok' => true] + $res;
    }

    private static function info(array $l): array
    {
        $p = json_decode((string)$l['params'], true) ?: [];
        $state = $l['used_at'] !== null ? 'used' : ((int)$l['expires_at'] < Auth::now() ? 'expired' : 'open');
        return ['state' => $state, 'target' => $p['target'] ?? 'file', 'path' => $p['path'] ?? null, 'name' => $p['name'] ?? null,
            'expires_at' => (int)$l['expires_at'], 'max_mb' => (int)Config::get('max_upload_mb'),
            'result' => $l['result'] !== null ? json_decode((string)$l['result'], true) : null];
    }

    /** Browser page: pick a file, it is sent in 1 MB pieces to /chunk, then /finish. */
    private static function page(array $l): never
    {
        $i = self::info($l);
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $where = $i['target'] === 'attachment' ? 'پیوست تسک' : ('پوشه/مسیر: ' . ($i['path'] ?: '(ریشه پروژه)'));
        $state = ['open' => '', 'used' => 'این لینک قبلاً استفاده شده است.', 'expired' => 'این لینک منقضی شده است.'][$i['state']];
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; connect-src 'self'");
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>آپلود فایل TaskMAN</title><style>body{font-family:Tahoma,sans-serif;max-width:520px;margin:40px auto;padding:0 16px;'
            . 'background:#f6f7f9;color:#222}.c{background:#fff;border-radius:12px;padding:24px;box-shadow:0 1px 4px #0002}'
            . 'progress{width:100%;height:18px}button{padding:10px 20px;font-size:16px;border-radius:8px;border:0;background:#2563eb;color:#fff}'
            . 'button:disabled{background:#999}#m{margin-top:12px;white-space:pre-wrap}</style></head><body><div class="c">'
            . '<h2>آپلود فایل در TaskMAN</h2><p>' . $h($where) . '<br>حداکثر ' . $i['max_mb'] . ' مگابایت · فقط یک فایل</p>'
            . ($state !== '' ? '<p><b>' . $h($state) . '</b></p>' : '<input type="file" id="f"><br><br><button id="b">ارسال</button>'
            . '<br><br><progress id="p" value="0" max="1"></progress>') . '<div id="m"></div></div>'
            . ($state !== '' ? '' : '<script>
const U=location.pathname.replace(/\/+$/,""),S=1<<20,m=document.getElementById("m"),p=document.getElementById("p");
async function post(u,body,json){let e;for(let t=0;t<5;t++){if(t)await new Promise(r=>setTimeout(r,1500*t));let r;
try{r=await fetch(u,{method:"POST",body,headers:json?{"Content-Type":"application/json"}:{}});}catch(x){e=x;continue;}
const j=await r.json().catch(()=>({error:"HTTP "+r.status}));if(r.ok)return j;e=new Error(j.error||("HTTP "+r.status));if(r.status<500)break;}throw e;}
document.getElementById("b").onclick=async()=>{const f=document.getElementById("f").files[0];if(!f){m.textContent="یک فایل انتخاب کنید.";return;}
const b=document.getElementById("b");b.disabled=true;m.textContent="در حال ارسال…";try{const n=Math.max(1,Math.ceil(f.size/S));
for(let i=0;i<n;i++){await post(U+"/chunk?index="+i,f.slice(i*S,(i+1)*S));p.value=(i+1)/n;}
const r=await post(U+"/finish",JSON.stringify({total:n,name:f.name,size:f.size}),true);
m.textContent="✓ ذخیره شد: "+(r.path||f.name)+(r.version?" (نسخه "+r.version+")":"");}catch(e){m.textContent="خطا: "+e.message;b.disabled=false;}};
</script>') . '</body></html>';
        exit;
    }
}
