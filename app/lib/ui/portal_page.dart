import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api.dart';
import '../models.dart';
import 'common.dart';
import 'doc_requests_tab.dart';
import 'files_tab.dart' show getMdlAll;
import '../l10n.dart';

Map<String, String> get _effects => {
  'approved': 'تأیید'.tr,
  'approved_with_comments': 'تأیید با اعمال نظرات'.tr,
  'revise': 'اصلاح و ارسال مجدد'.tr,
  'rejected': 'رد'.tr,
  'info': 'جهت اطلاع / بدون نظر'.tr,
};
Map<String, String> get _sections => {'contract': 'دیدن قرارداد و تعهدات'.tr, 'finance': 'دیدن مالی'.tr, 'approve': 'تأیید صورت‌وضعیت'.tr, 'requests': 'درخواست سند'.tr};
Map<String, String> get _roles => {'viewer': 'بیننده (فقط دانلود)'.tr, 'reviewer': 'بازبین (کامنت و کد)'.tr, 'approver': 'تأییدکننده (کامنت و کد)'.tr};
Map<String, String> get _orgKinds => {'client': 'کارفرما'.tr, 'consultant': 'مشاور'.tr, 'other': 'سایر'.tr};
Map<String, String> get _replyStatus => {'accepted': 'پذیرفته شد'.tr, 'explained': 'توضیح'.tr, 'not_accepted': 'پذیرفته نشد'.tr};

List<Map<String, dynamic>> _list(Object? v) => ((v ?? []) as List).map((e) => (e as Map).cast<String, dynamic>()).toList();
Map<String, dynamic> _map(Object? v) => v is Map ? v.cast<String, dynamic>() : <String, dynamic>{};
int? _i(Object? v) => v is int ? v : int.tryParse('${v ?? ''}');

Future<bool> _run(BuildContext context, Future<Object?> Function() f, [String? done]) async {
  try {
    await f();
    if (done != null && context.mounted) toast(context, done);
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

/// The client / consultant portal of one project: setup, people, issued documents, comment sheets, downloads.
class ClientPortalPage extends StatefulWidget {
  const ClientPortalPage({super.key, required this.p, this.tab = 0});
  final Project p;
  final int tab;
  @override
  State<ClientPortalPage> createState() => _ClientPortalPageState();
}

class _ClientPortalPageState extends State<ClientPortalPage> {
  Map<String, dynamic>? d;
  String? error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await context.read<Api>().tool('portal_overview', {'project_id': widget.p.id});
      if (mounted) setState(() => (d = r, error = null));
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    final w = _i(d?['waiting']) ?? 0;
    return DefaultTabController(
      length: 6,
      initialIndex: widget.tab,
      child: Scaffold(
        appBar: AppBar(
          title: Text('درگاه کارفرما — {0}'.trArgs([widget.p.name])),
          actions: [IconButton(icon: const Icon(Icons.refresh), onPressed: _load)],
          bottom: TabBar(isScrollable: true, tabs: [
            Tab(text: 'تنظیمات'.tr),
            Tab(text: 'افراد'.tr),
            Tab(text: 'مدارک منتشرشده'.tr),
            Tab(text: w > 0 ? 'کامنت‌شیت‌ها ({0})'.trArgs([faDigits(w)]) : 'کامنت‌شیت‌ها'.tr),
            Tab(text: 'درخواست‌های سند'.tr),
            Tab(text: 'دانلودها'.tr),
          ]),
        ),
        body: error != null
            ? Center(child: Text(error!))
            : d == null
                ? const Center(child: CircularProgressIndicator())
                : TabBarView(children: [
                    _SetupTab(p: widget.p, d: d!, reload: _load),
                    _PeopleTab(p: widget.p, d: d!, reload: _load),
                    _IssuedTab(p: widget.p, d: d!, reload: _load),
                    _SheetsTab(p: widget.p, d: d!, reload: _load),
                    DocRequestsTab(projectId: widget.p.id),
                    _LogTab(d: d!),
                  ]),
      ),
    );
  }
}

// ---------------------------------------------------------------- setup

class _SetupTab extends StatefulWidget {
  const _SetupTab({required this.p, required this.d, required this.reload});
  final Project p;
  final Map<String, dynamic> d;
  final Future<void> Function() reload;
  @override
  State<_SetupTab> createState() => _SetupTabState();
}

class _SetupTabState extends State<_SetupTab> {
  late final s = _map(widget.d['setup']);
  late final codes = _list(s['review_codes']).map((c) => Map<String, dynamic>.from(c)).toList();
  late final b = _map(s['brand']);
  late final company = TextEditingController(text: b['company'] as String?);
  late final phone = TextEditingController(text: b['phone'] as String?);
  late final email = TextEditingController(text: b['email'] as String?);
  late final address = TextEditingController(text: b['address'] as String?);
  late final website = TextEditingController(text: b['website'] as String?);
  late String? logo = b['logo_file_id'] as String?;
  late final up = _map(s['uploads']);
  late final ext = TextEditingController(text: ((up['extra_ext'] ?? []) as List).join(', '));
  late bool any = up['any'] == true;

  Future<void> _code([Map<String, dynamic>? c]) async {
    final code = TextEditingController(text: c?['code'] as String?);
    final label = TextEditingController(text: c?['label'] as String?);
    var effect = (c?['effect'] ?? 'approved') as String;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('کد بازبینی'.tr),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            TextField(controller: code, decoration: InputDecoration(labelText: 'کد (مثلاً A یا 1)'.tr)),
            TextField(controller: label, decoration: InputDecoration(labelText: 'عنوان همان‌طور که کارفرما می‌گوید'.tr)),
            DropdownButtonFormField<String>(
              initialValue: effect,
              decoration: InputDecoration(labelText: 'اثر روی سند'.tr),
              items: [for (final e in _effects.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
              onChanged: (v) => set(() => effect = v ?? effect),
            ),
          ]),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('تأیید'.tr)),
          ],
        ),
      ),
    );
    if (ok != true || code.text.trim().isEmpty) return;
    setState(() {
      final n = {'code': code.text.trim(), 'label': label.text.trim(), 'effect': effect};
      if (c != null) {
        codes[codes.indexOf(c)] = n;
      } else {
        codes.add(n);
      }
    });
  }

  Future<void> _pickLogo() async {
    final api = context.read<Api>();
    List<Map<String, dynamic>> files;
    try {
      files = _list((await api.tool('list_files', {'project_id': widget.p.id, 'limit': 1000}))['files'])
          .where((f) => '${f['mime']}'.startsWith('image/'))
          .toList();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
      return;
    }
    if (!mounted) return;
    final r = await showDialog<String>(
      context: context,
      builder: (ctx) => SimpleDialog(title: Text('لوگو از فایل‌های تصویری پروژه'.tr), children: [
        if (files.isEmpty)
          Padding(padding: EdgeInsets.all(16), child: Text('اول تصویر لوگو را در فایل‌های پروژه بارگذاری کنید (PNG یا JPG).'.tr)),
        for (final f in files) SimpleDialogOption(onPressed: () => Navigator.pop(ctx, f['id'] as String), child: Text('${f['path']}')),
        SimpleDialogOption(onPressed: () => Navigator.pop(ctx, ''), child: Text('بدون لوگو'.tr)),
      ]),
    );
    if (r != null) setState(() => logo = r.isEmpty ? null : r);
  }

  Future<void> _save() async {
    final ok = await _run(
        context,
        () => context.read<Api>().tool('portal_save_settings', {
              'project_id': widget.p.id,
              'review_codes': codes,
              'brand': {
                'company': company.text.trim(),
                'phone': phone.text.trim(),
                'email': email.text.trim(),
                'address': address.text.trim(),
                'website': website.text.trim(),
                'logo_file_id': logo,
              },
              'uploads': {'extra_ext': ext.text, 'any': any},
            }),
        'ذخیره شد'.tr);
    if (ok) await widget.reload();
  }

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    final url = '${s['portal_url'] ?? ''}';
    final missing = ((s['missing'] ?? []) as List).cast<String>();
    return ListView(padding: const EdgeInsets.all(12), children: [
      Card(
        child: ListTile(
          leading: const Icon(Icons.public),
          title: SelectableText(url, textDirection: TextDirection.ltr),
          subtitle: Text(s['smtp_ready'] == true
              ? 'کارفرما و مشاورین از این نشانی وارد می‌شوند. هیچ اثری از هوش مصنوعی، توکن، تسک یا حافظه به آن‌ها نمی‌رسد.'.tr
              : 'ایمیل (SMTP) هنوز تنظیم نشده: کد ورود، دعوت‌نامه و خبر انتشار مدارک ایمیل نمی‌شود (تنظیمات ← درگاه و ایمیل).'.tr),
          trailing: Wrap(children: [
            IconButton(icon: const Icon(Icons.copy), onPressed: () => Clipboard.setData(ClipboardData(text: url))),
            IconButton(icon: const Icon(Icons.open_in_new), onPressed: () => launchUrl(Uri.parse(url))),
          ]),
        ),
      ),
      if (missing.isNotEmpty)
        Card(
          color: Colors.orange.withValues(alpha: 0.10),
          child: ListTile(
            leading: Icon(Icons.info_outline),
            title: Text('کدهای بازبینی این کارفرما و برند درگاه را تعیین کنید'.tr),
            subtitle: Text('هر کارفرما کدهای خودش را دارد و ممکن است وسط پروژه عوض شود؛ هر وقت عوض شد همین‌جا اصلاح کنید.'.tr),
          ),
        ),
      Text('کدهای بازبینی کارفرما'.tr, style: tt.titleMedium),
      for (final c in codes)
        ListTile(
          dense: true,
          leading: CircleAvatar(child: Text('${c['code']}')),
          title: Text('${(c['label'] ?? '') == '' ? _effects[c['effect']] : c['label']}'),
          subtitle: Text('اثر روی سند: {0}'.trArgs([_effects[c['effect']] ?? c['effect']])),
          onTap: () => _code(c),
          trailing: IconButton(icon: const Icon(Icons.delete_outline), onPressed: () => setState(() => codes.remove(c))),
        ),
      Align(
        alignment: AlignmentDirectional.centerStart,
        child: TextButton.icon(onPressed: () => _code(), icon: const Icon(Icons.add), label: Text('افزودن کد'.tr)),
      ),
      const Divider(height: 24),
      Text('برند روی درگاه و ترنسمیتال‌ها'.tr, style: tt.titleMedium),
      TextField(controller: company, decoration: InputDecoration(labelText: 'نام شرکت'.tr)),
      TextField(controller: phone, decoration: InputDecoration(labelText: 'تلفن'.tr)),
      TextField(controller: email, decoration: InputDecoration(labelText: 'ایمیل'.tr)),
      TextField(controller: address, decoration: InputDecoration(labelText: 'نشانی'.tr)),
      TextField(controller: website, decoration: InputDecoration(labelText: 'وب‌سایت'.tr)),
      ListTile(
        contentPadding: EdgeInsets.zero,
        leading: const Icon(Icons.image_outlined),
        title: Text(logo == null ? 'بدون لوگو'.tr : 'لوگو انتخاب شده'.tr),
        trailing: TextButton(onPressed: _pickLogo, child: Text('انتخاب لوگو'.tr)),
      ),
      const Divider(height: 24),
      Text('فایل‌هایی که کارفرما می‌تواند بارگذاری کند'.tr, style: tt.titleMedium),
      Text('مجاز در همهٔ پروژه‌ها: {0}. فایل با پسوند دیگر تا تأیید شما نگه داشته می‌شود.'.trArgs([((s['upload_ext'] ?? []) as List).join('، '.tr)]),
          style: tt.bodySmall),
      TextField(controller: ext, decoration: InputDecoration(labelText: 'پسوندهای اضافه برای این پروژه (مثلاً dwg, rvt)'.tr)),
      SwitchListTile(
        contentPadding: EdgeInsets.zero,
        value: any,
        title: Text('همهٔ پسوندها مجاز باشد (به جز فایل‌های اجرایی)'.tr),
        onChanged: (v) => setState(() => any = v),
      ),
      const SizedBox(height: 12),
      FilledButton.icon(onPressed: _save, icon: const Icon(Icons.save), label: Text('ذخیره'.tr)),
    ]);
  }
}

// ---------------------------------------------------------------- people

class _PeopleTab extends StatelessWidget {
  const _PeopleTab({required this.p, required this.d, required this.reload});
  final Project p;
  final Map<String, dynamic> d;
  final Future<void> Function() reload;

  @override
  Widget build(BuildContext context) {
    final users = _list(d['users']);
    return Scaffold(
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () async {
          if (await editPortalUser(context, p, null)) await reload();
        },
        icon: const Icon(Icons.person_add_alt),
        label: Text('کاربر کارفرما / مشاور'.tr),
      ),
      body: users.isEmpty
          ? Center(child: Padding(padding: EdgeInsets.all(24), child: Text('هنوز کسی از کارفرما یا مشاور به این پروژه دسترسی ندارد.'.tr)))
          : ListView(padding: const EdgeInsets.fromLTRB(8, 8, 8, 80), children: [
              for (final u in users)
                Builder(builder: (context) {
                  final acc = _list(u['access']).where((a) => a['project_id'] == p.id).firstOrNull;
                  final disc = ((acc?['disciplines'] ?? []) as List).join('، '.tr);
                  return ListTile(
                    leading: Icon(u['disabled'] == true ? Icons.person_off_outlined : Icons.badge_outlined),
                    title: Text('${u['name']}${(u['title'] ?? '') != '' ? ' — ${u['title']}' : ''}'),
                    subtitle: Text([
                      if (u['organization'] != null) '${u['organization']} (${_orgKinds[u['org_kind']] ?? ''})',
                      _roles[acc?['role']] ?? '',
                      ...((acc?['sections'] ?? []) as List).map((s) => _sections[s] ?? ''),
                      if (disc.isNotEmpty) 'فقط: {0}'.trArgs([disc]),
                      '${u['email']}',
                      u['last_login_at'] != null ? 'آخرین ورود {0}'.trArgs([relTime(_i(u['last_login_at']))]) : 'هنوز وارد نشده'.tr,
                    ].join(' · ')),
                    isThreeLine: true,
                    onTap: () async {
                      if (await editPortalUser(context, p, u)) await reload();
                    },
                  );
                }),
            ]),
    );
  }
}

Future<bool> editPortalUser(BuildContext context, Project p, Map<String, dynamic>? u) async {
  final api = context.read<Api>();
  final acc = u == null ? null : _list(u['access']).where((a) => a['project_id'] == p.id).firstOrNull;
  final email = TextEditingController(text: u?['email'] as String?);
  final first = TextEditingController(text: u?['first_name'] as String?);
  final last = TextEditingController(text: u?['last_name'] as String?);
  final title = TextEditingController(text: u?['title'] as String?);
  final phone = TextEditingController(text: u?['phone'] as String?);
  final org = TextEditingController(text: u?['organization'] as String?);
  final disc = TextEditingController(text: ((acc?['disciplines'] ?? []) as List).join(', '));
  final pass = TextEditingController();
  var kind = (u?['org_kind'] ?? 'client') as String;
  var role = (acc?['role'] ?? 'approver') as String;
  final sections = {...((acc?['sections'] ?? []) as List).cast<String>()};
  var invite = u == null;
  var disabled = u?['disabled'] == true;
  final action = await showDialog<String>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text(u == null ? 'کاربر جدید درگاه'.tr : '${u['name']}'),
        content: SizedBox(
          width: 460,
          child: SingleChildScrollView(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              TextField(controller: email, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: 'ایمیل (نام کاربری)'.tr)),
              Row(children: [
                Expanded(child: TextField(controller: first, decoration: InputDecoration(labelText: 'نام'.tr))),
                const SizedBox(width: 8),
                Expanded(child: TextField(controller: last, decoration: InputDecoration(labelText: 'نام خانوادگی'.tr))),
              ]),
              TextField(controller: title, decoration: InputDecoration(labelText: 'سمت'.tr)),
              TextField(controller: phone, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: 'موبایل (برای کد پیامکی)'.tr)),
              TextField(controller: org, decoration: InputDecoration(labelText: 'سازمان (مثلاً نام شرکت کارفرما)'.tr)),
              DropdownButtonFormField<String>(
                initialValue: kind,
                decoration: InputDecoration(labelText: 'نوع سازمان'.tr),
                items: [for (final e in _orgKinds.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                onChanged: (v) => set(() => kind = v ?? kind),
              ),
              DropdownButtonFormField<String>(
                initialValue: role,
                decoration: InputDecoration(labelText: 'نقش در «{0}»'.trArgs([p.name])),
                items: [for (final e in _roles.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                onChanged: (v) => set(() => role = v ?? role),
              ),
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Wrap(spacing: 8, runSpacing: 4, children: [
                    for (final e in _sections.entries)
                      FilterChip(
                        label: Text(e.value),
                        // approving a statement includes seeing the money
                        selected: sections.contains(e.key) || (e.key == 'finance' && sections.contains('approve')),
                        onSelected: (v) => set(() => v ? sections.add(e.key) : sections.removeAll([e.key, if (e.key == 'finance') 'approve'])),
                      ),
                  ]),
                ),
              ),
              TextField(controller: disc, decoration: InputDecoration(labelText: 'فقط این دیسیپلین‌ها (خالی = همه)'.tr, hintText: 'EL, CV')),
              TextField(
                  controller: pass,
                  obscureText: true,
                  decoration: InputDecoration(labelText: u == null ? 'رمز (اختیاری، دست‌کم ۱۰ حرف)'.tr : 'رمز جدید (اختیاری)'.tr)),
              CheckboxListTile(
                contentPadding: EdgeInsets.zero,
                value: invite,
                title: Text('پیوند ورود ایمیل شود'.tr),
                onChanged: (v) => set(() => invite = v ?? false),
              ),
              if (u != null)
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  value: disabled,
                  title: Text('غیرفعال'.tr),
                  onChanged: (v) => set(() => disabled = v),
                ),
            ]),
          ),
        ),
        actions: [
          if (u != null) TextButton(onPressed: () => Navigator.pop(ctx, 'remove'), child: Text('حذف از این پروژه'.tr)),
          if (u != null) TextButton(onPressed: () => Navigator.pop(ctx, 'link'), child: Text('پیوند ورود تازه'.tr)),
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, 'save'), child: Text('ذخیره'.tr)),
        ],
      ),
    ),
  );
  if (action == null || !context.mounted) return false;
  try {
    Map<String, dynamic> r;
    if (action == 'link') {
      r = await api.tool('portal_invite', {'id': u!['id'], 'send': true});
    } else {
      r = await api.tool('portal_save_user', {
        if (u != null) 'id': u['id'],
        'email': email.text.trim(),
        'first_name': first.text.trim(),
        'last_name': last.text.trim(),
        'title': title.text.trim(),
        'phone': phone.text.trim(),
        'organization': org.text.trim(),
        'org_kind': kind,
        'project_id': p.id,
        'role': action == 'remove' ? 'none' : role,
        'sections': sections.toList(),
        'disciplines': disc.text.split(RegExp(r'[,،\s]+')).where((x) => x.trim().isNotEmpty).toList(),
        if (pass.text.isNotEmpty) 'password': pass.text,
        if (u != null) 'disabled': disabled,
        'invite': invite && action == 'save',
      });
    }
    final link = r['invite_link'] as String?;
    if (link != null && context.mounted) {
      await showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('پیوند ورود (۷ روز)'.tr),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            Text(r['emailed'] == true ? 'به ایمیل کاربر فرستاده شد. می‌توانید خودتان هم بفرستید:'.tr : 'این پیوند را برای کاربر بفرستید:'.tr),
            const SizedBox(height: 8),
            SelectableText(link, textDirection: TextDirection.ltr, style: const TextStyle(fontSize: 12)),
          ]),
          actions: [
            TextButton(onPressed: () => Clipboard.setData(ClipboardData(text: link)), child: Text('کپی'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr)),
          ],
        ),
      );
    }
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

// ---------------------------------------------------------------- issued documents

class _IssuedTab extends StatelessWidget {
  const _IssuedTab({required this.p, required this.d, required this.reload});
  final Project p;
  final Map<String, dynamic> d;
  final Future<void> Function() reload;

  @override
  Widget build(BuildContext context) {
    final api = context.read<Api>();
    final rel = _list(d['releases']);
    final trs = _list(d['transmittals']);
    return Scaffold(
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () async {
          if (await publishDocuments(context, p)) await reload();
        },
        icon: const Icon(Icons.publish),
        label: Text('انتشار مدارک'.tr),
      ),
      body: ListView(padding: const EdgeInsets.fromLTRB(8, 8, 8, 80), children: [
        if (trs.isNotEmpty) Padding(padding: const EdgeInsets.all(8), child: Text('ترنسمیتال‌ها'.tr, style: Theme.of(context).textTheme.titleMedium)),
        for (final t in trs)
          ListTile(
            dense: true,
            leading: Icon(t['portal_at'] != null ? Icons.cloud_done_outlined : Icons.cloud_off_outlined),
            title: Text('${t['number']} — ${t['purpose']}'),
            subtitle: Text(t['portal_at'] != null ? 'منتشر شده {0}'.trArgs([jDate(_i(t['portal_at']))]) : 'در درگاه منتشر نشده'.tr),
            trailing: t['portal_at'] != null
                ? null
                : TextButton(
                    onPressed: () async {
                      if (!await confirm(context, 'ترنسمیتال {0} و مدارکش در درگاه منتشر و به کارفرما ایمیل شود؟'.trArgs([t['number']]))) return;
                      if (!context.mounted) return;
                      if (await _run(context, () => api.tool('portal_publish', {'project_id': p.id, 'transmittal_id': t['id']}), 'منتشر شد'.tr)) {
                        await reload();
                      }
                    },
                    child: Text('انتشار'.tr),
                  ),
          ),
        Padding(padding: const EdgeInsets.all(8), child: Text('ریویژن‌های منتشرشده'.tr, style: Theme.of(context).textTheme.titleMedium)),
        if (rel.isEmpty) Padding(padding: EdgeInsets.all(16), child: Text('هنوز سندی در درگاه منتشر نشده است.'.tr)),
        for (final r in rel)
          ListTile(
            dense: true,
            leading: Icon(r['withdrawn'] == true ? Icons.remove_circle_outline : Icons.description_outlined),
            title: Text('${r['code'] ?? ''} Rev ${r['revision'] ?? '—'} — ${r['title'] ?? ''}'),
            subtitle: Text([jDate(_i(r['released_at'])), if (r['transmittal'] != null) '${r['transmittal']}', if (r['withdrawn'] == true) 'برداشته شده'.tr]
                .join(' · ')),
            trailing: r['withdrawn'] == true
                ? null
                : IconButton(
                    tooltip: 'برداشتن از درگاه'.tr,
                    icon: const Icon(Icons.visibility_off_outlined),
                    onPressed: () async {
                      if (!await confirm(context, 'این ریویژن از درگاه برداشته شود؟'.tr)) return;
                      if (!context.mounted) return;
                      if (await _run(context, () => api.tool('portal_unpublish', {'release_id': r['id']}))) await reload();
                    },
                  ),
          ),
      ]),
    );
  }
}

/// Pick documents of the MDL and issue their latest version on the portal (fileIds: these, without asking).
Future<bool> publishDocuments(BuildContext context, Project p, {List<String>? fileIds}) async {
  final api = context.read<Api>();
  var ids = fileIds;
  if (ids == null) {
    List<Map<String, dynamic>> docs;
    try {
      docs = _list((await getMdlAll(api, {'project_id': p.id}))['documents']).where((x) => (_i(x['version_no']) ?? 0) > 0).toList();
    } on ApiException catch (e) {
      if (context.mounted) toast(context, e.message);
      return false;
    }
    if (!context.mounted) return false;
    final sel = <String>{};
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('انتشار در درگاه کارفرما'.tr),
          content: SizedBox(
            width: 500,
            height: 420,
            child: ListView(children: [
              for (final x in docs)
                CheckboxListTile(
                  dense: true,
                  value: sel.contains(x['id']),
                  title: Text('${x['doc_code'] ?? ''} Rev ${x['revision'] ?? '—'}'),
                  subtitle: Text('${x['doc_title'] ?? (x['path'] as String).split('/').last}'),
                  onChanged: (v) => set(() => v == true ? sel.add(x['id'] as String) : sel.remove(x['id'])),
                ),
            ]),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
            FilledButton(onPressed: sel.isEmpty ? null : () => Navigator.pop(ctx, true), child: Text('انتشار {0} مدرک'.trArgs([faDigits(sel.length)]))),
          ],
        ),
      ),
    );
    if (ok != true) return false;
    ids = sel.toList();
  } else if (!await confirm(context, 'آخرین نسخهٔ این سند در درگاه کارفرما منتشر و به کاربران درگاه ایمیل شود؟'.tr)) {
    return false;
  }
  if (!context.mounted) return false;
  try {
    final r = await api.tool('portal_publish', {'project_id': p.id, 'file_ids': ids});
    if (context.mounted) {
      toast(context, 'منتشر شد{0}'.trArgs([(_i(r['emailed']) ?? 0) > 0 ? ' — ایمیل به {0} نفر'.trArgs([faDigits(r['emailed'])]) : '']));
    }
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

// ---------------------------------------------------------------- comment sheets

class _SheetsTab extends StatelessWidget {
  const _SheetsTab({required this.p, required this.d, required this.reload});
  final Project p;
  final Map<String, dynamic> d;
  final Future<void> Function() reload;

  @override
  Widget build(BuildContext context) {
    final sheets = _list(d['sheets']);
    if (sheets.isEmpty) return Center(child: Text('کامنت‌شیتی نرسیده است.'.tr));
    return ListView(padding: const EdgeInsets.all(8), children: [
      for (final s in sheets)
        Card(
          child: ListTile(
            leading: Icon(s['status'] == 'submitted' ? Icons.mark_email_unread_outlined : Icons.mark_email_read_outlined,
                color: s['status'] == 'submitted' ? Colors.orange.shade800 : null),
            title: Text('${s['code'] ?? ''} Rev ${s['revision'] ?? '—'} — ${s['from']}'),
            subtitle: Text([
              jDate(_i(s['created_at'])),
              if (s['decision'] != null) 'کد {0}{1}'.trArgs([s['decision'], s['decision_label'] != null ? ' (${s['decision_label']})' : '']),
              '{0} ردیف'.trArgs([faDigits(_list(s['items']).length)]),
              if (s['attachment'] != null) 'فایل: {0}{1}'.trArgs([s['attachment']['name'], s['attachment']['state'] == 'held' ? ' — منتظر تأیید شما'.tr : '']),
              s['status'] == 'submitted' ? 'پاسخ داده نشده'.tr : 'پاسخ منتشر شد'.tr,
            ].join(' · ')),
            isThreeLine: true,
            onTap: () async {
              await Navigator.push(context, MaterialPageRoute(builder: (_) => _SheetPage(s: s)));
              await reload();
            },
          ),
        ),
    ]);
  }
}

class _SheetPage extends StatefulWidget {
  const _SheetPage({required this.s});
  final Map<String, dynamic> s;
  @override
  State<_SheetPage> createState() => _SheetPageState();
}

class _SheetPageState extends State<_SheetPage> {
  late final items = _list(widget.s['items']);
  late final replies = {for (final i in items) i['id']: TextEditingController(text: i['reply'] as String?)};
  late final revs = {for (final i in items) i['id']: TextEditingController(text: i['reply_rev'] as String?)};
  late final status = {for (final i in items) i['id']: i['reply_status'] as String?};
  late final note = TextEditingController(text: widget.s['reply_note'] as String?);

  Future<void> _save(bool publish) async {
    if (publish && !await confirm(context, 'پاسخ‌ها در درگاه دیده و به فرستنده ایمیل شود؟'.tr)) return;
    if (!mounted) return;
    final ok = await _run(
        context,
        () => context.read<Api>().tool('portal_save_reply', {
              'sheet_id': widget.s['id'],
              'items': [
                for (final i in items)
                  {'item_id': i['id'], 'reply': replies[i['id']]!.text.trim(), 'status': status[i['id']], 'revision': revs[i['id']]!.text.trim()}
              ],
              'reply_note': note.text.trim(),
              'publish': publish,
            }),
        publish ? 'منتشر شد'.tr : 'ذخیره شد'.tr);
    if (ok && publish && mounted) Navigator.pop(context);
  }

  Future<void> _held(bool allow, [bool type = false]) async {
    final ok = await _run(context,
        () => context.read<Api>().tool('portal_decide_upload', {'sheet_id': widget.s['id'], 'allow': allow, 'allow_type': type}), 'انجام شد'.tr);
    if (ok && mounted) Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final s = widget.s;
    final att = s['attachment'] == null ? null : _map(s['attachment']);
    return Scaffold(
      appBar: AppBar(title: Text('کامنت‌شیت {0} Rev {1}'.trArgs([s['code'] ?? '', s['revision'] ?? '—']))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Text('${s['from']} — ${jDate(_i(s['created_at']), time: true)}', style: Theme.of(context).textTheme.titleSmall),
        if (s['decision'] != null) Text('کد بازبینی: {0} {1}'.trArgs([s['decision'], s['decision_label'] ?? ''])),
        if ((s['note'] ?? '') != '') Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text('${s['note']}')),
        if (att != null)
          Card(
            child: ListTile(
              leading: const Icon(Icons.attach_file),
              title: Text('${att['name']} (${fileSize(_i(att['size']) ?? 0)})'),
              subtitle: Text(att['state'] == 'held'
                  ? 'پسوند این فایل در فهرست مجاز نیست و تا تأیید شما نگه داشته شده است.'.tr
                  : att['state'] == 'rejected'
                      ? 'پذیرفته نشد'.tr
                      : 'در فایل‌های پروژه ذخیره شد (_portal/comment-sheets)'.tr),
              trailing: att['state'] == 'held'
                  ? Wrap(children: [
                      TextButton(onPressed: () => _held(true), child: Text('بپذیر'.tr)),
                      TextButton(onPressed: () => _held(true, true), child: Text('بپذیر و این پسوند مجاز شود'.tr)),
                      TextButton(onPressed: () => _held(false), child: Text('رد'.tr)),
                    ])
                  : null,
            ),
          ),
        const Divider(),
        if (items.isEmpty) Text('ردیفی ثبت نشده (اگر فایل فرستاده، هوش مصنوعی ردیف‌ها را از فایل استخراج می‌کند).'.tr),
        for (final i in items)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(8),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('${faDigits(i['n'])}. ${(i['location'] ?? '') != '' ? '(${i['location']}) ' : ''}${i['body']}${(i['code'] ?? '') != '' ? ' [${i['code']}]' : ''}'),
                Row(children: [
                  Expanded(
                    child: DropdownButtonFormField<String?>(
                      initialValue: status[i['id']],
                      decoration: InputDecoration(labelText: 'وضعیت پاسخ'.tr),
                      items: [
                        const DropdownMenuItem(value: null, child: Text('—')),
                        for (final e in _replyStatus.entries) DropdownMenuItem(value: e.key, child: Text(e.value)),
                      ],
                      onChanged: (v) => status[i['id']] = v,
                    ),
                  ),
                  const SizedBox(width: 8),
                  SizedBox(width: 110, child: TextField(controller: revs[i['id']], decoration: InputDecoration(labelText: 'در ریویژن'.tr))),
                ]),
                TextField(controller: replies[i['id']], maxLines: 3, minLines: 1, decoration: InputDecoration(labelText: 'پاسخ'.tr)),
              ]),
            ),
          ),
        TextField(controller: note, maxLines: 3, minLines: 1, decoration: InputDecoration(labelText: 'پاسخ کلی'.tr)),
        const SizedBox(height: 8),
        Text('پاسخ‌ها با نام تهیه‌کنندهٔ سند در درگاه دیده می‌شوند. پیش‌نویس هوش مصنوعی تا وقتی شما منتشر نکنید دیده نمی‌شود.'.tr,
            style: Theme.of(context).textTheme.bodySmall),
        const SizedBox(height: 8),
        Wrap(spacing: 8, children: [
          OutlinedButton(onPressed: () => _save(false), child: Text('ذخیرهٔ پیش‌نویس'.tr)),
          FilledButton(onPressed: () => _save(true), child: Text(s['replied_at'] == null ? 'انتشار پاسخ'.tr : 'انتشار دوباره'.tr)),
        ]),
      ]),
    );
  }
}

// ---------------------------------------------------------------- downloads

class _LogTab extends StatelessWidget {
  const _LogTab({required this.d});
  final Map<String, dynamic> d;
  static final _actions = {'login': 'ورود'.tr, 'download': 'دانلود'.tr, 'sheet': 'کامنت‌شیت'.tr, 'statement': 'صورت‌وضعیت'.tr, 'request': 'درخواست سند'.tr};

  @override
  Widget build(BuildContext context) {
    final log = _list(d['log']);
    if (log.isEmpty) return Center(child: Text('هنوز کسی وارد نشده است.'.tr));
    return ListView(children: [
      for (final l in log)
        ListTile(
          dense: true,
          leading: Icon(l['action'] == 'download' ? Icons.download_outlined : l['action'] == 'login' ? Icons.login : Icons.rate_review_outlined),
          title: Text('${l['who']} — ${_actions[l['action']] ?? l['action']}${l['code'] != null ? ' ${l['code']}' : ''}'),
          subtitle: Text('${jDate(_i(l['created_at']), time: true)} · ${l['detail'] ?? ''} · ${l['ip'] ?? ''}'),
        ),
    ]);
  }
}

// ---------------------------------------------------------------- project front page

/// On the project's front page: asks for the portal setup (review codes, brand) until it is given, then opens the portal page.
class PortalBanner extends StatefulWidget {
  const PortalBanner(this.p, {super.key});
  final Project p;
  @override
  State<PortalBanner> createState() => _PortalBannerState();
}

class _PortalBannerState extends State<PortalBanner> {
  List<String>? missing;
  int waiting = 0;

  @override
  void initState() {
    super.initState();
    _check();
  }

  Future<void> _check() async {
    try {
      final r = await context.read<Api>().tool('portal_overview', {'project_id': widget.p.id});
      if (mounted) {
        setState(() {
          missing = ((_map(r['setup'])['missing'] ?? []) as List).cast<String>();
          waiting = _i(r['waiting']) ?? 0;
        });
      }
    } catch (_) {}
  }

  void _open([int tab = 0]) =>
      Navigator.push(context, MaterialPageRoute(builder: (_) => ClientPortalPage(p: widget.p, tab: tab))).then((_) => _check());

  @override
  Widget build(BuildContext context) {
    if (missing == null) return const SizedBox.shrink();
    if (missing!.isNotEmpty && widget.p.type == 'engineering') {
      return Card(
        color: Colors.orange.withValues(alpha: 0.10),
        child: ListTile(
          leading: Icon(Icons.public, color: Colors.orange.shade800),
          title: Text('درگاه کارفرما: کدهای بازبینی و برند این پروژه تعیین نشده'.tr),
          subtitle: Text('کارفرمای این پروژه چه کدهایی (مثلاً A/B/C) به کار می‌برد؟ نام شرکت، لوگو، تلفن و ایمیل روی درگاه و ترنسمیتال‌ها چه باشد؟'.tr),
          isThreeLine: true,
          trailing: FilledButton(onPressed: _open, child: Text('تعیین'.tr)),
        ),
      );
    }
    return ListTile(
      dense: true,
      leading: const Icon(Icons.public),
      title: Text('درگاه کارفرما و مشاورین'.tr),
      subtitle: waiting > 0 ? Text('{0} کامنت‌شیت منتظر پاسخ'.trArgs([faDigits(waiting)])) : null,
      trailing: const Icon(Icons.chevron_left),
      onTap: () => _open(waiting > 0 ? 3 : 0),
    );
  }
}

// ---------------------------------------------------------------- server settings (admin)

/// Address of the portal, e-mail (SMTP) and SMS gateway used for codes, invitations and notices.
class PortalServerSettingsPage extends StatefulWidget {
  const PortalServerSettingsPage({super.key});
  @override
  State<PortalServerSettingsPage> createState() => _PortalServerSettingsPageState();
}

class _PortalServerSettingsPageState extends State<PortalServerSettingsPage> {
  Map<String, dynamic>? s;
  final c = <String, TextEditingController>{};
  String secure = 'tls';
  String smsMethod = 'GET';

  Future<void> _testMail() async {
    final to = await promptText(context, 'ایمیل آزمایشی به'.tr, ok: 'ارسال'.tr);
    if (to == null || to.trim().isEmpty || !mounted) return;
    try {
      final r = await context.read<Api>().tool('portal_test_email', {'to': to.trim()});
      if (mounted) toast(context, r['ok'] == true ? 'ایمیل فرستاده شد'.tr : 'خطا: {0}'.trArgs([r['error']]));
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  TextEditingController _c(String k, Object? v) => c.putIfAbsent(k, () => TextEditingController(text: v == null ? '' : '$v'));

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await context.read<Api>().tool('get_settings');
      if (!mounted) return;
      final smtp = _map(r['smtp']), sms = _map(r['sms']), portal = _map(r['portal']);
      secure = '${smtp['secure'] ?? 'tls'}';
      smsMethod = '${sms['method'] ?? 'GET'}';
      for (final e in {'host': smtp['host'], 'port': smtp['port'], 'user': smtp['user'], 'pass': smtp['pass'], 'from_email': smtp['from_email'],
        'from_name': smtp['from_name']}.entries) {
        _c('smtp.${e.key}', e.value);
      }
      _c('sms.url', sms['url']);
      _c('sms.body', sms['body']);
      _c('portal.url', portal['url']);
      _c('portal.title', portal['title']);
      _c('portal.upload_ext', ((portal['upload_ext'] ?? []) as List).join(', '));
      _c('portal.max_upload_mb', portal['max_upload_mb']);
      setState(() => s = r);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _save() async {
    String v(String k) => c[k]!.text.trim();
    final ok = await _run(
        context,
        () => context.read<Api>().tool('save_settings', {
              'smtp': {
                'host': v('smtp.host'),
                'port': int.tryParse(v('smtp.port')) ?? 587,
                'secure': secure,
                'user': v('smtp.user'),
                'pass': c['smtp.pass']!.text,
                'from_email': v('smtp.from_email'),
                'from_name': v('smtp.from_name'),
                'verify': true,
              },
              'sms': {'url': v('sms.url'), 'method': smsMethod, 'body': v('sms.body')},
              'portal': {
                'url': v('portal.url'),
                'title': v('portal.title'),
                'upload_ext': v('portal.upload_ext'),
                'max_upload_mb': int.tryParse(v('portal.max_upload_mb')) ?? 50,
              },
            }),
        'ذخیره شد'.tr);
    if (ok) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    if (s == null) return Scaffold(appBar: AppBar(title: Text('درگاه کارفرما و ایمیل'.tr)), body: const Center(child: CircularProgressIndicator()));
    Widget f(String k, String label, {bool ltr = true, bool secret = false, String? hint}) => TextField(
          controller: c[k],
          obscureText: secret,
          textDirection: ltr ? TextDirection.ltr : null,
          decoration: InputDecoration(labelText: label, hintText: hint),
        );
    return Scaffold(
      appBar: AppBar(title: Text('درگاه کارفرما و ایمیل'.tr)),
      body: ListView(padding: const EdgeInsets.all(16), children: [
        Text('درگاه'.tr, style: tt.titleMedium),
        Text(('زیردامنه (مثلاً portal.example.com) را در کنترل پنل هاست بسازید و ریشهٔ آن را همان پوشهٔ TaskMAN بگذارید. ' 'روی آن نشانی فقط درگاه باز می‌شود و هیچ بخش دیگری از برنامه در دسترس نیست. اگر خالی بماند درگاه زیر /portal همین سرور است.').tr,
            style: tt.bodySmall),
        f('portal.url', 'نشانی درگاه'.tr, hint: 'https://portal.example.com'),
        f('portal.title', 'عنوان صفحهٔ ورود (نام شرکت شما)'.tr, ltr: false),
        f('portal.upload_ext', 'پسوندهای مجاز بارگذاری کارفرما'.tr),
        f('portal.max_upload_mb', 'حداکثر حجم هر فایل (مگابایت)'.tr),
        const Divider(height: 32),
        Row(children: [
          Expanded(child: Text('ایمیل خروجی (SMTP)'.tr, style: tt.titleMedium)),
          Chip(label: Text(s!['smtp_ready'] == true ? 'آماده'.tr : 'تنظیم نشده'.tr)),
        ]),
        Text('برای کد ورود، دعوت‌نامه، خبر انتشار مدارک و پاسخ کامنت‌ها. اطلاعات را از بخش ایمیل کنترل پنل هاست بردارید (مثلاً mail.example.com، پورت 465 با SSL یا 587 با TLS).'.tr,
            style: tt.bodySmall),
        f('smtp.host', 'سرور SMTP'.tr, hint: 'mail.example.com'),
        Row(children: [
          Expanded(child: f('smtp.port', 'پورت'.tr)),
          const SizedBox(width: 8),
          Expanded(
            child: DropdownButtonFormField<String>(
              initialValue: secure,
              decoration: InputDecoration(labelText: 'امنیت'.tr),
              items: [
                DropdownMenuItem(value: 'ssl', child: Text('SSL (465)')),
                DropdownMenuItem(value: 'tls', child: Text('STARTTLS (587)')),
                DropdownMenuItem(value: 'none', child: Text('بدون رمزنگاری'.tr)),
              ],
              onChanged: (v) => secure = v ?? secure,
            ),
          ),
        ]),
        f('smtp.user', 'نام کاربری'.tr),
        f('smtp.pass', 'رمز'.tr, secret: true),
        f('smtp.from_email', 'ایمیل فرستنده'.tr, hint: 'docs@example.com'),
        f('smtp.from_name', 'نام فرستنده'.tr, ltr: false),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: OutlinedButton.icon(onPressed: _testMail, icon: const Icon(Icons.outgoing_mail), label: Text('ایمیل آزمایشی'.tr)),
        ),
        const Divider(height: 32),
        Row(children: [
          Expanded(child: Text('پیامک (کد ورود پیامکی)'.tr, style: tt.titleMedium)),
          Chip(label: Text(s!['sms_ready'] == true ? 'آماده'.tr : 'تنظیم نشده'.tr)),
        ]),
        Text('نشانی وب‌سرویس پنل پیامک با {to} و {text}؛ مثلاً https://api.kavenegar.com/v1/KEY/sms/send.json?receptor={to}&message={text}'.tr,
            style: tt.bodySmall),
        f('sms.url', 'نشانی وب‌سرویس'.tr),
        DropdownButtonFormField<String>(
          initialValue: smsMethod,
          decoration: InputDecoration(labelText: 'روش'.tr),
          items: const [DropdownMenuItem(value: 'GET', child: Text('GET')), DropdownMenuItem(value: 'POST', child: Text('POST'))],
          onChanged: (v) => smsMethod = v ?? smsMethod,
        ),
        f('sms.body', 'بدنهٔ POST (اختیاری؛ JSON یا فرم با {to} و {text})'.tr),
        const SizedBox(height: 16),
        FilledButton.icon(onPressed: _save, icon: const Icon(Icons.save), label: Text('ذخیره'.tr)),
      ]),
    );
  }
}
