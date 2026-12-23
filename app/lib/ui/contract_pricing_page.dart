import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';
import 'contracts_page.dart' show ContractDateField, contractDay, contractDayText, moneyText, plainNumber;
import 'doc_register_page.dart';

Map<String, String> get pricingModels => {
  'lump': 'مقطوع (بودجهٔ CBS و وزن)'.tr,
  'unit': 'هر مدرک (تعداد × نرخ)'.tr,
  'float': 'شناور با سقف قرارداد'.tr,
  'hourly': 'ساعتی (نفر-ساعت × نرخ)'.tr,
};

Map<String, String> get progressSteps => {
  'issued': 'ارسال شد'.tr,
  'commented': 'نظر کارفرما رسید'.tr,
  'resubmitted': 'اصلاحیه ارسال شد'.tr,
  'approved': 'تأیید کارفرما'.tr,
  'final': 'صدور جهت اجرا'.tr,
  'manual': 'دستی'.tr,
};

String _n(Object? v) {
  if (v == null) return '';
  final s = '$v';
  return s.contains('.') ? s.replaceAll(RegExp(r'\.?0+$'), '') : s;
}

/// Value, progress and earned amount of a contract: pricing model, CBS, priced documents and hours.
class ContractPricingPage extends StatefulWidget {
  const ContractPricingPage({super.key, required this.contractId, required this.projectId, required this.canEdit, required this.active});
  final String contractId, projectId;
  final bool canEdit, active;
  @override
  State<ContractPricingPage> createState() => _ContractPricingPageState();
}

class _ContractPricingPageState extends State<ContractPricingPage> {
  Map<String, dynamic>? data;
  Object? error;
  bool busy = false;
  Api get api => context.read<Api>();
  Map get d => data!;
  List<Map> get items => (d['items'] as List).cast<Map>();
  List<Map> get cbs => (d['cbs'] as List).cast<Map>();
  List<Map> get roles => (d['roles'] as List).cast<Map>();

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await api.tool('get_contract_pricing', {'contract_id': widget.contractId});
      if (mounted) {
        setState(() {
          data = r;
          error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<Map<String, dynamic>> _write(String tool, Map<String, dynamic> args) async {
    final r = await api.tool(tool, {'contract_id': widget.contractId, 'base_version': d['version'], ...args});
    if (mounted) setState(() => data = r);
    return r;
  }

  Future<void> _run(Future<void> Function() f) async {
    setState(() => busy = true);
    try {
      await f();
    } catch (e) {
      if (mounted) toast(context, '$e');
      await _load();
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _config() async {
    var pricing = '${d['pricing']}';
    final c = [for (final b in cbs) [for (final k in ['code', 'title', 'pct', 'budget']) TextEditingController(text: _n(b[k]))]];
    final r = [for (final x in roles) [for (final k in ['role', 'rate']) TextEditingController(text: _n(x[k]))]];
    final steps = {for (final k in progressSteps.keys.where((k) => k != 'manual')) k: TextEditingController(text: _n((d['steps'] as Map)[k]))};
    Widget rows(StateSetter set, String title, List<List<TextEditingController>> list, List<(String, int)> cols) => Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(padding: const EdgeInsets.only(top: 16), child: Text(title, style: Theme.of(context).textTheme.titleSmall)),
        for (final row in list)
          Row(
            children: [
              for (var j = 0; j < cols.length; j++)
                Expanded(
                  flex: cols[j].$2,
                  child: Padding(padding: const EdgeInsetsDirectional.only(end: 8), child: TextField(controller: row[j], decoration: InputDecoration(labelText: cols[j].$1, isDense: true))),
                ),
              IconButton(icon: const Icon(Icons.close), tooltip: 'حذف'.tr, onPressed: () => set(() => list.remove(row))),
            ],
          ),
        TextButton.icon(onPressed: () => set(() => list.add([for (final _ in cols) TextEditingController()])), icon: const Icon(Icons.add), label: Text('افزودن ردیف'.tr)),
      ],
    );
    await saveDialog(
      context,
      title: 'مدل قیمت، CBS و قواعد پیشرفت'.tr,
      fields: (set) => [
        DropdownButtonFormField<String>(
          initialValue: pricing,
          isExpanded: true,
          decoration: InputDecoration(labelText: 'مدل قیمت'.tr),
          items: [for (final e in pricingModels.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
          onChanged: (v) => set(() => pricing = v ?? pricing),
        ),
        rows(set, 'ساختار شکست هزینه (CBS)'.tr, c, [('کد'.tr, 2), ('شرح'.tr, 3), ('٪ مبلغ'.tr, 2), ('یا بودجه'.tr, 3)]),
        if (pricing == 'hourly') rows(set, 'نرخ نفر-ساعت'.tr, r, [('تخصص'.tr, 3), ('نرخ ساعتی'.tr, 3)]),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: Padding(padding: const EdgeInsets.only(top: 16), child: Text('درصد تجمعی هر مدرک بر اساس وضعیت آن'.tr, style: Theme.of(context).textTheme.titleSmall)),
        ),
        for (final e in steps.entries) TextField(controller: e.value, decoration: InputDecoration(labelText: progressSteps[e.key], suffixText: '٪', isDense: true)),
      ],
      save: () => _write('save_contract_pricing', {
        'pricing': pricing,
        'cbs': [
          for (final b in c)
            if (b[0].text.trim().isNotEmpty)
              {'code': b[0].text.trim(), 'title': b[1].text.trim(), 'pct': plainNumber(b[2].text).isEmpty ? '0' : plainNumber(b[2].text), 'budget': plainNumber(b[3].text)},
        ],
        'roles': [
          for (final x in r)
            if (x[0].text.trim().isNotEmpty) {'role': x[0].text.trim(), 'rate': plainNumber(x[1].text).isEmpty ? '0' : plainNumber(x[1].text)},
        ],
        'steps': {for (final e in steps.entries) e.key: plainNumber(e.value.text)},
      }),
    );
  }

  Future<void> _item([Map? i]) async {
    final p = '${d['pricing']}';
    final title = TextEditingController(text: '${i?['title'] ?? ''}');
    final nums = {
      if (p == 'lump') 'weight': 'وزن'.tr,
      if (p == 'unit' || p == 'float') ...{'qty': 'تعداد'.tr, 'unit_rate': 'نرخ واحد'.tr},
      if (p == 'hourly') 'est_hours': 'ساعت برآوردی'.tr,
      'manual_pct': 'پیشرفت دستی ٪ (خالی = از وضعیت سند)'.tr,
    };
    final c = {for (final k in nums.keys) k: TextEditingController(text: _n(i?[k]))};
    String? code = i?['cbs_code'] as String?, role = i?['role'] as String?;
    if (!cbs.any((b) => b['code'] == code)) code = null;
    if (!roles.any((x) => x['role'] == role)) role = null;
    int? due = contractDay(i?['due_at']);
    await saveDialog(
      context,
      title: i == null ? 'ردیف جدید'.tr : 'ویرایش ردیف'.tr,
      fields: (set) => [
        TextField(controller: title, decoration: InputDecoration(labelText: 'عنوان'.tr)),
        if (cbs.isNotEmpty)
          DropdownButtonFormField<String?>(
            initialValue: code,
            isExpanded: true,
            decoration: const InputDecoration(labelText: 'CBS'),
            items: [const DropdownMenuItem(value: null, child: Text('—')), for (final b in cbs) DropdownMenuItem(value: '${b['code']}', child: Text('${b['code']} – ${b['title'] ?? ''}'))],
            onChanged: (v) => code = v,
          ),
        if (p == 'hourly')
          DropdownButtonFormField<String?>(
            initialValue: role,
            isExpanded: true,
            decoration: InputDecoration(labelText: 'تخصص'.tr),
            items: [const DropdownMenuItem(value: null, child: Text('—')), for (final x in roles) DropdownMenuItem(value: '${x['role']}', child: Text('${x['role']}'))],
            onChanged: (v) => role = v,
          ),
        for (final e in nums.entries) TextField(controller: c[e.key], decoration: InputDecoration(labelText: e.value)),
        ContractDateField(label: 'تاریخ برنامه'.tr, value: due, onChanged: (v) => set(() => due = v)),
      ],
      save: () => _write('save_contract_items', {
        'items': [
          {
            if (i != null) 'id': i['id'],
            'title': title.text.trim(),
            'cbs_code': code,
            if (p == 'hourly') 'role': role,
            for (final e in c.entries)
              if (e.key == 'manual_pct' || e.value.text.trim().isNotEmpty) e.key: plainNumber(e.value.text).isEmpty ? null : plainNumber(e.value.text),
            'due_at': contractDayText(due),
          },
        ],
      }),
    );
  }

  Future<void> _hours(Map i) async {
    final hours = TextEditingController(), note = TextEditingController(), person = TextEditingController();
    String? role = roles.any((x) => x['role'] == i['role']) ? '${i['role']}' : null;
    int? day = DateTime.now().millisecondsSinceEpoch;
    final ok = await saveDialog(
      context,
      title: 'ثبت ساعت کار'.tr,
      fields: (set) => [
        Text('${i['title']}'),
        TextField(controller: hours, decoration: InputDecoration(labelText: 'ساعت'.tr)),
        DropdownButtonFormField<String?>(
          initialValue: role,
          decoration: InputDecoration(labelText: 'تخصص'.tr),
          items: [for (final x in roles) DropdownMenuItem(value: '${x['role']}', child: Text('${x['role']}'))],
          onChanged: (v) => role = v,
        ),
        TextField(controller: person, decoration: InputDecoration(labelText: 'نام (خالی = خودم)'.tr)),
        ContractDateField(label: 'تاریخ'.tr, value: day, onChanged: (v) => set(() => day = v)),
        TextField(controller: note, decoration: InputDecoration(labelText: 'شرح کار'.tr)),
      ],
      save: () => api.tool('log_contract_hours', {
        'contract_id': widget.contractId, 'item_id': i['id'], 'hours': plainNumber(hours.text), 'role': ?role,
        if (person.text.trim().isNotEmpty) 'person': person.text.trim(), if (day != null) 'day_at': contractDayText(day), if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
      }),
    );
    if (ok) await _load();
  }

  Future<void> _hoursLog() async {
    var r = await api.tool('list_contract_hours', {'contract_id': widget.contractId});
    if (!mounted) return;
    await showDialog<void>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('ساعت‌های ثبت‌شده'.tr),
          content: SizedBox(
            width: 560,
            child: ListView(
              shrinkWrap: true,
              children: [
                if ((r['hours'] as List).isEmpty) Text('ساعتی ثبت نشده است.'.tr),
                for (final h in (r['hours'] as List).cast<Map>())
                  ListTile(
                    title: Text('${h['item_title']}'),
                    subtitle: Text([jDate(contractDay(h['day_at'])), '${h['person'] ?? ''}', '${h['role']}', '{0} ساعت'.trArgs([faDigits(_n(h['hours']))]), if (h['note'] != null) '${h['note']}'].join(' · ')),
                    trailing: !widget.canEdit || h['statement_id'] != null
                        ? null
                        : IconButton(
                            icon: const Icon(Icons.delete_outline),
                            tooltip: 'حذف'.tr,
                            onPressed: () async {
                              try {
                                final n = await api.tool('log_contract_hours', {'contract_id': widget.contractId, 'delete_id': h['id']});
                                if (ctx.mounted) set(() => r = n);
                              } catch (e) {
                                if (ctx.mounted) toast(ctx, '$e');
                              }
                            },
                          ),
                  ),
              ],
            ),
          ),
          actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('بستن'.tr))],
        ),
      ),
    );
    await _load();
  }

  Future<void> _delete(Map i) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        content: Text('این ردیف از قیمت قرارداد حذف شود؟ خود سند حذف نمی‌شود.'.tr),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('لغو'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('حذف'.tr)),
        ],
      ),
    );
    if (ok == true && mounted) await _run(() => _write('save_contract_items', {'delete_ids': [i['id']]}));
  }

  @override
  Widget build(BuildContext context) {
    if (data == null) {
      return Scaffold(
        appBar: AppBar(title: Text('قیمت و پیشرفت'.tr)),
        body: Center(child: error == null ? const CircularProgressIndicator() : Text('$error')),
      );
    }
    final t = Theme.of(context), total = d['totals'] as Map, cur = '${d['currency'] ?? ''}';
    final hourly = d['pricing'] == 'hourly';
    final warnings = (d['warnings'] as List).cast<String>();
    return Scaffold(
      appBar: AppBar(
        title: Text('قیمت و پیشرفت'.tr),
        actions: [
          if (hourly) IconButton(onPressed: () => _run(_hoursLog), icon: const Icon(Icons.schedule), tooltip: 'ساعت‌های ثبت‌شده'.tr),
          if (widget.canEdit) IconButton(onPressed: busy ? null : _config, icon: const Icon(Icons.tune), tooltip: 'مدل قیمت، CBS و قواعد پیشرفت'.tr),
        ],
      ),
      floatingActionButton: widget.canEdit ? FloatingActionButton.extended(onPressed: busy ? null : _item, icon: const Icon(Icons.add), label: Text('ردیف جدید'.tr)) : null,
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
        children: [
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Wrap(
                    spacing: 28,
                    runSpacing: 12,
                    children: [
                      for (final (label, value) in [
                        ('مدل قیمت'.tr, pricingModels[d['pricing']] ?? ''),
                        ('مبلغ قرارداد'.tr, '${moneyText(total['amount'])} $cur'),
                        ('ارزش ردیف‌ها'.tr, '${moneyText(total['value'])} $cur'),
                        ('کارکرد'.tr, '${moneyText(total['earned'])} $cur'),
                        ('پیشرفت'.tr, '${faDigits(_n(total['pct']))}٪'),
                      ])
                        Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(label, style: t.textTheme.bodySmall), Text(value)]),
                    ],
                  ),
                  const SizedBox(height: 12),
                  LinearProgressIndicator(value: ((total['pct'] as num) / 100).clamp(0, 1).toDouble()),
                ],
              ),
            ),
          ),
          for (final w in warnings)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text(
                w == 'over_ceiling' ? 'ارزش ردیف‌ها از سقف قرارداد بیشتر است.'.tr : 'جمع ارزش ردیف‌ها با مبلغ قرارداد برابر نیست.'.tr,
                style: TextStyle(color: t.colorScheme.error),
              ),
            ),
          if (widget.canEdit)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Wrap(
                spacing: 8,
                children: [
                  TextButton.icon(
                    onPressed: busy
                        ? null
                        : () => _run(() async {
                            final r = await _write('import_contract_items', {});
                            if (context.mounted) toast(context, '{0} مدرک اضافه شد.'.trArgs([faDigits(r['imported'])]));
                          }),
                    icon: const Icon(Icons.playlist_add),
                    label: Text('افزودن مدارک MDL'.tr),
                  ),
                  TextButton.icon(
                    onPressed: busy
                        ? null
                        : () async {
                            if (await DocListImportPage.pick(context, widget.projectId, contractId: widget.contractId, contractVersion: d['version'] as int) && mounted) await _load();
                          },
                    icon: const Icon(Icons.upload_file),
                    label: Text('ورود از Excel'.tr),
                  ),
                ],
              ),
            ),
          if (cbs.isNotEmpty) ...[
            Text('CBS', style: t.textTheme.titleMedium),
            for (final b in cbs) _cbsTile(b),
            const SizedBox(height: 12),
          ],
          Text('ردیف‌ها'.tr, style: t.textTheme.titleMedium),
          if (items.isEmpty) Padding(padding: const EdgeInsets.all(16), child: Text('هنوز ردیفی قیمت‌گذاری نشده است.'.tr)),
          for (final i in items) _tile(i, hourly),
        ],
      ),
    );
  }

  Widget _cbsTile(Map b) {
    final own = items.where((i) => i['cbs_code'] == b['code']);
    double sum(String k) => own.fold(0, (s, i) => s + (double.tryParse('${i[k]}') ?? 0));
    final value = sum('value'), earned = sum('earned');
    return ListTile(
      dense: true,
      title: Text('${b['code']} – ${b['title'] ?? ''}'),
      subtitle: LinearProgressIndicator(value: value > 0 ? (earned / value).clamp(0, 1).toDouble() : 0),
      trailing: Text('{0} مدرک · {1}'.trArgs([faDigits(own.length), moneyText(b['amount'])])),
    );
  }

  Widget _tile(Map i, bool hourly) => Card(
    child: ListTile(
      title: Text('${i['title']}'),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            [
              if (i['doc_code'] != null) '\u2066${i['doc_code']}\u2069',
              if (i['revision'] != null) 'Rev ${i['revision']}',
              if (i['cbs_code'] != null) 'CBS ${i['cbs_code']}',
              if (i['step'] != null) progressSteps[i['step']] ?? '',
              if (i['due_at'] != null) 'برنامه: {0}'.trArgs([jDate(contractDay(i['due_at']))]),
              if (hourly) '{0} از {1} ساعت'.trArgs([faDigits(_n(i['logged_hours'])), faDigits(_n(i['est_hours']))]),
            ].join(' · '),
          ),
          Text('ارزش {0} · کارکرد {1} · {2}٪'.trArgs([moneyText(i['value']), moneyText(i['earned']), faDigits(_n(i['pct']))])),
        ],
      ),
      onTap: i['file_id'] == null || i['file_deleted'] == true
          ? null
          : () async {
              await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => DocRegisterPage(projectId: widget.projectId, fileId: '${i['file_id']}', canEdit: widget.canEdit)));
              if (mounted) await _load();
            },
      trailing: !widget.canEdit
          ? null
          : PopupMenuButton<String>(
              enabled: !busy,
              onSelected: (v) => switch (v) { 'edit' => _item(i), 'hours' => _hours(i), _ => _delete(i) },
              itemBuilder: (_) => [
                PopupMenuItem(value: 'edit', child: Text('ویرایش'.tr)),
                if (hourly && widget.active) PopupMenuItem(value: 'hours', child: Text('ثبت ساعت کار'.tr)),
                PopupMenuItem(value: 'delete', child: Text('حذف'.tr)),
              ],
            ),
    ),
  );
}
