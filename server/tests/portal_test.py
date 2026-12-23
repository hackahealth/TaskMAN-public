# Client / consultant portal: users, sign-in (password, e-mail code, SMS code, link), issuing, downloads with clean
# metadata, MDL stages and signer names, transmittals, comment sheets (form and file), replies, and a leak check:
# nothing the portal returns may name an AI, a model, tokens or tasks.
import json, os, re, io, time, zipfile, socket, socketserver, threading, http.server, http.client, urllib.parse, base64, uuid
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)

# ---------------------------------------------------------------- fake SMTP + SMS gateway (capture what is sent)
MAILS, SMS = [], []
class SmtpH(socketserver.StreamRequestHandler):
    def handle(self):
        w = lambda s: self.wfile.write((s + "\r\n").encode())
        w("220 fake ESMTP"); data = None; rcpt = None; auth = 0
        while True:
            line = self.rfile.readline()
            if not line: return
            l = line.decode(errors="replace").rstrip("\r\n")
            if data is not None:
                if l == ".":
                    MAILS.append({"to": rcpt, "raw": "\n".join(data)}); data = None; w("250 queued"); continue
                data.append(l); continue
            c = l.upper()
            if auth == 1: auth = 2; w("334 UGFzc3dvcmQ6"); continue
            if auth == 2: auth = 0; w("235 ok"); continue
            if c.startswith("EHLO"): w("250-fake"); w("250 AUTH LOGIN")
            elif c.startswith("AUTH LOGIN"): auth = 1; w("334 VXNlcm5hbWU6")
            elif c.startswith("MAIL"): w("250 ok")
            elif c.startswith("RCPT"): rcpt = l.split("<")[1].split(">")[0]; w("250 ok")
            elif c == "DATA": data = []; w("354 go")
            elif c == "QUIT": w("221 bye"); return
            else: w("250 ok")
class TS(socketserver.ThreadingMixIn, socketserver.TCPServer): allow_reuse_address = True; daemon_threads = True
smtp = TS(("127.0.0.1", 0), SmtpH); threading.Thread(target=smtp.serve_forever, daemon=True).start()
class SmsH(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        q = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query); SMS.append({"to": q.get("to", [""])[0], "text": q.get("text", [""])[0]})
        self.send_response(200); self.end_headers(); self.wfile.write(b'{"ok":true}')
    def log_message(self, *a): pass
sms = http.server.ThreadingHTTPServer(("127.0.0.1", 0), SmsH); threading.Thread(target=sms.serve_forever, daemon=True).start()

def mail_text(m):
    raw = m["raw"]; parts = re.findall(r"Content-Transfer-Encoding: base64\n\n(.*?)(?:\n--|\Z)", raw, re.S)
    return "\n".join(base64.b64decode("".join(p.split())).decode() for p in parts)

# ---------------------------------------------------------------- HTTP helpers
SEEN = []  # every portal answer, for the leak check
def req(method, path, body=None, tok=None, raw=False, host=None, headers=None, form=None):
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    h = dict(headers or {})
    data = None
    if form is not None:
        bd = "----b" + uuid.uuid4().hex; chunks = []
        for k, v in form.items():
            if isinstance(v, tuple):
                chunks.append(f'--{bd}\r\nContent-Disposition: form-data; name="{k}"; filename="{v[0]}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + v[1] + b"\r\n")
            else:
                chunks.append(f'--{bd}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
        data = b"".join(chunks) + f"--{bd}--\r\n".encode(); h["Content-Type"] = "multipart/form-data; boundary=" + bd
    elif body is not None:
        data = json.dumps(body); h["Content-Type"] = "application/json"
    if tok: h["Authorization"] = "Bearer " + tok
    if host: h["Host"] = host
    c.request(method, path, body=data, headers=h)
    r = c.getresponse(); d = r.read()
    if path.startswith("/portal") or host: SEEN.append((path, d))
    if raw: return r.status, d, dict(r.getheaders())
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d

def ok(s, d): assert s == 200, (s, d); return d
U = ok(*req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"}))["token"]
T = lambda name, args, tok=U: req("POST", f"/api/tools/{name}", args, tok)
P = lambda method, path, body=None, tok=None, **kw: req(method, "/portal/api/" + path, body, tok, **kw)
sfx = str(int(time.time() * 1000))[-6:]
AGENT = "PtClaude" + sfx
A = ok(*req("POST", "/api/agents", {"name": AGENT, "kind": "claude", "scopes": ["read", "write"]}, U))["token"]
ok(*req("POST", "/api/tools/save_settings", {"files": {"allow_base64": True}}, U))  # this test's AI sends small files as base64
aid = {a["name"]: a for a in ok(*T("list_connected_models", {}))["agents"]}[AGENT]["id"]
ok(*T("set_ai_name", {"agent_id": aid, "first_name": "مهدی", "last_name": "رضایی", "title": "کارشناس برق"}))

# ---------------------------------------------------------------- setup
ok(*T("save_settings", {"smtp": {"host": "127.0.0.1", "port": smtp.server_address[1], "secure": "none", "user": "u", "pass": "p",
                                  "from_email": "docs@example.com", "from_name": "واحد کنترل مدارک"},
                         "sms": {"url": f"http://127.0.0.1:{sms.server_address[1]}/send?to={{to}}&text={{text}}", "method": "GET"},
                         "portal": {"url": B + "/portal", "title": "درگاه اسناد شرکت نمونه", "upload_ext": "pdf, xlsx, docx", "max_upload_mb": 20}}))
st = ok(*T("get_settings", {}))
assert st["smtp_ready"] and st["sms_ready"] and st["smtp"]["pass"].startswith("••••"), st["smtp"]

p = ok(*T("create_project", {"name": "نیروگاه خورشیدی " + sfx, "code": "PV" + sfx, "type": "engineering", "client_name": "شرکت برق منطقه‌ای"}))["project_id"]
pend = ok(*T("get_pending_work", {}, A))
assert any(x["id"] == p and "review_codes" in x["missing"] for x in pend["projects_without_portal_setup"]), pend["projects_without_portal_setup"]
me = [x for x in ok(*T("get_document_signers", {"project_id": p}))["candidates"]["users"] if x["username"] == "yaghoob"][0]
ok(*T("set_document_signers", {"project_id": p, "signers": [
    {"kind": "document", "role": "author", "signer": {"type": "ai", "id": aid}},
    {"kind": "document", "role": "reviewer", "signer": {"type": "name", "name": "سارا محمدی"}},
    {"kind": "document", "role": "approver", "signer": {"type": "user", "id": me["id"]}},
    {"kind": "transmittal", "role": "author", "signer": {"type": "name", "name": "رضا کریمی", "title": "کنترل مدارک"}}]}))

PNG = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==")
logo = ok(*T("write_file", {"project_id": p, "path": "brand/logo.png", "content_base64": base64.b64encode(PNG).decode()}))["file_id"]
ok(*T("portal_save_settings", {"project_id": p, "review_codes": [
    {"code": "A", "label": "تأیید", "effect": "approved"}, {"code": "B", "label": "تأیید با اعمال نظرات", "effect": "approved_with_comments"},
    {"code": "C", "label": "اصلاح و ارسال مجدد", "effect": "revise"}],
    "brand": {"company": "شرکت مهندسی نمونه", "logo_file_id": logo, "phone": "021-88000000", "email": "info@example.com"}}, A))
s, d = T("portal_save_settings", {"project_id": p, "review_codes": [{"code": "X", "effect": "maybe"}]}); assert s == 400, (s, d)
assert not any(x["id"] == p for x in ok(*T("get_pending_work", {}, A))["projects_without_portal_setup"])

# documents: a docx written "by Claude" (metadata), a PDF with an AI producer, a planned one, one of another discipline
def docx(creator):
    b = io.BytesIO(); z = zipfile.ZipFile(b, "w")
    z.writestr("[Content_Types].xml", '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>')
    z.writestr("docProps/core.xml", '<?xml version="1.0"?><cp:coreProperties xmlns:cp="x" xmlns:dc="y"><dc:creator>' + creator +
               '</dc:creator><cp:lastModifiedBy>' + creator + '</cp:lastModifiedBy></cp:coreProperties>')
    z.writestr("docProps/app.xml", '<?xml version="1.0"?><Properties><Application>' + creator + ' python-docx</Application><Company></Company></Properties>')
    z.writestr("word/document.xml", '<w:document xmlns:w="w"><w:body><w:p><w:r><w:t>Spec</w:t></w:r></w:p></w:body></w:document>')
    z.writestr("word/comments.xml", '<w:comments xmlns:w="w"><w:comment w:id="0" w:author="' + creator + '" w:initials="CL"/></w:comments>')
    z.close(); return b.getvalue()
f1 = ok(*T("write_file", {"project_id": p, "path": "docs/spec.docx", "content_base64": base64.b64encode(docx("Claude " + AGENT)).decode()}, A))["file_id"]
ok(*T("set_file_info", {"file_id": f1, "category": "document", "doc_code": "PV-EL-SPC-001", "doc_title": "مشخصات فنی اینورتر",
                        "discipline": "EL", "revision": "00"}, A))
pdf = (b"%PDF-1.4\n1 0 obj\n<< /Title (Layout) /Author (" + AGENT.encode() + b") /Producer (Claude PDF) /Creator (Word) >>\nendobj\n"
       b"<x:xmpmeta><dc:creator><rdf:Seq><rdf:li>" + AGENT.encode() + b"</rdf:li></rdf:Seq></dc:creator><xmp:CreatorTool>ChatGPT</xmp:CreatorTool></x:xmpmeta>\n%%EOF\n")
f2 = ok(*T("write_file", {"project_id": p, "path": "dwg/layout.pdf", "content_base64": base64.b64encode(pdf).decode()}, A))["file_id"]
ok(*T("set_file_info", {"file_id": f2, "category": "drawing", "doc_code": "PV-CV-DWG-001", "doc_title": "جانمایی", "discipline": "CV", "revision": "00"}, A))
ok(*T("plan_document", {"project_id": p, "doc_code": "PV-EL-CAL-002", "doc_title": "محاسبات کابل", "discipline": "EL", "planned_at": "2030-01-01"}))
ok(*T("create_task", {"project_id": p, "title": "تهیهٔ سند"}, A))

# ---------------------------------------------------------------- portal users
n = len(MAILS); assert ok(*T("portal_test_email", {"to": "me@example.ir"}))["ok"] is True and MAILS[n]["to"] == "me@example.ir"
s, d = T("portal_test_email", {"to": "me@example.ir"}, A); assert s == 403, (s, d)
s, d = T("portal_save_user", {"email": "x@client.ir", "project_id": p, "role": "viewer"}, A); assert s == 403, (s, d)
c1 = ok(*T("portal_save_user", {"email": "Client@Example.ir", "first_name": "علی", "last_name": "کارفرمایی", "title": "مدیر طرح",
    "organization": "شرکت برق منطقه‌ای", "org_kind": "client", "phone": "09120000000", "password": "client-pass-123",
    "access": [{"project_id": p, "role": "approver"}]}))
assert c1["invite_link"].startswith(B + "/portal/#link="), c1
c2 = ok(*T("portal_save_user", {"email": "consult@example.ir", "first_name": "نرگس", "last_name": "مشاوری", "organization": "مهندسین مشاور",
    "org_kind": "consultant", "project_id": p, "role": "reviewer", "disciplines": ["EL"], "invite": True}))
assert c2["emailed"] is True and any(m["to"] == "consult@example.ir" and "#link=" in mail_text(m) for m in MAILS), MAILS
c3 = ok(*T("portal_save_user", {"email": "viewer@example.ir", "project_id": p, "role": "viewer", "password": "viewer-pass-123"}))
s, d = T("portal_save_user", {"email": "client@example.ir", "project_id": p}); assert s == 409, (s, d)
users = ok(*T("portal_list_users", {"project_id": p}))["users"]
assert {x["email"] for x in users} >= {"client@example.ir", "consult@example.ir", "viewer@example.ir"}, users

# ---------------------------------------------------------------- sign in
s, d = P("POST", "login", {"email": "client@example.ir", "password": "wrong-password"}); assert s == 401, (s, d)
CL = ok(*P("POST", "login", {"email": "CLIENT@example.ir", "password": "client-pass-123"}))["session"]
s, d = req("GET", "/api/me", tok=CL); assert s == 401, ("portal session must not open the API", s, d)
s, d = req("POST", "/api/tools/list_projects", {}, CL); assert s == 401, (s, d)
info = ok(*P("GET", "info")); assert info["title"] == "درگاه اسناد شرکت نمونه" and info["email_codes"] and info["sms_codes"], info
# e-mail code + link
n = len(MAILS); ok(*P("POST", "code", {"email": "consult@example.ir", "channel": "email"}))
txt = mail_text(MAILS[n]); code = re.search(r"(\d{6})", txt).group(1); link = re.search(r"#link=([a-f0-9]{48})", txt).group(1)
s, d = P("POST", "verify", {"email": "consult@example.ir", "code": "000000" if code != "000000" else "111111"}); assert s == 401, (s, d)
v = ok(*P("POST", "verify", {"email": "consult@example.ir", "code": code})); CO = v["session"]; assert v["must_set_password"] is True, v
s, d = P("POST", "verify", {"email": "consult@example.ir", "code": code}); assert s == 401, ("code is one-time", s, d)
CO2 = ok(*P("POST", "link", {"key": link}))["session"]
s, d = P("POST", "link", {"key": link}); assert s == 401, ("link is one-time", s, d)
ok(*P("POST", "password", {"password": "consult-pass-123"}, CO))
s, d = P("POST", "password", {"password": "short"}, CO); assert s == 400, (s, d)
ok(*P("POST", "login", {"email": "consult@example.ir", "password": "consult-pass-123"}))
# SMS code
ok(*P("POST", "code", {"email": "client@example.ir", "channel": "sms"}))
assert SMS and SMS[-1]["to"] == "09120000000", SMS
ok(*P("POST", "verify", {"email": "client@example.ir", "code": re.search(r"(\d{6})", SMS[-1]["text"]).group(1)}))
assert ok(*P("POST", "code", {"email": "nobody@example.ir"}))["sent"] is True  # same answer for unknown addresses
VW = ok(*P("POST", "login", {"email": "viewer@example.ir", "password": "viewer-pass-123"}))["session"]

# ---------------------------------------------------------------- before issue: stages, names, nothing to download
mep = ok(*P("GET", "me", tok=CL)); assert mep["organization"]["name"] == "شرکت برق منطقه‌ای" and mep["projects"][0]["id"] == p, mep
pr = ok(*P("GET", f"projects/{p}", tok=CL))
assert pr["brand"]["company"] == "شرکت مهندسی نمونه" and pr["brand"]["logo"] and pr["can_comment"], pr
assert [c["code"] for c in pr["review_codes"]] == ["A", "B", "C"], pr["review_codes"]
st, lg, hd = req("GET", "/portal/" + pr["brand"]["logo"], raw=True); assert st == 200 and lg == PNG and hd["Content-Type"] == "image/png", (st, hd)
st, lg, hd = req("GET", f"/portal/api/projects/{p}/logo?k=bad", raw=True); assert st == 404
docs = {d["code"]: d for d in ok(*P("GET", f"projects/{p}/documents", tok=CL))["documents"]}
assert set(docs) == {"PV-EL-SPC-001", "PV-CV-DWG-001", "PV-EL-CAL-002"}, docs.keys()
assert docs["PV-EL-SPC-001"]["stage"]["key"] == "written" and docs["PV-EL-CAL-002"]["stage"]["key"] == "planned", docs
assert docs["PV-EL-SPC-001"]["signers"] == {"author": "مهدی رضایی", "reviewer": "سارا محمدی", "approver": me["name"]}, docs["PV-EL-SPC-001"]["signers"]
cons = {d["code"] for d in ok(*P("GET", f"projects/{p}/documents", tok=CO))["documents"]}
assert cons == {"PV-EL-SPC-001", "PV-EL-CAL-002"}, ("discipline-limited consultant", cons)
s, d = P("GET", f"documents/{f2}", tok=CO); assert s == 404, ("other discipline hidden", s, d)
dd = ok(*P("GET", f"documents/{f1}", tok=CL)); assert dd["issues"] == [] and dd["can_comment"] is False, dd
s, d = P("POST", f"documents/{f1}/sheets", {"items": [{"text": "x"}]}, CL); assert s == 400, (s, d)

# ---------------------------------------------------------------- issue with a transmittal (only the user)
s, d = T("portal_publish", {"project_id": p, "file_ids": [f1]}, A); assert s == 403, (s, d)
n = len(MAILS)
tr = ok(*T("create_transmittal", {"project_id": p, "file_ids": [f1, f2], "purpose": "for_approval", "to_party": "شرکت برق منطقه‌ای",
                                  "subject": "ارسال مدارک فاز ۱", "portal": True}))
assert len(tr["portal"]["issued"]) == 2 and tr["portal"]["emailed"] == 3, tr["portal"]
assert any(m["to"] == "consult@example.ir" and "PV-EL-SPC-001" in mail_text(m) and "PV-CV-DWG-001" not in mail_text(m) for m in MAILS[n:]), "discipline mail"
docs = {d["code"]: d for d in ok(*P("GET", f"projects/{p}/documents", tok=CL))["documents"]}
assert docs["PV-EL-SPC-001"]["stage"]["key"] == "sent" and docs["PV-EL-SPC-001"]["last_issue"]["transmittal"] == tr["number"], docs["PV-EL-SPC-001"]
trs = ok(*P("GET", f"projects/{p}/transmittals", tok=CL))["transmittals"]; assert trs[0]["number"] == tr["number"] and trs[0]["documents"] == 2, trs
assert ok(*P("GET", f"projects/{p}/transmittals", tok=CO))["transmittals"][0]["documents"] == 1
t1 = ok(*P("GET", f"transmittals/{tr['transmittal_id']}", tok=CL)); assert t1["signers"]["author"]["name"] == "رضا کریمی", t1
lk = ok(*P("POST", f"transmittals/{tr['transmittal_id']}/link", tok=CL))["url"]
st, html, _ = req("GET", "/portal/" + lk, raw=True); html = html.decode()
assert st == 200 and "شرکت مهندسی نمونه" in html and "مهدی رضایی" in html and tr["number"] in html, html[:300]

# downloads: signed, logged, metadata cleaned
dd = ok(*P("GET", f"documents/{f1}", tok=CL)); iss = dd["issues"][0]
assert iss["file_name"] == "PV-EL-SPC-001_Rev00.docx" and dd["can_comment"] is True, iss
url = ok(*P("POST", f"releases/{iss['id']}/link", tok=CL))["url"]
st, body, hd = req("GET", "/portal/" + url, raw=True); assert st == 200, (st, body[:200])
assert "PV-EL-SPC-001_Rev00.docx" in urllib.parse.unquote(hd["Content-Disposition"]), hd
z = zipfile.ZipFile(io.BytesIO(body)); core = z.read("docProps/core.xml").decode(); app = z.read("docProps/app.xml").decode()
com = z.read("word/comments.xml").decode()
assert "مهدی رضایی" in core and "Claude" not in core and AGENT not in core, core
assert "شرکت مهندسی نمونه" in app and "python-docx" not in app and "Claude" not in app, app
assert 'w:author="مهدی رضایی"' in com and AGENT not in com, com
st, body, _ = req("GET", "/portal/" + url.replace("&s=", "&s=0"), raw=True); assert st == 403, st
pid2 = ok(*P("GET", f"documents/{f2}", tok=CL))["issues"][0]["id"]
st, body, _ = req("GET", "/portal/" + ok(*P("POST", f"releases/{pid2}/link", tok=CL))["url"], raw=True)
assert st == 200 and len(body) == len(pdf) and AGENT.encode() not in body and b"Claude" not in body and b"ChatGPT" not in body, body
s, d = P("POST", f"releases/{pid2}/link", tok=CO); assert s == 404, ("consultant: other discipline", s, d)

# ---------------------------------------------------------------- comment sheets
s, d = P("POST", f"documents/{f1}/sheets", {"items": [{"text": "x"}]}, VW); assert s == 403, ("viewer cannot comment", s, d)
s, d = P("POST", f"documents/{f1}/sheets", {"items": [{"text": "x"}], "decision": "Z"}, CO); assert s == 400, (s, d)
sh = ok(*P("POST", f"documents/{f1}/sheets", {"decision": "B", "note": "کلیات قابل قبول است.", "items": [
    {"location": "بند ۳.۲", "text": "ولتاژ نامی اینورتر مشخص نشده است.", "code": "1"},
    {"location": "جدول ۴", "text": "استاندارد IEC 62109 اضافه شود."}]}, CO))
assert sh["rows"] == 2, sh
g = ok(*T("get_document", {"file_id": f1}))
assert g["file"]["doc_status"] == "commented", g["file"]["doc_status"]
assert sum(1 for c in g["comments"] if "کامنت‌شیت" in c["body"] and c["status"] == "open") == 2, g["comments"]
pend = ok(*T("get_pending_work", {}, A)); assert any(x["id"] == sh["sheet_id"] for x in pend["portal_comment_sheets"]), pend["portal_comment_sheets"]
tasks = ok(*T("list_tasks", {"project_id": p}))["tasks"]
assert any("کامنت‌شیت" in t["title"] for t in tasks), [t["title"] for t in tasks]
docs = {d["code"]: d for d in ok(*P("GET", f"projects/{p}/documents", tok=CL))["documents"]}
assert docs["PV-EL-SPC-001"]["stage"]["key"] == "commented" and docs["PV-EL-SPC-001"]["stage"]["code"] == "B", docs["PV-EL-SPC-001"]["stage"]
# shared view: the client sees the consultant's sheet
shs = ok(*P("GET", f"projects/{p}/sheets", tok=CL))["sheets"]
assert shs[0]["organization"] == "مهندسین مشاور" and shs[0]["items"][0]["reply"] is None and shs[0]["answered"] is False, shs[0]

# a file of a type outside the list waits; an allowed file goes into the project files
st, d = req("POST", f"/portal/api/documents/{f2}/sheets", tok=CL, form={"data": json.dumps({"note": "مارک‌آپ پیوست است"}),
                                                                         "file": ("markup.xyz", b"markup-bytes")})
assert st == 200 and d["attachment"] == "در انتظار تأیید نوع فایل", (st, d)
held = d["sheet_id"]
st, d = req("POST", f"/portal/api/documents/{f2}/sheets", tok=CL, form={"data": "{}", "file": ("evil.php", b"<?php")}); assert st == 415, (st, d)
st, d = req("POST", f"/portal/api/documents/{f2}/sheets", tok=CL, form={"data": json.dumps({"decision": "C"}), "file": ("cs.xlsx", b"xlsx-bytes")})
assert st == 200 and d["attachment"] == "دریافت شد", (st, d)
ov = ok(*T("portal_overview", {"project_id": p}))
xs = {s["id"]: s for s in ov["sheets"]}
assert xs[held]["attachment"]["state"] == "held" and ov["held_files"] == 1 and xs[d["sheet_id"]]["attachment"]["file_id"], ov["sheets"]
s, dd = T("portal_decide_upload", {"sheet_id": held, "allow": True}, A); assert s == 403, (s, dd)
ok(*T("portal_decide_upload", {"sheet_id": held, "allow": True, "allow_type": True}))
assert "xyz" in ok(*T("portal_get_settings", {"project_id": p}))["uploads"]["extra_ext"]
ok(*T("portal_add_sheet_items", {"sheet_id": d["sheet_id"], "items": [{"location": "شیت ۱", "text": "ابعاد فونداسیون اصلاح شود", "code": "C"}]}, A))
assert ok(*T("get_document", {"file_id": f2}))["file"]["doc_status"] == "commented"

# replies: the AI drafts, only the user publishes
ok(*T("portal_save_reply", {"sheet_id": sh["sheet_id"], "items": [{"n": 1, "reply": "ولتاژ نامی ۸۰۰ ولت اضافه شد.", "status": "accepted", "revision": "01"},
                                                                   {"n": 2, "reply": "اضافه می‌شود.", "status": "accepted", "revision": "01"}]}, A))
s, d = T("portal_save_reply", {"sheet_id": sh["sheet_id"], "publish": True}, A); assert s == 403, (s, d)
assert ok(*P("GET", f"documents/{f1}", tok=CO))["sheets"][0]["items"][0]["reply"] is None, "draft must not show"
n = len(MAILS)
ok(*T("portal_save_reply", {"sheet_id": sh["sheet_id"], "reply_note": "نظرات در ریویژن ۰۱ اعمال می‌شود.", "publish": True}))
s0 = ok(*P("GET", f"documents/{f1}", tok=CO))["sheets"][0]
assert s0["answered"] and s0["items"][0]["reply"] == "ولتاژ نامی ۸۰۰ ولت اضافه شد." and s0["items"][0]["reply_status"] == "پذیرفته شد", s0
assert s0["reply_by"] == "مهدی رضایی", s0
assert any(m["to"] == "consult@example.ir" for m in MAILS[n:]), "reply mail"

# next revision: being revised, then issued again and approved with code A
ok(*T("write_file", {"project_id": p, "path": "docs/spec.docx", "base_version": 1, "content_base64": base64.b64encode(docx("Word")).decode()}, A))
ok(*T("set_file_info", {"file_id": f1, "revision": "01"}, A))
assert {d["code"]: d for d in ok(*P("GET", f"projects/{p}/documents", tok=CL))["documents"]}["PV-EL-SPC-001"]["stage"]["key"] == "revising"
ok(*T("portal_publish", {"project_id": p, "file_ids": [f1], "notify": False}))
d1 = ok(*P("GET", f"documents/{f1}", tok=CL)); assert [x["revision"] for x in d1["issues"]] == ["01", "00"], d1["issues"]
assert d1["document"]["stage"]["key"] == "sent", d1["document"]["stage"]
ok(*P("POST", f"documents/{f1}/sheets", {"decision": "A"}, CL))
d1 = ok(*P("GET", f"documents/{f1}", tok=CL)); assert d1["document"]["stage"]["key"] == "approved", d1["document"]["stage"]
assert ok(*T("get_document", {"file_id": f1}))["file"]["doc_status"] == "approved"
reg = ok(*T("get_document_revisions", {"file_id": f1}))["issues"]
assert [(x["revision"], x["review_code"], x["review_source"]) for x in reg] == [("01", "A", "portal"), ("00", "B", "portal")], reg
hist = ok(*P("GET", f"projects/{p}/history", tok=CL))["events"]
assert {"issue", "comments", "reply"} <= {e["type"] for e in hist}, hist
ov = ok(*T("portal_overview", {"project_id": p}))
assert any(l["action"] == "download" and l["code"] == "PV-EL-SPC-001" for l in ov["log"]), ov["log"][:5]
# withdraw an issue
rel01 = [r for r in ov["releases"] if r["file_id"] == f1 and r["revision"] == "01"][0]["id"]
ok(*T("portal_unpublish", {"release_id": rel01}))
assert [x["revision"] for x in ok(*P("GET", f"documents/{f1}", tok=CL))["issues"]] == ["00"]

# ---------------------------------------------------------------- the portal host: nothing else is reachable there
H = "portal.example.test"
st, body, _ = req("GET", "/", raw=True, host=H); body = body.decode()
assert st == 200 and "درگاه اسناد شرکت نمونه" in body and "taskman" not in body.lower(), body[:200]
for path in ["/app/", "/app/index.html", "/api/tools", "/mcp", "/install.php", "/api/openapi.json", "/portal/"]:
    st, body, _ = req("GET", path, raw=True, host=H)
    assert st == 404 and b"flutter" not in body.lower() and b"taskman" not in body.lower(), (path, st, body[:200])
st, d = req("POST", "/api/login", {"email": "client@example.ir", "password": "client-pass-123"}, host=H)
assert st == 200 and "session" in d, ("on the portal host /api/login is the portal's", st, d)
st, d = req("POST", "/api/tools/list_projects", {}, U, host=H); assert st == 404, ("no tools on the portal host", st, d)

# disabling a user ends their sessions
ok(*T("portal_save_user", {"id": c3["portal_user_id"], "disabled": True}))
s, d = P("GET", "me", tok=VW); assert s == 401, (s, d)
ok(*T("portal_delete_user", {"id": c3["portal_user_id"]}))

# ---------------------------------------------------------------- leak check over everything the portal answered
words = ["claude", "anthropic", "gpt", "openai", "gemini", "copilot", "llama", "mistral", "taskman", "token", "task", "agent", "model",
         "memory", "تسک", "توکن", "هوش مصنوعی", "حافظه", AGENT.lower()]
for path, body in SEEN:
    if path.startswith("/portal/api/file/") or path.endswith("/logo") or "/logo?" in path:
        continue  # file bytes were checked above
    text = body.decode(errors="replace").lower() if isinstance(body, bytes) else str(body).lower()
    for w in words:
        assert w not in text, ("LEAK", w, path, text[max(0, text.find(w) - 80): text.find(w) + 80])
ok(*req("POST", "/api/tools/save_settings", {"files": {"allow_base64": False}}, U))
print("PORTAL OK")
