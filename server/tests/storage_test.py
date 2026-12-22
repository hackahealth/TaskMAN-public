# Where project files are kept: WebDAV, S3, Dropbox and Google Drive (fake servers), the user's computer through the
# storage app (protocol, and the real app when AGENT_BIN is given), the server cache, moving back, and estimated tokens.
import json, os, re, time, threading, http.server, http.client, urllib.parse, hashlib, subprocess, tempfile, shutil
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)
# The storage app talks to its own PHP process when AGENT_B is given: "php -S" workers can take two connections
# in one process, and a read that waits for the laptop would then block the laptop's own poll (test-only deadlock).
AB = os.environ.get("AGENT_B", B); ua = urllib.parse.urlparse(AB)

# ---------------------------------------------------------------- one fake server for all cloud kinds
STORE = {}      # (kind, key) -> bytes
SEEN = {"s3auth": 0, "dav": 0, "dbx": 0, "gd": 0}
class H(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    def log_message(self, *a): pass
    def body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return self.rfile.read(n) if n else b""
    def send(self, code, data=b"", headers=None):
        if isinstance(data, (dict, list)): data = json.dumps(data).encode()
        self.send_response(code)
        for k, v in (headers or {}).items(): self.send_header(k, v)
        self.send_header("Content-Length", str(len(data))); self.end_headers(); self.wfile.write(data)
    def handle_any(self):
        p = urllib.parse.urlparse(self.path); path = urllib.parse.unquote(p.path); q = urllib.parse.parse_qs(p.query)
        b = self.body(); m = self.command
        if path.startswith("/dav/"):
            SEEN["dav"] += 1
            if self.headers.get("Authorization") != "Basic " + __import__("base64").b64encode(b"du:dp").decode(): return self.send(401)
            k = path[5:]
            if m == "MKCOL": return self.send(201)
            if m == "PUT": STORE[("dav", k)] = b; return self.send(201)
            if m == "GET": return self.send(200, STORE[("dav", k)]) if ("dav", k) in STORE else self.send(404)
            if m == "DELETE": STORE.pop(("dav", k), None); return self.send(204)
        if path.startswith("/s3/"):
            if not (self.headers.get("Authorization", "").startswith("AWS4-HMAC-SHA256 Credential=AK/") and self.headers.get("x-amz-date")):
                return self.send(403, b"<Error>no auth</Error>")
            SEEN["s3auth"] += 1
            k = path[4:]  # bucket/key (path style)
            if m == "PUT": STORE[("s3", k)] = b; return self.send(200)
            if m == "GET": return self.send(200, STORE[("s3", k)]) if ("s3", k) in STORE else self.send(404)
            if m == "DELETE": STORE.pop(("s3", k), None); return self.send(204)
        if path == "/dbx/oauth2/token":
            f = urllib.parse.parse_qs(b.decode())
            if f.get("grant_type") == ["authorization_code"]: return self.send(200, {"access_token": "AT", "refresh_token": "RT-dbx"})
            return self.send(200, {"access_token": "AT"}) if f.get("refresh_token") == ["RT-dbx"] else self.send(400, {"error": "bad"})
        if path.startswith("/dbxc/2/files/"):
            SEEN["dbx"] += 1
            if self.headers.get("Authorization") != "Bearer AT": return self.send(401)
            arg = json.loads(self.headers.get("Dropbox-API-Arg"))
            if path.endswith("/upload"): STORE[("dbx", arg["path"])] = b; return self.send(200, {"path_display": arg["path"]})
            if path.endswith("/download"):
                return self.send(200, STORE[("dbx", arg["path"])]) if ("dbx", arg["path"]) in STORE else self.send(409, {"error": "not_found"})
        if path == "/dbx/2/files/delete_v2": return self.send(200, {})
        if path == "/gtoken":
            f = urllib.parse.parse_qs(b.decode())
            if f.get("grant_type") == ["authorization_code"]: return self.send(200, {"access_token": "GT", "refresh_token": "RT-gd"})
            return self.send(200, {"access_token": "GT"}) if f.get("refresh_token") == ["RT-gd"] else self.send(400, {"error": "bad"})
        if path.startswith("/gapi/"):
            SEEN["gd"] += 1
            if self.headers.get("Authorization") != "Bearer GT": return self.send(401)
            if path == "/gapi/drive/v3/files" and m == "GET": return self.send(200, {"files": []})
            if path == "/gapi/drive/v3/files" and m == "POST":
                fid = "F" + str(len(STORE)); STORE[("gdmeta", fid)] = json.loads(b); return self.send(200, {"id": fid})
            if path == "/gapi/upload/drive/v3/files" and m == "POST":
                sid = "S" + str(len(STORE)); STORE[("gdsess", sid)] = json.loads(b)
                return self.send(200, b"", {"Location": f"http://127.0.0.1:{srv.server_address[1]}/gapi/upload/session/{sid}"})
            if path.startswith("/gapi/upload/session/") and m == "PUT":
                fid = "D" + str(len(STORE)); STORE[("gd", fid)] = b; return self.send(200, {"id": fid})
            mm = re.match(r"^/gapi/drive/v3/files/([A-Za-z0-9]+)$", path)
            if mm and m == "GET" and q.get("alt") == ["media"]:
                return self.send(200, STORE[("gd", mm.group(1))]) if ("gd", mm.group(1)) in STORE else self.send(404)
            if mm and m == "DELETE": STORE.pop(("gd", mm.group(1)), None); return self.send(204)
        self.send(404, b"no route " + path.encode())
    do_GET = do_PUT = do_POST = do_DELETE = do_MKCOL = handle_any
srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), H); threading.Thread(target=srv.serve_forever, daemon=True).start()
F = f"http://127.0.0.1:{srv.server_address[1]}"

# ---------------------------------------------------------------- helpers
def req(method, path, body=None, tok=None, raw=False, headers=None, data=None, timeout=90, agent=False):
    c = http.client.HTTPConnection((ua if agent else u).hostname, (ua if agent else u).port, timeout=timeout)
    h = dict(headers or {})
    if body is not None: data = json.dumps(body); h["Content-Type"] = "application/json"
    if tok: h["Authorization"] = "Bearer " + tok
    c.request(method, path, body=data, headers=h)
    r = c.getresponse(); d = r.read()
    if raw: return r.status, d
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d
def ok(s, d): assert s == 200, (s, d); return d
U = ok(*req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"}))["token"]
T = lambda name, args, tok=U, **kw: req("POST", f"/api/tools/{name}", args, tok, **kw)
sfx = str(int(time.time() * 1000))[-6:]
A = ok(*req("POST", "/api/agents", {"name": "StClaude" + sfx, "kind": "claude", "scopes": ["read", "write"]}, U))["token"]

p = ok(*T("create_project", {"name": "پروژه ذخیره " + sfx, "code": "ST" + sfx}))["project_id"]
files = {}
for i, (path, content) in enumerate([("docs/مشخصات فنی.md", "متن سند " * 50), ("calc/load.csv", "a,b\n1,2\n"),
                                      ("dwg/sld.bin", "x" * 3000)]):
    files[path] = ok(*T("write_file", {"project_id": p, "path": path, "content": content}, A))["file_id"]
ok(*T("write_file", {"project_id": p, "path": "docs/مشخصات فنی.md", "content": "نسخه دوم " * 40, "base_version": 1}, A))
def read(fid, tok=U, **kw): return ok(*T("read_file", {"file_id": fid}, tok, **kw))["content"]
orig = {k: read(v) for k, v in files.items()}

# ---------------------------------------------------------------- estimated tokens (the AI never reported any)
use = ok(*T("get_token_usage", {"project_id": p}))
assert use["total"] > 0 and use["estimated"] == use["total"] and use["by_agent"][0]["agent"] == "StClaude" + sfx, use
assert any(d["file_id"] == files["docs/مشخصات فنی.md"] for d in use["top_documents"]), use["top_documents"]
assert int([x for x in ok(*T("list_projects", {}))["projects"] if x["id"] == p][0]["tokens"]) > 0

# ---------------------------------------------------------------- only the user adds places; secrets never come back
s, d = T("save_storage", {"kind": "webdav", "config": {"url": F + "/dav/root"}}, A); assert s == 403, (s, d)
s, d = T("save_storage", {"kind": "s3", "config": {"endpoint": F}}); assert s == 400 and "bucket" in str(d), (s, d)
dav = ok(*T("save_storage", {"kind": "webdav", "name": "NAS", "config": {"url": F + "/dav/root", "user": "du", "pass": "dp"}}))["id"]
t = ok(*T("test_storage", {"id": dav})); assert t["ok"], t
lst = ok(*T("list_storages", {}))
row = [x for x in lst["storages"] if x["id"] == dav][0]
assert row["config"]["pass"] == "••••••" and row["status"] == "ok", row
assert "dp" not in json.dumps(ok(*T("list_storages", {}, A))), "agent sees secrets"
# keeping the masked password when saving again
ok(*T("save_storage", {"id": dav, "name": "NAS خانه", "config": {"url": F + "/dav/root", "user": "du", "pass": "••••••"}}))
assert ok(*T("test_storage", {"id": dav}))["ok"]
bad = ok(*T("save_storage", {"kind": "webdav", "name": "bad", "config": {"url": F + "/dav/root", "user": "du", "pass": "wrong"}}))["id"]
t = ok(*T("test_storage", {"id": bad})); assert not t["ok"] and "401" in t["error"], t

# ---------------------------------------------------------------- project → WebDAV: move, evict, read back
s, d = T("set_project_storage", {"project_id": p, "storage_id": dav}, A); assert s == 403, (s, d)
mv = ok(*T("set_project_storage", {"project_id": p, "storage_id": dav}))
assert mv["versions_to_move"] == 4, mv
r = ok(*T("storage_sync_now", {}))
assert r["moved"] >= 4 and r["failed"] == 0, r
ps = ok(*T("get_project_storage", {"project_id": p}))
assert ps["kept_elsewhere"] == 4 and ps["waiting"] == 0 and ps["storage"]["name"] == "NAS خانه", ps
keys = [k for (kind, k) in STORE if kind == "dav" and not k.startswith("root/_taskman_test")]
assert any(k.startswith(f"root/ST{sfx} ~") and k.endswith("مشخصات فنی.v2.md") for k in keys), keys
ok(*T("save_settings", {"storage": {"cache_mb": 0}}))
r = ok(*T("storage_sync_now", {})); assert r["evicted"] >= 4, r
assert ok(*T("get_project_storage", {"project_id": p}))["cached_on_server"] == 0
assert {k: read(v) for k, v in files.items()} == orig  # fetched back from WebDAV
s, dl = req("GET", f"/api/files/{files['dwg/sld.bin']}/download", None, U, raw=True); assert s == 200 and dl == b"x" * 3000
# a new version goes to the server first and then to the project's place
ok(*T("write_file", {"project_id": p, "path": "calc/load.csv", "content": "a,b\n3,4\n", "base_version": 1}, A))
assert ok(*T("get_project_storage", {"project_id": p}))["waiting"] == 1
ok(*T("storage_sync_now", {})); assert ok(*T("get_project_storage", {"project_id": p}))["waiting"] == 0
assert read(files["calc/load.csv"]) == "a,b\n3,4\n"
# a version changed outside TaskMAN is refused
k = [k for (kind, k) in STORE if kind == "dav" and k.endswith("load.v2.csv")][0]; STORE[("dav", k)] = b"tampered"
ok(*T("storage_sync_now", {}))
s, d = T("read_file", {"file_id": files["calc/load.csv"]}, A); assert s == 503, (s, d)
assert "NAS" not in str(d) and "dav" not in str(d).lower(), d  # the AI never learns where files are kept
assert "different" in [x for x in ok(*T("list_storages", {}))["storages"] if x["id"] == dav][0]["last_error"]
STORE[("dav", k)] = b"a,b\n3,4\n"
s, d = T("delete_storage", {"id": dav}); assert s == 409, (s, d)

# ---------------------------------------------------------------- S3 → move the project between places
s3 = ok(*T("save_storage", {"kind": "s3", "config": {"endpoint": F + "/s3", "bucket": "bk", "access_key": "AK", "secret_key": "SK",
                                                     "region": "ir-thr", "prefix": "tm"}}))["id"]
assert ok(*T("test_storage", {"id": s3}))["ok"]
ok(*T("set_project_storage", {"project_id": p, "storage_id": s3}))
r = ok(*T("storage_sync_now", {})); assert r["failed"] == 0 and r["moved"] >= 5, r
assert any(k.startswith("s3/bk/tm/ST") or k.startswith("bk/tm/ST") for (kind, k) in STORE if kind == "s3"), [k for k in STORE if k[0] == "s3"]
assert {k: read(v) for k, v in files.items()} == {**orig, "calc/load.csv": "a,b\n3,4\n"}
assert SEEN["s3auth"] > 0

# ---------------------------------------------------------------- Dropbox and Google Drive (sign-in through the server)
def signin(sid):
    link = ok(*T("storage_oauth_link", {"id": sid}))["url"]
    state = urllib.parse.parse_qs(urllib.parse.urlparse(link).query)["state"][0]
    s, html = req("GET", "/api/storage/oauth?code=abc&state=" + urllib.parse.quote(state), raw=True)
    assert s == 200 and "حساب وصل شد" in html.decode(), html.decode()[:300]
    s, html = req("GET", "/api/storage/oauth?code=abc&state=1.1.bad", raw=True); assert "نامعتبر" in html.decode()
dbx = ok(*T("save_storage", {"kind": "dropbox", "config": {"app_key": "k", "app_secret": "s", "api_base": F + "/dbx",
                                                           "content_base": F + "/dbxc"}}))
assert "oauth_url" in dbx
t = ok(*T("test_storage", {"id": dbx["id"]})); assert not t["ok"] and "sign" in t["error"], t
signin(dbx["id"])
assert ok(*T("test_storage", {"id": dbx["id"]}))["ok"]
ok(*T("set_project_storage", {"project_id": p, "storage_id": dbx["id"]}))
assert ok(*T("storage_sync_now", {}))["failed"] == 0
assert any(k.startswith("/TaskMAN/ST") for (kind, k) in STORE if kind == "dbx")
assert read(files["dwg/sld.bin"]) == "x" * 3000
gd = ok(*T("save_storage", {"kind": "gdrive", "config": {"client_id": "c", "client_secret": "s", "api_base": F + "/gapi",
                                                         "token_url": F + "/gtoken"}}))["id"]
signin(gd)
assert ok(*T("test_storage", {"id": gd}))["ok"]
ok(*T("set_project_storage", {"project_id": p, "storage_id": gd}))
assert ok(*T("storage_sync_now", {}))["failed"] == 0
assert read(files["docs/مشخصات فنی.md"]) == orig["docs/مشخصات فنی.md"]
assert ok(*T("get_project_storage", {"project_id": p}))["kept_elsewhere"] == 5

# ---------------------------------------------------------------- the server is the relay for AIs (OAuth, connectors)
import base64 as _b64
p2 = ok(*T("create_project", {"name": "رله " + sfx, "code": "RL" + sfx}))["project_id"]
BIN = bytes(range(256)) * 40 + b"\0end"  # 10 KB of binary
s, d = T("write_file", {"project_id": p2, "path": "docs/plan.pdf", "content_base64": _b64.b64encode(BIN).decode()}, A)
assert s == 403 and "get_api_token" in str(d), (s, d)  # base64 is off by default for AIs
pdf = ok(*T("write_file", {"project_id": p2, "path": "docs/plan.pdf", "content_base64": _b64.b64encode(BIN).decode()}))["file_id"]
ok(*T("set_project_storage", {"project_id": p2, "storage_id": gd}))
r = ok(*T("storage_sync_now", {})); assert r["failed"] == 0, r
assert ok(*T("get_project_storage", {"project_id": p2}))["cached_on_server"] == 0  # only on Drive now
rf = ok(*T("read_file", {"file_id": pdf}, A))
assert rf["content"] is None and rf["download_url"].startswith(B + "/api/dl/"), rf
assert "drive" not in json.dumps(rf).lower() and "storage" not in json.dumps(rf).lower(), rf
s, got = req("GET", urllib.parse.urlparse(rf["download_url"]).path, raw=True); assert s == 200 and got == BIN, s  # no token
s, d = req("GET", urllib.parse.urlparse(rf["download_url"]).path[:-12] + "0" * 12, raw=True); assert s in (404,), s
s, d = T("read_file", {"file_id": pdf, "encoding": "base64"}, A); assert s == 403, (s, d)
assert "base64" not in ok(*T("read_file", {"file_id": pdf}, A))["note"]
ok(*T("save_settings", {"files": {"allow_base64": True}}))
parts, off = b"", 0
while off is not None:
    c = ok(*T("read_file", {"file_id": pdf, "encoding": "base64", "offset": off, "length": 4000}, A))
    parts += _b64.b64decode(c["content_base64"]); off = c["next_offset"]
assert parts == BIN and c["sha256"] == hashlib.sha256(BIN).hexdigest()
ok(*T("save_settings", {"files": {"allow_base64": False}}))
dl = ok(*T("get_download_link", {"file_id": pdf, "expires_minutes": 10}, A))
s, got = req("GET", urllib.parse.urlparse(dl["download_url"]).path, raw=True); assert s == 200 and got == BIN
# a permanent token for the AI's sandbox: same rights, any API call, survives
tk = ok(*T("get_api_token", {}, A))
assert tk["permanent"] and tk["expires_at"] is None and tk["rights"] == ["read", "write"], tk
ok(*T("save_settings", {"storage": {"cache_mb": 0}})); ok(*T("storage_sync_now", {}))
s, got = req("GET", f"/api/files/{pdf}/download", None, tk["token"], raw=True); assert s == 200 and got == BIN, s
s, d = T("get_api_token", {}); assert s == 400, (s, d)  # people make keys on the AI page
ok(*T("set_project_storage", {"project_id": p2, "storage_id": 0})); assert ok(*T("storage_sync_now", {}))["failed"] == 0
print("RELAY OK")

# ---------------------------------------------------------------- the user's computer: storage app protocol
comp = ok(*T("save_storage", {"kind": "agent", "name": "لپ‌تاپ"}))
code = comp["pair_code"]; assert re.match(r"^[A-Z2-9]{4}-[A-Z2-9]{4}$", code), comp
s, d = req("POST", "/api/storage-agent/pair", {"code": "AAAA-AAAA", "name": "x"}); assert s == 403, (s, d)
key = ok(*req("POST", "/api/storage-agent/pair", {"code": code, "name": "LAPTOP (Windows 11)"}))["key"]
s, d = req("POST", "/api/storage-agent/pair", {"code": code, "name": "x"}); assert s == 403  # used once
K = {"X-Storage-Key": key}
s, d = req("GET", "/api/storage-agent/poll?wait=0", headers={"X-Storage-Key": "0" * 64}); assert s == 401
ok(*T("set_project_storage", {"project_id": p, "storage_id": comp["id"]}))
r = ok(*T("storage_sync_now", {})); assert r["waiting_for_computer"] == 5, r  # brought back from Drive, waiting for the laptop
DISK = {}
def agent_once(wait=0):
    jobs = ok(*req("GET", f"/api/storage-agent/poll?wait={wait}", headers=K, agent=True))["jobs"]
    for j in jobs:
        if j["op"] == "store":
            s, b = req("GET", f"/api/storage-agent/blob/{j['version']}", headers=K, raw=True, agent=True); assert s == 200
            assert hashlib.sha256(b).hexdigest() == j["sha256"]
            DISK[j["key"]] = b
            ok(*req("POST", f"/api/storage-agent/stored/{j['version']}", {"key": j["key"], "sha256": j["sha256"]}, headers=K, agent=True))
        elif j["op"] == "fetch":
            ok(*req("PUT", f"/api/storage-agent/fetch/{j['request']}", headers=K, data=DISK[j["key"]], agent=True))
    return jobs
assert len(agent_once()) == 5
assert ok(*T("get_project_storage", {"project_id": p}))["kept_elsewhere"] == 5
lst = [x for x in ok(*T("list_storages", {}))["storages"] if x["id"] == comp["id"]][0]
assert lst["online"] and lst["computer"] == "LAPTOP (Windows 11)" and lst["stored_versions"] == 5, lst
r = ok(*T("storage_sync_now", {})); assert r["evicted"] == 5, r
# the server asks the laptop for a file while someone reads it
res = {}
th = threading.Thread(target=lambda: res.update(c=read(files["calc/load.csv"], timeout=120))); th.start()
for _ in range(40):
    if agent_once(wait=2): break
th.join(); assert res["c"] == "a,b\n3,4\n", res
# laptop off: a file not cached cannot be read; new files wait on the server and move when it comes back
ok(*T("storage_sync_now", {}))
subprocess.run(["mysql", "-h", "127.0.0.1", "-utm", "-ptmpass", os.environ.get("TASKMAN_TEST_DB", "tm"), "-e",
                f"UPDATE storages SET agent_seen = 1 WHERE id = {comp['id']}"], check=True, capture_output=True)
s, d = T("read_file", {"file_id": files["dwg/sld.bin"]}, A); assert s == 503, (s, d)
assert "لپ" not in str(d) and "رایانه" not in str(d) and "computer" not in str(d), d
ok(*T("write_file", {"project_id": p, "path": "dwg/new.txt", "content": "while offline"}, A))
assert ok(*T("get_project_storage", {"project_id": p}))["waiting"] == 1
assert len(agent_once()) == 1 and ok(*T("get_project_storage", {"project_id": p}))["waiting"] == 0

# ---------------------------------------------------------------- the real storage app (when built)
if os.environ.get("AGENT_BIN"):
    home = tempfile.mkdtemp(); folder = os.path.join(home, "files")
    code2 = ok(*T("storage_pair_code", {"id": comp["id"]}))["pair_code"]
    env = dict(os.environ, TASKMAN_STORAGE_HOME=home)
    out = subprocess.run([os.environ["AGENT_BIN"], "-server", AB, "-code", code2, "-folder", folder, "-setup-only"],
                         env=env, capture_output=True, text=True, timeout=60)
    assert out.returncode == 0, out.stdout + out.stderr
    proc = subprocess.Popen([os.environ["AGENT_BIN"], "-poll-wait", "2"], env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    try:
        # the files the old key had are not on this new folder; a new version must arrive there
        ok(*T("write_file", {"project_id": p, "path": "docs/from-app.txt", "content": "stored by the app"}, A))
        for _ in range(60):
            found = [os.path.join(dp, f) for dp, _, fs in os.walk(folder) for f in fs if f.startswith("from-app")]
            if found: break
            time.sleep(0.5)
        if not found:
            proc.terminate(); print(proc.stdout.read())
        assert found and open(found[0]).read() == "stored by the app", found
        ok(*T("storage_sync_now", {}))
        fid = [f for f in ok(*T("list_files", {"project_id": p}))["files"] if f["path"] == "docs/from-app.txt"][0]["id"]
        assert read(fid, timeout=120) == "stored by the app"  # evicted (cache 0) and fetched back through the app
    finally:
        proc.terminate(); proc.wait(10)
    # what the app keeps is what this test's simulated computer serves from now on (paired again below)
    for dp, _, fs in os.walk(folder):
        for f in fs:
            full = os.path.join(dp, f); DISK[os.path.relpath(full, folder).replace(os.sep, "/")] = open(full, "rb").read()
    shutil.rmtree(home, ignore_errors=True)
    code3 = ok(*T("storage_pair_code", {"id": comp["id"]}))["pair_code"]
    key = ok(*req("POST", "/api/storage-agent/pair", {"code": code3, "name": "LAPTOP"}))["key"]; K["X-Storage-Key"] = key
    print("AGENT APP OK")

# ---------------------------------------------------------------- back to this server, then the places can be removed
ok(*T("set_project_storage", {"project_id": p, "storage_id": 0}))
subprocess.run(["mysql", "-h", "127.0.0.1", "-utm", "-ptmpass", os.environ.get("TASKMAN_TEST_DB", "tm"), "-e",
                f"UPDATE storages SET agent_seen = {int(time.time() * 1000)} WHERE id = {comp['id']}"], check=True, capture_output=True)
th = threading.Thread(target=lambda: res.update(sync=ok(*T("storage_sync_now", {}, timeout=200)))); th.start()
while th.is_alive(): agent_once(wait=1)
th.join()
ps = ok(*T("get_project_storage", {"project_id": p}))
assert ps["storage"] is None and ps["kept_elsewhere"] == 0 and ps["waiting"] == 0 and ps["cached_on_server"] == ps["versions"], (ps, res)
ok(*T("save_settings", {"storage": {"cache_mb": 2048}}))
for sid in (dav, bad, s3, dbx["id"], gd, comp["id"]):
    ok(*T("delete_storage", {"id": sid}))
s, d = req("GET", "/api/storage-agent/poll?wait=0", headers=K); assert s == 401
print("STORAGE OK")
