import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';
import 'contracts_page.dart' show contractDayText, moneyText, plainNumber;
import 'doc_register_page.dart' show saveDialog;

Map<String, String> get _states => {
  'open': 'تازه'.tr, 'offered': 'منتظر پاسخ کارفرما'.tr, 'countered': 'پیشنهاد متقابل کارفرما'.tr, 'agreed': 'توافق شد'.tr, 'declined': 'رد کردیم'.tr, 'cancelled': 'پس گرفته شد'.tr,
};
Map<String, String> get _actions => {'offer': 'پیشنهاد ما'.tr, 'accept': 'پذیرش'.tr, 'decline': 'رد'.tr, 'counter': 'پیشنهاد متقابل'.tr, 'cancel': 'انصراف'.tr};

/// Documents the client asked for in the portal: offers, counter-offers and adding the agreed ones to the MDL.
class DocRequestsTab extends StatefulWidget {
  const DocRequestsTab({super.key, required this.projectId});
  final String projectId;
  @override
  State<DocRequestsTab> createState() => _DocRequestsTabState();
}

class _DocRequestsTabState extends State<DocRequestsTab> {
  List<Map>? rows;
  Object? error;
  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await api.tool('list_document_requests', {'project_id': widget.projectId});
      if (mounted) setState(() => (rows = (r['requests'] as List).cast<Map>(), error = null));
    } catch (e) {
      if (mounted) setState(() => error = e);
    }
  }

  Future<void> _answer(Map r, String action) async {
    final amount = TextEditingController(), days = TextEditingController(), note = TextEditingController();
    final ok = await saveDialog(context, title: '${_actions[action]} — ${r['title']}', fields: (_) => [
      if (action == 'offer') ...[
        TextField(controller: amount, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: 'مبلغ بدون مالیات ({0})'.trArgs(['${r['currency']}']))),
        TextField(controller: days, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: 'تحویل، روز پس از توافق'.tr)),
      ],
      TextField(controller: note, decoration: InputDecoration(labelText: action == 'decline' ? 'دلیل'.tr : 'توضیح'.tr)),
    ], save: () => api.tool('answer_document_request', {
      'request_id': r['id'],
      'base_version': r['version'],
      'action': action,
      if (action == 'offer') 'amount': plainNumber(amount.text),
      if (action == 'offer' && days.text.trim().isNotEmpty) 'days': int.tryParse(plainNumber(days.text)) ?? -1,
      if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
    }));
    if (ok) await _load();
  }

  Future<void> _add(Map r) async {
    final discipline = TextEditingController(), type = TextEditingController(text: 'drawing'), code = TextEditingController();
    final ok = await saveDialog(context, title: 'افزودن به فهرست مدارک'.tr, fields: (_) => [
      TextField(controller: discipline, decoration: InputDecoration(labelText: 'دیسیپلین'.tr)),
      TextField(controller: type, decoration: InputDecoration(labelText: 'نوع سند'.tr)),
      TextField(controller: code, textDirection: TextDirection.ltr, decoration: InputDecoration(labelText: 'کد سند (خالی = شمارهٔ بعدی)'.tr)),
    ], save: () async {
      final x = await api.tool('add_requested_document', {
        'request_id': r['id'],
        if (discipline.text.trim().isNotEmpty) 'discipline': discipline.text.trim(),
        if (type.text.trim().isNotEmpty) 'type': type.text.trim(),
        if (code.text.trim().isNotEmpty) 'doc_code': code.text.trim(),
      });
      if (mounted) toast(context, 'سند {0} اضافه شد'.trArgs(['${x['doc_code']}']));
    });
    if (ok) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final list = rows;
    if (list == null) return Center(child: error == null ? const CircularProgressIndicator() : Text('$error'));
    if (list.isEmpty) return Center(child: Text('کارفرما سندی درخواست نکرده است.'.tr));
    final small = Theme.of(context).textTheme.bodySmall;
    return ListView(
      padding: const EdgeInsets.all(12),
      children: [
        for (final r in list)
          Card(
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Expanded(child: Text('${r['number']} – ${r['title']}', style: Theme.of(context).textTheme.titleMedium)),
                  Text(r['file_id'] != null ? 'در فهرست مدارک'.tr : _states[r['status']] ?? ''),
                ]),
                Text([
                  if (r['requested_by'] != null) '${r['requested_by']}',
                  contractDayText(r['created_at']),
                  if (r['needed_at'] != null) 'نیاز: {0}'.trArgs([contractDayText(r['needed_at'])]),
                ].join(' · '), style: small),
                if (r['description'] != null) Text('${r['description']}'),
                for (final t in (r['terms'] as List).cast<Map>())
                  Text([
                    _actions[t['action']] ?? '',
                    if (t['amount'] != null) '${moneyText(t['amount'])} ${r['currency']}',
                    if (t['days'] != null) '{0} روز'.trArgs([faDigits('${t['days']}')]),
                    if (t['note'] != null) '${t['note']}',
                    '${t['by'] ?? ''}',
                  ].join(' · ')),
                Wrap(spacing: 8, children: [
                  if (r['status'] == 'countered') FilledButton(onPressed: () => _answer(r, 'accept'), child: Text('پذیرش'.tr)),
                  if (['open', 'offered', 'countered'].contains(r['status'])) ...[
                    OutlinedButton(onPressed: () => _answer(r, 'offer'), child: Text('پیشنهاد مبلغ و زمان'.tr)),
                    TextButton(onPressed: () => _answer(r, 'decline'), child: Text('رد'.tr)),
                  ],
                  if (r['status'] == 'agreed' && r['file_id'] == null)
                    FilledButton(onPressed: () => _add(r), child: Text('افزودن به فهرست مدارک'.tr)),
                ]),
              ]),
            ),
          ),
      ],
    );
  }
}
