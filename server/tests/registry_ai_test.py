# File categories, letters, project-wide comments, MDL / MDR, AI activity and per-task model suggestion.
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
U = req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"})[1]["token"]
A = req("POST", "/api/agents", {"name": "RegAI", "kind": "claude", "scopes": ["read", "write"]}, U)[1]["token"]
G = req("POST", "/api/agents", {"name": "RegGemini", "kind": "gemini", "scopes": ["read", "write"]}, U)[1]["token"]
T = lambda name, args, tok=U: req("POST", f"/api/tools/{name}", args, tok)
def ok(s, d): assert s == 200, (s, d); return d

pid = ok(*T("create_project", {"name": "پروژهٔ دفتر مدارک", "type": "engineering", "code": "REG1"}))["project_id"]

# ---- categories guessed on upload ----
for p in ["letters/in/1404-12.md", "نامه به کارفرما.txt", "drawings/SLD.md", "صورتجلسه کارگاه.md", "report-monthly.md",
          "calc/pvsyst.md", "misc/readme.md"]:
    ok(*T("write_file", {"project_id": pid, "path": p, "content": "x " + p}))
files = {f["path"]: f for f in ok(*T("list_documents", {"project_id": pid}))["documents"]}
assert files["letters/in/1404-12.md"]["category"] == "letter", files
assert files["نامه به کارفرما.txt"]["category"] == "letter"
assert files["drawings/SLD.md"]["category"] == "drawing"
assert files["صورتجلسه کارگاه.md"]["category"] == "minutes"
assert files["report-monthly.md"]["category"] == "report"
assert files["calc/pvsyst.md"]["category"] == "calculation"
assert files["misc/readme.md"]["category"] == "other"
ov = ok(*T("files_overview", {"project_id": pid}))
assert ov["total"] == 7 and ov["categories"]["letter"]["count"] == 2 and ov["uncategorized"] == 1, ov

# ---- letters: incoming letter is open until closed ----
lt = files["letters/in/1404-12.md"]["id"]
ok(*T("set_file_info", {"file_id": lt, "direction": "in", "party": "کارفرما", "doc_date": "2026-10-20", "doc_code": "L-1404-12",
                        "reply_due": "2026-10-25"}))
opn = ok(*T("list_documents", {"project_id": pid, "view": "letters_open"}))["documents"]
assert [d["id"] for d in opn] == [lt] and opn[0]["party"] == "کارفرما", opn
ov = ok(*T("files_overview", {"project_id": pid}))
assert ov["open_letters"] == 1 and ov["overdue_letters"] == 1, ov
ok(*T("set_file_info", {"file_id": lt, "letter_state": "closed", "note": "پاسخ داده شد"}))
assert ok(*T("list_documents", {"project_id": pid, "view": "letters_open"}))["documents"] == []
assert len(ok(*T("list_documents", {"project_id": pid, "category": "letter,minutes"}))["documents"]) == 3
assert len(ok(*T("list_documents", {"project_id": pid, "q": "pvsyst"}))["documents"]) == 1

# ---- MDL / MDR ----
sld = files["drawings/SLD.md"]["id"]
pl = ok(*T("plan_document", {"project_id": pid, "doc_code": "reg1-el-dwg-002", "doc_title": "نقشهٔ ارتینگ",
                             "discipline": "electrical", "planned_at": "2020-01-01"}))
mdl = ok(*T("get_mdl", {"project_id": pid}))
codes = {d["doc_code"]: d for d in mdl["documents"]}
assert codes["REG1-EL-DWG-002"]["planned_only"] and codes["REG1-EL-DWG-002"]["late"], codes
assert mdl["late"] == 1
# the planned row is hidden from the file manager
assert all(d["id"] != pl["file_id"] for d in ok(*T("list_documents", {"project_id": pid}))["documents"])
ok(*T("set_file_info", {"file_id": sld, "doc_code": "REG1-EL-DWG-001", "doc_title": "تک‌خطی", "revision": "00", "doc_status": "draft"}))
ok(*T("set_file_info", {"file_id": sld, "doc_status": "issued", "transmittal": "TR-001", "note": "ارسال برای کارفرما"}))
ok(*T("add_document_comment", {"file_id": sld, "body": "سایز کابل اصلاح شود"}, A))
ok(*T("write_file", {"project_id": pid, "path": "drawings/SLD.md", "content": "v2"}))
ok(*T("set_file_info", {"file_id": sld, "revision": "01", "doc_status": "for_review", "transmittal": "TR-002"}))
# a real file takes over the planned row and its history
calc = files["calc/pvsyst.md"]["id"]
r = ok(*T("set_file_info", {"file_id": calc, "doc_code": "REG1-EL-DWG-002"}))
assert r["merged_planned"] == pl["file_id"], r
mdl = ok(*T("get_mdl", {"project_id": pid}))
codes = {d["doc_code"]: d for d in mdl["documents"]}
assert "REG1-EL-DWG-002" in codes and not codes["REG1-EL-DWG-002"]["planned_only"]
assert codes["REG1-EL-DWG-002"]["doc_title"] == "نقشهٔ ارتینگ" and codes["REG1-EL-DWG-002"]["discipline"] == "electrical"
d1 = codes["REG1-EL-DWG-001"]
assert d1["revision"] == "01" and d1["doc_status"] == "for_review" and d1["last_transmittal"] == "TR-002", d1
assert d1["open_comments"] == 1 and d1["first_issued_at"] and d1["version_no"] == 2, d1
assert d1["last_event"]["event"] in ("transmittal", "status", "revision"), d1
one = ok(*T("get_mdr", {"file_id": sld}))
ev = [e["event"] for e in one["events"]]
for need in ("version", "revision", "status", "transmittal", "comment", "code"):
    assert need in ev, (need, ev)
assert [e["to_value"] for e in one["events"] if e["event"] == "status"][:2] == ["for_review", "issued"], one["events"]
allr = ok(*T("get_mdr", {"project_id": pid, "limit": 5}))
assert len(allr["events"]) == 5 and allr["has_more"]
s, csv = req("GET", f"/api/projects/{pid}/mdl.csv", tok=U, raw=True)
assert s == 200 and b"REG1-EL-DWG-001" in csv and b"TR-002" in csv, (s, csv[:300])

# ---- project-wide comments ----
cm = ok(*T("list_project_comments", {"project_id": pid}))["comments"]
assert len(cm) == 1 and cm[0]["doc_code"] == "REG1-EL-DWG-001", cm
ok(*T("set_document_comment_status", {"comment_id": cm[0]["id"], "status": "resolved"}))
assert ok(*T("list_project_comments", {"project_id": pid}))["comments"] == []
assert len(ok(*T("list_project_comments", {"project_id": pid, "status": "all"}))["comments"]) == 1
assert "comment_resolved" in [e["event"] for e in ok(*T("get_mdr", {"file_id": sld}))["events"]]

# ---- auto categorize ----
ok(*T("set_file_info", {"file_id": files["misc/readme.md"]["id"], "category": "other"}))
assert ok(*T("auto_categorize_files", {"project_id": pid, "dry_run": True}))["count"] == 0

# ---- AI: connected models, live activity, suggestion ----
ok(*T("report_model", {"model": "gemini-2.5-pro"}, G))
tid = ok(*T("create_task", {"project_id": pid, "title": "شبیه‌سازی PVsyst و محاسبه تولید ۵ ساله",
                            "description": "تحلیل کامل و طراحی " * 40, "priority": 2}))["task_id"]
easy = ok(*T("create_task", {"project_id": pid, "title": "تماس و پیگیری ارسال نامه"}))["task_id"]
ok(*T("claim_task", {"task_id": tid, "model": "claude-opus-5-5", "doing": "اجرای تست شبیه‌سازی PVsyst"}, A))
act = ok(*T("get_ai_activity", {"project_id": pid}))
w = act["working"]
assert len(w) == 1 and w[0]["model"] == "claude-opus-5-5" and w[0]["doing"].startswith("اجرای") and w[0]["who"] == "RegAI", w
assert any(r["actor_name"] == "RegAI" for r in act["recent"])
names = {g["name"]: g for g in act["connected"]}
assert names["RegAI"]["model"] == "claude-opus-5-5" and names["RegGemini"]["model"] == "gemini-2.5-pro", names
sg = ok(*T("get_ai_suggestion", {"task_id": tid}))
assert sg["suggestion"]["source"] == "auto" and sg["suggestion"]["effort"] in ("high", "max"), sg["suggestion"]
assert sg["suggestion"]["tier"] == "top" and sg["suggestion"]["connected"], sg["suggestion"]
se = ok(*T("get_ai_suggestion", {"task_id": easy}))["suggestion"]
assert se["effort"] == "low" and se["tier"] == "fast", se
ok(*T("set_ai_suggestion", {"task_id": easy, "model": "claude-sonnet-5-5", "effort": "medium", "reason": "نامه حساس است"}))
se = ok(*T("get_ai_suggestion", {"task_id": easy}))["suggestion"]
assert se["source"] == "set" and se["model"] == "claude-sonnet-5-5" and se["effort"] == "medium", se
ok(*T("set_ai_suggestion", {"task_id": easy}))
assert ok(*T("get_ai_suggestion", {"task_id": easy}))["suggestion"]["source"] == "auto"
s, d = T("set_ai_suggestion", {"task_id": easy, "effort": "huge"}); assert s == 400, (s, d)
s, d = T("set_model_catalog", {"catalog": {"claude": {"top": "x"}}}, A); assert s == 403, (s, d)
cat = ok(*T("set_model_catalog", {"catalog": {"gpt": {"top": "gpt-6"}}}))["catalog"]
assert cat["gpt"]["top"] == "gpt-6" and cat["claude"]["top"] == "claude-opus-5-5"
lc = ok(*T("list_connected_models", {}, A))
assert lc["catalog"]["gpt"]["top"] == "gpt-6" and any(g["name"] == "RegAI" for g in lc["agents"])
ok(*T("complete_task", {"task_id": tid, "result": "شبیه‌سازی انجام شد و گزارش ثبت شد."}, A))
assert ok(*T("get_ai_activity", {"project_id": pid}))["working"] == []
# scheduled job shows up with its model while running
jid = ok(*T("save_agent_job", {"name": "تست شبانه", "kind": "custom", "prompt": "run tests", "project_id": pid, "interval_minutes": 60}))["job_id"]
job = ok(*T("claim_due_job", {"model": "qwen3-14b"}, A))["job"]
assert job and job["id"] == jid, job
act = ok(*T("get_ai_activity", {"project_id": pid}))
assert act["jobs_running"][0]["model"] == "qwen3-14b" and act["jobs_running"][0]["claimed_by"] == "RegAI", act["jobs_running"]
ok(*T("finish_agent_job", {"job_id": jid, "status": "ok", "result": "همهٔ تست‌ها سبز شد"}, A))
act = ok(*T("get_ai_activity", {"project_id": pid}))
assert act["jobs_running"] == [] and act["jobs_scheduled"][0]["last_status"] == "ok"
# ---- permission to run: reserved for one AI, or any AI first come ----
t_any = ok(*T("create_task", {"project_id": pid, "title": "تهیهٔ گزارش ماهانه"}))["task_id"]
t_gem = ok(*T("create_task", {"project_id": pid, "title": "خلاصهٔ کاتالوگ‌ها"}))["task_id"]
t_none = ok(*T("create_task", {"project_id": pid, "title": "کار بدون مجوز"}))["task_id"]
# v2 grants any by default; an explicit none remains authoritative.
ok(*T("set_ai_permission", {"task_id": t_none, "mode": "none"}))
s, d = T("set_ai_permission", {"task_id": t_any, "mode": "any"}, A); assert s == 403, (s, d)
s, d = T("set_ai_permission", {"task_id": t_gem, "mode": "agent", "agent": "NoSuchAI"}); assert s == 404, (s, d)
ok(*T("set_ai_permission", {"task_id": t_any, "mode": "any"}))
ok(*T("set_ai_permission", {"task_id": t_gem, "mode": "agent", "agent": "RegGemini"}))
mine = [t["id"] for t in ok(*T("get_my_tasks", {}, A))["tasks"]]
assert t_any in mine and t_gem not in mine and t_none not in mine, mine
ours = {t_any, t_gem, t_none}  # TaskMAN's own AI tasks (reply drafts, revision diffs …) are listed too
gm = [t for t in ok(*T("get_my_tasks", {"project_id": pid}, G))["tasks"] if t["id"] in ours]
assert [t["id"] for t in gm][:2] == [t_gem, t_any] and gm[0]["permit"] == "only_you", gm
assert t_any in [t["id"] for t in ok(*T("get_pending_work", {}, G))["permitted_tasks"]]
s, d = T("claim_task", {"task_id": t_gem}, A); assert s == 409 and "RegGemini" in d["error"], (s, d)
s, d = T("complete_task", {"task_id": t_gem, "result": "انجام شد توسط مدل دیگر"}, A); assert s == 409, (s, d)
ok(*T("claim_task", {"task_id": t_any, "model": "claude-sonnet-5-5"}, A))
assert t_any not in [t["id"] for t in ok(*T("get_my_tasks", {}, G))["tasks"]]  # first come: taken
s, d = T("claim_task", {"task_id": t_any}, G); assert s == 409, (s, d)
q = [x for x in ok(*T("get_ai_activity", {"project_id": pid}))["queued"] if x["task_id"] in ours]
assert [x["task_id"] for x in q] == [t_gem] and q[0]["for"] == "RegGemini", q
pm = ok(*T("get_ai_suggestion", {"task_id": t_gem}))["permit"]
assert pm["mode"] == "agent" and pm["agent"] == "RegGemini" and pm["source"] == "user", pm
ok(*T("set_ai_permission", {"task_id": t_gem, "mode": "none"}))
assert [t for t in ok(*T("get_my_tasks", {}, G))["tasks"] if t["id"] in ours] == []
print("REGISTRY+AI OK")
