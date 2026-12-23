import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import '../save_file.dart';
import 'common.dart';
import 'contracts_page.dart' show ContractDateField, contractDay, contractDayText, moneyText, plainNumber;
import 'doc_register_page.dart' show saveDialog;

Map<String, String> get statementStates => {
  'draft': 'پیش‌نویس'.tr, 'submitted': 'ارسال به کارفرما'.tr, 'approved': 'تأیید کارفرما'.tr, 'rejected': 'رد کارفرما'.tr, 'invoiced': 'فاکتور شد'.tr,
};
Map<String, String> get paymentStates => {'paid': 'تسویه'.tr, 'partial': 'پرداخت جزئی'.tr, 'unpaid': 'پرداخت‌نشده'.tr};
Map<String, String> get payMethods => {'transfer': 'حواله'.tr, 'cash': 'نقد'.tr, 'cheque': 'چک'.tr, 'card': 'کارت'.tr};
Map<String, String> get chequeStates => {'pending': 'نزد ما'.tr, 'deposited': 'خوابانده به حساب'.tr, 'cleared': 'وصول'.tr, 'bounced': 'برگشتی'.tr, 'returned': 'عودت'.tr};

String _pct(Object? v) => faDigits('$v'.replaceAll(RegExp(r'\.0$'), ''));
String _ltr(Object? v) => '\u2066$v\u2069';

/// "-1500" → "(1,500)", the accounting form that stays readable in right-to-left text.
String signedMoney(Object? v) {
  final s = '${v ?? '0'}';
  return s.startsWith('-') ? '(${moneyText(s.substring(1))})' : moneyText(s);
}

String invoiceState(Map i) {
  if (i['status'] == 'draft') return 'پیش‌نویس'.tr;
  if (i['status'] == 'cancelled') return 'ابطال‌شده'.tr;
  if (i['kind'] == 'proforma') return 'پیش‌فاکتور'.tr;
  return '${paymentStates[i['payment']]}${i['overdue'] == true ? ' · ${'مهلت گذشته'.tr}' : ''}';
}

String receiptState(Map r) => r['voided'] == true
    ? 'باطل'.tr
    : r['method'] == 'cheque'
    ? 'چک {0}'.trArgs([chequeStates[r['cheque_status']] ?? ''])
    : payMethods[r['method']] ?? '';

Future<void> _print(BuildContext context, String path, String name) async {
  final where = await saveBytes(await context.read<Api>().download(path), '$name.html');
  if (context.mounted && !kIsWeb) toast(context, 'ذخیره شد: {0}'.trArgs([where]));
}

Future<bool> _confirm(BuildContext context, String text) async =>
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

/// Loading, error and busy handling shared by the finance pages.
mixin _Loader<T extends StatefulWidget> on State<T> {
  Map<String, dynamic>? data;
  Object? error;
  bool busy = false;
  Api get api => context.read<Api>();
  Future<Map<String, dynamic>> fetch();

  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    try {
      final r = await fetch();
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

  Future<void> run(Future<void> Function() f) async {
    setState(() => busy = true);
    try {
      await f();
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
    if (mounted) await load();
    if (mounted) setState(() => busy = false);
  }

  Widget waiting(String title) => Scaffold(
    appBar: AppBar(title: Text(title)),
    body: Center(child: error == null ? const CircularProgressIndicator() : Text('$error')),
  );

  Widget amounts(List<(String, String)> list) => Wrap(
    spacing: 28,
    runSpacing: 12,
    children: [
      for (final (label, value) in list)
        Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(label, style: Theme.of(context).textTheme.bodySmall), Text(value)]),
    ],
  );
}

/// Statements, invoices and receipts of one contract.
class ContractFinancePage extends StatefulWidget {
  const ContractFinancePage({super.key, required this.contractId, required this.canEdit});
  final String contractId;
  final bool canEdit;
  @override
  State<ContractFinancePage> createState() => _ContractFinancePageState();
}

class _ContractFinancePageState extends State<ContractFinancePage> with _Loader {
  @override
  Future<Map<String, dynamic>> fetch() => api.tool('get_contract_account', {'contract_id': widget.contractId});

  Future<void> _open(Widget page) async {
    await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => page));
    if (mounted) await load();
  }

  Future<void> _newStatement() => run(() async {
    final r = await api.tool('save_statement', {'contract_id': widget.contractId});
    if (mounted) await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => StatementPage(id: '${(r['statement'] as Map)['id']}', canEdit: true)));
  });

  @override
  Widget build(BuildContext context) {
    final d = data;
    if (d == null) return waiting('مالی قرارداد'.tr);
    final t = d['totals'] as Map, a = d['advance'] as Map, cur = '${d['currency'] ?? ''}';
    final statements = (d['statements'] as List).cast<Map>(), invoices = (d['invoices'] as List).cast<Map>(), receipts = (d['receipts'] as List).cast<Map>();
    final style = Theme.of(context).textTheme.titleMedium;
    Widget head(String title, String action, VoidCallback f) => Padding(
      padding: const EdgeInsets.only(top: 16),
      child: Row(children: [Expanded(child: Text(title, style: style)), if (widget.canEdit) TextButton.icon(onPressed: busy ? null : f, icon: const Icon(Icons.add), label: Text(action))]),
    );
    final empty = Padding(padding: const EdgeInsets.all(12), child: Text('موردی ثبت نشده است.'.tr));
    return Scaffold(
      appBar: AppBar(title: Text('مالی قرارداد'.tr)),
      body: RefreshIndicator(
        onRefresh: load,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 48),
          children: [
            Text('${_ltr(d['number'])} – ${d['title']}', style: style),
            const SizedBox(height: 8),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: amounts([
                  ('مبلغ قرارداد'.tr, '${moneyText(t['amount'])} $cur'),
                  ('فاکتورشده (بدون مالیات)'.tr, moneyText(t['invoiced'])),
                  ('فاکتورنشده'.tr, moneyText(t['not_invoiced'])),
                  ('دریافت‌شده'.tr, moneyText(t['received'])),
                  ('چک‌های وصول‌نشده'.tr, moneyText(t['pending'])),
                  ('ماندهٔ فاکتورها'.tr, moneyText(t['open_invoices'])),
                  ('حسن انجام کار نزد کارفرما'.tr, moneyText(t['retention_held'])),
                  ('پیش‌پرداخت دریافتی / مستهلک‌شده'.tr, '${moneyText(a['received'])} / ${moneyText(a['recovered'])}'),
                ]),
              ),
            ),
            head('صورت‌وضعیت‌ها'.tr, 'صورت‌وضعیت جدید'.tr, _newStatement),
            if (statements.isEmpty) empty,
            for (final s in statements)
              Card(
                child: ListTile(
                  title: Text('صورت‌وضعیت {0}'.trArgs([faDigits(s['seq'])])),
                  subtitle: Text('${statementStates[s['status']]} · ${'این دوره {0} · خالص {1}'.trArgs([signedMoney((s['totals'] as Map)['current']), signedMoney((s['totals'] as Map)['net'])])}'),
                  trailing: Text(jDate(contractDay(s['date_at']))),
                  onTap: () => _open(StatementPage(id: '${s['id']}', canEdit: widget.canEdit)),
                ),
              ),
            head('فاکتورها'.tr, 'فاکتور جدید'.tr, () => editInvoice(context, contractId: widget.contractId).then((_) => load())),
            if (invoices.isEmpty) empty,
            for (final i in invoices) InvoiceTile(i, onTap: () => _open(InvoicePage(id: '${i['id']}', canEdit: widget.canEdit))),
            head('دریافت‌ها و چک‌ها'.tr, 'ثبت دریافت'.tr, () => editReceipt(context, contractId: widget.contractId, invoices: invoices).then((_) => load())),
            if (receipts.isEmpty) empty,
            for (final r in receipts) ReceiptTile(r, enabled: widget.canEdit && !busy, onAction: (v) => receiptAction(context, r, v, invoices).then((_) => load())),
          ],
        ),
      ),
    );
  }
}

class InvoiceTile extends StatelessWidget {
  const InvoiceTile(this.i, {super.key, required this.onTap});
  final Map i;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) => Card(
    child: ListTile(
      title: Text(i['number'] == null ? 'فاکتور پیش‌نویس'.tr : _ltr(i['number'])),
      subtitle: Text(
        [
          if (i['client_name'] != null) '${i['client_name']}',
          invoiceState(i),
          '${moneyText((i['totals'] as Map)['payable'])} ${i['currency']}',
          if (i['payment'] == 'partial') 'مانده {0}'.trArgs([moneyText(i['balance'])]),
          if (i['due_at'] != null) 'مهلت {0}'.trArgs([jDate(contractDay(i['due_at']))]),
        ].join(' · '),
        style: i['overdue'] == true ? TextStyle(color: Theme.of(context).colorScheme.error) : null,
      ),
      trailing: Text(jDate(contractDay(i['date_at']))),
      onTap: onTap,
    ),
  );
}

class ReceiptTile extends StatelessWidget {
  const ReceiptTile(this.r, {super.key, required this.enabled, required this.onAction});
  final Map r;
  final bool enabled;
  final ValueChanged<String> onAction;
  @override
  Widget build(BuildContext context) => Card(
    child: ListTile(
      title: Text('${moneyText(r['amount'])} ${r['currency']}', style: r['voided'] == true ? const TextStyle(decoration: TextDecoration.lineThrough) : null),
      subtitle: Text(
        [
          _ltr(r['number']),
          receiptState(r),
          if (r['is_advance'] == true) 'پیش‌پرداخت'.tr,
          if (r['cheque_due_at'] != null) 'سررسید {0}'.trArgs([jDate(contractDay(r['cheque_due_at']))]),
          if (r['ref'] != null) _ltr(r['ref']),
          if (r['is_advance'] != true && r['voided'] != true && r['unallocated'] != '0') 'تخصیص‌نیافته {0}'.trArgs([moneyText(r['unallocated'])]),
          jDate(contractDay(r['date_at'])),
        ].join(' · '),
      ),
      trailing: !enabled || r['voided'] == true
          ? null
          : PopupMenuButton<String>(
              onSelected: onAction,
              itemBuilder: (_) => [
                PopupMenuItem(value: 'edit', child: Text('ویرایش'.tr)),
                if (r['method'] == 'cheque')
                  for (final e in chequeStates.entries)
                    if (e.key != r['cheque_status']) PopupMenuItem(value: e.key, child: Text('چک: {0}'.trArgs([e.value]))),
                PopupMenuItem(value: 'void', child: Text('باطل کردن'.tr)),
              ],
            ),
    ),
  );
}

Future<void> receiptAction(BuildContext context, Map r, String action, List<Map> invoices) async {
  if (action == 'edit') return editReceipt(context, contractId: r['contract_id'] as String?, invoices: invoices, receipt: r);
  if (action == 'void' && !await _confirm(context, 'این دریافت باطل شود؟ شماره‌اش باقی می‌ماند.'.tr)) return;
  if (!context.mounted) return;
  try {
    await context.read<Api>().tool('set_receipt_status', {'receipt_id': r['id'], 'base_version': r['version'], 'status': action});
  } catch (e) {
    if (context.mounted) toast(context, '$e');
  }
}

/// A received payment and its allocation to the open invoices of the same customer.
Future<void> editReceipt(BuildContext context, {String? contractId, required List<Map> invoices, Map? receipt, Map? payFor}) async {
  final api = context.read<Api>();
  final amount = TextEditingController(text: '${receipt?['amount'] ?? payFor?['available'] ?? ''}'), ref = TextEditingController(text: '${receipt?['ref'] ?? ''}');
  final bank = TextEditingController(text: '${receipt?['cheque_bank'] ?? ''}'), note = TextEditingController(text: '${receipt?['note'] ?? ''}');
  var method = '${receipt?['method'] ?? 'transfer'}', advance = receipt?['is_advance'] == true;
  int? date = contractDay(receipt?['date_at']) ?? DateTime.now().millisecondsSinceEpoch, due = contractDay(receipt?['cheque_due_at']);
  final old = {for (final x in ((receipt?['allocations'] ?? []) as List).cast<Map>()) '${x['invoice_id']}': '${x['amount']}'};
  final open = invoices.where((i) => old.containsKey(i['id']) || (i['payment'] != null && i['payment'] != 'paid')).toList();
  final alloc = {for (final i in open) '${i['id']}': TextEditingController(text: old['${i['id']}'] ?? (i['id'] == payFor?['id'] ? '${i['available']}' : ''))};
  await saveDialog(
    context,
    title: receipt == null ? 'ثبت دریافت'.tr : 'ویرایش دریافت'.tr,
    fields: (set) => [
      TextField(controller: amount, decoration: InputDecoration(labelText: 'مبلغ'.tr)),
      DropdownButtonFormField<String>(
        initialValue: method,
        decoration: InputDecoration(labelText: 'روش'.tr),
        items: [for (final e in payMethods.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
        onChanged: (v) => set(() => method = v ?? method),
      ),
      ContractDateField(label: 'تاریخ دریافت'.tr, value: date, onChanged: (v) => set(() => date = v)),
      TextField(controller: ref, decoration: InputDecoration(labelText: method == 'cheque' ? 'شمارهٔ چک'.tr : 'شمارهٔ پیگیری'.tr)),
      if (method == 'cheque') ...[
        TextField(controller: bank, decoration: InputDecoration(labelText: 'بانک'.tr)),
        ContractDateField(label: 'سررسید چک'.tr, value: due, onChanged: (v) => set(() => due = v)),
      ],
      if (contractId != null)
        CheckboxListTile(contentPadding: EdgeInsets.zero, value: advance, title: Text('پیش‌پرداخت قرارداد'.tr), onChanged: (v) => set(() => advance = v ?? false)),
      if (!advance)
        for (final i in open)
          TextField(
            controller: alloc['${i['id']}'],
            decoration: InputDecoration(labelText: 'بابت فاکتور {0}'.trArgs([_ltr(i['number'])]), helperText: 'مانده {0}'.trArgs([moneyText(i['balance'])])),
          ),
      TextField(controller: note, decoration: InputDecoration(labelText: 'توضیح'.tr)),
    ],
    save: () => api.tool('save_receipt', {
      if (receipt != null) ...{'receipt_id': receipt['id'], 'base_version': receipt['version']} else if (contractId != null) 'contract_id': contractId else ...{
        'project_id': payFor!['project_id'], 'currency': payFor['currency'], 'client_name': payFor['client_name'],
        if (payFor['company_id'] != null) 'company_id': payFor['company_id'],
      },
      'amount': plainNumber(amount.text),
      'method': method,
      'date_at': contractDayText(date),
      'ref': ref.text.trim(),
      'note': note.text.trim(),
      'is_advance': advance,
      if (method == 'cheque') ...{'cheque_bank': bank.text.trim(), 'cheque_due_at': contractDayText(due)},
      'allocations': [
        if (!advance) // invoices that are not on this screen keep what they already had
          for (final e in old.entries)
            if (!alloc.containsKey(e.key)) {'invoice_id': e.key, 'amount': e.value},
        if (!advance)
          for (final e in alloc.entries)
            if (plainNumber(e.value.text).isNotEmpty) {'invoice_id': e.key, 'amount': plainNumber(e.value.text)},
      ],
    }),
  );
}

/// Draft invoice typed by hand (statement invoices are made from the statement itself).
Future<void> editInvoice(BuildContext context, {String? contractId, String? projectId, Map? invoice}) async {
  final api = context.read<Api>();
  final fixed = invoice?['statement_id'] != null;
  List<TextEditingController> row([Map? r]) => [for (final k in ['title', 'unit', 'qty', 'price']) TextEditingController(text: '${r?[k] ?? (k == 'qty' ? '1' : '')}')];
  final rows = [for (final r in ((invoice?['items'] ?? []) as List).cast<Map>()) row(r)];
  if (rows.isEmpty) rows.add(row());
  final client = TextEditingController(), currency = TextEditingController(text: 'IRR'), note = TextEditingController(text: '${invoice?['note'] ?? ''}');
  final discount = TextEditingController(text: '${(invoice?['totals'] as Map?)?['discount'] ?? ''}'), vat = TextEditingController(text: '${invoice?['vat_pct'] ?? ''}');
  var kind = '${invoice?['kind'] ?? 'invoice'}';
  int? date = contractDay(invoice?['date_at']) ?? DateTime.now().millisecondsSinceEpoch, due = contractDay(invoice?['due_at']);
  await saveDialog(
    context,
    title: invoice == null ? 'فاکتور جدید'.tr : 'ویرایش فاکتور'.tr,
    fields: (set) => [
      if (invoice == null) ...[
        DropdownButtonFormField<String>(
          initialValue: kind,
          decoration: InputDecoration(labelText: 'نوع'.tr),
          items: [DropdownMenuItem(value: 'invoice', child: Text('فاکتور'.tr)), DropdownMenuItem(value: 'proforma', child: Text('پیش‌فاکتور'.tr))],
          onChanged: (v) => kind = v ?? kind,
        ),
        if (contractId == null) ...[
          TextField(controller: client, decoration: InputDecoration(labelText: 'مشتری'.tr)),
          TextField(controller: currency, decoration: InputDecoration(labelText: 'واحد پول'.tr)),
        ],
      ],
      ContractDateField(label: 'تاریخ'.tr, value: date, onChanged: (v) => set(() => date = v)),
      ContractDateField(label: 'مهلت پرداخت'.tr, value: due, onChanged: (v) => set(() => due = v)),
      if (!fixed) ...[
        for (final r in rows)
          Row(
            children: [
              for (final (j, (label, flex)) in [('شرح'.tr, 5), ('واحد'.tr, 2), ('تعداد'.tr, 2), ('قیمت واحد'.tr, 4)].indexed)
                Expanded(
                  flex: flex,
                  child: Padding(padding: const EdgeInsetsDirectional.only(end: 6), child: TextField(controller: r[j], decoration: InputDecoration(labelText: label, isDense: true))),
                ),
              IconButton(icon: const Icon(Icons.close), tooltip: 'حذف'.tr, onPressed: rows.length == 1 ? null : () => set(() => rows.remove(r))),
            ],
          ),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: TextButton.icon(onPressed: () => set(() => rows.add(row())), icon: const Icon(Icons.add), label: Text('افزودن ردیف'.tr)),
        ),
        TextField(controller: discount, decoration: InputDecoration(labelText: 'تخفیف'.tr)),
        TextField(controller: vat, decoration: InputDecoration(labelText: contractId == null ? 'مالیات ٪'.tr : 'مالیات ٪ (خالی = قرارداد)'.tr)),
      ],
      TextField(controller: note, decoration: InputDecoration(labelText: 'توضیح'.tr)),
    ],
    save: () => api.tool('save_invoice', {
      if (invoice != null) ...{'invoice_id': invoice['id'], 'base_version': invoice['version']} else ...{
        'kind': kind,
        if (contractId != null) 'contract_id': contractId else ...{'project_id': projectId, 'client_name': client.text.trim(), 'currency': currency.text.trim()},
      },
      'date_at': contractDayText(date),
      'due_at': contractDayText(due),
      'note': note.text.trim(),
      if (!fixed) ...{
        'items': [
          for (final r in rows)
            if (r[0].text.trim().isNotEmpty) {'title': r[0].text.trim(), 'unit': r[1].text.trim(), 'qty': plainNumber(r[2].text), 'price': plainNumber(r[3].text)},
        ],
        'discount': plainNumber(discount.text),
        if (vat.text.trim().isNotEmpty) 'vat_pct': plainNumber(vat.text),
      },
    }),
  );
}

class StatementPage extends StatefulWidget {
  const StatementPage({super.key, required this.id, required this.canEdit});
  final String id;
  final bool canEdit;
  @override
  State<StatementPage> createState() => _StatementPageState();
}

class _StatementPageState extends State<StatementPage> with _Loader {
  Map get s => data!['statement'] as Map;

  @override
  Future<Map<String, dynamic>> fetch() => api.tool('get_statement', {'statement_id': widget.id});

  Future<void> _move(String to, [Map<String, dynamic> x = const {}]) =>
      api.tool('transition_statement', {'statement_id': widget.id, 'base_version': s['version'], 'status': to, ...x});

  Future<void> _answer(String to) async {
    final who = TextEditingController(text: '${s['client'] ?? ''}'), note = TextEditingController();
    await saveDialog(
      context,
      title: to == 'approved' ? 'ثبت تأیید کارفرما'.tr : 'ثبت رد کارفرما'.tr,
      fields: (_) => [
        TextField(controller: who, decoration: InputDecoration(labelText: 'پاسخ‌دهنده'.tr)),
        TextField(controller: note, minLines: 2, maxLines: 5, decoration: InputDecoration(labelText: to == 'approved' ? 'توضیح یا شمارهٔ نامه'.tr : 'دلیل رد'.tr)),
      ],
      save: () => _move(to, {'client_name': who.text.trim(), 'client_note': note.text.trim()}),
    );
    if (mounted) await load();
  }

  Future<void> _edit() async {
    final advance = TextEditingController(text: '${s['advance'] ?? ''}'), ret = TextEditingController(text: _raw(s['retention_pct'])), vat = TextEditingController(text: _raw(s['vat_pct']));
    final other = TextEditingController(text: '${(s['totals'] as Map)['other']}'), label = TextEditingController(text: '${s['other_label'] ?? ''}'), note = TextEditingController(text: '${s['note'] ?? ''}');
    final extras = [for (final e in (s['extras'] as List).cast<Map>()) (TextEditingController(text: '${e['title']}'), TextEditingController(text: '${e['amount']}'), e['cbs_code'])];
    int? date = contractDay(s['date_at']), from = contractDay(s['from_at']), to = contractDay(s['to_at']);
    await saveDialog(
      context,
      title: 'ویرایش صورت‌وضعیت'.tr,
      fields: (set) => [
        ContractDateField(label: 'تاریخ'.tr, value: date, onChanged: (v) => set(() => date = v)),
        ContractDateField(label: 'از تاریخ'.tr, value: from, onChanged: (v) => set(() => from = v)),
        ContractDateField(label: 'تا تاریخ'.tr, value: to, onChanged: (v) => set(() => to = v)),
        TextField(controller: advance, decoration: InputDecoration(labelText: 'استهلاک پیش‌پرداخت (خالی = خودکار)'.tr)),
        TextField(controller: ret, decoration: InputDecoration(labelText: 'حسن انجام کار ٪'.tr)),
        TextField(controller: vat, decoration: InputDecoration(labelText: 'مالیات ٪'.tr)),
        TextField(controller: other, decoration: InputDecoration(labelText: 'سایر کسورات'.tr)),
        TextField(controller: label, decoration: InputDecoration(labelText: 'شرح سایر کسورات'.tr)),
        for (final e in extras)
          Row(
            children: [
              Expanded(flex: 3, child: TextField(controller: e.$1, decoration: InputDecoration(labelText: 'کار اضافه یا تعدیل'.tr))),
              const SizedBox(width: 8),
              Expanded(flex: 2, child: TextField(controller: e.$2, decoration: InputDecoration(labelText: 'مبلغ'.tr))),
              IconButton(icon: const Icon(Icons.close), tooltip: 'حذف'.tr, onPressed: () => set(() => extras.remove(e))),
            ],
          ),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: TextButton.icon(
            onPressed: () => set(() => extras.add((TextEditingController(), TextEditingController(), null))),
            icon: const Icon(Icons.add),
            label: Text('کار اضافه یا تعدیل'.tr),
          ),
        ),
        TextField(controller: note, decoration: InputDecoration(labelText: 'توضیح'.tr)),
      ],
      save: () => api.tool('save_statement', {
        'statement_id': widget.id, 'base_version': s['version'], 'date_at': contractDayText(date), 'from_at': contractDayText(from), 'to_at': contractDayText(to),
        'advance': plainNumber(advance.text).isEmpty ? null : plainNumber(advance.text), 'retention_pct': plainNumber(ret.text), 'vat_pct': plainNumber(vat.text),
        'other': plainNumber(other.text), 'other_label': label.text.trim(), 'note': note.text.trim(),
        'extras': [
          for (final e in extras)
            if (e.$1.text.trim().isNotEmpty) {'title': e.$1.text.trim(), 'amount': plainNumber(e.$2.text), 'cbs_code': ?e.$3},
        ],
      }),
    );
    if (mounted) await load();
  }

  static String _raw(Object? v) => '$v'.replaceAll(RegExp(r'\.0$'), '');

  @override
  Widget build(BuildContext context) {
    if (data == null) return waiting('صورت‌وضعیت'.tr);
    final t = s['totals'] as Map, st = '${s['status']}', cur = '${s['currency']}';
    Widget act(String label, IconData icon, Future<void> Function() f, {bool main = false}) =>
        main ? FilledButton.icon(onPressed: busy ? null : f, icon: Icon(icon), label: Text(label)) : OutlinedButton.icon(onPressed: busy ? null : f, icon: Icon(icon), label: Text(label));
    return Scaffold(
      appBar: AppBar(
        title: Text('صورت‌وضعیت {0}'.trArgs([faDigits(s['seq'])])),
        actions: [IconButton(onPressed: () => run(() => _print(context, '/api/statements/${widget.id}.html', '${s['number']}')), icon: const Icon(Icons.print_outlined), tooltip: 'نسخهٔ چاپی'.tr)],
      ),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 48),
        children: [
          Text('${_ltr(s['number'])} · ${statementStates[st]}', style: Theme.of(context).textTheme.titleMedium),
          Text('دوره {0} تا {1}'.trArgs([jDate(contractDay(s['from_at'])), jDate(contractDay(s['to_at']))])),
          if (s['client_at'] != null) Text(['${s['client_name'] ?? ''}', jDate(contractDay(s['client_at'])), if (s['client_note'] != null) '${s['client_note']}'].join(' · ')),
          const SizedBox(height: 8),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: amounts([
                ('کارکرد تجمعی'.tr, signedMoney(t['cumulative'])),
                ('کارکرد قبلی'.tr, signedMoney(t['previous'])),
                ('این دوره'.tr, signedMoney(t['current'])),
                ('مالیات {0}٪'.trArgs([_pct(s['vat_pct'])]), signedMoney(t['vat'])),
                ('استهلاک پیش‌پرداخت'.tr, '(${moneyText(t['advance'])})'),
                ('حسن انجام کار {0}٪'.trArgs([_pct(s['retention_pct'])]), '(${moneyText(t['retention'])})'),
                if (t['other'] != '0') ('${s['other_label'] ?? 'سایر کسورات'.tr}', '(${moneyText(t['other'])})'),
                ('خالص قابل پرداخت'.tr, '${signedMoney(t['net'])} $cur'),
              ]),
            ),
          ),
          if (widget.canEdit)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  if (st == 'draft') ...[
                    act('ارسال برای تأیید کارفرما'.tr, Icons.send_outlined, () => run(() => _move('submitted')), main: true),
                    act('ویرایش'.tr, Icons.edit_outlined, _edit),
                    act('حذف'.tr, Icons.delete_outline, () async {
                      if (!await _confirm(context, 'پیش‌نویس صورت‌وضعیت حذف شود؟'.tr)) return;
                      try {
                        await api.tool('delete_statement', {'statement_id': widget.id, 'base_version': s['version']});
                        if (context.mounted) Navigator.pop(context);
                      } catch (e) {
                        if (context.mounted) toast(context, '$e');
                      }
                    }),
                  ],
                  if (st == 'submitted') ...[
                    act('ثبت تأیید کارفرما'.tr, Icons.check, () => _answer('approved'), main: true),
                    act('ثبت رد کارفرما'.tr, Icons.close, () => _answer('rejected')),
                  ],
                  if (st == 'approved')
                    act('ساخت فاکتور'.tr, Icons.receipt_long_outlined, () => run(() async {
                      final r = await api.tool('save_invoice', {'statement_id': widget.id});
                      if (context.mounted) await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => InvoicePage(id: '${(r['invoice'] as Map)['id']}', canEdit: true)));
                    }), main: true),
                  if (['submitted', 'approved', 'rejected'].contains(st)) act('برگشت به پیش‌نویس'.tr, Icons.undo, () => run(() => _move('draft'))),
                  if (s['invoice_id'] != null)
                    act('فاکتور'.tr, Icons.receipt_long_outlined, () async {
                      await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => InvoicePage(id: '${s['invoice_id']}', canEdit: widget.canEdit)));
                      if (mounted) await load();
                    }),
                ],
              ),
            ),
          for (final l in (s['lines'] as List).cast<Map>())
            Card(
              child: ListTile(
                title: Text('${l['title']}'),
                subtitle: Text(
                  [
                    if (l['doc_code'] != null) _ltr(l['doc_code']),
                    if (l['cbs_code'] != null) 'CBS ${l['cbs_code']}',
                    '{0}٪ ← {1}٪'.trArgs([_pct(l['previous_pct']), _pct(l['pct'])]),
                    'ارزش {0}'.trArgs([moneyText(l['value'])]),
                    if (l['removed'] == true) 'از قرارداد حذف شده'.tr,
                  ].join(' · '),
                ),
                trailing: Text(signedMoney(l['current'])),
              ),
            ),
          for (final e in (s['extras'] as List).cast<Map>())
            Card(child: ListTile(title: Text('${e['title']}'), subtitle: Text('کار اضافه یا تعدیل'.tr), trailing: Text(signedMoney(e['amount'])))),
          if (s['note'] != null) Padding(padding: const EdgeInsets.all(8), child: Text('${s['note']}')),
        ],
      ),
    );
  }
}

class InvoicePage extends StatefulWidget {
  const InvoicePage({super.key, required this.id, required this.canEdit});
  final String id;
  final bool canEdit;
  @override
  State<InvoicePage> createState() => _InvoicePageState();
}

class _InvoicePageState extends State<InvoicePage> with _Loader {
  Map get i => data!['invoice'] as Map;

  @override
  Future<Map<String, dynamic>> fetch() => api.tool('get_invoice', {'invoice_id': widget.id});

  Future<void> _move(String to) => api.tool('transition_invoice', {'invoice_id': widget.id, 'base_version': i['version'], 'status': to});

  @override
  Widget build(BuildContext context) {
    if (data == null) return waiting('فاکتور'.tr);
    final t = i['totals'] as Map, draft = i['status'] == 'draft';
    return Scaffold(
      appBar: AppBar(
        title: Text(i['kind'] == 'proforma' ? 'پیش‌فاکتور'.tr : 'فاکتور'.tr),
        actions: [
          IconButton(onPressed: () => run(() => _print(context, '/api/invoices/${widget.id}.html', '${i['number'] ?? 'invoice-draft'}')), icon: const Icon(Icons.print_outlined), tooltip: 'نسخهٔ چاپی'.tr),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 48),
        children: [
          Text('${i['number'] == null ? 'فاکتور پیش‌نویس'.tr : _ltr(i['number'])} · ${invoiceState(i)}', style: Theme.of(context).textTheme.titleMedium),
          Text([
            '${i['client_name'] ?? ''}', if (i['contract_number'] != null) _ltr(i['contract_number']), jDate(contractDay(i['date_at'])),
            if (i['due_at'] != null) 'مهلت {0}'.trArgs([jDate(contractDay(i['due_at']))]),
          ].join(' · ')),
          const SizedBox(height: 8),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: amounts([
                ('جمع'.tr, moneyText(t['subtotal'])),
                if (t['discount'] != '0') ('تخفیف'.tr, '(${moneyText(t['discount'])})'),
                ('مالیات {0}٪'.trArgs([_pct(i['vat_pct'])]), moneyText(t['vat'])),
                for (final d in (i['deductions'] as List).cast<Map>()) ('${d['label']}', '(${moneyText(d['amount'])})'),
                ('قابل پرداخت'.tr, '${moneyText(t['payable'])} ${i['currency']}'),
                if (i['payment'] != null) ...[
                  ('دریافت‌شده'.tr, moneyText(i['cleared'])),
                  if (i['pending'] != '0') ('چک‌های وصول‌نشده'.tr, moneyText(i['pending'])),
                  ('مانده'.tr, moneyText(i['balance'])),
                ],
              ]),
            ),
          ),
          if (widget.canEdit)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Wrap(
                spacing: 8,
                children: [
                  if (draft) ...[
                    FilledButton.icon(
                      onPressed: busy
                          ? null
                          : () async {
                              if (await _confirm(context, 'فاکتور صادر شود؟ پس از صدور، شماره می‌گیرد و قابل ویرایش نیست.'.tr)) await run(() => _move('issued'));
                            },
                      icon: const Icon(Icons.check),
                      label: Text('صدور فاکتور'.tr),
                    ),
                    OutlinedButton.icon(
                      onPressed: busy ? null : () => editInvoice(context, contractId: i['contract_id'] as String?, invoice: i).then((_) => load()),
                      icon: const Icon(Icons.edit_outlined),
                      label: Text('ویرایش'.tr),
                    ),
                    OutlinedButton.icon(
                      onPressed: busy
                          ? null
                          : () async {
                              try {
                                await _move('deleted');
                                if (context.mounted) Navigator.pop(context);
                              } catch (e) {
                                if (context.mounted) toast(context, '$e');
                              }
                            },
                      icon: const Icon(Icons.delete_outline),
                      label: Text('حذف'.tr),
                    ),
                  ],
                  if (i['payment'] != null && i['available'] != '0')
                    FilledButton.icon(
                      onPressed: busy ? null : () => editReceipt(context, contractId: i['contract_id'] as String?, invoices: [i], payFor: i).then((_) => load()),
                      icon: const Icon(Icons.add_card),
                      label: Text('ثبت دریافت'.tr),
                    ),
                  if (i['status'] == 'issued')
                    OutlinedButton.icon(
                      onPressed: busy
                          ? null
                          : () async {
                              if (await _confirm(context, 'فاکتور ابطال شود؟ شماره‌اش دوباره استفاده نمی‌شود.'.tr)) await run(() => _move('cancelled'));
                            },
                      icon: const Icon(Icons.block),
                      label: Text('ابطال'.tr),
                    ),
                ],
              ),
            ),
          for (final l in (i['items'] as List).cast<Map>())
            Card(
              child: ListTile(
                title: Text('${l['title']}'),
                subtitle: Text('{0} {1} × {2}'.trArgs([faDigits(l['qty']), l['unit'] ?? '', moneyText(l['price'])])),
                trailing: Text(moneyText(l['total'])),
              ),
            ),
          if (i['note'] != null) Padding(padding: const EdgeInsets.all(8), child: Text('${i['note']}')),
        ],
      ),
    );
  }
}

/// Balances of customers, what is due, and all invoices of the workspace.
class FinancePage extends StatefulWidget {
  const FinancePage({super.key, required this.canEdit, this.projects = const {}});
  /// Projects the user may edit: id → name.
  final Map<String, String> projects;
  final bool Function(String projectId) canEdit;
  @override
  State<FinancePage> createState() => _FinancePageState();
}

class _FinancePageState extends State<FinancePage> with _Loader {
  @override
  Future<Map<String, dynamic>> fetch() async {
    final r = await Future.wait([api.tool('list_customer_balances'), api.tool('list_finance_dues', {'days': 30}), api.tool('list_invoices', {'limit': 100}), api.tool('list_receipts', {'limit': 100})]);
    return {...r[0], ...r[1], 'invoices': r[2]['invoices'], 'receipts': r[3]['receipts']};
  }

  Future<void> _newInvoice() async {
    final pid = await showDialog<String>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text('پروژهٔ فاکتور'.tr),
        children: [for (final e in widget.projects.entries) SimpleDialogOption(onPressed: () => Navigator.pop(ctx, e.key), child: Text(e.value))],
      ),
    );
    if (pid == null || !mounted) return;
    await editInvoice(context, projectId: pid);
    if (mounted) await load();
  }

  Future<void> _open(Widget page) async {
    await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => page));
    if (mounted) await load();
  }

  @override
  Widget build(BuildContext context) {
    final d = data;
    if (d == null) return waiting('مالی'.tr);
    List<Map> rows(String k) => (d[k] as List).cast<Map>();
    final invoices = rows('invoices');
    Widget tab(List<Widget> list) => list.isEmpty
        ? EmptyHint('موردی ثبت نشده است.'.tr, icon: Icons.payments_outlined)
        : ListView(padding: const EdgeInsets.all(12), children: list);
    return DefaultTabController(
      length: 4,
      child: Scaffold(
        appBar: AppBar(
          title: Text('مالی'.tr),
          actions: [
            if (widget.projects.isNotEmpty) IconButton(onPressed: _newInvoice, icon: const Icon(Icons.add), tooltip: 'فاکتور بدون قرارداد'.tr),
          ],
          bottom: TabBar(isScrollable: true, tabs: [Tab(text: 'تراز مشتریان'.tr), Tab(text: 'سررسیدها'.tr), Tab(text: 'فاکتورها'.tr), Tab(text: 'دریافت‌ها و چک‌ها'.tr)]),
        ),
        body: TabBarView(
          children: [
            tab([
              for (final c in rows('customers'))
                Card(
                  child: ListTile(
                    title: Text('${c['name'] ?? '—'}'),
                    subtitle: Text('بدهکار {0} · بستانکار {1} · چک وصول‌نشده {2}'.trArgs([moneyText(c['debit']), moneyText(c['credit']), moneyText(c['pending'])])),
                    trailing: Text('${signedMoney(c['balance'])} ${c['currency']}'),
                    onTap: () => _open(LedgerPage(customer: '${c['customer']}', currency: '${c['currency']}')),
                  ),
                ),
            ]),
            tab([
              for (final x in rows('dues'))
                Card(
                  child: ListTile(
                    leading: Icon(x['type'] == 'cheque' ? Icons.account_balance_outlined : Icons.receipt_long_outlined),
                    title: Text('${x['type'] == 'cheque' ? 'چک'.tr : 'فاکتور'.tr} ${_ltr(x['number'])}'),
                    subtitle: Text('${x['client_name'] ?? ''} · ${moneyText(x['amount'])} ${x['currency']}'),
                    trailing: Text(jDate(contractDay(x['due_at'])), style: x['overdue'] == true ? TextStyle(color: Theme.of(context).colorScheme.error) : null),
                    onTap: x['type'] == 'invoice' ? () => _open(InvoicePage(id: '${x['id']}', canEdit: widget.canEdit('${x['project_id']}'))) : null,
                  ),
                ),
            ]),
            tab([for (final i in invoices) InvoiceTile(i, onTap: () => _open(InvoicePage(id: '${i['id']}', canEdit: widget.canEdit('${i['project_id']}'))))]),
            tab([
              for (final r in rows('receipts'))
                ReceiptTile(
                  r,
                  enabled: !busy && widget.canEdit('${r['project_id']}'),
                  onAction: (v) => receiptAction(context, r, v, [
                    for (final i in invoices)
                      if (i['contract_id'] == r['contract_id'] && i['currency'] == r['currency'] && i['client_name'] == r['client_name']) i,
                  ]).then((_) => load()),
                ),
            ]),
          ],
        ),
      ),
    );
  }
}

class LedgerPage extends StatefulWidget {
  const LedgerPage({super.key, required this.customer, required this.currency});
  final String customer, currency;
  @override
  State<LedgerPage> createState() => _LedgerPageState();
}

class _LedgerPageState extends State<LedgerPage> with _Loader {
  @override
  Future<Map<String, dynamic>> fetch() => api.tool('get_customer_ledger', {'customer': widget.customer, 'currency': widget.currency});

  @override
  Widget build(BuildContext context) {
    final d = data;
    if (d == null) return waiting('گردش حساب'.tr);
    final types = {'contract': 'مبلغ قرارداد'.tr, 'invoice': 'فاکتور (مالیات و مازاد بر قرارداد)'.tr, 'receipt': 'دریافت'.tr};
    return Scaffold(
      appBar: AppBar(title: Text('${d['name'] ?? '—'}')),
      body: ListView(
        padding: const EdgeInsets.all(12),
        children: [
          Text('مانده {0}'.trArgs(['${signedMoney(d['balance'])} ${widget.currency}']), style: Theme.of(context).textTheme.titleMedium),
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: DataTable(
              columns: [for (final c in ['تاریخ'.tr, 'شرح'.tr, 'شماره'.tr, 'بدهکار'.tr, 'بستانکار'.tr, 'مانده'.tr]) DataColumn(label: Text(c))],
              rows: [
                for (final l in (d['lines'] as List).cast<Map>())
                  DataRow(
                    cells: [
                      DataCell(Text(jDate(contractDay(l['date_at'])))),
                      DataCell(Text(l['type'] == 'invoice' && l['contract_id'] == null ? 'فاکتور'.tr : types[l['type']]!)),
                      DataCell(Text('${l['ref'] ?? ''}', textDirection: TextDirection.ltr)),
                      DataCell(Text(l['debit'] == '0' ? '' : signedMoney(l['debit']))),
                      DataCell(Text(l['credit'] == '0' ? '' : signedMoney(l['credit']))),
                      DataCell(Text(signedMoney(l['balance']))),
                    ],
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
