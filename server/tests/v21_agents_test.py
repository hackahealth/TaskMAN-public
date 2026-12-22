"""2.1: TaskMAN as reliable shared memory between AI models.

Implicit work runs (single writes without start_work_run) never show up as unfinished work, whoami / get_agent_guide
say which server and schema are running, create_task / create_subtasks refuse near-identical open tasks, and
get_pending_work / get_project_context answer with bounded pages plus totals.
"""
import http.client
import json
import os
import subprocess
import time
import urllib.parse
import uuid

BASE = urllib.parse.urlparse(os.environ.get('B', 'http://127.0.0.1:8080'))
HERE = os.path.dirname(os.path.abspath(__file__))


def request(method, path, body=None, token=None):
    conn = http.client.HTTPConnection(BASE.hostname, BASE.port, timeout=90)
    headers = {}
    if token:
        headers['Authorization'] = 'Bearer ' + token
    if body is not None:
        body = json.dumps(body).encode()
        headers['Content-Type'] = 'application/json'
    conn.request(method, path, body, headers)
    r = conn.getresponse()
    raw = r.read()
    conn.close()
    try:
        return r.status, json.loads(raw), len(raw)
    except Exception:
        return r.status, raw, len(raw)


def ok(res):
    status, data, _ = res
    assert status == 200, (status, data)
    return data


def tool(name, body=None, token=None):
    return ok(request('POST', '/api/tools/' + name, body or {}, token or USER))


def size(name, body, token):
    status, data, n = request('POST', '/api/tools/' + name, body, token)
    assert status == 200, (status, data)
    return data, n


# ---- direct SQL (only to move a lease into the past / insert a 2.0-style row), credentials from server/config.php
DB = json.loads(subprocess.run(['php', '-r', '$c = require $argv[1]; echo json_encode($c["db"]);',
                                os.path.join(HERE, '..', 'config.php')], capture_output=True, text=True, check=True).stdout)
DSN = dict(p.split('=', 1) for p in DB['dsn'].split(':', 1)[1].split(';') if '=' in p)


def sql(q):
    out = subprocess.run(['mysql', '-h', DSN.get('host', '127.0.0.1'), '-u' + DB['user'], '-p' + DB['pass'], DSN['dbname'],
                          '-N', '-B', '-e', q], capture_output=True, text=True)
    assert out.returncode == 0, out.stderr
    return out.stdout.strip()


USER = ok(request('POST', '/api/login', {'username': 'yaghoob', 'password': 'secret123'}))['token']
pid = tool('create_project', {'name': 'V21 shared memory'})['project_id']
pid2 = tool('create_project', {'name': 'V21 other project'})['project_id']
AG = ok(request('POST', '/api/agents', {'name': 'V21-Claude', 'kind': 'claude', 'scopes': ['read', 'write']}, USER))
A = AG['token']
owner = sql("SELECT id FROM users WHERE username='yaghoob'")

# ---------------------------------------------------------------- 2. whoami / guide: server block
me = tool('whoami', token=A)
srv = me['server']
assert set(srv) == {'server_version', 'app_version', 'schema', 'schema_installed', 'php'}, srv
assert isinstance(srv['schema'], int) and srv['schema'] >= 16, srv
assert srv['schema_installed'] == int(sql("SELECT v FROM meta WHERE k='schema_version'")), srv
assert srv['php'].count('.') >= 2, srv
vfile = os.path.join(HERE, '..', 'public', 'downloads', 'version.json')
if os.path.exists(vfile):
    assert srv['app_version'] and srv['app_version'].startswith(json.load(open(vfile))['version']), srv
else:
    assert srv['app_version'] is None, srv
assert tool('whoami')['server'] == srv  # people get it too
guide = tool('get_agent_guide', token=A)
assert guide['server'] == srv
for needle in ('get_doc_rules', 'duplicate_of', 'allow_duplicate', 'recorded automatically', 'workspace'):
    assert needle in guide['guide'], needle
assert len(guide['guide']) < 11700, len(guide['guide'])  # 2.0 guide was 9.8k chars; 2.3 write-back rule adds ~0.4k
print('whoami/guide server block OK', srv)

# ---------------------------------------------------------------- 1. implicit runs
t1 = tool('create_task', {'project_id': pid, 'title': 'ثبت اولیه تسک عامل'}, A)
assert t1['created'] is True, t1


def runs(p=pid):
    return tool('list_work_runs', {'project_id': p, 'limit': 100})['runs']


imp = [r for r in runs() if r['implicit']]
assert len(imp) == 1 and imp[0]['effective_status'] == 'running' and imp[0]['goal'] == 'create_task', imp
imp_id = imp[0]['id']
assert sql(f"SELECT implicit FROM agent_runs WHERE id='{imp_id}'") == '1'
tool('update_task', {'task_id': t1['task_id'], 'description': 'توضیح'}, A)  # same implicit run
assert [r['id'] for r in runs() if r['implicit']] == [imp_id]
def unfinished():
    p = tool('get_pending_work', {'limit': 100}, A)
    return [r for r in p['unfinished_runs'] if r['project_id'] in (pid, pid2)]


assert unfinished() == []

# an explicit run takes over: the implicit run is completed with its automatic report
ex = tool('start_work_run', {'project_id': pid, 'goal': 'بازبینی کامل نقشه‌ها', 'model': 'claude-opus-5-5'}, A)['run_id']
row = {r['id']: r for r in runs()}[imp_id]
assert row['status'] == 'completed' and row['effective_status'] == 'completed', row
assert row['report'].startswith('ثبت خودکار: 2 عمل') and 'create_task' in row['report'] and 'update_task' in row['report'], row['report']
# writes now go to the explicit run, and it is unfinished work
tool('create_task', {'project_id': pid, 'title': 'تسک داخل اجرای صریح'}, A)
assert not [r for r in runs() if r['implicit'] and r['status'] == 'running']
u = unfinished()
assert [r['id'] for r in u] == [ex], u
assert 'events' not in u[0]
tool('finish_work_run', {'run_id': ex, 'report': 'بازبینی تمام شد و دو تسک ثبت شد.'}, A)

# an expired implicit run is completed (lazily in list, stored by expire), an expired explicit run is interrupted
tool('create_task', {'project_id': pid, 'title': 'تسک تکی بعدی'}, A)
imp2 = [r for r in runs() if r['implicit'] and r['status'] == 'running'][0]['id']
ex2 = tool('start_work_run', {'project_id': pid2, 'goal': 'کار چندمرحله‌ای', 'model': 'claude-opus-5-5'}, A)['run_id']
sql(f"UPDATE agent_runs SET lease_until=1000 WHERE id IN ('{imp2}','{ex2}')")
row = {r['id']: r for r in runs()}[imp2]
assert row['status'] == 'running' and row['effective_status'] == 'completed', row
assert row['report'] == 'ثبت خودکار: 1 عمل (create_task)', row['report']
row2 = {r['id']: r for r in runs(pid2)}[ex2]
assert row2['effective_status'] == 'interrupted', row2
assert [r['id'] for r in unfinished()] == [ex2]
# expire() runs on the next start_work_run and stores both outcomes
ex3 = tool('start_work_run', {'project_id': pid, 'goal': 'اجرای سوم', 'model': 'claude-opus-5-5'}, A)['run_id']
assert sql(f"SELECT CONCAT(status,'|',implicit) FROM agent_runs WHERE id='{imp2}'") == 'completed|1'
assert sql(f"SELECT report FROM agent_runs WHERE id='{imp2}'") == 'ثبت خودکار: 1 عمل (create_task)'
assert sql(f"SELECT status FROM agent_runs WHERE id='{ex2}'") == 'interrupted'
tool('finish_work_run', {'run_id': ex3, 'report': 'اجرای سوم بدون تغییر بسته شد.'}, A)

# 2.0 rows without the flag: goal = a tool name, no model, no report, no checkpoint → implicit (heuristic)
agent_id = AG['agent_id']
legacy, legacy_cp, legacy_goal = (str(uuid.uuid4()) for _ in range(3))
for rid, goal in ((legacy, 'update_task'), (legacy_cp, 'upload_chunk'), (legacy_goal, 'مستندسازی پروژه')):
    sql("INSERT INTO agent_runs (id,user_id,project_id,agent_id,goal,status,started_at,updated_at,finished_at,lease_until) "
        f"VALUES ('{rid}',{owner},'{pid}',{agent_id},'{goal}','interrupted',1000,2000,2000,1500)")
sql(f"INSERT INTO run_events (run_id,actor_id,tool,details,created_at) VALUES ('{legacy}',{agent_id},'update_task','{{}}',1100),"
    f"('{legacy}',{agent_id},'update_task','{{}}',1200),('{legacy_cp}',{agent_id},'checkpoint','نیمه کاره',1100)")
by = {r['id']: r for r in runs()}
assert by[legacy]['implicit'] and by[legacy]['effective_status'] == 'completed', by[legacy]
assert by[legacy]['report'] == 'ثبت خودکار: 2 عمل (update_task×2)', by[legacy]['report']
assert not by[legacy_cp]['implicit'] and by[legacy_cp]['effective_status'] == 'interrupted'
assert not by[legacy_goal]['implicit'] and by[legacy_goal]['effective_status'] == 'interrupted'
ids = [r['id'] for r in unfinished()]
assert legacy not in ids and legacy_cp in ids and legacy_goal in ids, ids
tool('start_work_run', {'project_id': pid, 'goal': 'اجرای چهارم', 'model': 'claude-opus-5-5'}, A)  # expire() stores it
assert sql(f"SELECT CONCAT(status,'|',implicit) FROM agent_runs WHERE id='{legacy}'") == 'completed|1'
assert sql(f"SELECT status FROM agent_runs WHERE id='{legacy_cp}'") == 'interrupted'
print('implicit work runs OK')

# ---------------------------------------------------------------- 3. duplicate tasks
base = tool('create_task', {'project_id': pid, 'title': 'بررسی نقشه‌های برق'})
assert base['created'] is True
for variant in ('بررسي نقشه هاي برق', 'بررسی نقشه‌های برق!', '  بررسی   نقشه‌های برق  ', 'بررسی نقشه‌های برق فاز'):
    d = tool('create_task', {'project_id': pid, 'title': variant}, A)
    assert d['created'] is False and d['duplicate_of'] == base['task_id'], (variant, d)
    assert d['title'] == 'بررسی نقشه‌های برق' and d['status'] == 'todo' and d['hint'], d
d = tool('create_task', {'project_id': pid, 'title': 'بررسی نقشه‌های برق'})  # a person gets the same answer
assert d['created'] is False and d['duplicate_of'] == base['task_id'], d
assert tool('create_task', {'project_id': pid, 'title': 'بررسی نقشه‌های برق و تهیه گزارش نهایی'}, A)['created'] is True
assert tool('create_task', {'project_id': pid2, 'title': 'بررسی نقشه‌های برق'}, A)['created'] is True  # other project
forced = tool('create_task', {'project_id': pid, 'title': 'بررسی نقشه‌های برق', 'allow_duplicate': True})
assert forced['created'] is True and forced['task_id'] != base['task_id']
n = tool('create_task', {'project_id': pid, 'title': 'تهیه گزارش ۳'})
assert tool('create_task', {'project_id': pid, 'title': 'تهیه گزارش 3'}, A)['duplicate_of'] == n['task_id']
e = tool('create_task', {'project_id': pid, 'title': 'Review SLD'})
assert tool('create_task', {'project_id': pid, 'title': 'review sld.'}, A)['duplicate_of'] == e['task_id']
k = tool('create_task', {'project_id': pid, 'title': 'كنترل كيفيت'})
assert tool('create_task', {'project_id': pid, 'title': 'کنترل کیفیت'}, A)['duplicate_of'] == k['task_id']
# a finished task is not a duplicate
tool('update_task', {'task_id': e['task_id'], 'status': 'done'})
assert tool('create_task', {'project_id': pid, 'title': 'Review SLD'}, A)['created'] is True
# inbox scope (no project)
tag = uuid.uuid4().hex[:8]
i1 = tool('create_task', {'title': f'تماس با آقای رضایی درباره قرارداد {tag}'})
assert tool('create_task', {'title': f'تماس با آقاي رضايي درباره قرارداد {tag}'})['duplicate_of'] == i1['task_id']
# create_subtasks: per-item check against open tasks of the project
parent = tool('create_task', {'project_id': pid, 'title': 'درخواست کارفرما برای بسته مدارک'})
sub = tool('create_subtasks', {'parent_id': parent['task_id'], 'subtasks': [
    {'title': 'بررسي نقشه‌هاي برق'}, {'title': 'ارسال بسته مدارک یکتا'}, {'title': 'تهیه گزارش ۳', 'allow_duplicate': True}]}, A)
assert len(sub['task_ids']) == 2, sub
assert len(sub['skipped_duplicates']) == 1 and sub['skipped_duplicates'][0]['duplicate_of'] == base['task_id'], sub
assert sub['skipped_duplicates'][0]['status'] == 'todo'
# sync push (the app's offline path) is never blocked
sid = str(uuid.uuid4())
r = ok(request('POST', '/api/sync', {'tasks': [{'id': sid, 'project_id': pid, 'title': 'بررسی نقشه‌های برق',
                                                  'created_at': 1000, 'updated_at': int(time.time() * 1000)}]}, USER))
assert sql(f"SELECT COUNT(*) FROM tasks WHERE id='{sid}'") == '1', r
# the schema advertises the flag
tl = ok(request('POST', '/mcp', {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'}, A))['result']['tools']
props = {t['name']: t['inputSchema']['properties'] for t in tl}
assert 'allow_duplicate' in props['create_task'] and 'allow_duplicate' in props['create_subtasks']
print('duplicate tasks OK')

# ---------------------------------------------------------------- 4. bounded pending work + project context
long_text = 'شرح طولانی تماس و درخواست‌ها. ' * 60
for i in range(25):
    tool('create_task', {'title': f'پیام ورودی شماره {i} درباره موضوع {uuid.uuid4().hex[:6]}', 'description': long_text})
pend, n_small = size('get_pending_work', {}, USER)
assert pend['limit'] == 10 and len(pend['inbox']) == 10, len(pend['inbox'])
assert pend['counts']['inbox'] >= 26 and pend['has_more']['inbox'] is True, pend['counts']
assert all(len(t['description'] or '') <= 301 for t in pend['inbox'])
assert any(t.get('truncated') for t in pend['inbox'])
assert set(pend['has_more']) == set(pend['counts'])
pend_all, n_big = size('get_pending_work', {'limit': 100}, USER)
assert len(pend_all['inbox']) == pend_all['counts']['inbox'] and pend_all['has_more']['inbox'] is False
assert size('get_pending_work', {'limit': 5000}, USER)[0]['limit'] == 100
print(f'pending work OK: default {n_small} bytes, limit=100 {n_big} bytes')

for i in range(55):
    tool('write_file', {'project_id': pid, 'path': f'docs/note-{i:02d}.md', 'content': f'متن {i}'})
tool('write_file', {'project_id': pid, 'path': '_workspace/gen.md', 'content': 'helper'})
for i in range(35):
    tool('remember', {'project_id': pid, 'content': f'تصمیم شماره {i}: ولتاژ {i} کیلوولت', 'kind': 'fact'})
ctx, n_ctx = size('get_project_context', {'project_id': pid}, A)
fc, fp = ctx['file_counts'], ctx['file_page']
assert fc == {'files': 55, 'planned_without_file': 0}, fc  # official files (workspace / document parts excluded)
assert len(ctx['files']) == 50 and fp['listed'] == 50 and fp['total'] == 56 and fp['workspace'] == 1, fp
assert fp['official'] == 55 and fp['parts'] == 0 and fp['has_more'] is True, fp
assert not [f for f in ctx['files'] if f['path'].startswith('_workspace/')]
assert ctx['files'][0]['path'] == 'docs/note-54.md', ctx['files'][0]  # most recent first
assert len(ctx['memories']) == 30 and ctx['memory_counts'] == {'total': 35, 'listed': 30, 'has_more': True}, ctx['memory_counts']
assert ctx['doc_rules']['rules']['path_template'] and ctx['doc_rules']['labels']['folders']['workspace']
assert ctx['rules_for_ai'] == ('مسیر اسناد را سرور تعیین می‌کند؛ فایل کمکی را در فضای کار بگذار؛ کد مدرک را در نام فایل بیاور؛ '
                              'قبل از ساخت تسک، تسک‌های باز را بخوان.')
more = tool('get_project_context', {'project_id': pid, 'files_limit': 300, 'memories_limit': 100}, A)
assert len(more['files']) == 55 and not more['file_page']['has_more'] and len(more['memories']) == 35
print(f'project context OK: {n_ctx} bytes')
print('V21 AGENTS OK')
