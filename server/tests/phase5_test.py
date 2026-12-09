# Users and project access, token usage, default AI per kind of work, review by a second model, search inside files,
# revision diffs, document dependencies, transmittals, daily report, bots, cron, e-mail → letters (fake IMAP server),
# commitments, ask the project, forecast, decision conflicts, voice notes and app updates.
import json, os, http.client, urllib.parse, io, zipfile, socket, threading, hashlib, base64, time
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)

def req(method, path, body=None, tok=None, raw=False, headers=None):
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=120)
    h = {"Content-Type": "application/json"}
    if tok: h["Authorization"] = "Bearer " + tok
    h.update(headers or {})
    c.request(method, path, body=json.dumps(body) if body is not None and not isinstance(body, bytes) else body, headers=h)
    r = c.getresponse(); d = r.read()
    if raw: return r.status, d
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d

def ok(s, d): assert s == 200, (s, d); return d
U = ok(*req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"}))["token"]
T = lambda name, args, tok=U: req("POST", f"/api/tools/{name}", args, tok)
A = ok(*req("POST", "/api/agents", {"name": "P5Claude", "kind": "claude", "scopes": ["read", "write"]}, U))["token"]
G = ok(*req("POST", "/api/agents", {"name": "P5Gemini", "kind": "gemini", "scopes": ["read", "write"]}, U))["token"]

def upload(tok, data, name, finish):
    uid = hashlib.md5((name + str(time.time())).encode()).hexdigest()
    bnd = "----tm" + uid
    body = (f"--{bnd}\r\nContent-Disposition: form-data; name=\"upload_id\"\r\n\r\n{uid}\r\n"
            f"--{bnd}\r\nContent-Disposition: form-data; name=\"index\"\r\n\r\n0\r\n"
            f"--{bnd}\r\nContent-Disposition: form-data; name=\"chunk\"; filename=\"chunk\"\r\n"
            "Content-Type: application/octet-stream\r\n\r\n").encode() + data + f"\r\n--{bnd}--\r\n".encode()
    ok(*req("POST", "/api/upload/chunk", body, tok, headers={"Content-Type": "multipart/form-data; boundary=" + bnd}))
    return ok(*req("POST", "/api/upload/finish", {"upload_id": uid, "total": 1, "name": name, "size": len(data),
                                                  "sha256": hashlib.sha256(data).hexdigest(), **finish}, tok))

p1 = ok(*T("create_project", {"name": "نیروگاه خورشیدی یزد", "code": "YZD", "type": "engineering"}))["project_id"]
p2 = ok(*T("create_project", {"name": "ساختمان اداری", "code": "OFC"}))["project_id"]

# ---------------------------------------------------------------- users and access levels
ali = ok(*T("save_user", {"username": "ali", "password": "alipass123", "display_name": "علی", "role": "member",
                          "projects": [{"project_id": p1, "level": "editor"}]}))["user_id"]
sara = ok(*T("save_user", {"username": "sara", "password": "sarapass123", "role": "member"}))["user_id"]
ok(*T("set_project_access", {"user_id": sara, "project_id": p1, "level": "viewer"}))
s, d = T("save_user", {"username": "ali", "password": "xxxxxxxx1"}); assert s == 409, (s, d)
UA = ok(*req("POST", "/api/login", {"username": "ali", "password": "alipass123"}))["token"]
US = ok(*req("POST", "/api/login", {"username": "sara", "password": "sarapass123"}))["token"]
me = ok(*req("GET", "/api/me", None, UA))
assert me["role"] == "member" and me["levels"] == {p1: "editor"} and me["project_ids"] == [p1], me
assert [p["id"] for p in ok(*T("list_projects", {}, UA))["projects"]] == [p1]
s, d = T("get_project_context", {"project_id": p2}, UA); assert s in (403, 404), (s, d)
t_ali = ok(*T("create_task", {"project_id": p1, "title": "نقشهٔ تک‌خطی ۲۰ کیلوولت"}, UA))["task_id"]
s, d = T("create_task", {"project_id": p1, "title": "x"}, US); assert s == 403, (s, d)          # viewer
s, d = T("delete_task", {"task_id": t_ali}, UA); assert s == 403, (s, d)                        # needs manager
s, d = T("create_project", {"name": "x"}, UA); assert s == 403, (s, d)
s, d = T("list_users", {}, UA); assert s == 403, (s, d)
t_inbox = ok(*T("create_task", {"title": "inbox"}, UA))["task_id"]                                # 1.7: members keep a private inbox
s, d = T("get_task", {"task_id": t_inbox}, US); assert s == 403, (s, d)                          # ... that other members cannot see
# sync push by a viewer is skipped, by an editor accepted
TID = "44444444-4444-4444-8444-444444444444"
r = ok(*req("POST", "/api/sync", {"tasks": [{"id": TID, "project_id": p1, "title": "از اپ", "updated_at": 5, "created_at": 5}]}, US))
assert r["accepted"] == 0, r
r = ok(*req("POST", "/api/sync", {"tasks": [{"id": TID, "project_id": p1, "title": "از اپ", "updated_at": 5, "created_at": 5}]}, UA))
assert r["accepted"] == 1, r
pulled = ok(*req("GET", "/api/sync?since=0", None, US))["changes"]
assert {t["project_id"] for t in pulled["tasks"]} == {p1}, pulled["tasks"]
h = ok(*T("get_history", {"project_id": p1}))
assert any(x["actor_name"] == "ali" for x in h["history"]), h
ok(*T("save_user", {"user_id": sara, "disabled": True}))
s, d = req("GET", "/api/me", None, US); assert s == 401, (s, d)
s, d = req("POST", "/api/login", {"username": "sara", "password": "sarapass123"}); assert s == 401, (s, d)
lu = ok(*T("list_users", {}))["users"]
assert [x["role"] for x in lu][0] == "owner" and any(x["username"] == "ali" and x["projects"][0]["level"] == "editor" for x in lu), lu

# ---------------------------------------------------------------- default AI per kind of work
s, d = T("save_settings", {"ai_rules": {"task_code": {"agent": "Nobody"}}}); assert s == 404, (s, d)
ok(*T("save_settings", {"ai_rules": {"task_engineering": {"agent": "P5Claude", "effort": "high", "auto": True},
                                     "review": {"agent": "P5Gemini"}, "letter_reply": {"agent": "P5Gemini"}}}))
st = ok(*T("get_settings", {}))
assert st["ai_rules"]["task_engineering"]["agent"] == "P5Claude" and "task_code" in st["ai_kinds"], st["ai_rules"]
sug = ok(*T("get_ai_suggestion", {"task_id": t_ali}))
assert sug["permit"]["mode"] == "agent" and sug["permit"]["agent"] == "P5Claude" and sug["permit"]["source"] == "default", sug["permit"]
t_calc = ok(*T("create_task", {"project_id": p1, "title": "محاسبات افت ولتاژ کابل‌ها"}))["task_id"]
assert t_calc in [t["id"] for t in ok(*T("get_my_tasks", {}, A))["tasks"]]
assert t_calc not in [t["id"] for t in ok(*T("get_my_tasks", {}, G))["tasks"]]
# the user's own decision wins over the default
ok(*T("set_ai_permission", {"task_id": t_calc, "mode": "agent", "agent": "P5Gemini"}))
ok(*T("save_settings", {"ai_rules": {"task_engineering": {"agent": "P5Claude", "effort": "max", "auto": True},
                                     "review": {"agent": "P5Gemini"}, "letter_reply": {"agent": "P5Gemini"}}}))
assert ok(*T("get_ai_suggestion", {"task_id": t_calc}))["permit"]["agent"] == "P5Gemini"

# ---------------------------------------------------------------- review by a second model + tokens
ok(*T("claim_task", {"task_id": t_ali, "model": "claude-opus-5-5"}, A))
r = ok(*T("complete_task", {"task_id": t_ali, "result": "نقشهٔ تک‌خطی کشیده شد و در پوشهٔ نقشه‌ها ذخیره شد.",
                           "input_tokens": 12000, "output_tokens": 3000, "model": "claude-opus-5-5"}, A))
assert r["status"] == "review", r
tr = ok(*T("get_pending_work", {}, G))["to_review"]
assert [x["id"] for x in tr if x["id"] == t_ali] == [t_ali], tr
assert t_ali not in [x["id"] for x in ok(*T("get_pending_work", {}, A))["to_review"]]
s, d = T("review_task", {"task_id": t_ali, "verdict": "approve"}, A); assert s == 409, (s, d)       # own work
s, d = T("review_task", {"task_id": t_ali, "verdict": "reject"}, G); assert s == 422, (s, d)         # needs a note
ok(*T("review_task", {"task_id": t_ali, "verdict": "reject", "note": "سطح مقطع کابل خروجی اینورتر نوشته نشده",
                      "input_tokens": 2000, "output_tokens": 400}, G))
t = ok(*T("get_task", {"task_id": t_ali}))
assert t["status"] == "todo" and "سطح مقطع" in t["result"], t
ok(*T("claim_task", {"task_id": t_ali}, A))
ok(*T("complete_task", {"task_id": t_ali, "result": "سطح مقطع کابل‌ها اضافه شد.", "input_tokens": 5000, "output_tokens": 1000}, A))
ok(*T("review_task", {"task_id": t_ali, "verdict": "approve"}, G))
assert ok(*T("get_task", {"task_id": t_ali}))["status"] == "done"
sc = {x["agent"]: x for x in ok(*T("get_model_scores", {}))["scores"]}
assert sc["P5Claude"]["approved"] == 1 and sc["P5Claude"]["rejected"] == 1 and sc["P5Claude"]["approval_rate"] == 0.5, sc

# ---------------------------------------------------------------- search inside files (docx) + revision diff + tokens per document
def docx(paragraphs):
    b = io.BytesIO()
    with zipfile.ZipFile(b, "w") as z:
        z.writestr("[Content_Types].xml", "<Types/>")
        z.writestr("word/document.xml", "<w:document><w:body>" + "".join(
            f"<w:p><w:r><w:t>{p}</w:t></w:r></w:p>" for p in paragraphs) + "</w:body></w:document>")
    return b.getvalue()
calc = upload(U, docx(["محاسبات افت ولتاژ", "کابل اصلی ۲۴۰ میلی‌متر مربع", "افت ولتاژ ۱.۲ درصد"]), "calc-voltage-drop.docx",
              {"target": "file", "project_id": p1, "path": "calc/", "doc_code": "YZD-EL-CAL-001", "revision": "00"})
sld = ok(*T("write_file", {"project_id": p1, "path": "drawings/SLD.md", "content": "تک‌خطی\nکابل ۲۴۰\nترانس ۲۰ کیلوولت"}))
ok(*T("set_document_dependencies", {"file_id": sld["file_id"], "depends_on": [calc["file_id"]]}))
hits = ok(*T("search", {"query": "میلی‌متر مربع", "types": ["contents"]}))["contents"]
assert hits and hits[0]["id"] == calc["file_id"] and "۲۴۰" in hits[0]["snippet"] or "240" in hits[0]["snippet"], hits
cid = ok(*T("add_document_comment", {"file_id": calc["file_id"], "body": "سطح مقطع کابل اصلی بیشتر شود"}))["comment_id"]
calc2 = upload(U, docx(["محاسبات افت ولتاژ", "کابل اصلی 300 میلی‌متر مربع", "افت ولتاژ ۰.۹ درصد"]), "calc-voltage-drop.docx",
               {"target": "file", "project_id": p1, "path": "calc/", "revision": "01"})
assert calc2["version"] == 2
dd = ok(*T("get_document", {"file_id": sld["file_id"]}))
assert dd["file"]["needs_review"] == 1 and "YZD-EL-CAL-001" in dd["file"]["needs_review_reason"], dd["file"]
assert dd["links"]["depends_on"][0]["id"] == calc["file_id"], dd["links"]
diff_tasks = [t for t in ok(*T("get_my_tasks", {"project_id": p1}, A))["tasks"] if t["title"].startswith("مقایسهٔ ریویژن")]
assert len(diff_tasks) == 1, diff_tasks
df = ok(*T("get_revision_diff", {"file_id": calc["file_id"]}, A))
assert df["added"] == 2 and df["removed"] == 2 and "+ کابل اصلی 300" in df["diff"] and df["open_comments"][0]["id"] == cid, df
ok(*T("record_revision_summary", {"file_id": calc["file_id"], "summary": "سطح مقطع کابل اصلی از ۲۴۰ به ۳۰۰ رسید.",
                                  "resolved_comment_ids": [cid], "input_tokens": 3000, "output_tokens": 500}, A))
ok(*T("claim_task", {"task_id": diff_tasks[0]["id"]}, A))
ok(*T("complete_task", {"task_id": diff_tasks[0]["id"], "result": "خلاصهٔ تغییرات ثبت شد.", "input_tokens": 1000, "output_tokens": 100}, A))
doc = ok(*T("get_document", {"file_id": calc["file_id"]}))
assert doc["comments"][0]["status"] == "resolved", doc["comments"]
assert doc["usage"]["total"] == 3500 + 1100, doc["usage"]       # the summary and the diff task both count for the document
ev = [e["event"] for e in doc["events"]]
assert "revision_diff" in ev and "revision_summary" in ev, ev
# the dependent drawing gets a new version → flag cleared
ok(*T("write_file", {"project_id": p1, "path": "drawings/SLD.md", "content": "تک‌خطی\nکابل ۳۰۰\nترانس ۲۰ کیلوولت"}))
assert ok(*T("get_document", {"file_id": sld["file_id"]}))["file"]["needs_review"] == 0
mdl = ok(*T("get_mdl", {"project_id": p1}))
row = [d for d in mdl["documents"] if d["id"] == calc["file_id"]][0]
assert row["tokens"] == 4600 and mdl["tokens"] >= 4600, row
use = ok(*T("get_token_usage", {"project_id": p1}))
assert use["total"] == 15000 + 2400 + 6000 + 4600 and use["by_agent"][0]["agent"] == "P5Claude", use
assert use["top_documents"][0]["file_id"] == calc["file_id"]
pl = {p["id"]: p for p in ok(*T("list_projects", {}))["projects"]}
assert int(pl[p1]["tokens"]) == use["total"], pl[p1]
ok(*T("report_usage", {"project_id": p2, "input_tokens": 100, "output_tokens": 50}, A))
_u = ok(*T("get_token_usage", {"project_id": p2})); assert _u["total"] == 150, _u
s, d = T("report_usage", {"project_id": p2}, A); assert s == 400, (s, d)

# ---------------------------------------------------------------- transmittal
trm = ok(*T("create_transmittal", {"project_id": p1, "file_ids": [calc["file_id"], sld["file_id"]], "to_party": "کارفرما",
                                   "purpose": "for_approval", "subject": "ارسال محاسبات"}))
assert trm["number"] == "TR-YZD-001" and trm["documents"] == 2, trm
s, html = req("GET", f"/api/transmittals/{trm['transmittal_id']}.html", None, U, raw=True)
assert s == 200 and "TR-YZD-001" in html.decode() and "YZD-EL-CAL-001" in html.decode(), s
assert ok(*T("list_transmittals", {"project_id": p1}))["transmittals"][0]["documents"] == 2
mdl = {d["id"]: d for d in ok(*T("get_mdl", {"project_id": p1}))["documents"]}
assert mdl[calc["file_id"]]["doc_status"] == "for_review" and mdl[calc["file_id"]]["last_transmittal"] == "TR-YZD-001"

# ---------------------------------------------------------------- letters: reply draft, commitments
lt = ok(*T("write_file", {"project_id": p1, "path": "letters/in/YZD-L-005.md",
                          "content": "کارفرما: لطفاً نقشه‌های چون‌ساخت تا ۱۵ آذر ارسال شود. ما بازدید سایت را هفتهٔ بعد انجام می‌دهیم."}))
ok(*T("set_file_info", {"file_id": lt["file_id"], "direction": "in", "party": "کارفرما", "doc_code": "YZD-L-005",
                        "reply_due": "2030-01-01"}))
mine_g = ok(*T("get_my_tasks", {"project_id": p1}, G))["tasks"]
rep = [t for t in mine_g if t["title"].startswith("پیش‌نویس پاسخ")]
assert rep and rep[0]["permit"] == "only_you", mine_g        # letter_reply → P5Gemini by default
assert not [t for t in ok(*T("get_my_tasks", {"project_id": p1}, A))["tasks"] if t["title"].startswith("پیش‌نویس پاسخ")]
com = [t for t in ok(*T("get_my_tasks", {"project_id": p1}, A))["tasks"] if t["title"].startswith("استخراج تعهدات")]
assert com, "commitments task"
ok(*T("save_reply_draft", {"file_id": lt["file_id"], "draft": "با سلام، نقشه‌ها تا تاریخ مقرر ارسال می‌شود."}, G))
assert "نقشه‌ها" in ok(*T("get_document", {"file_id": lt["file_id"]}))["file"]["reply_draft"]
s, d = T("approve_reply_draft", {"file_id": lt["file_id"]}, A); assert s == 403, (s, d)
ap = ok(*T("approve_reply_draft", {"file_id": lt["file_id"], "text": "با سلام، نقشه‌های چون‌ساخت تا ۱۵ آذر ارسال می‌شود."}))
f = ok(*T("get_document", {"file_id": lt["file_id"]}))["file"]
assert f["letter_state"] == "closed" and f["reply_draft"] is None, f
out = ok(*T("get_document", {"file_id": ap["reply_file_id"]}))["file"]
assert out["direction"] == "out" and out["category"] == "letter", out
cm = ok(*T("record_commitments", {"file_id": lt["file_id"], "items": [
    {"text": "ارسال نقشه‌های چون‌ساخت", "owed_by": "us", "party": "کارفرما", "due_at": "2020-01-01"},
    {"text": "بازدید سایت توسط کارفرما", "owed_by": "them", "party": "کارفرما", "due_at": "2030-01-08"}]}, A))
cl = ok(*T("list_commitments", {"project_id": p1}))["commitments"]
assert len(cl) == 2 and cl[0]["overdue"] and cl[0]["task_id"], cl
ok(*T("update_commitment", {"commitment_id": cl[1]["id"], "status": "done"}))
assert len(ok(*T("list_commitments", {"project_id": p1}))["commitments"]) == 1

# ---------------------------------------------------------------- ask the project, forecast
ans = ok(*T("ask_project", {"project_id": p1, "question": "سطح مقطع کابل اصلی چند است؟"}))
assert ans["sources"] and ans["sources"][0]["type"] == "document" and ans["sources"][0]["source"]["doc_code"] == "YZD-EL-CAL-001", ans["sources"][:2]
q = ok(*T("ask_project_ai", {"project_id": p1, "question": "وضعیت نقشه‌ها چیست؟"}))
assert q["task_id"] and q["task_id"] in [t["id"] for t in ok(*T("get_my_tasks", {}, A))["tasks"]]
ok(*T("plan_document", {"project_id": p1, "doc_code": "YZD-EL-DWG-010", "doc_title": "ارتینگ", "discipline": "electrical",
                        "planned_at": "2020-02-01"}))
fc = ok(*T("get_forecast", {"project_id": p1}))
assert fc["total"] >= 2 and fc["issued"] >= 1 and fc["series"] and any(d["discipline"] == "electrical" for d in fc["disciplines"]), fc

# ---------------------------------------------------------------- decision conflicts
ok(*T("remember", {"project_id": p1, "kind": "decision", "content": "اینورترهای مرکزی ۱ مگاواتی استفاده می‌شوند"}))
m2 = ok(*T("remember", {"project_id": p1, "kind": "decision", "content": "به‌جای اینورترهای مرکزی از اینورترهای رشته‌ای استفاده می‌شوند"}))["memory_id"]
cf = [t for t in ok(*T("get_my_tasks", {"project_id": p1}, A))["tasks"] if t["title"].startswith("بررسی تناقض")]
assert cf and m2 in cf[0]["description"], cf
m1 = [x for x in ok(*T("list_memories", {"project_id": p1}))["memories"] if x["content"].startswith("اینورترهای مرکزی")][0]["id"]
fl = ok(*T("flag_conflict", {"memory_id": m2, "other_memory_id": m1, "note": "نوع اینورتر عوض شده"}, A))
dg = ok(*T("get_daily_digest", {"project_id": p1}))
pj = dg["projects"][0]
assert pj["decision_conflicts"] and pj["commitments_due"] and "تناقض" in dg["text"], dg["text"]
assert fl["task_id"] not in [t["id"] for t in ok(*T("get_my_tasks", {}, A))["tasks"]]   # the user decides

# ---------------------------------------------------------------- voice note → AI task, read_attachment
vt = ok(*T("create_task", {"project_id": p1, "title": "یادداشت صوتی جلسه"}))["task_id"]
att = upload(U, b"OggS-fake-voice", "voice-1.ogg", {"target": "attachment", "task_id": vt, "kind": "voice"})
assert att["kind"] == "voice", att
vtasks = [t for t in ok(*T("get_my_tasks", {"project_id": p1}, G))["tasks"] if t["title"].startswith("متنی کردن ویس")]
assert vtasks and att["attachment_id"] in vtasks[0]["description"], vtasks
ra = ok(*T("read_attachment", {"attachment_id": att["attachment_id"]}, G))
assert base64.b64decode(ra["content_base64"]) == b"OggS-fake-voice" and ra["mime"] == "audio/ogg", ra

# ---------------------------------------------------------------- bots (webhook) + cron
code = ok(*T("bot_link_code", {}, UA))["code"]
sec = hashlib.sha256  # secret is server-side; get the webhook URL from settings
wh = ok(*T("get_settings", {}))["bot_webhooks"]["telegram"]
path = urllib.parse.urlparse(wh).path
s, r = req("POST", path, {"message": {"chat": {"id": 777}, "text": "سلام"}}); assert s == 200 and "کد اتصال" in r["text"], r
s, r = req("POST", path, {"message": {"chat": {"id": 777}, "text": "/start " + code}}); assert "اتصال برقرار" in r["text"], r
assert ok(*req("GET", "/api/me", None, UA))["telegram_linked"] is True
s, r = req("POST", path, {"message": {"chat": {"id": 777}, "text": "#YZD بررسی گزارش تست اینورترها"}})
assert "ثبت شد" in r["text"] and "نیروگاه" in r["text"], r
assert any(t["title"] == "بررسی گزارش تست اینورترها" for t in ok(*T("list_tasks", {"project_id": p1}))["tasks"])
s, r = req("POST", path, {"message": {"chat": {"id": 777}, "text": "/report"}}); assert "گزارش روزانه" in r["text"], r
s, r = req("POST", path, {"message": {"chat": {"id": 777}, "text": "/ask کابل اصلی"}}); assert "YZD-EL-CAL-001" in r["text"], r
s, r = req("POST", path, {"message": {"chat": {"id": 777}, "text": "بدون پروژه"}})
assert "ورودی" in r["text"] or "⚠️" in r["text"], r     # a member has no Inbox: refused politely
s, r = req("POST", path.replace(path.split("/")[-1], "0" * 32), {"message": {"chat": {"id": 1}, "text": "x"}}); assert s == 404, (s, r)
cron = ok(*T("get_settings", {}))["cron_url"]
s, r = req("GET", urllib.parse.urlparse(cron).path + "?" + urllib.parse.urlparse(cron).query + "&force=1"); assert s == 200 and r["ok"], r
s, r = req("GET", "/api/cron?key=wrong"); assert s == 403, (s, r)

# ---------------------------------------------------------------- e-mail → letters through a fake IMAP server
EML_PROJECT = ("From: =?UTF-8?B?" + base64.b64encode("دفتر کارفرما".encode()).decode() + "?= <client@example.com>\r\n"
    "Subject: =?UTF-8?B?" + base64.b64encode("YZD درخواست نقشه‌ها".encode()).decode() + "?=\r\n"
    "Message-ID: <m1@example.com>\r\nDate: Mon, 02 Nov 2026 10:00:00 +0000\r\nMIME-Version: 1.0\r\n"
    "Content-Type: multipart/mixed; boundary=\"XX\"\r\n\r\n--XX\r\nContent-Type: text/plain; charset=UTF-8\r\n"
    "Content-Transfer-Encoding: base64\r\n\r\n" + base64.b64encode("لطفاً نقشه‌ها ارسال شود.".encode()).decode() + "\r\n"
    "--XX\r\nContent-Type: application/pdf; name=\"spec.pdf\"\r\nContent-Disposition: attachment; filename=\"spec.pdf\"\r\n"
    "Content-Transfer-Encoding: base64\r\n\r\n" + base64.b64encode(b"%PDF-1.4 fake").decode() + "\r\n--XX--\r\n")
EML_INBOX = ("From: someone@else.com\r\nSubject: Hello\r\nMessage-ID: <m2@else.com>\r\nContent-Type: text/plain\r\n\r\n"
             "Just a note.\r\n")
mails = {1: EML_PROJECT.encode(), 2: EML_INBOX.encode()}
seen = set()
def imap(conn):
    f = conn.makefile("rb")
    conn.sendall(b"* OK fake\r\n")
    while True:
        line = f.readline()
        if not line: break
        tag, cmd = line.decode().split(" ", 1)
        c = cmd.strip().upper()
        if c.startswith("UID SEARCH"):
            conn.sendall(("* SEARCH " + " ".join(str(k) for k in mails if k not in seen) + "\r\n").encode())
        elif c.startswith("UID FETCH"):
            n = int(c.split()[2]); m = mails[n]
            conn.sendall(f"* {n} FETCH (UID {n} BODY[] {{{len(m)}}}\r\n".encode() + m + b")\r\n")
        elif c.startswith("UID STORE"):
            seen.add(int(c.split()[2]))
        conn.sendall(f"{tag} OK done\r\n".encode())
        if c.startswith("LOGOUT"): break
    conn.close()
srv = socket.socket(); srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); srv.bind(("127.0.0.1", 0)); srv.listen(5)
port = srv.getsockname()[1]
def serve():
    while True:
        c, _ = srv.accept(); threading.Thread(target=imap, args=(c,), daemon=True).start()
threading.Thread(target=serve, daemon=True).start()
ok(*T("save_settings", {"mail": {"enabled": True, "host": "127.0.0.1", "port": port, "ssl": False, "user": "u", "pass": "p"},
                        "letters": {"reply_days": 5}}))
assert ok(*T("get_settings", {}))["mail"]["pass"].startswith("••••")
ok(*T("save_settings", {"mail": {"enabled": True, "host": "127.0.0.1", "port": port, "ssl": False, "user": "u", "pass": "••••p"}}))
assert ok(*T("mail_test", {}))["unseen"] == 2
r = ok(*T("mail_check_now", {}))
assert r["letters"] == 1 and r["inbox"] == 1, r
letters = ok(*T("list_documents", {"project_id": p1, "view": "letters_open"}))["documents"]
em = [d for d in letters if d["path"].endswith(".eml")]
assert em and em[0]["direction"] == "in" and "client@example.com" in em[0]["party"] and em[0]["reply_due"], letters
assert any(d["path"].endswith("/spec.pdf") for d in ok(*T("list_documents", {"project_id": p1}))["documents"])
hits = ok(*T("search", {"query": "ارسال شود", "types": ["contents"], "project_id": p1}))["contents"]
assert any(h["id"] == em[0]["id"] for h in hits), hits
inbox = ok(*T("get_pending_work", {}))["inbox"]
assert any(t["title"] == "ایمیل: Hello" for t in inbox), inbox
assert ok(*T("mail_check_now", {}))["letters"] == 0      # nothing new

# ---------------------------------------------------------------- app update info, reindex
s, r = req("GET", "/api/app/version"); assert s == 200 and r["available"] in (True, False), r
assert ok(*T("reindex_file_text", {"project_id": p1}))["more"] is False
print("PHASE5 OK")
