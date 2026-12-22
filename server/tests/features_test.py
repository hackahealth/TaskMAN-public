# Paging, storage report, search normalization, agent reporting rules, brief concurrency, documents, profile, jobs.
import json, os, http.client, urllib.parse
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)
def req(method, path, body=None, tok=None):
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    h = {"Content-Type": "application/json"}
    if tok: h["Authorization"] = "Bearer " + tok
    c.request(method, path, body=json.dumps(body) if body is not None else None, headers=h)
    r = c.getresponse(); d = r.read()
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d
U = req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"})[1]["token"]
s, ag = req("POST", "/api/agents", {"name": "TestAI", "kind": "claude", "scopes": ["read", "write"]}, U); A = ag["token"]
T = lambda name, args, tok=U: req("POST", f"/api/tools/{name}", args, tok)
def ok(s, d): assert s == 200, (s, d); return d

pid = ok(*T("create_project", {"name": "نیروگاه رستاق", "code": "RST7", "client_code": "1008-137", "client_name": "سیمتن",
                               "profile": {"companies": [{"name": "تاپیک", "role": "طراح"}], "people": [{"name": "مهندس نواب", "role": "ناظر"}]}}))["project_id"]
ctx = ok(*T("get_project_context", {"project_id": pid}))
assert ctx["project"]["code"] == "RST7" and ctx["project"]["profile"]["people"][0]["name"] == "مهندس نواب", ctx["project"]

# history paging
for i in range(7): ok(*T("log_activity", {"project_id": pid, "message": f"event {i}"}))
h1 = ok(*T("get_history", {"project_id": pid, "limit": 3}))
assert len(h1["history"]) == 3 and h1["has_more"] and h1["next_offset"] == 3
h2 = ok(*T("get_history", {"project_id": pid, "limit": 3, "offset": 3}))
assert not set(x["id"] for x in h1["history"]) & set(x["id"] for x in h2["history"])

# files paging + documents
for i in range(5): ok(*T("write_file", {"project_id": pid, "path": f"docs/f{i}.md", "content": f"v1 {i}"}))
ok(*T("write_file", {"project_id": pid, "path": "docs/f0.md", "content": "v2"}))
f1 = ok(*T("list_files", {"project_id": pid, "limit": 2}))
assert len(f1["files"]) == 2 and f1["has_more"]
f0 = [f for f in ok(*T("list_files", {"project_id": pid}))["files"] if f["path"] == "docs/f0.md"][0]
ok(*T("set_file_info", {"file_id": f0["id"], "doc_code": "rst7-el-dwg-001", "client_doc_code": "1008-137-22-E-DR-001",
                        "doc_title": "تک‌خطی", "revision": "01", "doc_status": "for_review"}))
s, d = T("set_file_info", {"project_id": pid, "path": "docs/f1.md", "doc_code": "RST7-EL-DWG-001"}); assert s == 409, (s, d)
ok(*T("set_file_info", {"project_id": pid, "path": "docs/f1.md", "category": "letter", "doc_code": "RST7-LTR-001"}))
docs = ok(*T("list_documents", {"project_id": pid}))["documents"]
assert docs[0]["doc_code"] == "RST7-EL-DWG-001" and docs[0]["category"] == "document", docs[0]
assert ok(*T("find_document", {"code": "E-DR-001", "project_id": pid}))["documents"][0]["id"] == f0["id"]
cid = ok(*T("add_document_comment", {"file_id": f0["id"], "body": "سایز کابل اصلاح شود"}))["comment_id"]
ok(*T("set_document_comment_status", {"comment_id": cid, "status": "resolved"}))
det = ok(*T("get_document", {"file_id": f0["id"]}))
assert det["versions"][0]["revision"] == "01" and det["comments"][0]["status"] == "resolved", det

# storage report
rep = ok(*T("storage_report", {"project_id": pid}))["projects"][0]
assert rep["files"] == 5 and rep["old_versions"] == 1 and rep["latest_bytes"] > 0, rep

# search normalization (Arabic ي/ك typed, Persian stored) + projects + history
r = ok(*T("search", {"query": "رستاق"}))
assert any(p["id"] == pid for p in r["projects"]), r
r = ok(*T("search", {"query": "سيمتن"}))  # Arabic yeh
assert any(p["id"] == pid for p in r["projects"]), r
r = ok(*T("search", {"query": "event ۳"}))  # Persian digit
assert r["history"], r

# agent must report a result; structured parts are kept
tid = ok(*T("create_task", {"project_id": pid, "title": "کار تست"}))["task_id"]
s, d = T("complete_task", {"task_id": tid}, A); assert s == 422, (s, d)
ok(*T("complete_task", {"task_id": tid, "result": "انجام شد و تست شد.", "remaining": "هیچ"}, A))
assert "باقی‌مانده" in ok(*T("get_task", {"task_id": tid}))["result"]

# brief concurrency for agents
ok(*T("update_project_brief", {"project_id": pid, "brief": "نسخه اول"}))
s, d = T("update_project_brief", {"project_id": pid, "brief": "بدون پایه"}, A); assert s == 428, (s, d)
base = ok(*T("get_project_context", {"project_id": pid}, A))["brief_updated_at"]
ok(*T("update_project_brief", {"project_id": pid, "brief": "نسخه دوم", "base_brief_updated_at": base}, A))
s, d = T("update_project_brief", {"project_id": pid, "brief": "نسخه قدیمی", "base_brief_updated_at": base}, A); assert s == 409, (s, d)

# sub-task decomposition: dependencies, missing info, duplicates skipped
r = ok(*T("create_subtasks", {"parent_id": tid, "subtasks": [{"title": "پیش‌فاکتور"},
       {"title": "شبیه‌سازی PVsyst", "missing_info": "مشخصات پنل"}, {"title": "ارسال به کارفرما", "depends_on": [0, 1]}]}, A))
assert len(r["task_ids"]) == 3
r2 = ok(*T("create_subtasks", {"parent_id": tid, "subtasks": [{"title": "پیش فاکتور"}, {"title": "کاتالوگ‌ها"}]}, A))
assert len(r2["task_ids"]) == 1 and len(r2["skipped_duplicates"]) == 1, r2
desc = ok(*T("get_task", {"task_id": r["task_ids"][2]}))["description"]
assert "پیش‌نیاز" in desc and "PVsyst" in desc, desc

# scheduled jobs: user creates, runner claims and finishes
s, d = T("save_agent_job", {"kind": "refresh_briefs", "interval_minutes": 30}, A); assert s == 403, (s, d)
jid = ok(*T("save_agent_job", {"name": "خلاصه‌ها", "kind": "refresh_briefs", "project_id": pid, "interval_minutes": 30}))["job_id"]
j = ok(*T("claim_due_job", {}, A))["job"]
assert j and j["id"] == jid and "update_project_brief" in j["instructions"] and pid in j["instructions"], j
assert ok(*T("claim_due_job", {}, A))["job"] is None  # claimed, not handed out twice
# 2.3: a job that says it updated the brief must really have saved it
s, d = T("finish_agent_job", {"job_id": jid, "status": "ok", "result": "خلاصه پروژه به‌روز شد."}, A); assert s == 409, (s, d)
cur = ok(*T("checkout_document", {"project_id": pid, "target": "brief"}, A))
ok(*T("update_project_brief", {"project_id": pid, "brief": "نسخه سوم", "base_brief_updated_at": cur["base_version"]}, A))
ok(*T("finish_agent_job", {"job_id": jid, "status": "ok", "result": "خلاصه پروژه به‌روز شد."}, A))
jobs = [x for x in ok(*T("list_agent_jobs", {}))["jobs"] if x["id"] == jid]
assert jobs[0]["last_status"] == "ok" and jobs[0]["runs"] == 1 and jobs[0]["next_run_at"] > jobs[0]["last_run_at"], jobs
assert ok(*T("claim_due_job", {}, A))["job"] is None  # not due yet
ok(*T("run_agent_job_now", {"job_id": jid}))
assert ok(*T("claim_due_job", {}, A))["job"]["id"] == jid
# project profile through sync: valid JSON text is kept, malformed profile never blocks the batch
import uuid as _uuid
sp1, sp2 = str(_uuid.uuid4()), str(_uuid.uuid4())
ok(*req("POST", "/api/sync", {"projects": [
    {"id": sp1, "name": "sync-profile", "code": "SP1", "profile": json.dumps({"address": "تهران", "junk": 1}), "updated_at": 5000, "created_at": 5000},
    {"id": sp2, "name": "sync-bad", "profile": "{not json", "updated_at": 5000, "created_at": 5000}]}, U))
c1 = ok(*T("get_project_context", {"project_id": sp1}))["project"]
assert c1["code"] == "SP1" and c1["profile"] == {"address": "تهران"}, c1
c2 = ok(*T("get_project_context", {"project_id": sp2}))["project"]
assert c2["name"] == "sync-bad" and c2["profile"] is None, c2

print("FEATURES OK")
