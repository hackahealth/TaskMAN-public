import 'dart:convert';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

/// 2.2 company bank, project parties (ارکان پروژه) and the design paradigm.

const partyRoles = <String, String>{
  'client': 'کارفرما',
  'consultant': 'مشاور',
  'contractor': 'پیمانکار',
  'own': 'شرکت خودمان',
  'supervisor': 'ناظر',
};

Future<Map<String, dynamic>?> _companyDialog(BuildContext context, {Map<String, dynamic>? company}) async {
  final name = TextEditingController(text: company?['name'] ?? '');
  final nameEn = TextEditingController(text: company?['name_en'] ?? '');
  final short = TextEditingController(text: company?['short_name'] ?? '');
  final phone = TextEditingController(text: company?['phone'] ?? '');
  final email = TextEditingController(text: company?['email'] ?? '');
  String? logo;
  final api = context.read<Api>();
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => AlertDialog(
        title: Text(company == null ? 'شرکت جدید'.tr : 'ویرایش شرکت'.tr),
        content: SizedBox(
          width: 480,
          child: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                TextField(controller: name, decoration: InputDecoration(labelText: 'نام رسمی شرکت'.tr)),
                TextField(controller: nameEn, decoration: InputDecoration(labelText: 'نام انگلیسی'.tr)),
                TextField(controller: short, decoration: InputDecoration(labelText: 'نام مخفف'.tr)),
                TextField(controller: phone, decoration: InputDecoration(labelText: 'تلفن'.tr)),
                TextField(controller: email, decoration: InputDecoration(labelText: 'ایمیل'.tr)),
                const SizedBox(height: 8),
                OutlinedButton.icon(
                  icon: const Icon(Icons.image_outlined),
                  label: Text(logo != null ? 'لوگو انتخاب شد'.tr : 'انتخاب لوگو (PNG/JPEG)'.tr),
                  onPressed: () async {
                    final r = await FilePicker.pickFiles(type: FileType.custom, allowedExtensions: ['png', 'jpg', 'jpeg']);
                    if (r.isEmpty) return;
                    final b = await r.single.readAsBytes();
                    set(() => logo = base64Encode(b));
                  },
                ),
              ],
            ),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('ذخیره'.tr)),
        ],
      ),
    ),
  );
  if (ok != true || name.text.trim().isEmpty) return null;
  final r = await api.tool('save_company', {
    if (company != null) 'company_id': company['id'],
    'name': name.text.trim(),
    'name_en': nameEn.text.trim(),
    'short_name': short.text.trim(),
    'phone': phone.text.trim(),
    'email': email.text.trim(),
    'logo_base64': ?logo,
  });
  if (r['duplicate_of'] != null && context.mounted) toast(context, 'این شرکت از قبل در بانک بود.'.tr);
  return Map<String, dynamic>.from(r['company']);
}

class CompaniesPage extends StatefulWidget {
  const CompaniesPage({super.key});
  @override
  State<CompaniesPage> createState() => _CompaniesPageState();
}

class _CompaniesPageState extends State<CompaniesPage> {
  Future<Map<String, dynamic>>? data;
  final q = TextEditingController();
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() => data = context.read<Api>().tool('list_companies', {'query': q.text.trim(), 'limit': 500}));

  Future<void> _import() async {
    final api = context.read<Api>();
    try {
      final p = await api.tool('import_companies', {});
      final add = ((p['companies'] ?? []) as List).where((c) => c['already_in_bank'] != true).toList();
      if (!mounted) return;
      if (add.isEmpty) {
        toast(context, 'شرکت تازه‌ای در شناسنامهٔ پروژه‌ها نبود.'.tr);
        return;
      }
      final go = await confirm(context, 'این {0} شرکت از شناسنامهٔ پروژه‌ها به بانک اضافه شوند؟\n{1}'.trArgs([add.length, add.map((c) => c['name']).join('، ')]));
      if (!go) return;
      await api.tool('import_companies', {'apply': true});
      _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text('بانک شرکت‌ها'.tr),
      actions: [IconButton(icon: const Icon(Icons.download_outlined), tooltip: 'ورود از شناسنامهٔ پروژه‌ها'.tr, onPressed: _import)],
    ),
    floatingActionButton: FloatingActionButton(
      onPressed: () async {
        try {
          if (await _companyDialog(context) != null) _load();
        } catch (e) {
          if (context.mounted) toast(context, '$e');
        }
      },
      child: const Icon(Icons.add),
    ),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.all(8),
          child: TextField(
            controller: q,
            onSubmitted: (_) => _load(),
            decoration: InputDecoration(prefixIcon: const Icon(Icons.search), labelText: 'جستجوی شرکت'.tr),
          ),
        ),
        Expanded(
          child: FutureBuilder<Map<String, dynamic>>(
            future: data,
            builder: (_, s) {
              if (s.hasError) return EmptyHint('${s.error}');
              if (!s.hasData) return const Center(child: CircularProgressIndicator());
              final list = (s.data!['companies'] ?? []) as List;
              if (list.isEmpty) return EmptyHint('هنوز شرکتی در بانک نیست.'.tr);
              return ListView(
                children: [
                  for (final c in list)
                    ListTile(
                      leading: Icon(c['has_logo'] == true ? Icons.image : Icons.business),
                      title: Text('${c['name']}${c['name_en'] != null && c['name_en'] != '' ? ' · ${c['name_en']}' : ''}'),
                      subtitle: Text(((c['projects'] ?? []) as List).map((p) => '${p['project']} (${(partyRoles[p['role']] ?? p['role']).toString().tr})').join('، ')),
                      onTap: () async {
                        try {
                          if (await _companyDialog(context, company: Map<String, dynamic>.from(c)) != null) _load();
                        } catch (e) {
                          if (context.mounted) toast(context, '$e');
                        }
                      },
                    ),
                ],
              );
            },
          ),
        ),
      ],
    ),
  );
}

/// Parties of one project: pick a company from the bank, add a new one, "not known yet" or "none in this project".
class ProjectPartiesPage extends StatefulWidget {
  const ProjectPartiesPage({super.key, required this.projectId, required this.projectName, this.canEdit = true});
  final String projectId, projectName;
  final bool canEdit;
  @override
  State<ProjectPartiesPage> createState() => _ProjectPartiesPageState();
}

class _ProjectPartiesPageState extends State<ProjectPartiesPage> {
  Future<Map<String, dynamic>>? data;
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() => data = context.read<Api>().tool('get_project_parties', {'project_id': widget.projectId}));

  Future<void> _set(String role, Object value) async {
    try {
      await context.read<Api>().tool('set_project_parties', {
        'project_id': widget.projectId,
        'parties': {role: value},
      });
      _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
  }

  Future<void> _pick(String role) async {
    final api = context.read<Api>();
    final all = ((await api.tool('list_companies', {'limit': 500}))['companies'] ?? []) as List;
    if (!mounted) return;
    final choice = await showDialog<Object>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text('{0} این پروژه'.trArgs([partyRoles[role]!.tr])),
        children: [
          SimpleDialogOption(onPressed: () => Navigator.pop(ctx, 'new'), child: ListTile(leading: const Icon(Icons.add_business), title: Text('شرکت جدید…'.tr))),
          SimpleDialogOption(onPressed: () => Navigator.pop(ctx, 'unknown'), child: ListTile(leading: const Icon(Icons.help_outline), title: Text('هنوز مشخص نیست'.tr))),
          SimpleDialogOption(onPressed: () => Navigator.pop(ctx, 'none'), child: ListTile(leading: const Icon(Icons.block), title: Text('در این پروژه ندارد'.tr))),
          const Divider(),
          for (final c in all)
            SimpleDialogOption(
              onPressed: () => Navigator.pop(ctx, {'company_id': c['id']}),
              child: ListTile(leading: Icon(c['has_logo'] == true ? Icons.image : Icons.business), title: Text('${c['name']}')),
            ),
        ],
      ),
    );
    if (choice == null || !mounted) return;
    if (choice == 'new') {
      try {
        final c = await _companyDialog(context);
        if (c != null) await _set(role, {'company_id': c['id']});
      } catch (e) {
        if (mounted) toast(context, '$e');
      }
      return;
    }
    await _set(role, choice);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('ارکان پروژهٔ {0}'.trArgs([widget.projectName]))),
    body: FutureBuilder<Map<String, dynamic>>(
      future: data,
      builder: (_, s) {
        if (s.hasError) return EmptyHint('${s.error}');
        if (!s.hasData) return const Center(child: CircularProgressIndicator());
        final parties = (s.data!['parties'] ?? []) as List;
        return ListView(
          padding: const EdgeInsets.all(8),
          children: [
            Text('برای هر نقش، شرکت را از بانک انتخاب کنید؛ نام و لوگوی آن در شناسنامه و سربرگ اسناد می‌آید.'.tr),
            for (final p in parties)
              Card(
                child: ListTile(
                  leading: Icon(p['status'] == 'set' ? Icons.business : (p['status'] == 'none' ? Icons.block : Icons.help_outline)),
                  title: Text((partyRoles[p['role']] ?? p['role']).toString().tr),
                  subtitle: Text(switch (p['status']) {
                    'set' => '${p['company']?['name'] ?? ''}',
                    'none' => 'در این پروژه ندارد'.tr,
                    'unknown' => 'هنوز مشخص نیست'.tr,
                    _ => 'تعیین نشده'.tr,
                  }),
                  trailing: widget.canEdit ? const Icon(Icons.edit_outlined) : null,
                  onTap: widget.canEdit ? () => _pick(p['role']) : null,
                ),
              ),
          ],
        );
      },
    ),
  );
}

/// The workspace design paradigm: approved sections, a proposal from an AI to approve or reject.
class DesignParadigmPage extends StatefulWidget {
  const DesignParadigmPage({super.key});
  @override
  State<DesignParadigmPage> createState() => _DesignParadigmPageState();
}

class _DesignParadigmPageState extends State<DesignParadigmPage> {
  Future<Map<String, dynamic>>? data;
  static const sectionNames = <String, String>{
    'writing': 'نگارش و لحن',
    'presentation': 'قالب ارائه، جدول و نقشه',
    'coding_and_revisions': 'کدگذاری، نام فایل و بازنگری',
    'design_inputs': 'ورودی‌های طراحی',
    'calculation_and_decisions': 'روش محاسبه و ثبت تصمیم',
    'coordination': 'هماهنگی بین رشته‌ها',
    'pre_issue_checklist': 'کنترل پیش از صدور',
    'project_specific_boundaries': 'مرز قواعد مشترک و قراردادی',
    'open_conflicts': 'موارد متعارض برای تصمیم',
  };
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() => data = context.read<Api>().tool('get_design_paradigm', {}));

  Future<void> _decide(bool approve) async {
    try {
      await context.read<Api>().tool('approve_design_paradigm', {if (!approve) 'reject': true});
      _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
  }

  Widget _sections(Map sections) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      for (final e in sectionNames.entries)
        if ((sections[e.key] ?? '').toString().trim().isNotEmpty)
          ExpansionTile(title: Text(e.value.tr), children: [Padding(padding: const EdgeInsets.all(12), child: SelectableText('${sections[e.key]}'))]),
    ],
  );

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('پارادایم طراحی'.tr)),
    body: FutureBuilder<Map<String, dynamic>>(
      future: data,
      builder: (_, s) {
        if (s.hasError) return EmptyHint('${s.error}');
        if (!s.hasData) return const Center(child: CircularProgressIndicator());
        final ap = s.data!['approved'] as Map?;
        final pr = s.data!['proposed'] as Map?;
        return ListView(
          padding: const EdgeInsets.all(8),
          children: [
            if (pr != null)
              Card(
                color: Theme.of(context).colorScheme.secondaryContainer,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    ListTile(
                      leading: const Icon(Icons.rate_review_outlined),
                      title: Text('پیشنهاد تازه از {0}'.trArgs([pr['author'] ?? 'AI'])),
                      subtitle: Text('${pr['note'] ?? ''}'),
                    ),
                    _sections(Map.from(pr['sections'] ?? {})),
                    OverflowBar(
                      alignment: MainAxisAlignment.end,
                      children: [
                        TextButton(onPressed: () => _decide(false), child: Text('رد'.tr)),
                        FilledButton(onPressed: () => _decide(true), child: Text('تأیید و انتشار'.tr)),
                      ],
                    ),
                  ],
                ),
              ),
            if (ap == null)
              ListTile(
                leading: const Icon(Icons.info_outline),
                title: Text('هنوز پارادایم تأییدشده‌ای نیست.'.tr),
                subtitle: Text('از یکی از هوش‌های مصنوعی بخواهید از آخرین اسناد تأییدشده پیش‌نویس آن را بسازد.'.tr),
              )
            else ...[
              ListTile(
                leading: const Icon(Icons.verified_outlined),
                title: Text('نسخهٔ {0} · تأیید: {1}'.trArgs([ap['version'], ap['approved_by'] ?? ''])),
              ),
              _sections(Map.from(ap['sections'] ?? {})),
            ],
          ],
        );
      },
    ),
  );
}
