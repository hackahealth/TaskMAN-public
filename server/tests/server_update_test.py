# Server self-update from GitHub releases, against a fake GitHub API. The server under test is a COPY of server/
# (the update overwrites its code), on its own port, sharing the test database. Needs: the main test server's
# config.php (DB settings) and a user yaghoob/secret123 (created by smoke.sh, or here on an empty database).
import hashlib, http.client, http.server, io, json, os, re, shutil, subprocess, sys, tempfile, threading, time, urllib.parse, zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(HERE)
PORT, GH = 8093, 8094
work = tempfile.mkdtemp(prefix="tm-upd-")
root = os.path.join(work, "server")
shutil.copytree(SRC, root, ignore=shutil.ignore_patterns("tests", "storage", "*.txt"))
os.makedirs(os.path.join(root, "storage"))
open(os.path.join(root, "storage", "index.html"), "w").close()
open(os.path.join(root, "storage", "installed.lock"), "w").write("x")
cfg = open(os.path.join(SRC, "config.php")).read()
cfg = cfg.replace("return [", f"return [\n    'update_repo' => 'acme/TaskMAN-public', 'update_api' => 'http://127.0.0.1:{GH}',", 1)
open(os.path.join(root, "config.php"), "w").write(cfg)
CUR = re.search(r"SERVER_VERSION = '([^']+)'", open(os.path.join(root, "src", "Guide.php")).read()).group(1)
base_v, cur_build = CUR.split("+")

# ---- the release package: this code, version 9.9.9+99, a marker file, and things an update must never write
def package():
    b = io.BytesIO()
    with zipfile.ZipFile(b, "w") as z:
        for d, _, files in os.walk(root):
            for f in files:
                p = os.path.join(d, f); rel = os.path.relpath(p, root).replace(os.sep, "/")
                if rel.startswith("storage/") or rel == "config.php":
                    continue
                data = open(p, "rb").read()
                if rel == "src/Guide.php":
                    data = data.replace(CUR.encode(), b"9.9.9+99")
                z.writestr(rel, data)
        z.writestr("public/upd-marker.txt", "new release")
        z.writestr("config.php", "<?php return ['hacked' => true];")
        z.writestr("storage/installed.lock", "overwritten")
    return b.getvalue()
PKG = package()
def broken():
    b = io.BytesIO()
    with zipfile.ZipFile(io.BytesIO(PKG)) as a, zipfile.ZipFile(b, "w") as z:
        for i in a.infolist():
            z.writestr(i.filename, b"<?php this is not php" if i.filename == "src/Migrate.php" else a.read(i.filename))
    return b.getvalue()
APK = b"fake apk bytes"
bad_sums = {"on": False}

def rel(tag, name, assets, draft=False, pre=False, body=""):
    return {"tag_name": tag, "name": name, "draft": draft, "prerelease": pre, "body": body,
            "html_url": f"http://127.0.0.1:{GH}/r/{tag}", "published_at": "2026-12-14T00:00:00Z",
            "assets": [{"name": n, "size": 10, "browser_download_url": f"http://127.0.0.1:{GH}/dl/{tag}/{n}"} for n in assets]}

class GitHub(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, data, ctype="application/json"):
        if not isinstance(data, bytes):
            data = json.dumps(data).encode()
        self.send_response(code); self.send_header("Content-Type", ctype); self.send_header("Content-Length", str(len(data)))
        self.end_headers(); self.wfile.write(data)
    def do_GET(self):
        p = urllib.parse.urlparse(self.path).path
        if p == "/repos/acme/TaskMAN-public/releases":
            return self.send(200, [
                rel("v11.0.0", "draft", ["TaskMAN-server.zip"], draft=True),
                rel("v10.0.0", "TaskMAN 10.0.0 (build 100)", ["TaskMAN-server.zip"], pre=True),
                rel("v9.9.9", "TaskMAN 9.9.9 (build 99)", ["TaskMAN-server.zip", "TaskMAN.apk", "SHA256SUMS.txt"],
                    body="## New\n- Self-update\n## Fixes\n- Memory sync"),
                rel("v1.0.0", "TaskMAN 1.0.0 (build 1)", ["TaskMAN-server.zip"]),
            ])
        if p == f"/repos/acme/TaskMAN-public/releases/tags/v{base_v}":
            return self.send(200, rel(f"v{base_v}", f"TaskMAN {base_v} (build {cur_build})", ["TaskMAN.apk", "SHA256SUMS.txt"], body="this version"))
        if p.startswith("/repos/"):
            return self.send(404, {"message": "Not Found"})
        m = re.match(r"^/dl/([^/]+)/(.+)$", p)
        if m:
            tag, n = m.groups()
            if n == "TaskMAN-server.zip":
                return self.send(200, PKG, "application/zip")
            if n == "TaskMAN.apk":
                return self.send(200, APK, "application/octet-stream")
            if n == "SHA256SUMS.txt":
                h = "0" * 64 if bad_sums["on"] else hashlib.sha256(PKG).hexdigest()
                return self.send(200, f"{h}  TaskMAN-server.zip\n{hashlib.sha256(APK).hexdigest()}  TaskMAN.apk\n".encode(), "text/plain")
        self.send(404, {"message": "Not Found"})

srv = http.server.ThreadingHTTPServer(("127.0.0.1", GH), GitHub)
threading.Thread(target=srv.serve_forever, daemon=True).start()
env = dict(os.environ, PHP_CLI_SERVER_WORKERS="3")
php = subprocess.Popen(["php", "-S", f"127.0.0.1:{PORT}", "-t", "public", "public/index.php"], cwd=root, env=env,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1)

def req(method, path, body=None, tok=None):
    c = http.client.HTTPConnection("127.0.0.1", PORT, timeout=120)
    h = {"Content-Type": "application/json", **({"Authorization": "Bearer " + tok} if tok else {})}
    c.request(method, path, json.dumps(body) if body is not None else None, h)
    r = c.getresponse(); d = r.read()
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d
def ok(s, d): assert s == 200, (s, d); return d

try:
    req("POST", "/api/setup", {"setup_key": "setupkey123", "username": "yaghoob", "password": "secret123"})
    U = ok(*req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"}))["token"]
    A = ok(*req("POST", "/api/agents", {"name": "UpdBot", "kind": "claude", "scopes": ["read", "write", "admin"]}, U))["token"]

    st = ok(*req("POST", "/api/server/update/check", {}, U))
    assert st["current"] == CUR and st["available"] and st["error"] is None, st
    assert st["latest"]["version"] == "9.9.9+99" and "Self-update" in st["latest"]["notes"], st["latest"]   # not draft / prerelease
    assert st["is_server_admin"] and st["can_apply"] and st["requirements"] == {"zip": True, "curl": True, "writable": True}, st
    # an AI never installs; confirming another version fails
    assert req("POST", "/api/server/update/apply", {"version": "9.9.9+99"}, A)[0] == 403
    assert req("POST", "/api/server/update/apply", {"version": "1.0.0"}, U)[0] == 409

    # checksum mismatch: nothing changes
    bad_sums["on"] = True
    s, d = req("POST", "/api/server/update/apply", {"version": "9.9.9+99"}, U)
    assert s == 409 and "SHA256SUMS" in d["error"], (s, d)
    assert not os.path.exists(os.path.join(root, "public", "upd-marker.txt"))
    bad_sums["on"] = False

    d = ok(*req("POST", "/api/server/update/apply", {"version": "9.9.9+99"}, U))
    assert d["ok"] and d["from"] == CUR and d["to"] == "9.9.9+99" and d["backup"].startswith("code-"), d
    assert open(os.path.join(root, "public", "upd-marker.txt")).read() == "new release"
    assert "9.9.9+99" in open(os.path.join(root, "src", "Guide.php")).read()
    assert "hacked" not in open(os.path.join(root, "config.php")).read(), "config.php must never be overwritten"
    assert open(os.path.join(root, "storage", "installed.lock")).read() == "x", "storage/ must never be overwritten"
    assert os.path.exists(os.path.join(root, "storage", "updates", "backups", d["backup"]))
    st = ok(*req("GET", "/api/server/update", None, U))
    assert st["current"] == "9.9.9+99" and not st["available"] and st["last_apply"]["to"] == "9.9.9+99", st
    ok(*req("GET", "/api/me", None, U))   # still serving after the update (migrations ran)

    d = ok(*req("POST", "/api/server/update/rollback", {}, U))
    assert d["ok"] and CUR in open(os.path.join(root, "src", "Guide.php")).read(), d
    st = ok(*req("GET", "/api/server/update", None, U))
    assert st["current"] == CUR and st["available"], st

    # dismissing hides the prompt for this version only
    st = ok(*req("POST", "/api/server/update/dismiss", {"version": "9.9.9+99"}, U))
    assert st["dismissed"], st

    # mobile app: this server has no APK of its own → the APK of the same version from the GitHub release
    v = ok(*req("GET", "/api/app/version"))
    assert v["available"] and v["source"] == "github" and v["build"] == int(cur_build), v
    assert v["apk_url"].endswith(f"/dl/v{base_v}/TaskMAN.apk") and v["sha256"] == hashlib.sha256(APK).hexdigest(), v
    assert v["server_version"] == CUR and v["server_build"] == int(cur_build), v
    # with its own APK of this version: its own first, GitHub as the fallback
    dl = os.path.join(root, "public", "downloads"); os.makedirs(dl, exist_ok=True)
    open(os.path.join(dl, "TaskMAN.apk"), "wb").write(b"own apk")
    open(os.path.join(dl, "version.json"), "w").write(json.dumps({"version": base_v, "build": int(cur_build), "notes": "n"}))
    v = ok(*req("GET", "/api/app/version"))
    assert v["source"] == "server" and v["apk_url"].endswith("/downloads/TaskMAN.apk") and v["fallback_url"].endswith("/TaskMAN.apk"), v
    # an old APK left on the server loses to GitHub's copy of the server's own version
    open(os.path.join(dl, "version.json"), "w").write(json.dumps({"version": "1.0.0", "build": 1, "notes": "old"}))
    v = ok(*req("GET", "/api/app/version"))
    assert v["source"] == "github" and v["build"] == int(cur_build), v

    # ---- 2.4: update through a connector (the owner's AI, tools check/apply/rollback_server_update)
    guide = lambda: open(os.path.join(root, "src", "Guide.php")).read()
    marker = os.path.join(root, "public", "upd-marker.txt")
    tool = lambda n, a, t: req("POST", "/api/tools/" + n, a, t)
    RO = ok(*req("POST", "/api/agents", {"name": "UpdRead", "kind": "gpt", "scopes": ["read"]}, U))["token"]
    assert tool("check_server_update", {}, RO)[0] == 403 and tool("apply_server_update", {"version": "9.9.9+99"}, RO)[0] == 403
    assert req("POST", "/api/server/update/settings", {"auto": False}, A)[0] == 403, "settings are for people"
    st = ok(*req("POST", "/api/server/update/settings", {"connector": False}, U)); assert st["connector_update"] is False, st
    assert tool("apply_server_update", {"version": "9.9.9+99"}, A)[0] == 403
    st = ok(*req("POST", "/api/server/update/settings", {"connector": True}, U)); assert st["connector_update"] is True, st
    st = ok(*tool("check_server_update", {}, A)); assert st["available"] and st["can_apply"] and not st["running"], st
    assert tool("apply_server_update", {"version": "9.9.8"}, A)[0] == 409
    os.remove(marker)
    d = ok(*tool("apply_server_update", {"version": "9.9.9+99"}, A))
    assert d["to"] == "9.9.9+99" and d["by"] == "UpdBot" and d["checked"] is True and "9.9.9+99" in guide(), d
    d = ok(*tool("rollback_server_update", {}, A)); assert CUR in guide(), d

    # ---- 2.4: automatic installation by the cron
    cron_url = ok(*tool("get_settings", {}, U))["cron_url"]
    CRON = cron_url[cron_url.index("/api/cron"):] + "&force=1"
    st = ok(*req("GET", "/api/server/update", None, U)); assert st["auto_install"] is True, st
    ok(*req("GET", CRON)); assert CUR in guide(), "a version the admin rolled back must not come back by itself"
    ok(*req("POST", "/api/server/update/check", {}, U))
    def forget_skip():
        # as if this release were new: only the marks of the earlier steps are removed
        code = r'''
spl_autoload_register(fn($c) => require 'src/' . substr($c, 8) . '.php');
$p = TaskMan\Db::pdo();
$s = json_decode($p->query("SELECT v FROM meta WHERE k = 'server_update'")->fetchColumn(), true);
unset($s['skip'], $s['dismissed'], $s['auto_try'], $s['notified'], $s['announce']);
$p->prepare("REPLACE INTO meta (k, v) VALUES ('server_update', ?)")->execute([json_encode($s)]);
'''
        subprocess.run(["php", "-r", code], cwd=root, check=True)
    # switched off: only a notice
    forget_skip(); ok(*req("POST", "/api/server/update/settings", {"auto": False}, U))
    ok(*req("GET", CRON)); assert CUR in guide()
    ok(*req("POST", "/api/server/update/settings", {"auto": True}, U))
    # a release that does not run on this host: the previous code comes back and it is not tried again
    good_pkg, PKG = PKG, broken()
    forget_skip(); ok(*req("GET", CRON))
    st = ok(*req("GET", "/api/server/update", None, U))
    assert st["current"] == CUR and "does not run" in st["last_error"]["error"] and CUR in guide(), st
    PKG = good_pkg
    ok(*req("GET", CRON)); assert CUR in guide(), "a version that failed its check is not installed again by itself"
    # a good one is installed without anyone pressing a button
    forget_skip(); ok(*req("GET", CRON))
    st = ok(*req("GET", "/api/server/update", None, U))
    assert st["current"] == "9.9.9+99" and st["last_apply"]["checked"] is True and st["last_error"] is None, st
    ok(*req("GET", CRON))   # the notice to the admins, sent by the new version
    d = ok(*req("POST", "/api/server/update/rollback", {}, U)); assert CUR in guide(), d

    # health shows it
    h = ok(*req("GET", "/api/health", None, U))
    assert any(c["id"] == "update" and c["status"] == "warn" and "9.9.9+99" in c["detail"] for c in h["checks"]), h
    print("SERVER UPDATE OK")
finally:
    php.terminate(); srv.shutdown()
    shutil.rmtree(work, ignore_errors=True)
