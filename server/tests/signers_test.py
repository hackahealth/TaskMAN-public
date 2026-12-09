# AI person names, signers (author / reviewer / approver) per project and per document, on MDL, transmittal and letters.
import json, os, http.client, urllib.parse, time
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)

def req(method, path, body=None, tok=None, raw=False):
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    h = {"Content-Type": "application/json"}
    if tok: h["Authorization"] = "Bearer " + tok
    c.request(method, path, body=json.dumps(body) if body is not None else None, headers=h)
    r = c.getresponse(); d = r.read()
    if raw: return r.status, d
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d

def ok(s, d): assert s == 200, (s, d); return d
U = ok(*req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"}))["token"]
T = lambda name, args, tok=U: req("POST", f"/api/tools/{name}", args, tok)
sfx = str(int(time.time() * 1000))[-6:]
A = ok(*req("POST", "/api/agents", {"name": "SgClaude" + sfx, "kind": "claude", "scopes": ["read", "write"]}, U))["token"]
G = ok(*req("POST", "/api/agents", {"name": "SgGemini" + sfx, "kind": "gemini", "scopes": ["read", "write"]}, U))["token"]
agents = {a["name"]: a for a in ok(*T("list_connected_models", {}))["agents"]}
aid, gid = agents["SgClaude" + sfx]["id"], agents["SgGemini" + sfx]["id"]

# names for the AIs
ok(*T("set_ai_name", {"agent_id": aid, "first_name": "مهدی", "last_name": "رضایی", "title": "کارشناس برق"}))
ok(*T("set_ai_name", {"agent": "SgGemini" + sfx, "first_name": "سارا", "last_name": "محمدی"}))
s, d = T("set_ai_name", {"agent_id": aid, "first_name": "x"}, A); assert s == 403, (s, d)
cm = {a["name"]: a for a in ok(*T("list_connected_models", {}))["agents"]}
assert cm["SgClaude" + sfx]["person_name"] == "مهدی رضایی", cm["SgClaude" + sfx]

p = ok(*T("create_project", {"name": "پست ۶۳ کیلوولت " + sfx, "code": "S" + sfx}))["project_id"]
g = ok(*T("get_document_signers", {"project_id": p}))
assert g["missing"] is True and g["labels"]["author"] == "تهیه‌کننده", g
assert any(c["id"] == aid and c["name"] == "مهدی رضایی" for c in g["candidates"]["ai"]), g["candidates"]
pend = ok(*T("get_pending_work", {}, A))
assert any(x["id"] == p for x in pend["projects_without_signers"]), pend.get("projects_without_signers")

me = [x for x in g["candidates"]["users"] if x["username"] == "yaghoob"][0]
ok(*T("save_user", {"user_id": me["id"], "first_name": "یعقوب", "last_name": "طیبی", "title": "مدیر پروژه"}))
ok(*T("set_document_signers", {"project_id": p, "signers": [
    {"kind": "document", "role": "author", "signer": {"type": "ai", "id": aid}},
    {"kind": "document", "role": "reviewer", "signer": {"type": "ai", "agent": "SgGemini" + sfx}},
    {"kind": "document", "role": "approver", "signer": {"type": "user", "id": me["id"]}},
    {"kind": "transmittal", "role": "author", "signer": {"type": "name", "name": "رضا کریمی", "title": "کنترل مدارک"}},
    {"kind": "transmittal", "role": "approver", "signer": {"type": "user", "id": me["id"]}},
    {"kind": "letter", "role": "author", "signer": {"type": "user", "id": me["id"]}},
]}))
s, d = T("set_document_signers", {"project_id": p, "signers": [{"role": "boss", "signer": None}]}); assert s == 400, (s, d)
assert ok(*T("get_document_signers", {"project_id": p}))["missing"] is False
assert not any(x["id"] == p for x in ok(*T("get_pending_work", {}, A))["projects_without_signers"])

f1 = ok(*T("write_file", {"project_id": p, "path": "calc/load.md", "content": "محاسبات بار"}, A))["file_id"]
ok(*T("set_file_info", {"file_id": f1, "category": "calculation", "doc_code": "S-EL-CAL-01", "revision": "0"}))
f2 = ok(*T("write_file", {"project_id": p, "path": "dwg/sld.md", "content": "تک‌خطی"}, A))["file_id"]
ok(*T("set_file_info", {"file_id": f2, "category": "drawing", "doc_code": "S-EL-DWG-01", "revision": "0"}))
# one document: written by someone else
ok(*T("set_document_signers", {"file_id": f2, "signers": [{"role": "author", "signer": {"type": "name", "name": "علی احمدی"}}]}))

d1 = ok(*T("get_document", {"file_id": f1}))
assert d1["signers"]["author"]["name"] == "مهدی رضایی" and d1["signers"]["author"]["source"] == "project", d1["signers"]
assert d1["signers"]["approver"]["name"] == "یعقوب طیبی", d1["signers"]
d2 = ok(*T("get_document_signers", {"file_id": f2}))
assert d2["resolved"]["author"]["name"] == "علی احمدی" and d2["resolved"]["author"]["source"] == "document", d2["resolved"]
assert d2["resolved"]["reviewer"]["name"] == "سارا محمدی", d2["resolved"]

mdl = {x["id"]: x for x in ok(*T("get_mdl", {"project_id": p}))["documents"]}
assert mdl[f1]["signers"] == {"author": "مهدی رضایی", "reviewer": "سارا محمدی", "approver": "یعقوب طیبی"}, mdl[f1]["signers"]
assert mdl[f2]["signers"]["author"] == "علی احمدی", mdl[f2]["signers"]
s, csv = req("GET", f"/api/projects/{p}/mdl.csv", None, U, raw=True)
csv = csv.decode("utf-8-sig")
assert s == 200 and "Prepared by" in csv and "علی احمدی" in csv and ("SgClaude" + sfx) not in csv, csv[:400]

# transmittal sheet: only the chosen names, never the AI
tr = ok(*T("create_transmittal", {"project_id": p, "file_ids": [f1, f2], "purpose": "for_review"}, A))
s, html = req("GET", f"/api/transmittals/{tr['transmittal_id']}.html", None, U, raw=True)
html = html.decode()
assert s == 200 and "رضا کریمی" in html and "یعقوب طیبی" in html and "مهدی رضایی" in html and "علی احمدی" in html, html[-900:]
assert ("SgClaude" + sfx) not in html and "Claude" not in html, html

# letters are signed by the letter signers
lt = ok(*T("write_file", {"project_id": p, "path": "letters/in/req.md", "content": "درخواست ارسال نقشه‌ها"}))["file_id"]
ok(*T("set_file_info", {"file_id": lt, "category": "letter", "direction": "in", "party": "کارفرما", "letter_state": "open"}))
ok(*T("save_reply_draft", {"file_id": lt, "draft": "با سلام، نقشه‌ها ارسال می‌شود."}, G))
ap = ok(*T("approve_reply_draft", {"file_id": lt}))
body = ok(*T("read_file", {"file_id": ap["reply_file_id"]}))["content"]
assert "تهیه‌کننده: یعقوب طیبی — مدیر پروژه" in body and "Gemini" not in body, body

# English and abbreviated names: English documents carry the English name
ok(*T("set_ai_name", {"agent_id": aid, "name_en": "Mahdi Rezaei", "title_en": "Electrical Engineer", "initials": "M.R."}))
ok(*T("save_user", {"user_id": me["id"], "name_en": "Yaghoob Tayyebi", "initials": "Y.T."}))
# the app's AI list (the name dialog opens with what is saved)
ags = {x["id"]: x for x in ok(*req("GET", "/api/agents", None, U))["agents"]}
assert ags[aid]["name_en"] == "Mahdi Rezaei" and ags[aid]["title_en"] == "Electrical Engineer" and ags[aid]["initials"] == "M.R.", ags[aid]
us = {x["user_id"]: x for x in ok(*T("list_users", {}))["users"]}
assert us[me["id"]]["name_en"] == "Yaghoob Tayyebi" and us[me["id"]]["initials"] == "Y.T.", us[me["id"]]
f3 = ok(*T("write_file", {"project_id": p, "path": "spec/pv.md", "content": "PV module specification"}, A))["file_id"]
ok(*T("set_file_info", {"file_id": f3, "category": "document", "doc_code": "S-EL-SPC-01", "doc_title": "PV Module Specification"}))
d3 = ok(*T("get_document", {"file_id": f3}))
assert d3["file"]["doc_lang"] == "en" and d3["signers"]["author"]["in_document"] == "Mahdi Rezaei", d3["signers"]
assert d3["signers"]["author"]["initials"] == "M.R." and d3["signers"]["author"]["title_in_document"] == "Electrical Engineer", d3
assert d3["signers"]["reviewer"]["in_document"] == "سارا محمدی", d3["signers"]  # no English name yet: falls back
mdl = {x["id"]: x for x in ok(*T("get_mdl", {"project_id": p}))["documents"]}
assert mdl[f3]["signers"]["author"] == "Mahdi Rezaei" and mdl[f3]["signers"]["approver"] == "Yaghoob Tayyebi", mdl[f3]["signers"]
assert mdl[f1]["signers"]["author"] == "مهدی رضایی", mdl[f1]["signers"]
ok(*T("set_file_info", {"file_id": f3, "doc_lang": "fa"}))
assert ok(*T("get_document", {"file_id": f3}))["signers"]["author"]["in_document"] == "مهدی رضایی"
ok(*T("set_file_info", {"file_id": f3, "doc_lang": ""}))
s, d = T("set_file_info", {"file_id": f3, "doc_lang": "de"}); assert s == 400, (s, d)
ok(*T("set_document_signers", {"file_id": f2, "signers": [{"role": "reviewer", "signer": {"type": "name", "name": "رضا کریمی",
    "name_en": "Reza Karimi", "initials": "R.K."}}]}))
assert ok(*T("get_document_signers", {"file_id": f2}))["resolved"]["reviewer"]["initials"] == "R.K."
cand = ok(*T("get_document_signers", {"project_id": p}))["candidates"]
assert any(x.get("name_en") == "Mahdi Rezaei" and x.get("initials") == "M.R." for x in cand["ai"]), cand["ai"]
assert any(x["name"] == "رضا کریمی" and x.get("name_en") == "Reza Karimi" for x in cand["names"]), cand["names"]

# renamed role words
ok(*T("save_settings", {"signer_labels": {"reviewer": "بازبین"}}))
assert ok(*T("get_document_signers", {"project_id": p}))["labels"] == {"author": "تهیه‌کننده", "reviewer": "بازبین", "approver": "تأییدکننده"}
ok(*T("save_settings", {"signer_labels": {"reviewer": ""}}))
assert ok(*T("get_document_signers", {"project_id": p}))["labels"]["reviewer"] == "کنترل‌کننده"
# remove a signer
ok(*T("set_document_signers", {"file_id": f2, "signers": [{"role": "author", "signer": None}]}))
assert ok(*T("get_document_signers", {"file_id": f2}))["resolved"]["author"]["name"] == "مهدی رضایی"
print("SIGNERS OK")
