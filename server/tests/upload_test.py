# Chunked upload: 5 MB binary in 1 MB parts, verified roundtrip + corruption detection.
import json, os, hashlib, secrets, http.client, urllib.parse, uuid
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)
def req(method, path, body=None, headers=None, raw=None, ctype=None):
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    h = dict(headers or {})
    data = raw if raw is not None else (json.dumps(body).encode() if body is not None else None)
    if ctype: h["Content-Type"] = ctype
    elif body is not None: h["Content-Type"] = "application/json"
    c.request(method, path, body=data, headers=h); r = c.getresponse(); return r.status, r.read()
def multipart(fields, fname, content):
    b = uuid.uuid4().hex; out = b""
    for k, v in fields.items():
        out += f"--{b}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode()
    out += f"--{b}\r\nContent-Disposition: form-data; name=\"{fname}\"; filename=\"c\"\r\nContent-Type: application/octet-stream\r\n\r\n".encode() + content + f"\r\n--{b}--\r\n".encode()
    return out, "multipart/form-data; boundary=" + b
tok = json.loads(req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"})[1])["token"]
H = {"Authorization": "Bearer " + tok}
pid = json.loads(req("POST", "/api/tools/create_project", {"name": "upload test"}, H)[1])["project_id"]
data = os.urandom(5 * 1024 * 1024 + 77); sha = hashlib.sha256(data).hexdigest()
def send(d):
    uid = secrets.token_hex(16); n = 0
    for i in range(0, len(d), 1024 * 1024):
        raw, ct = multipart({"upload_id": uid, "index": str(n)}, "chunk", d[i:i + 1024 * 1024])
        s, _ = req("POST", "/api/upload/chunk", headers=H, raw=raw, ctype=ct); assert s == 200, s; n += 1
    return uid, n
uid, n = send(data)
s, r = req("POST", "/api/upload/finish", {"upload_id": uid, "total": n, "name": "big.xlsx", "size": len(data), "sha256": sha, "project_id": pid, "path": "docs/"}, H)
res = json.loads(r); assert s == 200 and res["sha256"] == sha, r
s, back = req("GET", f"/api/files/{res['file_id']}/download", headers=H); assert hashlib.sha256(back).hexdigest() == sha
uid, n = send(data)
s, r = req("POST", "/api/upload/finish", {"upload_id": uid, "total": n, "name": "big.xlsx", "sha256": "0" * 64, "project_id": pid}, H)
assert s == 422, (s, r)
# Tool path for web connectors / relay (no disk): base64 chunks via upload_chunk + finish_upload.
import base64
d2 = os.urandom(3 * 1024 * 1024 + 5); sha2 = hashlib.sha256(d2).hexdigest(); uid2 = secrets.token_hex(16); n2 = 0
for i in range(0, len(d2), 2 * 1024 * 1024):
    s, r = req("POST", "/api/tools/upload_chunk", {"upload_id": uid2, "index": n2, "data_base64": base64.b64encode(d2[i:i + 2 * 1024 * 1024]).decode()}, H)
    assert s == 200, (s, r); n2 += 1
s, r = req("POST", "/api/tools/finish_upload", {"upload_id": uid2, "total": n2, "name": "web.pdf", "size": len(d2), "sha256": sha2, "project_id": pid, "path": "docs/"}, H)
res2 = json.loads(r); assert s == 200 and res2["sha256"] == sha2, r
s, back = req("GET", f"/api/files/{res2['file_id']}/download", headers=H); assert hashlib.sha256(back).hexdigest() == sha2
s, r = req("POST", "/api/tools/upload_chunk", {"upload_id": secrets.token_hex(16), "index": 0, "data_base64": "not base64!!"}, H); assert s == 400, (s, r)
# upload_from_url refuses local/private addresses (SSRF guard).
for bad in ["http://127.0.0.1:8080/api/openapi.json", "http://10.0.0.1/x", "file:///etc/passwd", "http://localhost/x"]:
    s, r = req("POST", "/api/tools/upload_from_url", {"url": bad, "project_id": pid}, H); assert s in (400, 403, 422), (bad, s, r)
# One-time upload links (create_upload_link) for OAuth / web connectors: no Authorization header on the link.
def link(**kw):
    s, r = req("POST", "/api/tools/create_upload_link", dict(project_id=pid, **kw), H); assert s == 200, (s, r)
    j = json.loads(r); return urllib.parse.urlparse(j["upload_url"]).path, j
lp, lj = link(path="links/")
assert lj["curl"].startswith("curl") and "/api/up/" in lp
s, page = req("GET", lp); assert s == 200 and b"<input type=\"file\"" in page, (s, page[:200])
s, r = req("GET", lp + "?info=1"); assert s == 200 and json.loads(r)["state"] == "open", r
d3 = os.urandom(4 * 1024 * 1024 + 11); sha3 = hashlib.sha256(d3).hexdigest()
s, r = req("PUT", lp + "?name=plan%20A.pdf&sha256=" + sha3, raw=d3, ctype="application/octet-stream"); res3 = json.loads(r)
assert s == 200 and res3["sha256"] == sha3, (s, r)
s, back = req("GET", f"/api/files/{res3['file_id']}/download", headers=H); assert hashlib.sha256(back).hexdigest() == sha3
s, r = req("PUT", lp + "?name=again.pdf", raw=b"x"); assert s == 410, (s, r)
s, r = req("GET", lp + "?info=1"); assert json.loads(r)["state"] == "used", r
# chunked through the link, raw bodies, out of order + retry
lp, _ = link(path="links/big.dwg")
d4 = os.urandom(3 * 1024 * 1024 + 3); sha4 = hashlib.sha256(d4).hexdigest(); parts = [d4[i:i + 1024 * 1024] for i in range(0, len(d4), 1024 * 1024)]
for i in [2, 0, 3, 1, 1]:
    s, r = req("POST", f"{lp}/chunk?index={i}", raw=parts[i], ctype="application/octet-stream"); assert s == 200, (s, r)
s, r = req("POST", lp + "/finish", {"total": len(parts), "name": "ignored.dwg", "size": len(d4), "sha256": sha4})
res4 = json.loads(r); assert s == 200 and res4["sha256"] == sha4, (s, r)
# multipart form upload (browser / requests files=)
lp, _ = link(path="links/", name="photo.jpg")
raw, ct = multipart({}, "file", b"\xff\xd8jpegdata")
s, r = req("POST", lp, raw=raw, ctype=ct); assert s == 200 and json.loads(r)["size"] == 10, (s, r)
# wrong project / unknown link / bad sha
s, r = req("POST", "/api/tools/create_upload_link", {"project_id": "11111111-1111-4111-8111-111111111111"}, H); assert s in (403, 404), (s, r)
s, r = req("PUT", "/api/up/" + "0" * 40 + "?name=x", raw=b"x"); assert s == 404, (s, r)
lp, _ = link()
s, r = req("PUT", lp + "?name=x.bin&sha256=" + "0" * 64, raw=b"abc"); assert s == 422, (s, r)
s, r = req("PUT", lp + "?name=x.bin", raw=b"abc"); assert s == 200, (s, r)
print("UPLOAD LINK OK")
print("UPLOAD OK")
