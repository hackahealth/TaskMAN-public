import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import '../store.dart';
import 'common.dart';
import 'contract_pricing_page.dart';
import 'finance_pages.dart';
import 'task_meta.dart' show pickDateTime;

const contractTransitions = <String, List<String>>{
  'draft': ['active', 'terminated'],
  'active': ['suspended', 'completed', 'terminated'],
  'suspended': ['active', 'terminated'],
  'completed': ['active'],
};

Map<String, String> get contractStates => {
  'draft': 'پیش‌نویس'.tr,
  'active': 'در حال اجرا'.tr,
  'suspended': 'تعلیق'.tr,
  'completed': 'خاتمه‌یافته'.tr,
  'terminated': 'فسخ‌شده'.tr,
};

Map<String, String> get obligationOwners => {'us': 'ما'.tr, 'client': 'کارفرما'.tr, 'both': 'طرفین'.tr};

Map<String, String> get obligationBases => {
  'none': 'بدون مبنا'.tr,
  'sign': 'پس از امضا'.tr,
  'start': 'پس از شروع'.tr,
  'end': 'نسبت به پایان'.tr,
};

int? _int(Object? v) => v == null ? null : num.tryParse('$v')?.toInt();

/// Contract dates are calendar days in Tehran: the same day is shown and sent whatever the time zone of the device is.
int? contractDay(Object? v) {
  final ms = _int(v);
  if (ms == null) return null;
  final d = DateTime.fromMillisecondsSinceEpoch(ms, isUtc: true).add(const Duration(hours: 3, minutes: 30));
  return DateTime(d.year, d.month, d.day).millisecondsSinceEpoch;
}

/// The picked day as YYYY-MM-DD for the server.
String? contractDayText(int? ms) => ms == null ? null : DateTime.fromMillisecondsSinceEpoch(ms).toIso8601String().substring(0, 10);

/// Persian and Arabic digits, thousands separators and spaces typed by people → a plain decimal.
String plainNumber(String s) {
  const fa = '۰۱۲۳۴۵۶۷۸۹', ar = '٠١٢٣٤٥٦٧٨٩';
  final b = StringBuffer();
  for (final ch in s.trim().split('')) {
    final i = fa.indexOf(ch), j = ar.indexOf(ch);
    if (i >= 0 || j >= 0) {
      b.write(i >= 0 ? i : j);
    } else if (ch == '٫') {
      b.write('.');
    } else if (!',٬، '.contains(ch)) {
      b.write(ch);
    }
  }
  return b.toString();
}

/// 1500000.5000 → 1,500,000.5 in the chosen digits.
String moneyText(Object? v) {
  if (v == null || '$v'.isEmpty) return '';
  final parts = '$v'.split('.');
  final whole = parts[0].replaceAllMapped(RegExp(r'\B(?=(\d{3})+$)'), (_) => ',');
  final dec = parts.length > 1 ? parts[1].replaceAll(RegExp(r'0+$'), '') : '';
  return faDigits(dec.isEmpty ? whole : '$whole.$dec');
}

String _trimDecimal(Object? v) {
  final s = '${v ?? ''}';
  return s.contains('.') ? s.replaceAll(RegExp(r'\.?0+$'), '') : s;
}

/// Contracts of one project, or of every accessible project when [projectId] is null.
class ContractsPage extends StatefulWidget {
  const ContractsPage({super.key, this.projectId, required this.canEdit});
  final String? projectId;
  final bool Function(String projectId) canEdit;
  @override
  State<ContractsPage> createState() => _ContractsPageState();
}

class _ContractsPageState extends State<ContractsPage> {
  Future<List<Map<String, dynamic>>>? data;
  int offset = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    final api = context.read<Api>();
    final scope = {if (widget.projectId != null) 'project_id': widget.projectId};
    setState(() {
      data = Future.wait([
        api.tool('list_contracts', {...scope, 'limit': 50, 'offset': offset}),
        api.tool('list_contract_deadlines', {...scope, 'days': 30}),
      ]);
    });
  }

  Future<void> _open(String id, String projectId) async {
    await Navigator.push(
      context,
      MaterialPageRoute(builder: (_) => ContractPage(contractId: id, canEdit: widget.canEdit(projectId))),
    );
    if (mounted) _load();
  }

  Future<void> _create() async {
    final r = await Navigator.push<Map<String, dynamic>>(
      context,
      MaterialPageRoute(builder: (_) => ContractFormPage(projectId: widget.projectId!)),
    );
    if (r != null && mounted) await _open('${(r['contract'] as Map)['id']}', widget.projectId!);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(
        title: Text('قراردادها'.tr),
        actions: [IconButton(onPressed: _load, icon: const Icon(Icons.refresh), tooltip: 'تازه‌سازی'.tr)],
      ),
      floatingActionButton: widget.projectId != null && widget.canEdit(widget.projectId!)
          ? FloatingActionButton.extended(onPressed: _create, icon: const Icon(Icons.add), label: Text('قرارداد جدید'.tr))
          : null,
      body: FutureBuilder<List<Map<String, dynamic>>>(
        future: data,
        builder: (context, snap) {
          if (snap.connectionState != ConnectionState.done) return const Center(child: CircularProgressIndicator());
          if (snap.hasError) return Center(child: Text('${snap.error}'));
          final rows = ((snap.data![0]['contracts'] ?? []) as List).whereType<Map>().toList();
          final due = ((snap.data![1]['deadlines'] ?? []) as List).whereType<Map>().toList();
          final more = snap.data![0]['has_more'] == true;
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
            children: [
              if (due.isNotEmpty)
                Card(
                  child: ExpansionTile(
                    initiallyExpanded: due.any((d) => d['overdue'] == true),
                    leading: const Icon(Icons.event_outlined),
                    title: Text('سررسیدهای ۳۰ روز آینده'.tr),
                    subtitle: Text('{0} مورد'.trArgs([faDigits(due.length)])),
                    children: [
                      for (final d in due)
                        ListTile(
                          dense: true,
                          title: Text('${d['type'] == 'contract_end' ? 'پایان مدت قرارداد'.tr : d['title']}'),
                          subtitle: Text('${d['number']} · ${obligationOwners[d['owner']] ?? ''}'),
                          trailing: Text(
                            jDate(contractDay(d['due_at'])),
                            style: d['overdue'] == true ? TextStyle(color: scheme.error, fontWeight: FontWeight.bold) : null,
                          ),
                          onTap: () => _open('${d['contract_id']}', '${d['project_id']}'),
                        ),
                    ],
                  ),
                ),
              if (rows.isEmpty)
                Padding(
                  padding: const EdgeInsets.all(32),
                  child: Center(child: Text('قراردادی ثبت نشده است.'.tr)),
                ),
              for (final c in rows)
                Card(
                  child: ListTile(
                    onTap: () => _open('${c['id']}', '${c['project_id']}'),
                    title: Text('${c['title']}'),
                    subtitle: Text(
                      [
                        '${c['number']}',
                        if (widget.projectId == null) '${c['project_name']}',
                        if (c['client_name'] != null) '${c['client_name']}',
                        if (c['amount'] != null) '${moneyText(c['amount'])} ${c['currency'] ?? ''}'.trim(),
                        if (c['effective_end_at'] != null) 'پایان: {0}'.trArgs([jDate(contractDay(c['effective_end_at']))]),
                      ].join(' · '),
                    ),
                    trailing: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        Text(contractStates[c['status']] ?? '${c['status']}'),
                        if ((_int(c['overdue_obligations']) ?? 0) > 0)
                          Text(
                            '{0} عقب‌افتاده'.trArgs([faDigits(c['overdue_obligations'])]),
                            style: TextStyle(color: scheme.error, fontSize: 12),
                          ),
                      ],
                    ),
                  ),
                ),
              if (offset > 0 || more)
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    TextButton(
                      onPressed: offset == 0
                          ? null
                          : () {
                              offset = (offset - 50).clamp(0, 1 << 30);
                              _load();
                            },
                      child: Text('قبلی'.tr),
                    ),
                    TextButton(
                      onPressed: !more
                          ? null
                          : () {
                              offset += 50;
                              _load();
                            },
                      child: Text('بعدی'.tr),
                    ),
                  ],
                ),
            ],
          );
        },
      ),
    );
  }
}

/// One contract: terms, status and obligations.
class ContractPage extends StatefulWidget {
  const ContractPage({super.key, required this.contractId, required this.canEdit});
  final String contractId;
  final bool canEdit;
  @override
  State<ContractPage> createState() => _ContractPageState();
}

class _ContractPageState extends State<ContractPage> {
  Map<String, dynamic>? data;
  Object? error;
  bool busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Map get c => data!['contract'] as Map;

  Future<void> _load() async {
    try {
      final r = await context.read<Api>().tool('get_contract', {'contract_id': widget.contractId});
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

  Future<Map<String, dynamic>?> _run(String tool, Map<String, dynamic> args) async {
    setState(() => busy = true);
    try {
      final r = await context.read<Api>().tool(tool, {
        'contract_id': widget.contractId,
        if (tool != 'create_contract_obligation_task') 'base_version': c['version'],
        ...args,
      });
      if (mounted && r['contract'] != null) setState(() => data = r);
      return r;
    } catch (e) {
      if (mounted) toast(context, '$e');
      await _load(); // e.g. somebody else changed it meanwhile
      return null;
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<bool> _sure(String text) async =>
      await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          content: Text(text),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('لغو'.tr)),
            FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text('تأیید'.tr)),
          ],
        ),
      ) ??
      false;

  Future<void> _status(String to) async {
    if (to == 'terminated' && !await _sure('قرارداد فسخ شود؟ پس از فسخ دیگر قابل ویرایش نیست.'.tr)) return;
    if (mounted) await _run('transition_contract', {'status': to});
  }

  Future<void> _edit() async {
    final r = await Navigator.push<Map<String, dynamic>>(
      context,
      MaterialPageRoute(builder: (_) => ContractFormPage(projectId: '${c['project_id']}', contract: c)),
    );
    if (!mounted) return;
    r == null ? _load() : setState(() => data = r);
  }

  Future<void> _obligation([Map? o]) async {
    final args = await showDialog<Map<String, dynamic>>(context: context, builder: (_) => ObligationDialog(obligation: o));
    if (args != null && mounted) {
      await _run('save_contract_obligation', {if (o != null) 'obligation_id': o['id'], ...args});
    }
  }

  Future<void> _obligationAction(String action, Map o) async {
    switch (action) {
      case 'edit':
        await _obligation(o);
      case 'task':
        final r = await _run('create_contract_obligation_task', {'obligation_id': o['id']});
        if (r != null && mounted) {
          toast(context, r['created'] == true ? 'تسک ساخته شد.'.tr : 'تسک این تعهد قبلاً ساخته شده است.'.tr);
          await _load();
        }
      case 'delete':
        if (await _sure('این تعهد حذف شود؟'.tr) && mounted) {
          await _run('save_contract_obligation', {'obligation_id': o['id'], 'delete': true});
        }
      default:
        await _run('save_contract_obligation', {'obligation_id': o['id'], 'status': action});
    }
  }

  @override
  Widget build(BuildContext context) {
    if (data == null) {
      return Scaffold(
        appBar: AppBar(title: Text('قرارداد'.tr)),
        body: Center(child: error == null ? const CircularProgressIndicator() : Text('$error')),
      );
    }
    final edit = widget.canEdit && c['status'] != 'terminated';
    final next = widget.canEdit ? contractTransitions[c['status']] ?? const <String>[] : const <String>[];
    final obligations = ((data!['obligations'] ?? []) as List).whereType<Map>().toList();
    final facts = <(String, String)>[
      ('کارفرما'.tr, '${c['client_name'] ?? ''}'),
      ('مبلغ'.tr, '${moneyText(c['amount'])} ${c['amount'] == null ? '' : c['currency'] ?? ''}'.trim()),
      for (final (label, key) in [('پیش‌پرداخت'.tr, 'advance_pct'), ('حسن انجام کار'.tr, 'retention_pct'), ('مالیات بر ارزش افزوده'.tr, 'vat_pct')])
        (label, (num.tryParse('${c[key]}') ?? 0) == 0 ? '' : '${faDigits(_trimDecimal(c[key]))}٪'),
      ('مهلت پرداخت'.tr, '{0} روز'.trArgs([faDigits(c['pay_days'])])),
      ('تاریخ امضا'.tr, jDate(contractDay(c['sign_at']))),
      ('تاریخ شروع'.tr, jDate(contractDay(c['start_at']))),
      ('تاریخ پایان'.tr, jDate(contractDay(c['effective_end_at']))),
    ].where((f) => f.$2.isNotEmpty).toList();
    return Scaffold(
      appBar: AppBar(
        title: Text('${c['number']}'),
        actions: [
          if (edit) IconButton(onPressed: busy ? null : _edit, icon: const Icon(Icons.edit_outlined), tooltip: 'ویرایش'.tr),
        ],
      ),
      floatingActionButton: edit
          ? FloatingActionButton.extended(onPressed: busy ? null : _obligation, icon: const Icon(Icons.add), label: Text('تعهد جدید'.tr))
          : null,
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
        children: [
          Text('${c['title']}', style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: 8),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              Chip(label: Text(contractStates[c['status']] ?? '${c['status']}')),
              if (next.isNotEmpty)
                PopupMenuButton<String>(
                  enabled: !busy,
                  tooltip: 'تغییر وضعیت'.tr,
                  onSelected: _status,
                  itemBuilder: (_) => [for (final s in next) PopupMenuItem(value: s, child: Text(contractStates[s]!))],
                  child: Chip(avatar: const Icon(Icons.swap_horiz, size: 18), label: Text('تغییر وضعیت'.tr)),
                ),
            ],
          ),
          if (c['status'] == 'draft' && c['sign_at'] == null)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text('برای شروع اجرا، تاریخ امضا را در ویرایش قرارداد ثبت کنید.'.tr),
            ),
          const SizedBox(height: 12),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Wrap(
                spacing: 28,
                runSpacing: 12,
                children: [
                  for (final (label, value) in facts)
                    Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [Text(label, style: Theme.of(context).textTheme.bodySmall), Text(value)],
                    ),
                ],
              ),
            ),
          ),
          for (final (label, key) in [('موضوع و شرح خدمات'.tr, 'scope'), ('یادداشت'.tr, 'notes')])
            if ('${c[key] ?? ''}'.isNotEmpty)
              ExpansionTile(
                title: Text(label),
                childrenPadding: const EdgeInsets.all(12),
                expandedCrossAxisAlignment: CrossAxisAlignment.start,
                children: [SelectableText('${c[key]}')],
              ),
          Card(
            child: ListTile(
              leading: const Icon(Icons.stacked_line_chart),
              title: Text('قیمت و پیشرفت'.tr),
              subtitle: Text('CBS، ارزش مدارک و کارکرد بر اساس وضعیت سند'.tr),
              trailing: const Icon(Icons.chevron_right),
              onTap: () async {
                await Navigator.push(
                  context,
                  MaterialPageRoute<void>(
                    builder: (_) => ContractPricingPage(contractId: widget.contractId, projectId: '${c['project_id']}', canEdit: edit && c['status'] != 'completed', active: c['status'] == 'active'),
                  ),
                );
                if (mounted) await _load(); // the pricing page changes the contract version
              },
            ),
          ),
          if (c['status'] != 'draft' && (Provider.of<AppState?>(context, listen: false)?.moduleAllowed('finance') ?? true))
            Card(
              child: ListTile(
                leading: const Icon(Icons.payments_outlined),
                title: Text('مالی قرارداد'.tr),
                subtitle: Text('صورت‌وضعیت، فاکتور، دریافت و چک'.tr),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => ContractFinancePage(contractId: widget.contractId, canEdit: widget.canEdit))),
              ),
            ),
          const SizedBox(height: 12),
          Text('تعهدات'.tr, style: Theme.of(context).textTheme.titleMedium),
          if (obligations.isEmpty) Padding(padding: const EdgeInsets.all(16), child: Text('تعهدی ثبت نشده است.'.tr)),
          for (final o in obligations) _tile(o, edit),
        ],
      ),
    );
  }

  Widget _tile(Map o, bool edit) {
    final open = o['status'] == 'open', late = o['overdue'] == true;
    final error = Theme.of(context).colorScheme.error;
    return Card(
      child: ListTile(
        leading: Checkbox(
          value: o['status'] == 'done',
          onChanged: !edit || busy ? null : (v) => _obligationAction(v == true ? 'done' : 'open', o),
        ),
        title: Text('${o['title']}', style: open ? null : TextStyle(color: Theme.of(context).disabledColor)),
        subtitle: Text(
          [
            obligationOwners[o['owner']] ?? '',
            if (o['clause'] != null) 'بند {0}'.trArgs([o['clause']]),
            if (o['status'] == 'na') 'موضوعیت ندارد'.tr,
            if (o['status'] == 'done') 'انجام: {0}'.trArgs([jDate(contractDay(o['done_at']))]),
            if (open && o['due_at'] != null) 'موعد: {0}'.trArgs([jDate(contractDay(o['due_at']))]),
            if (o['task_id'] != null) 'تسک دارد'.tr,
            if (o['note'] != null) '${o['note']}',
          ].join(' · '),
          style: late ? TextStyle(color: error) : null,
        ),
        trailing: !edit
            ? null
            : PopupMenuButton<String>(
                enabled: !busy,
                onSelected: (v) => _obligationAction(v, o),
                itemBuilder: (_) => [
                  PopupMenuItem(value: 'edit', child: Text('ویرایش'.tr)),
                  if (open) PopupMenuItem(value: 'task', child: Text('ساخت تسک'.tr)),
                  PopupMenuItem(value: open ? 'na' : 'open', child: Text(open ? 'موضوعیت ندارد'.tr : 'باز کردن دوباره'.tr)),
                  PopupMenuItem(value: 'delete', child: Text('حذف'.tr)),
                ],
              ),
      ),
    );
  }
}

/// A date shown in the chosen calendar, with pick and clear.
class ContractDateField extends StatelessWidget {
  const ContractDateField({super.key, required this.label, required this.value, required this.onChanged});
  final String label;
  final int? value;
  final ValueChanged<int?> onChanged;
  @override
  Widget build(BuildContext context) => ListTile(
    contentPadding: EdgeInsets.zero,
    leading: const Icon(Icons.event_outlined),
    title: Text(label),
    subtitle: Text(value == null ? 'تعیین نشده'.tr : jDate(value)),
    trailing: value == null
        ? null
        : IconButton(icon: const Icon(Icons.clear), tooltip: 'پاک کردن'.tr, onPressed: () => onChanged(null)),
    onTap: () async {
      final v = await pickDateTime(context, value, withTime: false);
      if (v != null) onChanged(v);
    },
  );
}

class ObligationDialog extends StatefulWidget {
  const ObligationDialog({super.key, this.obligation});
  final Map? obligation;
  @override
  State<ObligationDialog> createState() => _ObligationDialogState();
}

class _ObligationDialogState extends State<ObligationDialog> {
  final form = GlobalKey<FormState>();
  late final Map o = widget.obligation ?? const {};
  late final title = TextEditingController(text: '${o['title'] ?? ''}');
  late final clause = TextEditingController(text: '${o['clause'] ?? ''}');
  late final days = TextEditingController(text: '${o['due_days'] ?? 0}');
  late final note = TextEditingController(text: '${o['note'] ?? ''}');
  late String owner = '${o['owner'] ?? 'us'}', base = '${o['due_base'] ?? 'none'}';
  late bool workdays = o['due_workdays'] == true;
  late int? fixed = contractDay(o['fixed_due_at']);

  @override
  void dispose() {
    for (final x in [title, clause, days, note]) {
      x.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text(widget.obligation == null ? 'تعهد جدید'.tr : 'ویرایش تعهد'.tr),
    content: SizedBox(
      width: 480,
      child: Form(
        key: form,
        child: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextFormField(
                controller: title,
                maxLines: null,
                decoration: InputDecoration(labelText: 'شرح تعهد'.tr),
                validator: (v) => (v ?? '').trim().isEmpty ? 'این فیلد الزامی است.'.tr : null,
              ),
              TextFormField(controller: clause, decoration: InputDecoration(labelText: 'بند قرارداد'.tr)),
              DropdownButtonFormField<String>(
                initialValue: owner,
                decoration: InputDecoration(labelText: 'مسئول'.tr),
                items: [for (final e in obligationOwners.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                onChanged: (v) => owner = v!,
              ),
              DropdownButtonFormField<String>(
                initialValue: base,
                decoration: InputDecoration(labelText: 'مبنای موعد'.tr),
                items: [for (final e in obligationBases.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                onChanged: (v) => setState(() => base = v!),
              ),
              if (base != 'none') ...[
                TextFormField(
                  controller: days,
                  keyboardType: const TextInputType.numberWithOptions(signed: true),
                  decoration: InputDecoration(labelText: 'چند روز بعد (منفی = قبل)'.tr),
                  validator: (v) => int.tryParse(plainNumber(v ?? '')) == null ? 'عدد معتبر وارد کنید.'.tr : null,
                ),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text('روز کاری (بدون پنجشنبه و جمعه)'.tr),
                  value: workdays,
                  onChanged: (v) => setState(() => workdays = v),
                ),
              ],
              ContractDateField(label: 'موعد ثابت (به‌جای محاسبه)'.tr, value: fixed, onChanged: (v) => setState(() => fixed = v)),
              TextFormField(controller: note, maxLines: null, decoration: InputDecoration(labelText: 'یادداشت'.tr)),
            ],
          ),
        ),
      ),
    ),
    actions: [
      TextButton(onPressed: () => Navigator.pop(context), child: Text('لغو'.tr)),
      FilledButton(
        onPressed: () {
          if (!form.currentState!.validate()) return;
          Navigator.pop(context, <String, dynamic>{
            'title': title.text.trim(),
            'clause': clause.text.trim(),
            'owner': owner,
            'due_base': base,
            'due_days': base == 'none' ? 0 : int.parse(plainNumber(days.text)),
            'due_workdays': base != 'none' && workdays,
            'fixed_due_at': contractDayText(fixed),
            'note': note.text.trim(),
          });
        },
        child: Text('ذخیره'.tr),
      ),
    ],
  );
}

/// Create a contract, or edit [contract]. Pops the saved contract.
class ContractFormPage extends StatefulWidget {
  const ContractFormPage({super.key, required this.projectId, this.contract});
  final String projectId;
  final Map? contract;
  @override
  State<ContractFormPage> createState() => _ContractFormPageState();
}

class _ContractFormPageState extends State<ContractFormPage> {
  final form = GlobalKey<FormState>();
  late final Map c = widget.contract ?? const {};
  bool get isNew => widget.contract == null;
  late final Map<String, TextEditingController> t = {
    for (final k in ['title', 'number', 'client_name', 'scope', 'notes', 'currency', 'duration_months'])
      k: TextEditingController(text: '${c[k] ?? (k == 'currency' && isNew ? 'IRR' : '')}'),
    for (final k in ['amount', 'advance_pct', 'retention_pct', 'vat_pct']) k: TextEditingController(text: _trimDecimal(c[k])),
    'pay_days': TextEditingController(text: '${c['pay_days'] ?? 10}'),
    'extension_days': TextEditingController(text: '${c['extension_days'] ?? 0}'),
  };
  late final Map<String, int?> dates = {for (final k in ['sign_at', 'start_at', 'end_at']) k: contractDay(c[k])};
  List<Map> kinds = [], companies = [], proposals = [];
  String kind = 'general';
  String? company, proposal;
  bool loading = true, busy = false;

  @override
  void initState() {
    super.initState();
    company = c['company_id'] as String?;
    _load();
  }

  @override
  void dispose() {
    for (final x in t.values) {
      x.dispose();
    }
    super.dispose();
  }

  Future<List<Map>> _rows(String tool, String key, Map<String, dynamic> args) async {
    try {
      return ((await context.read<Api>().tool(tool, args))[key] as List? ?? []).whereType<Map>().toList();
    } catch (_) {
      return []; // the member may not have that module; the form works without the list
    }
  }

  Future<void> _load() async {
    final r = await Future.wait([
      _rows('list_companies', 'companies', {'limit': 500}),
      if (isNew) _rows('list_contract_kinds', 'kinds', {}),
      if (isNew) _rows('list_proposals', 'proposals', {'project_id': widget.projectId, 'limit': 100}),
    ]);
    if (!mounted) return;
    setState(() {
      companies = r[0];
      if (isNew) {
        kinds = r[1];
        proposals = r[2].where((p) => p['status'] == 'won').toList();
      }
      loading = false;
    });
  }

  Future<void> _save() async {
    if (!form.currentState!.validate()) return;
    setState(() => busy = true);
    String text(String k) => t[k]!.text.trim();
    String? number(String k) => text(k).isEmpty ? null : plainNumber(text(k));
    try {
      final r = await context.read<Api>().tool('save_contract', {
        if (isNew) ...{'project_id': widget.projectId, 'kind': kind, if (proposal != null) 'proposal_id': proposal}
        else ...{'contract_id': c['id'], 'base_version': c['version']},
        'title': text('title'),
        if (text('number').isNotEmpty) 'number': text('number'),
        if (company != null) 'company_id': company else ...{'client_name': text('client_name'), if (!isNew) 'company_id': null},
        for (final k in ['scope', 'notes', 'currency']) k: text(k),
        for (final k in ['amount', 'advance_pct', 'retention_pct', 'vat_pct', 'pay_days', 'duration_months', 'extension_days']) k: number(k),
        for (final d in dates.entries) d.key: contractDayText(d.value),
      });
      if (mounted) Navigator.pop(context, r);
    } catch (e) {
      if (mounted) {
        toast(context, '$e');
        setState(() => busy = false);
      }
    }
  }

  Widget _text(String k, String label, {bool required = false, bool multi = false, String? helper}) => TextFormField(
    controller: t[k],
    maxLines: multi ? null : 1,
    minLines: multi ? 2 : 1,
    decoration: InputDecoration(labelText: label, helperText: helper),
    validator: required ? (v) => (v ?? '').trim().isEmpty ? 'این فیلد الزامی است.'.tr : null : null,
  );

  Widget _number(String k, String label, {bool decimal = false}) => TextFormField(
    controller: t[k],
    keyboardType: TextInputType.numberWithOptions(decimal: decimal),
    decoration: InputDecoration(labelText: label),
    validator: (v) => (v ?? '').trim().isEmpty || RegExp(decimal ? r'^\d+(\.\d+)?$' : r'^\d+$').hasMatch(plainNumber(v!))
        ? null
        : 'عدد معتبر وارد کنید.'.tr,
  );

  Widget _pair(Widget a, Widget b) =>
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(child: a), const SizedBox(width: 16), Expanded(child: b)]);

  void _pickProposal(String? id) => setState(() {
    proposal = id;
    final p = proposals.where((x) => x['id'] == id).firstOrNull;
    if (p == null) return;
    t['title']!.text = '${p['title'] ?? ''}';
    t['client_name']!.text = '${p['client_name'] ?? ''}';
    t['amount']!.text = _trimDecimal(p['amount']);
    t['currency']!.text = '${p['currency'] ?? ''}';
    t['scope']!.text = '${p['description'] ?? ''}';
  });

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(isNew ? 'قرارداد جدید'.tr : 'ویرایش قرارداد'.tr),
      actions: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: FilledButton(onPressed: loading || busy ? null : _save, child: Text('ذخیره'.tr)),
        ),
      ],
    ),
    body: loading
        ? const Center(child: CircularProgressIndicator())
        : Form(
            key: form,
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(16),
              child: Center(
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 720),
                  child: Column(
                    children: [
                      if (proposals.isNotEmpty)
                        DropdownButtonFormField<String?>(
                          initialValue: proposal,
                          isExpanded: true,
                          decoration: InputDecoration(labelText: 'از پیشنهاد موفق'.tr),
                          items: [
                            const DropdownMenuItem(value: null, child: Text('—')),
                            for (final p in proposals)
                              DropdownMenuItem(value: '${p['id']}', child: Text('${p['number']} · ${p['title']}', overflow: TextOverflow.ellipsis)),
                          ],
                          onChanged: _pickProposal,
                        ),
                      if (kinds.isNotEmpty)
                        DropdownButtonFormField<String>(
                          initialValue: kind,
                          isExpanded: true,
                          decoration: InputDecoration(labelText: 'نوع قرارداد'.tr, helperText: 'تعهدات اولیه بر اساس نوع قرارداد ساخته می‌شود.'.tr),
                          items: [for (final k in kinds) DropdownMenuItem(value: '${k['key']}', child: Text('${k['title']}'))],
                          onChanged: (v) => kind = v!,
                        ),
                      _text('title', 'عنوان'.tr, required: true),
                      if (isNew || c['status'] == 'draft')
                        _text('number', 'شماره قرارداد'.tr, helper: isNew ? 'خالی = شماره خودکار'.tr : null),
                      if (companies.isNotEmpty)
                        DropdownButtonFormField<String?>(
                          initialValue: companies.any((x) => x['id'] == company) ? company : null,
                          isExpanded: true,
                          decoration: InputDecoration(labelText: 'کارفرما از بانک شرکت‌ها'.tr),
                          items: [
                            const DropdownMenuItem(value: null, child: Text('—')),
                            for (final x in companies)
                              DropdownMenuItem(value: '${x['id']}', child: Text('${x['name']}', overflow: TextOverflow.ellipsis)),
                          ],
                          onChanged: (v) => setState(() => company = v),
                        ),
                      if (company == null) _text('client_name', 'نام کارفرما'.tr),
                      _pair(_number('amount', 'مبلغ بدون مالیات'.tr, decimal: true), _text('currency', 'واحد پول'.tr)),
                      _pair(_number('advance_pct', 'پیش‌پرداخت (٪)'.tr, decimal: true), _number('retention_pct', 'حسن انجام کار (٪)'.tr, decimal: true)),
                      _pair(_number('vat_pct', 'مالیات بر ارزش افزوده (٪)'.tr, decimal: true), _number('pay_days', 'مهلت پرداخت (روز)'.tr)),
                      const SizedBox(height: 12),
                      ContractDateField(label: 'تاریخ امضا'.tr, value: dates['sign_at'], onChanged: (v) => setState(() => dates['sign_at'] = v)),
                      ContractDateField(label: 'تاریخ شروع'.tr, value: dates['start_at'], onChanged: (v) => setState(() => dates['start_at'] = v)),
                      _pair(_number('duration_months', 'مدت (ماه)'.tr), _number('extension_days', 'تمدید (روز)'.tr)),
                      ContractDateField(label: 'تاریخ پایان ثابت (به‌جای محاسبه)'.tr, value: dates['end_at'], onChanged: (v) => setState(() => dates['end_at'] = v)),
                      _text('scope', 'موضوع و شرح خدمات'.tr, multi: true),
                      _text('notes', 'یادداشت'.tr, multi: true),
                      const SizedBox(height: 32),
                    ],
                  ),
                ),
              ),
            ),
          ),
  );
}
