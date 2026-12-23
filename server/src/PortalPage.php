<?php
declare(strict_types=1);

namespace TaskMan;

/** The portal's single web page (Persian, RTL, no external files). It talks only to the portal API next to it. */
final class PortalPage
{
    public static function notFound(): never
    {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>یافت نشد</title>'
            . '<body style="font-family:Tahoma,sans-serif;text-align:center;padding:64px;color:#555">صفحه پیدا نشد. <a href="./">ورود به درگاه</a></body></html>';
        exit;
    }

    public static function render(): never
    {
        $title = htmlspecialchars(PortalAuth::info()['title'], ENT_QUOTES, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'self'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src 'self' data:; "
            . "connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        echo str_replace('{{TITLE}}', $title, self::HTML);
        exit;
    }

    private const HTML = <<<'HTML'
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{TITLE}}</title>
<style>
:root{--bg:#f4f6f9;--card:#fff;--ink:#1c2430;--muted:#667085;--line:#e4e7ec;--accent:#1f5fae;--accent-soft:#e8f0fb;
--good:#16794c;--good-soft:#e3f5ec;--warn:#9a6700;--warn-soft:#fff4d6;--bad:#b42318;--bad-soft:#fde8e7;--info:#5b4bb7;--info-soft:#efecfb}
@media (prefers-color-scheme:dark){:root{--bg:#0f141b;--card:#171e27;--ink:#e6eaf0;--muted:#98a2b3;--line:#2a3340;--accent:#6ea8ff;
--accent-soft:#1b2a40;--good:#5fd39a;--good-soft:#123527;--warn:#f2c14e;--warn-soft:#3a2f12;--bad:#ff8a80;--bad-soft:#3d1b19;--info:#b3a8ff;--info-soft:#251f45}}
*{box-sizing:border-box}html,body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.8 Vazirmatn,"IRANSans",Tahoma,sans-serif}
a{color:var(--accent);text-decoration:none}button,input,select,textarea{font:inherit;color:inherit}
.wrap{max-width:1180px;margin:0 auto;padding:16px}
header.top{background:var(--card);border-bottom:1px solid var(--line)}
header.top .wrap{display:flex;align-items:center;gap:12px;padding-top:10px;padding-bottom:10px}
header.top img{max-height:44px;max-width:140px;object-fit:contain}
.brand b{display:block;font-size:16px}.brand small{color:var(--muted)}
.sp{flex:1}.muted{color:var(--muted)}.small{font-size:12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:16px}
.btn{border:1px solid var(--line);background:var(--card);border-radius:8px;padding:6px 14px;cursor:pointer}
.btn.primary{background:var(--accent);border-color:var(--accent);color:#fff}.btn.link{border:none;background:none;color:var(--accent);padding:4px 6px}
.btn:disabled{opacity:.5;cursor:default}
input,select,textarea{border:1px solid var(--line);background:var(--card);border-radius:8px;padding:7px 10px;width:100%}
textarea{min-height:64px;resize:vertical}label{display:block;margin:10px 0 4px;color:var(--muted)}
.login{max-width:420px;margin:48px auto}.login h1{font-size:20px;margin:0 0 4px}
.tabs{display:flex;gap:4px;border-bottom:1px solid var(--line);margin-bottom:12px;flex-wrap:wrap}
.tabs button{border:none;background:none;padding:8px 14px;cursor:pointer;border-bottom:2px solid transparent;color:var(--muted)}
.tabs button.on{color:var(--accent);border-bottom-color:var(--accent);font-weight:bold}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px}
.proj{cursor:pointer;transition:border-color .15s}.proj:hover{border-color:var(--accent)}.proj img{max-height:36px;max-width:110px;float:left}
table{width:100%;border-collapse:collapse}th,td{text-align:right;padding:8px;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--muted);font-weight:normal;font-size:12px;white-space:nowrap}tr.row{cursor:pointer}tr.row:hover td{background:var(--accent-soft)}
.ltr{direction:ltr;unicode-bidi:embed;display:inline-block}td.ltr{display:table-cell;text-align:right}
.chip{display:inline-block;border-radius:999px;padding:1px 10px;font-size:12px;white-space:nowrap;background:var(--line)}
.s-planned,.s-written{background:var(--line);color:var(--muted)}.s-writing,.s-internal_review{background:var(--info-soft);color:var(--info)}
.s-internal_approved,.s-sent{background:var(--accent-soft);color:var(--accent)}.s-commented,.s-revising,.s-reviewed{background:var(--warn-soft);color:var(--warn)}
.s-rejected{background:var(--bad-soft);color:var(--bad)}.s-approved{background:var(--good-soft);color:var(--good)}
.filters{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px}.filters>*{width:auto;min-width:160px}
.kpis{display:flex;gap:12px;flex-wrap:wrap;margin:8px 0 16px}.kpi{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:8px 16px}
.kpi b{font-size:20px;display:block}
.overlay{position:fixed;inset:0;background:rgba(10,15,25,.45);display:flex;justify-content:flex-start;z-index:10}
.drawer{background:var(--bg);width:min(760px,100%);height:100%;overflow:auto;padding:16px;box-shadow:0 0 24px rgba(0,0,0,.25)}
.drawer h2{margin:0 0 4px;font-size:18px}.kv{display:grid;grid-template-columns:140px 1fr;gap:4px 12px}
.sheet{border:1px solid var(--line);border-radius:10px;padding:12px;margin:10px 0;background:var(--card)}
.reply{background:var(--good-soft);border-radius:8px;padding:6px 10px;margin-top:4px}
.rows td{padding:4px}.rows input,.rows textarea{padding:5px 8px}.err{color:var(--bad);margin:8px 0}.ok{color:var(--good);margin:8px 0}
.scroll{overflow-x:auto}.hide{display:none}
@media (max-width:700px){.kv{grid-template-columns:1fr}.hide-sm{display:none}}
</style>
</head>
<body>
<div id="app"></div>
<script>
(function () {
'use strict';
var S = { session: null, info: null, me: null, project: null, docs: null, tab: 'docs' };
try { S.session = localStorage.getItem('ps'); } catch (e) {}
var app = document.getElementById('app');
function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
function fa(d) { if (!d) return '—'; try { return new Date(d + 'T12:00:00').toLocaleDateString('fa-IR'); } catch (e) { return d; } }
function $(sel, root) { return (root || document).querySelector(sel); }
function api(method, path, body, isForm) {
  var h = {};
  if (S.session) h['Authorization'] = 'Bearer ' + S.session;
  if (body && !isForm) h['Content-Type'] = 'application/json';
  return fetch('api/' + path, { method: method, headers: h, body: body ? (isForm ? body : JSON.stringify(body)) : undefined })
    .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) {
      if (r.status === 401 && path !== 'login' && path !== 'verify' && path !== 'link') { setSession(null); render(); throw new Error(d.error || 'لطفاً وارد شوید.'); }
      if (!r.ok) throw new Error(d.error || 'خطا'); return d; }); });
}
function setSession(t) { S.session = t; try { t ? localStorage.setItem('ps', t) : localStorage.removeItem('ps'); } catch (e) {} }
function stage(s) { return '<span class="chip s-' + esc(s.key) + '">' + esc(s.label) + '</span>'; }
function brandHead(b, name) {
  b = b || {};
  return '<header class="top"><div class="wrap">' + (b.logo ? '<img alt="" src="' + esc(b.logo) + '">' : '') +
    '<div class="brand"><b>' + esc(b.company || S.info.title) + '</b><small>' + esc([b.phone, b.email].filter(Boolean).join(' · ')) + '</small></div>' +
    '<div class="sp"></div>' + (S.me ? '<span class="muted small hide-sm">' + esc(S.me.name) + (S.me.organization ? ' — ' + esc(S.me.organization.name) : '') + '</span>' +
    (S.project ? '<button class="btn link" id="home">پروژه‌ها</button>' : '') +
    '<button class="btn link" id="pw">رمز</button><button class="btn link" id="out">خروج</button>' : '') + '</div></header>';
}
function bindHead() {
  var h = $('#home'); if (h) h.onclick = function () { S.project = null; location.hash = ''; render(); };
  var o = $('#out'); if (o) o.onclick = function () { api('POST', 'logout').finally(function () { setSession(null); S.me = null; S.project = null; render(); }); };
  var p = $('#pw'); if (p) p.onclick = passwordDialog;
}

// ---------------------------------------------------------------- sign in
function loginView() {
  var i = S.info || {};
  app.innerHTML = '<div class="wrap"><div class="card login"><h1>' + esc(i.title || 'درگاه اسناد') + '</h1><div class="muted small">ورود به درگاه اسناد پروژه</div>' +
    '<div class="tabs" style="margin-top:12px"><button class="on" data-t="pw">رمز عبور</button>' + (i.email_codes || i.sms_codes ? '<button data-t="code">کد یک‌بارمصرف</button>' : '') + '</div>' +
    '<div id="lpw"><label>ایمیل</label><input id="em" type="email" dir="ltr" autocomplete="username"><label>رمز عبور</label>' +
    '<input id="pa" type="password" dir="ltr" autocomplete="current-password"><div class="err" id="le"></div><button class="btn primary" id="go">ورود</button></div>' +
    '<div id="lcode" class="hide"><label>ایمیل</label><input id="em2" type="email" dir="ltr"><div style="margin-top:10px;display:flex;gap:8px">' +
    (i.email_codes ? '<button class="btn" id="ce">ارسال کد به ایمیل</button>' : '') + (i.sms_codes ? '<button class="btn" id="cs">ارسال کد پیامکی</button>' : '') +
    '</div><div id="cbox" class="hide"><label>کد ۶ رقمی</label><input id="cd" inputmode="numeric" dir="ltr" maxlength="6">' +
    '<button class="btn primary" style="margin-top:10px" id="vf">ورود</button></div><div class="err" id="le2"></div><div class="ok" id="lo2"></div></div></div></div>';
  app.querySelectorAll('.tabs button').forEach(function (b) { b.onclick = function () {
    app.querySelectorAll('.tabs button').forEach(function (x) { x.classList.toggle('on', x === b); });
    $('#lpw').classList.toggle('hide', b.dataset.t !== 'pw'); $('#lcode').classList.toggle('hide', b.dataset.t !== 'code'); }; });
  function done(d) { setSession(d.session); start(d.must_set_password); }
  $('#go').onclick = function () { $('#le').textContent = ''; api('POST', 'login', { email: $('#em').value, password: $('#pa').value }).then(done)
    .catch(function (e) { $('#le').textContent = e.message; }); };
  $('#pa').onkeydown = function (e) { if (e.key === 'Enter') $('#go').click(); };
  function ask(ch) { $('#le2').textContent = ''; api('POST', 'code', { email: $('#em2').value, channel: ch }).then(function () {
    $('#cbox').classList.remove('hide'); $('#lo2').textContent = ch === 'sms' ? 'کد به تلفن همراه شما فرستاده شد.' : 'کد و پیوند ورود به ایمیل شما فرستاده شد.'; })
    .catch(function (e) { $('#le2').textContent = e.message; }); }
  if ($('#ce')) $('#ce').onclick = function () { ask('email'); };
  if ($('#cs')) $('#cs').onclick = function () { ask('sms'); };
  $('#vf').onclick = function () { api('POST', 'verify', { email: $('#em2').value, code: $('#cd').value }).then(done)
    .catch(function (e) { $('#le2').textContent = e.message; }); };
}
function passwordDialog(first) {
  var o = document.createElement('div'); o.className = 'overlay';
  o.innerHTML = '<div class="drawer" style="height:auto;max-height:100%;margin:auto;border-radius:12px;width:min(420px,100%)"><h2>تعیین رمز عبور</h2>' +
    (first === true ? '<div class="muted small">برای ورودهای بعدی یک رمز تعیین کنید (دست‌کم ۱۰ حرف).</div>' : '') +
    '<label>رمز جدید</label><input id="np" type="password" dir="ltr" autocomplete="new-password"><div class="err" id="pe"></div>' +
    '<button class="btn primary" id="ps">ذخیره</button> <button class="btn" id="pc">بعداً</button></div>';
  document.body.appendChild(o);
  $('#pc', o).onclick = function () { o.remove(); };
  $('#ps', o).onclick = function () { api('POST', 'password', { password: $('#np', o).value }).then(function () { o.remove(); })
    .catch(function (e) { $('#pe', o).textContent = e.message; }); };
}

// ---------------------------------------------------------------- projects
function start(mustSet) {
  api('GET', 'me').then(function (me) {
    S.me = me;
    var m = /#p=([0-9a-f-]{36})/.exec(location.hash);
    if (m && me.projects.some(function (p) { return p.id === m[1]; })) openProject(m[1]);
    else if (me.projects.length === 1) openProject(me.projects[0].id);
    else homeView();
    if (mustSet) passwordDialog(true);
  }).catch(function () { setSession(null); loginView(); });
}
function homeView() {
  S.project = null;
  var me = S.me;
  app.innerHTML = brandHead(null) + '<div class="wrap"><h2 style="font-size:18px">پروژه‌های شما</h2><div class="grid">' +
    (me.projects.length ? me.projects.map(function (p) {
      return '<div class="card proj" data-id="' + esc(p.id) + '">' + (p.brand.logo ? '<img alt="" src="' + esc(p.brand.logo) + '">' : '') +
        '<b>' + esc(p.name) + '</b><div class="muted small">' + esc([p.code, p.client].filter(Boolean).join(' · ')) + '</div>' +
        '<div class="small" style="margin-top:6px">نقش شما: ' + esc(p.role_label) + '</div></div>';
    }).join('') : '<div class="muted">هنوز پروژه‌ای برای شما تعریف نشده است.</div>') + '</div></div>';
  bindHead();
  app.querySelectorAll('.proj').forEach(function (c) { c.onclick = function () { openProject(c.dataset.id); }; });
}
function openProject(id) {
  location.hash = 'p=' + id;
  Promise.all([api('GET', 'projects/' + id), api('GET', 'projects/' + id + '/documents')]).then(function (r) {
    S.project = r[0]; S.docs = r[1]; S.tab = S.tab || 'docs'; projectView();
  }).catch(function (e) { alert(e.message); homeView(); });
}
function has(x) { return (S.project.sections || []).indexOf(x) >= 0; }
function projectView() {
  var p = S.project, c = p.counts;
  if ((S.tab === 'ctr' && !has('contract') && !has('finance')) || (S.tab === 'req' && !has('requests'))) S.tab = 'docs';
  app.innerHTML = brandHead(p.brand) + '<div class="wrap"><div style="display:flex;align-items:baseline;gap:12px;flex-wrap:wrap"><h2 style="font-size:18px;margin:8px 0">' +
    esc(p.name) + '</h2><span class="muted">' + esc([p.code, p.client].filter(Boolean).join(' · ')) + '</span><span class="sp"></span><span class="chip">' + esc(p.role_label) + '</span></div>' +
    '<div class="kpis"><div class="kpi"><b>' + c.documents + '</b><span class="muted small">مدرک</span></div><div class="kpi"><b>' + c.issued +
    '</b><span class="muted small">ارسال‌شده</span></div><div class="kpi"><b>' + c.awaiting_reply + '</b><span class="muted small">کامنت‌شیت در حال بررسی</span></div></div>' +
    '<div class="tabs"><button data-t="docs">فهرست مدارک (MDL)</button><button data-t="tr">ترنسمیتال‌ها</button><button data-t="sh">کامنت‌شیت‌ها</button>' +
    '<button data-t="hist">سوابق (MDR)</button>' + (has('contract') || has('finance') ? '<button data-t="ctr">قرارداد و مالی</button>' : '') +
    (has('requests') ? '<button data-t="req">درخواست سند</button>' : '') + '</div><div id="tab"></div></div>';
  bindHead();
  app.querySelectorAll('.tabs button').forEach(function (b) { b.classList.toggle('on', b.dataset.t === S.tab); b.onclick = function () { S.tab = b.dataset.t; projectView(); }; });
  ({ docs: docsTab, tr: trTab, sh: sheetsTab, hist: histTab, ctr: ctrTab, req: reqTab })[S.tab]();
}
function docsTab() {
  var d = S.docs, lb = d.labels, t = $('#tab');
  var stages = {}; d.documents.forEach(function (x) { stages[x.stage.key] = S.project.stages[x.stage.key]; });
  t.innerHTML = '<div class="filters"><input id="q" placeholder="جستجو: کد، عنوان…"><select id="fd"><option value="">همهٔ دیسیپلین‌ها</option>' +
    d.disciplines.map(function (x) { return '<option>' + esc(x) + '</option>'; }).join('') + '</select><select id="fs"><option value="">همهٔ مراحل</option>' +
    Object.keys(stages).map(function (k) { return '<option value="' + esc(k) + '">' + esc(stages[k]) + '</option>'; }).join('') + '</select></div>' +
    '<div class="card scroll" style="padding:0"><table><thead><tr><th>کد</th><th class="hide-sm">کد کارفرما</th><th>عنوان</th><th class="hide-sm">دیسیپلین</th><th>ریویژن</th>' +
    '<th>وضعیت</th><th class="hide-sm">' + esc(lb.author) + '</th><th class="hide-sm">' + esc(lb.reviewer) + '</th><th class="hide-sm">' + esc(lb.approver) +
    '</th><th class="hide-sm">آخرین ارسال</th></tr></thead><tbody id="tb"></tbody></table></div>';
  function fill() {
    var q = $('#q').value.trim().toLowerCase(), fd = $('#fd').value, fs = $('#fs').value;
    var rows = d.documents.filter(function (x) {
      return (!fd || x.discipline === fd) && (!fs || x.stage.key === fs) &&
        (!q || [x.code, x.client_code, x.title].join(' ').toLowerCase().indexOf(q) >= 0);
    });
    $('#tb').innerHTML = rows.length ? rows.map(function (x) {
      return '<tr class="row" data-id="' + esc(x.id) + '"><td><span class="ltr">' + esc(x.code || '—') + '</span></td><td class="hide-sm"><span class="ltr">' + esc(x.client_code || '') +
        '</span></td><td>' + esc(x.title) + '</td><td class="hide-sm">' + esc(x.discipline || '') + '</td><td><span class="ltr">' + esc(x.revision || '—') + '</span></td><td>' +
        stage(x.stage) + '</td><td class="hide-sm">' + esc(x.signers.author || '') + '</td><td class="hide-sm">' + esc(x.signers.reviewer || '') + '</td><td class="hide-sm">' +
        esc(x.signers.approver || '') + '</td><td class="hide-sm small">' + (x.last_issue ? fa(x.last_issue.date) + (x.last_issue.transmittal ? '<br><span class="ltr muted">' +
        esc(x.last_issue.transmittal) + '</span>' : '') : (x.planned ? '<span class="muted">برنامه: ' + fa(x.planned) + '</span>' : '—')) + '</td></tr>';
    }).join('') : '<tr><td colspan="10" class="muted">مدرکی نیست.</td></tr>';
    app.querySelectorAll('tr.row').forEach(function (r) { r.onclick = function () { openDoc(r.dataset.id); }; });
  }
  ['q', 'fd', 'fs'].forEach(function (id) { $('#' + id).oninput = fill; });
  fill();
}
function download(issueId) {
  api('POST', 'releases/' + issueId + '/link').then(function (r) { window.location.href = r.url; }).catch(function (e) { alert(e.message); });
}
function drawer(html) {
  var o = document.createElement('div'); o.className = 'overlay';
  o.innerHTML = '<div class="drawer"><div style="text-align:left"><button class="btn link" data-close>بستن ✕</button></div>' + html + '</div>';
  o.onclick = function (e) { if (e.target === o || e.target.hasAttribute('data-close')) o.remove(); };
  document.body.appendChild(o);
  return o;
}
function sheetHtml(s, withDoc) {
  return '<div class="sheet"><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><b>' + esc(s.by) + '</b>' + (s.organization ? '<span class="muted">' +
    esc(s.organization) + '</span>' : '') + '<span class="muted small">' + fa(s.date) + ' · ریویژن <span class="ltr">' + esc(s.revision || '—') + '</span></span>' +
    (withDoc ? '<span class="ltr small">' + esc(s.document.code || '') + '</span>' : '') + '<span class="sp"></span>' +
    (s.decision ? '<span class="chip s-commented">کد ' + esc(s.decision.code) + (s.decision.label ? ' — ' + esc(s.decision.label) : '') + '</span>' : '') +
    '<span class="chip ' + (s.answered ? 's-approved' : 's-sent') + '">' + esc(s.status) + '</span></div>' +
    (s.note ? '<div style="margin-top:6px">' + esc(s.note) + '</div>' : '') +
    (s.attachment ? '<div class="small muted">فایل: ' + esc(s.attachment.name) + ' — ' + esc(s.attachment.state || '') + '</div>' : '') +
    (s.items.length ? '<table class="small" style="margin-top:6px"><tr><th>#</th><th>محل</th><th>کامنت</th><th>کد</th></tr>' + s.items.map(function (i) {
      return '<tr><td>' + i.n + '</td><td>' + esc(i.location || '') + '</td><td>' + esc(i.text) + (i.reply ? '<div class="reply"><b>پاسخ' +
        (i.reply_status ? ' (' + esc(i.reply_status) + ')' : '') + ':</b> ' + esc(i.reply) + (i.reply_revision ? ' — ریویژن <span class="ltr">' + esc(i.reply_revision) +
        '</span>' : '') + '</div>' : '') + '</td><td>' + esc(i.code || '') + '</td></tr>';
    }).join('') + '</table>' : '') +
    (s.answered && (s.reply_note || s.reply_by) ? '<div class="reply" style="margin-top:8px">' + (s.reply_note ? esc(s.reply_note) : '') +
      (s.reply_by ? '<div class="small muted">' + esc(s.reply_by) + ' — ' + fa(s.reply_date) + '</div>' : '') + '</div>' : '') + '</div>';
}
function openDoc(id) {
  api('GET', 'documents/' + id).then(function (r) {
    var d = r.document, lb = r.labels;
    var o = drawer('<h2><span class="ltr">' + esc(d.code || '') + '</span> ' + esc(d.title) + '</h2><div style="margin:6px 0">' + stage(d.stage) + '</div>' +
      '<div class="card kv"><span class="muted">کد کارفرما</span><span class="ltr">' + esc(d.client_code || '—') + '</span><span class="muted">دیسیپلین</span><span>' +
      esc(d.discipline || '—') + '</span><span class="muted">ریویژن</span><span class="ltr">' + esc(d.revision || '—') + '</span><span class="muted">' + esc(lb.author) +
      '</span><span>' + esc(d.signers.author || '—') + '</span><span class="muted">' + esc(lb.reviewer) + '</span><span>' + esc(d.signers.reviewer || '—') +
      '</span><span class="muted">' + esc(lb.approver) + '</span><span>' + esc(d.signers.approver || '—') + '</span>' +
      (d.planned ? '<span class="muted">تاریخ برنامه</span><span>' + fa(d.planned) + '</span>' : '') + '</div>' +
      '<h3 style="font-size:15px">ریویژن‌های ارسال‌شده</h3><div class="card" style="padding:0">' + (r.issues.length ? '<table><tr><th>ریویژن</th><th>تاریخ</th><th>ترنسمیتال</th><th></th></tr>' +
      r.issues.map(function (x) { return '<tr><td class="ltr">' + esc(x.revision || '—') + '</td><td>' + fa(x.date) + '</td><td><span class="ltr">' + esc(x.transmittal || '') +
        '</span>' + (x.purpose ? '<div class="muted small">' + esc(x.purpose) + '</div>' : '') + '</td><td><button class="btn" data-dl="' + esc(x.id) + '">دانلود</button>' +
        '<div class="muted small ltr">' + esc(x.file_name) + '</div></td></tr>'; }).join('') + '</table>' : '<div style="padding:12px" class="muted">هنوز ارسال نشده است.</div>') + '</div>' +
      '<h3 style="font-size:15px">کامنت‌شیت‌ها</h3><div id="shs">' + (r.sheets.length ? r.sheets.map(function (s) { return sheetHtml(s, false); }).join('') :
        '<div class="muted">کامنتی ثبت نشده است.</div>') + '</div>' + (r.can_comment ? sheetForm(r) : ''));
    o.querySelectorAll('[data-dl]').forEach(function (b) { b.onclick = function () { download(b.dataset.dl); }; });
    if (r.can_comment) bindSheetForm(o, r, id);
  }).catch(function (e) { alert(e.message); });
}
function sheetForm(r) {
  var codes = r.review_codes || [];
  return '<div class="card" id="sf"><h3 style="font-size:15px;margin-top:0">ثبت کامنت‌شیت برای ریویژن <span class="ltr">' + esc(r.issues[0].revision || '—') + '</span></h3>' +
    '<div class="scroll"><table class="rows"><thead><tr><th>#</th><th>محل (بند/صفحه/شیت)</th><th>کامنت</th><th>کد</th><th></th></tr></thead><tbody id="rw"></tbody></table></div>' +
    '<button class="btn" id="addr">+ ردیف</button>' +
    (codes.length ? '<label>نتیجهٔ بازبینی (کد)</label><select id="dec"><option value="">— بدون تعیین کد —</option>' + codes.map(function (c) {
      return '<option value="' + esc(c.code) + '">' + esc(c.code + ' — ' + c.label) + '</option>'; }).join('') + '</select>' : '') +
    '<label>توضیح کلی</label><textarea id="nt"></textarea><label>یا فایل کامنت‌شیت / مارک‌آپ</label><input type="file" id="fl">' +
    '<div class="muted small">' + (S.project.uploads.types ? 'پسوندهای مجاز: ' + esc(S.project.uploads.types.join('، ')) + ' — ' : '') + 'حداکثر ' +
    S.project.uploads.max_mb + ' مگابایت</div><div class="err" id="se"></div><div class="ok" id="so"></div><button class="btn primary" id="snd">ارسال کامنت‌شیت</button></div>';
}
function bindSheetForm(o, r, id) {
  var tb = $('#rw', o);
  function add() { var n = tb.children.length + 1; var tr = document.createElement('tr');
    tr.innerHTML = '<td>' + n + '</td><td><input class="lc"></td><td><textarea class="tx" rows="2"></textarea></td><td><input class="cd" style="width:70px"></td>' +
      '<td><button class="btn link" title="حذف">✕</button></td>'; tr.querySelector('button').onclick = function () { tr.remove();
      Array.prototype.forEach.call(tb.children, function (x, i) { x.firstChild.textContent = i + 1; }); }; tb.appendChild(tr); }
  add(); $('#addr', o).onclick = add;
  $('#snd', o).onclick = function () {
    var items = Array.prototype.map.call(tb.children, function (tr) { return { location: $('.lc', tr).value, text: $('.tx', tr).value, code: $('.cd', tr).value }; })
      .filter(function (x) { return x.text.trim(); });
    var data = { items: items, decision: $('#dec', o) ? $('#dec', o).value : '', note: $('#nt', o).value, issue_id: r.issues[0].id };
    var f = $('#fl', o).files[0], body = data, form = false;
    if (f) { body = new FormData(); body.append('data', JSON.stringify(data)); body.append('file', f); form = true; }
    $('#snd', o).disabled = true; $('#se', o).textContent = '';
    api('POST', 'documents/' + id + '/sheets', body, form).then(function (x) {
      $('#so', o).textContent = 'کامنت‌شیت ثبت شد' + (x.attachment ? ' — فایل: ' + x.attachment : '') + '.';
      setTimeout(function () { o.remove(); openProject(S.project.id); setTimeout(function () { openDoc(id); }, 400); }, 900);
    }).catch(function (e) { $('#se', o).textContent = e.message; $('#snd', o).disabled = false; });
  };
}
function trTab() {
  api('GET', 'projects/' + S.project.id + '/transmittals').then(function (r) {
    $('#tab').innerHTML = '<div class="card scroll" style="padding:0"><table><tr><th>شماره</th><th>تاریخ</th><th>هدف</th><th>موضوع</th><th>مدارک</th></tr>' +
      (r.transmittals.length ? r.transmittals.map(function (t) { return '<tr class="row" data-id="' + esc(t.id) + '"><td class="ltr">' + esc(t.number) + '</td><td>' + fa(t.date) +
        '</td><td>' + esc(t.purpose) + '</td><td>' + esc(t.subject || '') + '</td><td>' + t.documents + '</td></tr>'; }).join('') :
        '<tr><td colspan="5" class="muted">ترنسمیتالی منتشر نشده است.</td></tr>') + '</table></div>';
    app.querySelectorAll('tr.row').forEach(function (x) { x.onclick = function () { openTr(x.dataset.id); }; });
  });
}
function openTr(id) {
  api('GET', 'transmittals/' + id).then(function (t) {
    var o = drawer('<h2>ترنسمیتال <span class="ltr">' + esc(t.number) + '</span></h2><div class="muted">' + fa(t.date) + ' · ' + esc(t.purpose) + (t.to ? ' · به: ' + esc(t.to) : '') +
      '</div>' + (t.subject ? '<div>موضوع: ' + esc(t.subject) + '</div>' : '') + '<div style="margin:10px 0"><button class="btn" id="prn">برگهٔ ترنسمیتال (چاپ / PDF)</button></div>' +
      '<div class="card scroll" style="padding:0"><table><tr><th>کد</th><th>عنوان</th><th>ریویژن</th><th>' + esc(t.labels.author) + '</th><th></th></tr>' + t.items.map(function (i) {
        return '<tr><td class="ltr">' + esc(i.code || '—') + '</td><td>' + esc(i.title || '') + '</td><td class="ltr">' + esc(i.revision || '—') + '</td><td>' + esc(i.author || '') +
          '</td><td>' + (i.issue_id ? '<button class="btn" data-dl="' + esc(i.issue_id) + '">دانلود</button>' : '') + '</td></tr>'; }).join('') + '</table></div>' +
      (t.note ? '<div class="card">' + esc(t.note) + '</div>' : ''));
    o.querySelectorAll('[data-dl]').forEach(function (b) { b.onclick = function () { download(b.dataset.dl); }; });
    $('#prn', o).onclick = function () { var w = window.open('', '_blank'); api('POST', 'transmittals/' + id + '/link').then(function (r) { w.location.href = r.url; })
      .catch(function (e) { w.close(); alert(e.message); }); };
  });
}
function sheetsTab() {
  api('GET', 'projects/' + S.project.id + '/sheets').then(function (r) {
    $('#tab').innerHTML = r.sheets.length ? r.sheets.map(function (s) { return sheetHtml(s, true); }).join('') : '<div class="card muted">کامنت‌شیتی ثبت نشده است.</div>';
  });
}
function histTab() {
  api('GET', 'projects/' + S.project.id + '/history').then(function (r) {
    $('#tab').innerHTML = '<div class="card scroll" style="padding:0"><table><tr><th>تاریخ</th><th>سند</th><th>ریویژن</th><th>رویداد</th></tr>' + (r.events.length ? r.events.map(function (e) {
      return '<tr><td>' + fa(e.date) + '</td><td><span class="ltr">' + esc(e.document.code || '') + '</span> <span class="muted small">' + esc(e.document.title || '') + '</span></td><td class="ltr">' +
        esc(e.revision || '—') + '</td><td>' + esc(e.text) + '</td></tr>'; }).join('') : '<tr><td colspan="4" class="muted">سابقه‌ای نیست.</td></tr>') + '</table></div>';
  });
}
// ---------------------------------------------------------------- contracts, money, document requests
function num(v) { v = String(v == null ? '' : v); if (!v) return '—'; var neg = v[0] === '-', a = (neg ? v.slice(1) : v).split('.');
  var s = (a[0].replace(/\B(?=(\d{3})+$)/g, ',') + (a[1] ? '.' + a[1] : '')).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); return neg ? '(' + s + ')' : s; }
function plain(v) { return String(v).replace(/[۰-۹]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'.indexOf(d); }).replace(/[٠-٩]/g, function (d) { return '٠١٢٣٤٥٦٧٨٩'.indexOf(d); }).replace(/[,٬،\s]/g, '').replace('٫', '.'); }
function cur(c) { return { IRR: 'ریال', IRT: 'تومان' }[c] || c || ''; }
function tbl(head, rows, empty) { return '<div class="card scroll" style="padding:0"><table><tr>' + head.map(function (h) { return '<th>' + h + '</th>'; }).join('') + '</tr>' +
  (rows.length ? rows.join('') : '<tr><td colspan="' + head.length + '" class="muted">' + empty + '</td></tr>') + '</table></div>'; }
function printPaper(kind, id) { var w = window.open('', '_blank'); api('POST', kind + '/' + id + '/link').then(function (r) { w.location.href = r.url; }).catch(function (e) { w.close(); alert(e.message); }); }
function ctrTab() {
  api('GET', 'projects/' + S.project.id + '/contracts').then(function (r) {
    $('#tab').innerHTML = r.contracts.length ? r.contracts.map(function (c) {
      var f = c.finance, h = '<div class="card"><b><span class="ltr">' + esc(c.number) + '</span> ' + esc(c.title) + '</b> <span class="chip">' + esc(c.status) + '</span>';
      if (c.obligations) h += '<div class="muted small">' + 'امضا: ' + fa(c.signed) + ' · شروع: ' + fa(c.start) + ' · پایان: ' + fa(c.end) + '</div>' + (c.scope ? '<p style="white-space:pre-wrap">' + esc(c.scope) + '</p>' : '');
      if (f) h += '<div class="kpis">' + [['مبلغ قرارداد', f.totals.amount], ['فاکتورشده', f.totals.invoiced], ['پرداخت‌شده', f.totals.received], ['ماندهٔ فاکتورها', f.totals.open_invoices], ['حسن انجام کار', f.totals.retention_held]]
        .map(function (k) { return '<div class="kpi"><b style="font-size:15px">' + num(k[1]) + '</b><span class="muted small">' + k[0] + ' (' + esc(cur(f.currency)) + ')</span></div>'; }).join('') + '</div>';
      h += '</div>';
      if (f) h += '<h3 style="font-size:15px">صورت‌وضعیت‌ها</h3>' + tbl(['شماره', 'تاریخ', 'این دوره', 'خالص', 'وضعیت'], f.statements.map(function (s) {
        return '<tr class="row" data-st="' + esc(s.id) + '"><td class="ltr">' + esc(s.number) + '</td><td>' + fa(s.date) + '</td><td>' + num(s.current) + '</td><td>' + num(s.net) + '</td><td><span class="chip ' +
          (s.waiting ? 's-commented' : 's-sent') + '">' + esc(s.waiting && !r.can_approve ? 'در انتظار تأیید' : s.status) + '</span></td></tr>'; }), 'صورت‌وضعیتی ارسال نشده است.') +
        '<h3 style="font-size:15px">فاکتورها</h3>' + tbl(['شماره', 'تاریخ', 'مهلت', 'قابل پرداخت', 'مانده', 'وضعیت', ''], f.invoices.map(function (i) {
        return '<tr><td class="ltr">' + esc(i.number) + '</td><td>' + fa(i.date) + '</td><td>' + fa(i.due) + '</td><td>' + num(i.payable) + '</td><td>' + num(i.balance) + '</td><td><span class="chip ' + (i.overdue ? 's-rejected' : '') + '">' +
          esc(i.status) + '</span></td><td><button class="btn" data-inv="' + esc(i.id) + '">چاپ / PDF</button></td></tr>'; }), 'فاکتوری صادر نشده است.') +
        '<h3 style="font-size:15px">پرداخت‌ها</h3>' + tbl(['شماره', 'تاریخ', 'مبلغ', 'وضعیت'], f.receipts.map(function (x) {
        return '<tr><td class="ltr">' + esc(x.number) + '</td><td>' + fa(x.date) + '</td><td>' + num(x.amount) + (x.advance ? ' <span class="muted small">پیش‌پرداخت</span>' : '') + '</td><td>' + esc(x.status) + '</td></tr>'; }), 'پرداختی ثبت نشده است.');
      if (c.obligations) h += '<h3 style="font-size:15px">تعهدات</h3>' + tbl(['تعهد', 'بند', 'بر عهدهٔ', 'موعد', 'وضعیت'], c.obligations.map(function (o) {
        return '<tr><td>' + esc(o.title) + '</td><td class="ltr">' + esc(o.clause || '') + '</td><td>' + esc(o.owner) + '</td><td>' + fa(o.due) + '</td><td><span class="chip ' + (o.done ? 's-approved' : o.overdue ? 's-rejected' : '') + '">' +
          (o.done ? 'انجام شد' : o.overdue ? 'موعد گذشته' : 'باز') + '</span></td></tr>'; }), 'تعهدی ثبت نشده است.');
      return h;
    }).join('') : '<div class="card muted">قراردادی ثبت نشده است.</div>';
    app.querySelectorAll('[data-st]').forEach(function (x) { x.onclick = function () { openStatement(x.dataset.st); }; });
    app.querySelectorAll('[data-inv]').forEach(function (x) { x.onclick = function () { printPaper('invoices', x.dataset.inv); }; });
  }).catch(function (e) { $('#tab').textContent = e.message; });
}
function openStatement(id) {
  api('GET', 'statements/' + id).then(function (s) {
    var t = s.totals, o = drawer('<h2>صورت‌وضعیت <span class="ltr">' + esc(s.number) + '</span></h2><div class="muted">دوره ' + fa(s.from) + ' تا ' + fa(s.to) + ' · ' + esc(s.status) + '</div>' +
      (s.answer ? '<div class="reply">' + esc(s.answer.by) + ' — ' + fa(s.answer.date) + (s.answer.note ? ': ' + esc(s.answer.note) : '') + '</div>' : '') +
      '<div style="margin:10px 0"><button class="btn" id="prn">چاپ / PDF</button></div>' + tbl(['شرح', 'ارزش', '٪ قبلی', '٪ تجمعی', 'این دوره'], s.lines.map(function (l) {
        return '<tr><td>' + esc(l.title) + (l.doc_code ? '<br><span class="ltr muted small">' + esc(l.doc_code) + '</span>' : '') + '</td><td>' + num(l.value) + '</td><td>' + num(l.previous_pct) + '</td><td>' + num(l.pct) + '</td><td>' + num(l.current) + '</td></tr>';
      }).concat(s.extras.map(function (x) { return '<tr><td colspan="4">' + esc(x.title) + '</td><td>' + num(x.amount) + '</td></tr>'; })), '') +
      '<div class="card kv">' + [['کارکرد این دوره', t.current], ['مالیات ' + num(s.vat_pct) + '٪', t.vat], ['استهلاک پیش‌پرداخت', '-' + t.advance], ['حسن انجام کار ' + num(s.retention_pct) + '٪', '-' + t.retention],
        [esc(s.other_label || 'سایر کسورات'), '-' + t.other], ['خالص قابل پرداخت (' + esc(cur(s.currency)) + ')', t.net]].filter(function (k) { return k[1] !== '-0'; })
        .map(function (k) { return '<span class="muted">' + k[0] + '</span><span>' + num(k[1]) + '</span>'; }).join('') + '</div>' + (s.note ? '<div class="card">' + esc(s.note) + '</div>' : '') +
      (s.can_answer ? '<div class="card"><label>توضیح (برای رد لازم است)</label><textarea id="an"></textarea><div class="err" id="ae"></div><button class="btn primary" id="ay">تأیید صورت‌وضعیت</button> <button class="btn" id="ax">رد</button></div>' : ''));
    $('#prn', o).onclick = function () { printPaper('statements', id); };
    function send(ok) { if (ok && !confirm('صورت‌وضعیت تأیید شود؟')) return; api('POST', 'statements/' + id + '/answer', { approve: ok, note: $('#an', o).value, version: s.version }).then(function () { o.remove(); ctrTab(); })
      .catch(function (e) { $('#ae', o).textContent = e.message; }); }
    if (s.can_answer) { $('#ay', o).onclick = function () { send(true); }; $('#ax', o).onclick = function () { send(false); }; }
  }).catch(function (e) { alert(e.message); });
}
function reqTab() {
  api('GET', 'projects/' + S.project.id + '/requests').then(show).catch(function (e) { $('#tab').textContent = e.message; });
  function show(r) {
    $('#tab').innerHTML = '<div class="card"><b>درخواست سند تازه</b><label>عنوان سند</label><input id="rt" maxlength="255"><label>توضیح</label><textarea id="rd"></textarea><label>تاریخ نیاز</label><input id="rn" type="date" style="width:auto">' +
      '<div class="err" id="re"></div><button class="btn primary" id="rs">ثبت درخواست</button></div>' + r.requests.map(function (x) {
      var acts = { offer: 'پیشنهاد ما', accept: 'پذیرش', decline: 'عدم پذیرش', counter: 'پیشنهاد متقابل', cancel: 'انصراف' }, open = ['open', 'offered', 'countered'].indexOf(x.state) >= 0;
      return '<div class="card" data-rq="' + esc(x.id) + '" data-v="' + x.version + '"><b><span class="ltr">' + esc(x.number) + '</span> ' + esc(x.title) + '</b> <span class="chip ' + ({ offered: 's-commented', agreed: 's-approved', declined: 's-rejected' }[x.state] || '') + '">' +
        esc(x.status) + '</span><div class="muted small">' + esc(x.by) + ' — ' + fa(x.date) + (x.needed ? ' · نیاز: ' + fa(x.needed) : '') + '</div>' + (x.description ? '<div style="white-space:pre-wrap">' + esc(x.description) + '</div>' : '') +
        x.terms.map(function (t) { return '<div class="sheet"><b>' + acts[t.action] + '</b> <span class="muted small">' + (t.ours ? '' : esc(t.by) + ' · ') + fa(t.date) + '</span>' + (t.amount !== null ? '<div>' + num(t.amount) + ' ' + esc(cur(x.currency)) +
          (t.days !== null ? ' · تحویل ' + num(t.days) + ' روز پس از توافق' : '') + '</div>' : '') + (t.note ? '<div>' + esc(t.note) + '</div>' : '') + '</div>'; }).join('') +
        (x.state === 'offered' ? '<div class="filters"><input class="am" inputmode="decimal" placeholder="مبلغ متقابل"><input class="nt" placeholder="توضیح"></div><button class="btn primary" data-a="accept">پذیرش پیشنهاد</button> <button class="btn" data-a="counter">پیشنهاد متقابل</button> ' : '') +
        (open ? '<button class="btn link" data-a="cancel">پس گرفتن درخواست</button>' : '') + '<div class="err"></div></div>'; }).join('');
    $('#rs').onclick = function () { $('#rs').disabled = true; api('POST', 'projects/' + S.project.id + '/requests', { title: $('#rt').value, description: $('#rd').value, needed_at: $('#rn').value }).then(show)
      .catch(function (e) { $('#re').textContent = e.message; $('#rs').disabled = false; }); };
    app.querySelectorAll('[data-a]').forEach(function (b) { b.onclick = function () { var c = b.closest('[data-rq]'), a = b.dataset.a, am = $('.am', c), nt = $('.nt', c);
      if (a !== 'counter' && !confirm(a === 'accept' ? 'پیشنهاد پذیرفته شود؟' : 'درخواست پس گرفته شود؟')) return;
      api('POST', 'requests/' + c.dataset.rq + '/answer', { action: a, amount: am ? plain(am.value) : null, note: nt ? nt.value : null, version: +c.dataset.v }).then(show).catch(function (e) { c.querySelector(':scope > .err').textContent = e.message; }); }; });
  }
}
function render() { if (!S.session) loginView(); else if (S.project) projectView(); else if (S.me) homeView(); else start(false); }

fetch('api/info').then(function (r) { return r.json(); }).then(function (i) {
  S.info = i; document.title = i.title;
  var m = /#link=([a-f0-9]{48})/.exec(location.hash);
  if (m) { history.replaceState(null, '', location.pathname); api('POST', 'link', { key: m[1] }).then(function (d) { setSession(d.session); start(d.must_set_password); })
    .catch(function (e) { setSession(null); loginView(); $('#le').textContent = e.message; }); return; }
  render();
});
})();
</script>
</body>
</html>
HTML;
}
