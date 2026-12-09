import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../models.dart';
import 'common.dart';
import '../l10n.dart';

Map<String, String> get _kindLabels => {'document': 'مدارک فنی (نقشه، محاسبات، گزارش…)'.tr, 'letter': 'نامه‌ها'.tr, 'transmittal': 'ترنسمیتال‌ها'.tr};
const _roles = ['author', 'reviewer', 'approver'];

/// The person's name an AI signs documents with.
Future<bool> editAiName(BuildContext context, Map<String, dynamic> a) async {
  final first = TextEditingController(text: a['first_name'] as String?);
  final last = TextEditingController(text: a['last_name'] as String?);
  final title = TextEditingController(text: a['title'] as String?);
  final nameEn = TextEditingController(text: a['name_en'] as String?);
  final titleEn = TextEditingController(text: a['title_en'] as String?);
  final initials = TextEditingController(text: a['initials'] as String?);
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text('نام {0}'.trArgs([a['name']])),
      content: SizedBox(
        width: 400,
        child: SingleChildScrollView(child: Column(mainAxisSize: MainAxisSize.min, children: [
          Text('این نام به جای نام مدل روی اسناد، نامه‌ها و ترنسمیتال‌ها می‌آید.'.tr, style: TextStyle(fontSize: 12)),
          TextField(controller: first, decoration: InputDecoration(labelText: 'نام'.tr)),
          TextField(controller: last, decoration: InputDecoration(labelText: 'نام خانوادگی'.tr)),
          TextField(controller: title, decoration: InputDecoration(labelText: 'سمت (مثلاً کارشناس برق)'.tr)),
          ...signerFormFields(nameEn, titleEn, initials),
        ])),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
        FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ذخیره'.tr)),
      ],
    ),
  );
  if (ok != true || !context.mounted) return false;
  try {
    await context.read<Api>().tool('set_ai_name', {
      'agent_id': a['id'],
      'first_name': first.text.trim(),
      'last_name': last.text.trim(),
      'title': title.text.trim(),
      'name_en': nameEn.text.trim(),
      'title_en': titleEn.text.trim(),
      'initials': initials.text.trim(),
    });
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

/// English name / title and abbreviation: English documents carry the English name, some documents only initials.
List<Widget> signerFormFields(TextEditingController nameEn, TextEditingController titleEn, TextEditingController initials) => [
      const SizedBox(height: 8),
      Text('برای اسناد انگلیسی و اسنادی که نام را مخفف می‌نویسند:'.tr, style: TextStyle(fontSize: 12)),
      TextField(
          controller: nameEn,
          textDirection: TextDirection.ltr,
          decoration: InputDecoration(labelText: 'نام انگلیسی'.tr, hintText: 'Yaghoob Tayyebi')),
      TextField(
          controller: titleEn,
          textDirection: TextDirection.ltr,
          decoration: InputDecoration(labelText: 'سمت به انگلیسی'.tr, hintText: 'Electrical Engineer')),
      TextField(
          controller: initials,
          textDirection: TextDirection.ltr,
          decoration: InputDecoration(labelText: 'مخفف نام'.tr, hintText: 'Y.T.')),
    ];

String signerText(Map<String, dynamic>? s) {
  if (s == null) return '—';
  final n = (s['name'] ?? '') as String;
  final who = n.isNotEmpty ? n : (s['type'] == 'ai' ? '{0} (بدون نام!)'.trArgs([s['agent'] ?? 'هوش مصنوعی'.tr]) : '—');
  final other = [s['name_en'], s['initials']].where((v) => v is String && v.isNotEmpty).join(' · ');
  final t = (s['title'] ?? '') != '' ? '$who — ${s['title']}' : who;
  return other.isEmpty ? t : '$t ($other)';
}

/// Pick a signer: an AI (by its person name), a user, a name used before, a new name, or nobody.
Future<Map<String, dynamic>?> _pick(BuildContext context, Map<String, dynamic> cand, String label) async {
  final ai = ((cand['ai'] ?? []) as List).cast<Map<String, dynamic>>();
  final users = ((cand['users'] ?? []) as List).cast<Map<String, dynamic>>();
  final names = ((cand['names'] ?? []) as List).cast<Map<String, dynamic>>();
  final r = await showDialog<Map<String, dynamic>>(
    context: context,
    builder: (ctx) => SimpleDialog(title: Text(label), children: [
      if (ai.isNotEmpty) Padding(padding: EdgeInsets.fromLTRB(24, 8, 24, 0), child: Text('هوش مصنوعی‌ها (با نامی که داده‌اید)'.tr)),
      for (final a in ai)
        SimpleDialogOption(
          onPressed: () => Navigator.pop(ctx, {'type': 'ai', 'id': a['id']}),
          child: ListTile(
            dense: true,
            leading: const Icon(Icons.smart_toy_outlined),
            title: Text((a['name'] ?? '') == '' ? '{0} — هنوز نامی ندارد'.trArgs([a['agent']]) : '${a['name']}'),
            subtitle: Text([a['agent'], if ((a['title'] ?? '') != '') a['title']].join(' · ')),
          ),
        ),
      if (users.isNotEmpty) Padding(padding: EdgeInsets.fromLTRB(24, 8, 24, 0), child: Text('کاربران'.tr)),
      for (final u in users)
        SimpleDialogOption(
          onPressed: () => Navigator.pop(ctx, {'type': 'user', 'id': u['id']}),
          child: ListTile(dense: true, leading: const Icon(Icons.person_outline), title: Text('${u['name']}'), subtitle: Text('${u['title'] ?? ''}')),
        ),
      if (names.isNotEmpty) Padding(padding: EdgeInsets.fromLTRB(24, 8, 24, 0), child: Text('نام‌های قبلی'.tr)),
      for (final n in names)
        SimpleDialogOption(
          onPressed: () => Navigator.pop(ctx, {
            'type': 'name',
            'name': n['name'],
            'title': n['title'],
            'name_en': n['name_en'],
            'title_en': n['title_en'],
            'initials': n['initials'],
          }),
          child: ListTile(dense: true, leading: const Icon(Icons.badge_outlined), title: Text('${n['name']}'), subtitle: Text('${n['title'] ?? ''}')),
        ),
      const Divider(),
      SimpleDialogOption(
        onPressed: () => Navigator.pop(ctx, {'type': 'new'}),
        child: ListTile(dense: true, leading: Icon(Icons.person_add_alt), title: Text('نام دیگر…'.tr)),
      ),
      SimpleDialogOption(
        onPressed: () => Navigator.pop(ctx, {'type': 'none'}),
        child: ListTile(dense: true, leading: Icon(Icons.clear), title: Text('هیچ‌کس'.tr)),
      ),
    ]),
  );
  if (r == null || r['type'] != 'new' || !context.mounted) return r;
  final name = TextEditingController();
  final title = TextEditingController();
  final nameEn = TextEditingController();
  final titleEn = TextEditingController();
  final initials = TextEditingController();
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(label),
      content: SingleChildScrollView(child: Column(mainAxisSize: MainAxisSize.min, children: [
        TextField(controller: name, autofocus: true, decoration: InputDecoration(labelText: 'نام و نام خانوادگی'.tr)),
        TextField(controller: title, decoration: InputDecoration(labelText: 'سمت (اختیاری)'.tr)),
        ...signerFormFields(nameEn, titleEn, initials),
      ])),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
        FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('تأیید'.tr)),
      ],
    ),
  );
  if (ok != true || name.text.trim().isEmpty) return null;
  return {
    'type': 'name',
    'name': name.text.trim(),
    'title': title.text.trim(),
    'name_en': nameEn.text.trim(),
    'title_en': titleEn.text.trim(),
    'initials': initials.text.trim(),
  };
}

/// Who prepares / checks / approves documents, letters and transmittals of a project (its defaults).
class SignersPage extends StatefulWidget {
  const SignersPage({super.key, required this.p});
  final Project p;
  @override
  State<SignersPage> createState() => _SignersPageState();
}

class _SignersPageState extends State<SignersPage> {
  Map<String, dynamic>? d;
  String? error;
  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await api.tool('get_document_signers', {'project_id': widget.p.id});
      if (mounted) setState(() => d = r);
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    }
  }

  Future<void> _set(String kind, String role, String label) async {
    final s = await _pick(context, (d!['candidates'] as Map).cast<String, dynamic>(), label);
    if (s == null || !mounted) return;
    try {
      await api.tool('set_document_signers', {
        'project_id': widget.p.id,
        'signers': [
          {'kind': kind, 'role': role, 'signer': s['type'] == 'none' ? null : s}
        ],
      });
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _labels() async {
    final l = (d!['labels'] as Map).cast<String, dynamic>();
    final c = {for (final r in _roles) r: TextEditingController(text: l[r] as String?)};
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('عنوان نقش‌ها'.tr),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          Text('مثلاً «کنترل‌کننده» را «بازبین» یا «Checked by» بنویسید. خالی = پیش‌فرض.'.tr, style: TextStyle(fontSize: 12)),
          for (final r in _roles) TextField(controller: c[r], decoration: InputDecoration(labelText: r)),
        ]),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ذخیره'.tr)),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    try {
      await api.tool('save_settings', {
        'signer_labels': {for (final r in _roles) r: c[r]!.text.trim()}
      });
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (d == null) {
      return Scaffold(
          appBar: AppBar(title: Text('امضاکنندگان اسناد'.tr)),
          body: error == null ? const Center(child: CircularProgressIndicator()) : EmptyHint(error!, icon: Icons.cloud_off));
    }
    final labels = (d!['labels'] as Map).cast<String, dynamic>();
    final defs = ((d!['defaults'] is Map ? d!['defaults'] : {}) as Map).cast<String, dynamic>();
    return Scaffold(
      appBar: AppBar(title: Text('امضاکنندگان — {0}'.trArgs([widget.p.name])), actions: [
        IconButton(icon: const Icon(Icons.label_outline), tooltip: 'عنوان نقش‌ها'.tr, onPressed: _labels),
      ]),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        Text(('روی هر سند، نامه و ترنسمیتال این پروژه همین نام‌ها دیده می‌شود (نه نام مدل‌ها). ' 'برای یک سند خاص می‌توانید در جزئیات همان سند نام دیگری بگذارید.').tr, style: TextStyle(fontSize: 12)),
        const SizedBox(height: 8),
        for (final k in _kindLabels.entries)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(8),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Padding(padding: const EdgeInsets.all(8), child: Text(k.value, style: Theme.of(context).textTheme.titleMedium)),
                for (final r in _roles)
                  ListTile(
                    dense: true,
                    title: Text('${labels[r]}'),
                    subtitle: Text(signerText(((defs[k.key] ?? {}) as Map).cast<String, dynamic>()[r] as Map<String, dynamic>?)),
                    trailing: const Icon(Icons.edit),
                    onTap: () => _set(k.key, r, '${labels[r]} — ${k.value}'),
                  ),
              ]),
            ),
          ),
      ]),
    );
  }
}

/// One document's own signers (instead of the project defaults).
Future<bool> editDocumentSigners(BuildContext context, String fileId) async {
  final api = context.read<Api>();
  Map<String, dynamic> d;
  try {
    d = await api.tool('get_document_signers', {'file_id': fileId});
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
  if (!context.mounted) return false;
  var changed = false;
  await showDialog(
    context: context,
    builder: (ctx) => StatefulBuilder(builder: (ctx, set) {
      final labels = (d['labels'] as Map).cast<String, dynamic>();
      final res = (d['resolved'] as Map).cast<String, dynamic>();
      return AlertDialog(
        title: Text('امضاکنندگان این سند'.tr),
        content: SizedBox(
          width: 440,
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            for (final r in _roles)
              ListTile(
                title: Text('${labels[r]}'),
                subtitle: Text([
                  signerText(res[r] as Map<String, dynamic>?),
                  if (res[r] != null) (res[r]['source'] == 'document' ? 'مخصوص این سند'.tr : 'پیش‌فرض پروژه'.tr),
                ].join(' · ')),
                trailing: const Icon(Icons.edit),
                onTap: () async {
                  final s = await _pick(ctx, (d['candidates'] as Map).cast<String, dynamic>(), '${labels[r]}');
                  if (s == null) return;
                  try {
                    await api.tool('set_document_signers', {
                      'file_id': fileId,
                      'signers': [
                        {'role': r, 'signer': s['type'] == 'none' ? null : s}
                      ],
                    });
                    d = await api.tool('get_document_signers', {'file_id': fileId});
                    changed = true;
                    set(() {});
                  } on ApiException catch (e) {
                    if (ctx.mounted) toast(ctx, e.message);
                  }
                },
              ),
            Text('«هیچ‌کس» برای این سند = برگشت به پیش‌فرض پروژه.'.tr, style: TextStyle(fontSize: 12)),
          ]),
        ),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr))],
      );
    }),
  );
  return changed;
}

/// On the project's front page while its signers are not chosen.
class SignersMissingBanner extends StatefulWidget {
  const SignersMissingBanner(this.p, {super.key});
  final Project p;
  @override
  State<SignersMissingBanner> createState() => _SignersMissingBannerState();
}

class _SignersMissingBannerState extends State<SignersMissingBanner> {
  bool? missing;

  @override
  void initState() {
    super.initState();
    _check();
  }

  Future<void> _check() async {
    try {
      final r = await context.read<Api>().tool('get_document_signers', {'project_id': widget.p.id});
      if (mounted) setState(() => missing = r['missing'] == true);
    } catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    if (missing != true) {
      return ListTile(
        dense: true,
        leading: const Icon(Icons.draw_outlined),
        title: Text('امضاکنندگان اسناد (تهیه، کنترل، تأیید)'.tr),
        trailing: const Icon(Icons.chevron_left),
        onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => SignersPage(p: widget.p))).then((_) => _check()),
      );
    }
    return Card(
      color: Colors.orange.withValues(alpha: 0.10),
      child: ListTile(
        leading: Icon(Icons.draw_outlined, color: Colors.orange.shade800),
        title: Text('برای این پروژه تعیین نشده چه کسی اسناد را تهیه، کنترل و تأیید می‌کند'.tr),
        subtitle: Text('کدام مدل (با نامی که به آن داده‌اید)، شما یا شخص دیگری نامش روی اسناد، نامه‌ها و ترنسمیتال‌ها بیاید؟'.tr),
        isThreeLine: true,
        trailing: FilledButton(
          onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => SignersPage(p: widget.p))).then((_) => _check()),
          child: Text('تعیین'.tr),
        ),
      ),
    );
  }
}
