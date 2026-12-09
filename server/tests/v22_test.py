"""2.2: memory engine (dedupe, replace, topics, ranked recall, auto-recall), compact context, get_file_content,
company bank + parties, document register sync, design paradigm, voice commands, MCP blocks."""
import base64, hashlib, io, json, os, struct, urllib.request, urllib.error, uuid, zlib, time
B = os.environ.get('B', 'http://127.0.0.1:8080')

def req(method, path, body=None, token=None, raw=None, ctype=None):
    data = raw if raw is not None else (json.dumps(body).encode() if body is not None else None)
    h = {'Content-Type': ctype or 'application/json'}
    if token: h['Authorization'] = 'Bearer ' + token
    r = urllib.request.Request(B + path, data, h, method=method)
    try:
        with urllib.request.urlopen(r, timeout=60) as x: d = x.read(); st = x.status
    except urllib.error.HTTPError as e: d = e.read(); st = e.code
    try: return st, json.loads(d)
    except Exception: return st, d

def ok(r):
    assert r[0] == 200, r
    return r[1]

U = ok(req('POST', '/api/login', {'username': 'yaghoob', 'password': 'secret123'}))['token']
T = lambda n, b=None, t=None: req('POST', '/api/tools/' + n, b or {}, t or U)
pid = ok(T('create_project', {'name': 'آزمون ۲.۲ حافظه', 'code': 'V22'}))['project_id']
ag = ok(req('POST', '/api/agents', {'name': 'V22-AI', 'kind': 'gpt', 'scopes': ['read', 'write'], 'project_ids': None}, U))
A = ag['token']

# ---- memory: dedupe, number update replaces, topic slot, conflicts
m1 = ok(T('remember', {'project_id': pid, 'kind': 'decision', 'content': 'ارتفاع پایه‌های سازه پنل ۱.۲ متر تعیین شد.'}))
assert m1['action'] == 'created' and m1['state'] == 'confirmed'
m2 = ok(T('remember', {'project_id': pid, 'kind': 'decision', 'content': 'ارتفاع پایه های سازه پنل ۱٫۲ متر تعیین شد'}))
assert m2['action'] == 'duplicate' and m2['memory_id'] == m1['memory_id'], m2
m3 = ok(T('remember', {'project_id': pid, 'kind': 'decision', 'content': 'ارتفاع پایه‌های سازه پنل ۱.۵ متر تعیین شد.'}))
assert m3['action'] == 'replaced' and m3['replaces'] == m1['memory_id'], m3
r = ok(T('recall', {'project_id': pid, 'query': 'ارتفاع پایه سازه چقدر است؟'}))
assert r['memories'][0]['id'] == m3['memory_id'] and all(m['id'] != m1['memory_id'] for m in r['memories']), r
h = ok(T('recall', {'project_id': pid, 'query': 'ارتفاع پایه سازه', 'include_history': True}))
assert any(m['id'] == m1['memory_id'] for m in h['memories'])
t1 = ok(T('remember', {'project_id': pid, 'kind': 'fact', 'topic': 'client.contact', 'content': 'رابط کارفرما آقای احمدی است.'}))
t2 = ok(T('remember', {'project_id': pid, 'kind': 'fact', 'topic': 'client.contact', 'content': 'رابط جدید کارفرما خانم کریمی است.'}))
assert t2['replaces'] == t1['memory_id']
c = ok(T('remember', {'project_id': pid, 'kind': 'decision', 'content': 'ارتفاع پایه‌های سازه پنل برای زمین شیب‌دار جداگانه طراحی شود.'}))
assert c.get('possible_conflicts'), c

# ---- agent memories: proposed but recalled; live confirmation; global preferences come along
pa = ok(T('remember', {'project_id': pid, 'kind': 'fact', 'content': 'کابل‌های DC از نوع سولار ۶ میلی‌متری هستند.'}, A))
assert pa['state'] == 'proposed'
assert T('remember', {'project_id': pid, 'content': 'x', 'state': 'confirmed'}, A)[0] == 403
lc = ok(T('remember', {'project_id': pid, 'kind': 'decision', 'content': 'اینورترها از نوع رشته‌ای ۱۰۰ کیلوواتی انتخاب شدند.', 'user_confirmed': True}, A))
assert lc['state'] == 'confirmed'
g = ok(T('remember', {'kind': 'preference', 'content': 'گزارش‌ها به فارسی و با تاریخ شمسی نوشته شوند.'}))
r = ok(T('recall', {'project_id': pid, 'query': 'کابل DC چه نوعی است'}, A))
assert r['memories'][0]['id'] == pa['memory_id'] and r['memories'][0]['state'] == 'proposed'
assert any(s['id'] == g['memory_id'] for s in r['standing']), r['standing']

# ---- auto-recall on task tools (agent)
tk = ok(T('create_task', {'project_id': pid, 'title': 'بررسی ارتفاع پایه سازه پنل در نقشه'}, A))
assert any(m['id'] == m3['memory_id'] for m in tk.get('related_memories', [])), tk
gt = ok(T('get_task', {'task_id': tk['task_id']}, A))
assert gt.get('related_memories'), gt.keys()

# ---- compact context with focus
ctx = ok(T('get_project_context', {'project_id': pid, 'focus': 'رابط کارفرما'}))
assert ctx['memories'][0]['id'] == t2['memory_id'], ctx['memories'][:2]
assert any(s['id'] == g['memory_id'] for s in ctx['standing_memories'])
full = ok(T('get_project_context', {'project_id': pid, 'detail': 'full'}))
assert 'memories' in full and 'open_tasks' in full

# ---- consolidate (preview by AI, apply by person)
for i in range(2):
    ok(T('remember', {'project_id': pid, 'kind': 'note', 'content': 'جلسه هماهنگی هر شنبه ساعت ۱۰', 'on_duplicate': 'keep_both'}))
cp = ok(T('consolidate_memories', {'project_id': pid}, A))
assert cp['duplicates'] >= 1
assert T('consolidate_memories', {'project_id': pid, 'apply': True}, A)[0] == 403
ap = ok(T('consolidate_memories', {'project_id': pid, 'apply': True}))
assert ap['removed'] >= 1 and ok(T('consolidate_memories', {'project_id': pid}))['duplicates'] == 0

# ---- search uses ranked memories; ask_project includes proposed (marked)
s = ok(T('search', {'query': 'کابل سولار', 'project_id': pid, 'types': ['memories']}))
assert s['memories'] and s['memories'][0]['id'] == pa['memory_id']

# ---- get_file_content: text, image block over MCP, bytes pieces
def upload(name, data, path=None):
    bnd = 'b' + uuid.uuid4().hex
    parts = [f'--{bnd}\r\nContent-Disposition: form-data; name="project_id"\r\n\r\n{pid}\r\n'.encode(),
             f'--{bnd}\r\nContent-Disposition: form-data; name="path"\r\n\r\n{path or name}\r\n'.encode(),
             f'--{bnd}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode(), data, f'\r\n--{bnd}--\r\n'.encode()]
    return ok(req('POST', '/api/files/upload', raw=b''.join(parts), token=U, ctype='multipart/form-data; boundary=' + bnd))
def png(w=4, h=4):
    raw = b''.join(b'\x00' + b'\xff\x00\x00' * w for _ in range(h))
    chunk = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')
tf = upload('notes.md', ('# یادداشت\n' + 'متن آزمایشی ' * 50).encode())
fc = ok(T('get_file_content', {'file_id': tf['file_id']}, A))
assert 'یادداشت' in fc['content']
img = upload('logo.png', png(), 'workspace-test/logo.png')
mc = ok(req('POST', '/mcp', {'jsonrpc': '2.0', 'id': 7, 'method': 'tools/call', 'params': {'name': 'get_file_content', 'arguments': {'file_id': img['file_id']}}}, A))
blocks = mc['result']['content']
assert any(b['type'] == 'image' and b['mimeType'] == 'image/png' and base64.b64decode(b['data'])[:4] == b'\x89PNG' for b in blocks), blocks
big = os.urandom(300 * 1024)
bf = upload('blob.zip', big)
got = b''; i = 0
while True:
    p = ok(T('get_file_content', {'file_id': bf['file_id'], 'mode': 'bytes', 'chunk_size': 131072, 'chunk_index': i}, A))
    got += base64.b64decode(p['content_base64'])
    if not p['has_more']: break
    i = p['next_chunk_index']
assert hashlib.sha256(got).hexdigest() == p['sha256'] and got == big and p['total_chunks'] == 3

# ---- MCP: compact JSON, _meta for ChatGPT file params, import_attachment refuses local URLs
tl = ok(req('POST', '/mcp', {'jsonrpc': '2.0', 'id': 8, 'method': 'tools/list', 'params': {}}, A))['result']['tools']
ia = [t for t in tl if t['name'] == 'import_attachment'][0]
assert ia['_meta']['openai/fileParams'] == ['file']
st, e = T('import_attachment', {'file': {'download_url': 'http://127.0.0.1/x', 'file_id': 'f1'}, 'project_id': pid}, A)
assert st in (400, 403, 422), (st, e)
st, e = T('import_attachment', {'file': {'download_url': 'https://nonexistent-host-for-taskman-test.invalid/a.pdf'}, 'project_id': pid}, A)
assert st in (422, 502) and 'kind=dns' in str(e) and 'correlation_id=' in str(e), e

# ---- company bank and project parties
co = ok(T('save_company', {'name': 'شرکت مهندسی تاپیک', 'name_en': 'Tapik Engineering', 'logo_base64': base64.b64encode(png()).decode()}))
assert co['created'] and co['company']['has_logo']
dup = ok(T('save_company', {'name': 'تاپیک'}))
assert dup['created'] is False and dup['duplicate_of'] == co['company']['id'], dup
pp = ok(T('get_project_parties', {'project_id': pid}))
assert set(pp['unanswered']) == {'client', 'consultant', 'contractor', 'own', 'supervisor'}
pp = ok(T('set_project_parties', {'project_id': pid, 'parties': {'own': {'company_id': co['company']['id']}, 'client': {'name': 'شرکت برق منطقه‌ای'}, 'supervisor': 'none', 'consultant': 'unknown'}}))
assert pp['unanswered'] == ['contractor'] and len(pp['companies_created']) == 1
lc2 = ok(T('list_companies', {'query': 'تاپیک'}))
assert lc2['companies'][0]['projects'][0]['role'] == 'own'
assert req('GET', '/api/companies/' + co['company']['id'] + '/logo', token=U)[0] == 200
imp = ok(T('import_companies', {}))
assert any(c['already_in_bank'] for c in imp['companies'])

# ---- document register sync (MDL + MDR + memory)
doc = upload('V22-EL-001 Rev 0.pdf', b'%PDF-1.4\n% test\n')
ok(T('set_file_info', {'file_id': doc['file_id'], 'doc_code': 'V22-EL-001', 'doc_title': 'تک‌خطی', 'revision': '0', 'doc_status': 'draft'}))
fact = ok(T('recall', {'project_id': pid, 'query': 'V22-EL-001 تک‌خطی وضعیت'}))['memories']
assert fact and 'V22-EL-001' in fact[0]['content'] and 'پیش‌نویس' in fact[0]['content'], fact
chk = ok(T('check_document_sync', {'project_id': pid}))
assert chk['out_of_sync'] == 0, chk

# ---- design paradigm: AI proposes, person approves
assert ok(T('get_design_paradigm'))['approved'] is None
ok(T('design_paradigm_sources', {}, A))
sp = ok(T('save_design_paradigm', {'sections': {'writing': 'جمله‌های کوتاه، اصطلاحات یکسان.'}}, A))
assert sp['state'] == 'proposed'
assert T('approve_design_paradigm', {}, A)[0] == 403
assert ok(T('approve_design_paradigm', {}))['version'] == 1
assert ok(T('get_design_paradigm'))['approved']['sections']['writing'].startswith('جمله')

# ---- voice commands
vq = ok(T('voice_command', {'text': 'ارتفاع پایه سازه پنل چقدر است؟', 'project_id': pid}, A))
assert vq['intent'] == 'question' and '۱.۵' in vq['reply'], vq
vm = ok(T('voice_command', {'text': 'یادت باشه بازدید سایت پنجشنبه است', 'project_id': pid}, A))
assert vm['intent'] == 'memory'
vt = ok(T('voice_command', {'text': 'ارسال نقشه ارتینگ به مشاور #V22'}, A))
assert vt['intent'] == 'task' and vt['project_id'] == pid, vt
print('V22 OK')
