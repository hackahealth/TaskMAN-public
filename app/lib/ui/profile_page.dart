import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../models.dart';
import '../store.dart';
import '../l10n.dart';

Map<String, String> get _companyFields => {'name': 'نام شرکت'.tr, 'role': 'نقش (کارفرما، مشاور، پیمانکار…)'.tr, 'code': 'کد'.tr, 'phone': 'تلفن'.tr, 'email': 'ایمیل'.tr};
Map<String, String> get _personFields => {'name': 'نام'.tr, 'role': 'سمت'.tr, 'company': 'شرکت'.tr, 'phone': 'تلفن'.tr, 'email': 'ایمیل'.tr};
Map<String, String> get _generalFields => {
  'address': 'آدرس'.tr,
  'location': 'موقعیت / ساختگاه'.tr,
  'capacity': 'ظرفیت / مشخصهٔ اصلی'.tr,
  'phone': 'تلفن'.tr,
  'email': 'ایمیل'.tr,
  'notes': 'یادداشت'.tr,
};

/// Read-only view of the project profile (شناسنامه) with an edit button.
class ProfileTab extends StatelessWidget {
  const ProfileTab(this.p, {super.key});
  final Project p;

  @override
  Widget build(BuildContext context) {
    final prof = p.profileMap;
    final companies = ((prof['companies'] ?? []) as List).whereType<Map>().toList();
    final people = ((prof['people'] ?? []) as List).whereType<Map>().toList();
    Widget kv(String k, String? v) => v == null || v.trim().isEmpty
        ? const SizedBox.shrink()
        : ListTile(dense: true, title: Text(k), subtitle: SelectableText(v), onLongPress: () => Clipboard.setData(ClipboardData(text: v)));
    return ListView(padding: const EdgeInsets.only(bottom: 24), children: [
      Align(
        alignment: AlignmentDirectional.centerEnd,
        child: Padding(
          padding: const EdgeInsets.all(8),
          child: FilledButton.tonalIcon(
            icon: const Icon(Icons.edit),
            label: Text('ویرایش شناسنامه'.tr),
            onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ProfileEditPage(p))),
          ),
        ),
      ),
      kv('کد پروژه'.tr, p.code),
      kv('کارفرما'.tr, p.clientName),
      kv('کد پروژه نزد کارفرما'.tr, p.clientCode),
      for (final e in _generalFields.entries) kv(e.value, prof[e.key]?.toString()),
      if (companies.isNotEmpty) ListTile(title: Text('شرکت‌ها'.tr), dense: true),
      for (final c in companies)
        ListTile(
          leading: const Icon(Icons.business),
          title: Text('${c['name']}${c['role'] == null ? '' : ' · ${c['role']}'}'),
          subtitle: Text([c['code'], c['phone'], c['email']].where((x) => x != null && '$x'.isNotEmpty).join(' · ')),
        ),
      if (people.isNotEmpty) ListTile(title: Text('افراد'.tr), dense: true),
      for (final c in people)
        ListTile(
          leading: const Icon(Icons.person_outline),
          title: Text('${c['name']}${c['role'] == null ? '' : ' · ${c['role']}'}'),
          subtitle: Text([c['company'], c['phone'], c['email']].where((x) => x != null && '$x'.isNotEmpty).join(' · ')),
        ),
      if (p.code == null && p.clientName == null && prof.isEmpty)
        Padding(
          padding: EdgeInsets.all(24),
          child: Text(('شناسنامهٔ پروژه خالی است: کد پروژه، کارفرما، شرکت‌ها، افراد، آدرس و … را اینجا ثبت کنید. ' 'هوش مصنوعی‌ها هم آن را در get_project_context می‌بینند.').tr),
        ),
    ]);
  }
}

class ProfileEditPage extends StatefulWidget {
  const ProfileEditPage(this.p, {super.key});
  final Project p;
  @override
  State<ProfileEditPage> createState() => _ProfileEditPageState();
}

class _ProfileEditPageState extends State<ProfileEditPage> {
  late final code = TextEditingController(text: widget.p.code);
  late final clientName = TextEditingController(text: widget.p.clientName);
  late final clientCode = TextEditingController(text: widget.p.clientCode);
  late final Map<String, TextEditingController> general;
  late final List<Map<String, TextEditingController>> companies;
  late final List<Map<String, TextEditingController>> people;

  @override
  void initState() {
    super.initState();
    final prof = widget.p.profileMap;
    general = {for (final k in _generalFields.keys) k: TextEditingController(text: prof[k]?.toString())};
    companies = [for (final c in ((prof['companies'] ?? []) as List).whereType<Map>()) _row(_companyFields.keys, c)];
    people = [for (final c in ((prof['people'] ?? []) as List).whereType<Map>()) _row(_personFields.keys, c)];
  }

  Map<String, TextEditingController> _row(Iterable<String> keys, [Map? v]) =>
      {for (final k in keys) k: TextEditingController(text: v?[k]?.toString())};

  String? _t(TextEditingController c) => c.text.trim().isEmpty ? null : c.text.trim();

  Future<void> _save() async {
    List<Map<String, String>> list(List<Map<String, TextEditingController>> rows) => [
          for (final r in rows)
            if (_t(r['name']!) != null) {for (final e in r.entries) if (_t(e.value) != null) e.key: _t(e.value)!},
        ];
    final prof = <String, Object>{
      for (final e in general.entries) if (_t(e.value) != null) e.key: _t(e.value)!,
      'companies': list(companies),
      'people': list(people),
    };
    final p = widget.p
      ..code = _t(code)
      ..clientName = _t(clientName)
      ..clientCode = _t(clientCode)
      ..profile = jsonEncode(prof);
    await context.read<AppState>().saveProject(p);
    if (mounted) Navigator.pop(context);
  }

  Widget _field(TextEditingController c, String label, {bool ltr = false, int lines = 1}) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 4),
        child: TextField(
          controller: c,
          maxLines: lines,
          minLines: 1,
          textDirection: ltr ? TextDirection.ltr : null,
          decoration: InputDecoration(labelText: label, border: const OutlineInputBorder(), isDense: true),
        ),
      );

  Widget _rows(String title, List<Map<String, TextEditingController>> rows, Map<String, String> fields, IconData icon) =>
      Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          Expanded(child: Text(title, style: Theme.of(context).textTheme.titleMedium)),
          TextButton.icon(
              onPressed: () => setState(() => rows.add(_row(fields.keys))), icon: const Icon(Icons.add), label: Text('افزودن'.tr)),
        ]),
        for (final r in rows)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(8),
              child: Column(children: [
                Row(children: [
                  Icon(icon),
                  const Spacer(),
                  IconButton(icon: const Icon(Icons.delete_outline), onPressed: () => setState(() => rows.remove(r))),
                ]),
                for (final e in fields.entries) _field(r[e.key]!, e.value, ltr: e.key == 'phone' || e.key == 'email'),
              ]),
            ),
          ),
      ]);

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text('شناسنامهٔ {0}'.trArgs([widget.p.name])),
        actions: [IconButton(icon: const Icon(Icons.check), tooltip: 'ذخیره'.tr, onPressed: _save)],
      ),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        _field(code, 'کد پروژه (داخلی)'.tr, ltr: true),
        _field(clientName, 'کارفرما'.tr),
        _field(clientCode, 'کد پروژه نزد کارفرما'.tr, ltr: true),
        for (final e in _generalFields.entries)
          _field(general[e.key]!, e.value, ltr: e.key == 'phone' || e.key == 'email', lines: e.key == 'notes' || e.key == 'address' ? 3 : 1),
        const SizedBox(height: 12),
        _rows('شرکت‌ها'.tr, companies, _companyFields, Icons.business),
        const SizedBox(height: 12),
        _rows('افراد'.tr, people, _personFields, Icons.person_outline),
        const SizedBox(height: 12),
        FilledButton.icon(onPressed: _save, icon: const Icon(Icons.save), label: Text('ذخیره'.tr)),
      ]),
    );
  }
}
