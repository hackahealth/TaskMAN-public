"""2.3: write-back enforced by the server — checkouts, base_version, damage guard + quarantine, finish/complete guards,
brief/description history and rollback. Run against a fresh database (like the other tests)."""
import json, os, urllib.request, urllib.error
B = os.environ.get('B', 'http://127.0.0.1:8080')

def req(method, path, body=None, token=None):
    r = urllib.request.Request(B + path, json.dumps(body).encode() if body is not None else None,
                               {'Content-Type': 'application/json', **({'Authorization': 'Bearer ' + token} if token else {})}, method=method)
    try:
        with urllib.request.urlopen(r, timeout=60) as x: d = x.read(); st = x.status
    except urllib.error.HTTPError as e: d = e.read(); st = e.code
    try: return st, json.loads(d)
    except Exception: return st, d

def ok(r):
    assert r[0] == 200, r
    return r[1]

def err(r, code):
    assert r[0] == code, r
    return r[1]

U = ok(req('POST', '/api/login', {'username': 'yaghoob', 'password': 'secret123'}))['token']
T = lambda n, b=None, t=None: req('POST', '/api/tools/' + n, b or {}, t or U)
A = ok(req('POST', '/api/agents', {'name': 'ChatGPT', 'kind': 'gpt', 'scopes': ['read', 'write'], 'project_ids': None}, U))['token']
C = ok(req('POST', '/api/agents', {'name': 'Claude', 'kind': 'claude', 'scopes': ['read', 'write'], 'project_ids': None}, U))['token']
pid = ok(T('create_project', {'name': 'آزمون بازنویسی', 'description': 'پروژه آزمایشی برای کنترل ذخیره تغییرات توسط مدل‌ها.'}))['project_id']

GOOD = """## هدف و وضعیت
نرم‌افزار اکانتینگ و مدیریت مصرف کاربران روی روتر میکروتیک با اتصال به اکتیو دایرکتوری، کنترل کاربران، هات‌اسپات و محدودیت سرعت و حجم.
- مخزن مرجع: github.com/hackahealth/mikrotikaccounting
- سورس خصوصی فقط در گیت‌هاب نگهداری می‌شود.

## تصمیم‌های کلیدی
- احراز هویت کاربران از طریق RADIUS مستقل انجام می‌شود.
- گزارش مصرف روزانه و ماهانه برای هر کاربر ساخته می‌شود.
- نسخه جاری روی سرور شرکت نصب است و نسخه بعدی در شاخه اصلی توسعه پیدا می‌کند.

## کارهای باز
- تطبیق نسخه نصب‌شده با شاخه اصلی و ثبت شماره نسخه.
- تعیین قالب و فونت گزارش‌های رسمی.
- آزمون پذیرش با کاربران واقعی در دو دپارتمان.

## افراد
- طراح و برنامه‌نویس: یعقوب طیبی
"""
SQUEEZED = ("هدف: نرم‌افزارTAPIK Net برایمدیریتخدماتشبکه،RADIUSمستقل،هات‌اسپات/VPNمیکروتیک،ActiveDirectory،گزارشمصرف"
            "وزمان/حجم/سرعت. طراح/برنامه‌نویس درREADMEیعقوبطیبی است. مرجعgithub.com/hackahealth/MikrotikAccounting؛"
            "اختلافنسخه:سوابقTaskMAN۱٫۲۵٫۰،فایلنسخهشاخهmainدرGitHub۱٫۲۲٫۰؛نصبجاریاحرازنشده. کارهایباز:تطبیقنسخهنصب‌شده"
            "باشاخهاصلی،تعیینقالبوفونتگزارش‌هایرسمی،آزمونپذیرشباکاربرانواقعیدردودپارتمان.")

# ---- brief: the user writes a good brief; an AI tries to squeeze it → 422 + quarantine, brief unchanged
b1 = ok(T('update_project_brief', {'project_id': pid, 'brief': GOOD}))
e = err(T('update_project_brief', {'project_id': pid, 'brief': SQUEEZED, 'base_brief_updated_at': b1['brief_updated_at']}, A), 422)
assert 'spaces_removed' in json.dumps(e, ensure_ascii=False), e
# hard problems cannot be overridden
err(T('update_project_brief', {'project_id': pid, 'brief': SQUEEZED, 'base_brief_updated_at': b1['brief_updated_at'],
                               'confirm_restructure': True, 'change_reason': 'کوتاه‌سازی برای خوانایی بیشتر خلاصه'}, A), 422)
ctx = ok(T('get_project_context', {'project_id': pid, 'detail': 'full'}))
assert GOOD.strip() in json.dumps(ctx, ensure_ascii=False).replace('\\n', '\n'), list(ctx)
lw = ok(T('list_writebacks', {'project_id': pid}))
assert len(lw['quarantined']) == 2 and lw['quarantined'][0]['target'] == 'brief', lw
pw = ok(T('get_pending_work', {}))
assert pw['counts']['quarantined_writes'] >= 2, pw['counts']

# flattened structure / big cut: refused, but allowed when the AI confirms with a reason
FLAT = 'هدف: نرم‌افزار اکانتینگ میکروتیک با اکتیو دایرکتوری و هات‌اسپات. ' * 6
e = err(T('update_project_brief', {'project_id': pid, 'brief': FLAT, 'base_brief_updated_at': b1['brief_updated_at']}, A), 422)
assert 'structure_lost' in json.dumps(e) or 'large_deletion' in json.dumps(e), e
ok(T('update_project_brief', {'project_id': pid, 'brief': FLAT, 'base_brief_updated_at': b1['brief_updated_at'],
                              'confirm_restructure': True, 'change_reason': 'کاربر خواست خلاصه در یک بند کوتاه نوشته شود'}, A))
# "rest unchanged" placeholder: refused
cur = ok(T('checkout_document', {'project_id': pid, 'target': 'brief', 'intent': 'افزودن تصمیم جدید'}, A))
assert cur['brief'].strip() == FLAT.strip() and cur['base_version']
PH = GOOD + '\n## تصمیم جدید\n- مورد تازه\n\n(بقیه موارد بدون تغییر)'
e = err(T('update_project_brief', {'project_id': pid, 'brief': PH.replace(GOOD, '## هدف\nمتن کوتاه شده\n## افراد\n- یعقوب\n'),
                                   'base_brief_updated_at': cur['base_version']}, A), 422)
assert 'placeholder' in json.dumps(e), e

# ---- checkout of the brief: every answer reminds, finish is refused until the brief is saved
r = ok(T('get_project_context', {'project_id': pid}, A))
assert r.get('writeback_required') and r['writeback_required']['items'][0]['target'] == 'brief', r.keys()
run = ok(T('start_work_run', {'project_id': pid, 'goal': 'به‌روزرسانی خلاصه پروژه', 'model': 'gpt-5'}, A))
err(T('finish_work_run', {'run_id': run['run_id'], 'report': 'خلاصه پروژه اصلاح شد و تصمیم جدید افزوده شد.'}, A), 409)
ok(T('update_project_brief', {'project_id': pid, 'brief': GOOD + '\n## تصمیم جدید\n- گزارش هفتگی هم ساخته شود.\n',
                              'base_brief_updated_at': cur['base_version']}, A))
r = ok(T('get_project_context', {'project_id': pid}, A))
assert 'writeback_required' not in r
ok(T('finish_work_run', {'run_id': run['run_id'], 'report': 'خلاصه پروژه اصلاح شد و تصمیم جدید افزوده شد.'}, A))

# ---- the ChatGPT case: report says the document was fixed, nothing was saved → refused
run2 = ok(T('start_work_run', {'project_id': pid, 'goal': 'اصلاح سند مشخصات', 'model': 'gpt-5'}, A))
e = err(T('finish_work_run', {'run_id': run2['run_id'], 'report': 'سند مشخصات فنی را اصلاح کردم و نسخه اصلاح‌شده آماده است.'}, A), 409)
assert 'saved nothing' in json.dumps(e), e
# blocked/failed runs and explicit "nothing to save" pass
ok(T('finish_work_run', {'run_id': run2['run_id'], 'report': 'سند مشخصات فنی را اصلاح کردم؛ متن در گفتگو به کاربر داده شد.',
                         'no_writeback_reason': 'کاربر خواست متن فقط در گفتگو نمایش داده شود'}, A))

# ---- files: base_version required for AIs over an existing file; checkout via lock; unlock needs a save or a reason
DOC = GOOD.replace('## هدف و وضعیت', '# مشخصات فنی\n## هدف و وضعیت')
f1 = ok(T('write_file', {'project_id': pid, 'path': 'docs/spec.md', 'content': DOC, 'message': 'نسخه اول'}, C))
assert f1['version'] == 1
e = err(T('write_file', {'project_id': pid, 'path': 'docs/spec.md', 'content': DOC + '\n- بند تازه\n'}, A), 428)
assert 'base_version' in json.dumps(e)
f2 = ok(T('write_file', {'project_id': pid, 'path': 'docs/spec.md', 'content': DOC + '\n- بند تازه\n', 'base_version': 1, 'message': 'بند تازه'}, A))
assert f2['version'] == 2
# stale base → 409
err(T('write_file', {'project_id': pid, 'path': 'docs/spec.md', 'content': DOC + '\n- بند دیگر\n', 'base_version': 1}, C), 409)
# damaging file write (spaces removed) → 422, file unchanged
err(T('write_file', {'project_id': pid, 'path': 'docs/spec.md', 'content': SQUEEZED, 'base_version': 2}, A), 422)
h = ok(T('file_history', {'project_id': pid, 'path': 'docs/spec.md'}))
assert len(h['versions']) == 2
# lock = checkout; unlock without a save is refused unless a reason is given
lk = ok(T('lock_file', {'project_id': pid, 'path': 'docs/spec.md', 'intent': 'اصلاح جدول'}, A))
assert lk['checkout_id'] and lk['base_version'] == 2
err(T('unlock_file', {'project_id': pid, 'path': 'docs/spec.md'}, A), 409)
ok(T('unlock_file', {'project_id': pid, 'path': 'docs/spec.md', 'no_change_reason': 'جدول نیازی به اصلاح نداشت'}, A))
# checkout_document returns the text; write without base_version is accepted while the checkout holds; it closes the checkout
co = ok(T('checkout_document', {'project_id': pid, 'path': 'docs/spec.md', 'intent': 'افزودن بند'}, A))
assert co['base_version'] == 2 and co['content'].startswith('# مشخصات فنی'), co
tk = ok(T('create_task', {'project_id': pid, 'title': 'اصلاح سند مشخصات فنی'}, U))
ok(T('claim_task', {'task_id': tk['task_id']}, A))
err(T('complete_task', {'task_id': tk['task_id'], 'result': 'سند مشخصات فنی اصلاح شد و بند جدید اضافه شد.'}, A), 409)
ok(T('write_file', {'project_id': pid, 'path': 'docs/spec.md', 'content': co['content'] + '\n- بند سوم\n', 'message': 'بند سوم'}, A))
assert 'writeback_required' not in ok(T('list_tasks', {'project_id': pid}, A))
ok(T('complete_task', {'task_id': tk['task_id'], 'result': 'سند مشخصات فنی اصلاح شد و بند جدید اضافه شد.'}, A))
# csv/json are not checked for spacing
ok(T('write_file', {'project_id': pid, 'path': 'data/a.csv', 'content': 'a,b\n1,2\n'}, A))
ok(T('write_file', {'project_id': pid, 'path': 'data/a.csv', 'content': 'a,b\n1,3\n', 'base_version': 1}, A))

# ---- expired checkout → missed write-back, listed for the user
co = ok(T('checkout_document', {'project_id': pid, 'target': 'description', 'intent': 'اصلاح توضیح', 'minutes': 5}, A))
import subprocess
subprocess.run(['mysql', '-h', '127.0.0.1', '-utm', '-ptmpass', os.environ.get('TASKMAN_TEST_DB', 'tm'), '-e', f"UPDATE edit_checkouts SET expires_at = 1 WHERE id = {co['checkout_id']}"], check=True)
lw = ok(T('list_writebacks', {'project_id': pid}))
assert any(m['id'] == co['checkout_id'] for m in lw['missed']), lw
assert ok(T('get_pending_work', {}))['counts']['missed_writebacks'] >= 1
hist = ok(T('get_history', {'project_id': pid, 'limit': 100}))['history']
assert any(x['action'] == 'writeback_missed' for x in hist)

# ---- description: versioned, guarded, restorable
D2 = 'پروژه آزمایشی برای کنترل ذخیره تغییرات توسط مدل‌ها، با تمرکز بر حافظه مشترک و نسخه‌بندی اسناد.'
ok(T('update_project', {'project_id': pid, 'description': D2}, A))
err(T('update_project', {'project_id': pid, 'description': 'پروژهآزمایشیبرایکنترلذخیرهتغییراتتوسطمدل‌ها،باتمرکزبرحافظهمشترکونسخه‌بندیاسنادوگزارش‌ها.' * 2}, A), 422)
dh = ok(T('project_text_history', {'project_id': pid, 'field': 'description'}))
assert len(dh['versions']) == 2 and dh['versions'][1]['author'] == '(before 2.3)', dh
# brief history flags the damaged version; restore it
bh = ok(T('project_text_history', {'project_id': pid}))
flat = [v for v in bh['versions'] if v['suspect']]
assert flat, bh
good_v = [v for v in bh['versions'] if v['author'] == 'yaghoob'][0]
ok(T('restore_project_text', {'project_id': pid, 'version_id': good_v['version_id']}))
assert ok(T('checkout_document', {'project_id': pid, 'target': 'brief'}, C))['brief'].strip() == GOOD.strip()
ok(T('release_checkout', {'project_id': pid, 'target': 'brief', 'reason': 'فقط برای آزمون خوانده شد'}, C))

# ---- quarantine: AIs cannot accept; the user can
q = ok(T('list_writebacks', {'project_id': pid}))['quarantined']
err(T('resolve_quarantine', {'quarantine_id': q[0]['id'], 'decision': 'accept'}, A), 403)
ok(T('resolve_quarantine', {'quarantine_id': q[-1]['id'], 'decision': 'discard'}))
print('v23 write-back: OK')
