import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

const proposalTransitions = <String, List<String>>{
  'draft': ['issued'],
  'issued': ['sent', 'rejected', 'expired'],
  'sent': ['negotiating', 'won', 'rejected', 'expired'],
  'negotiating': ['won', 'rejected', 'expired'],
};

Map<String, String> get proposalStates => {
  'draft': 'پیش‌نویس'.tr,
  'issued': 'صادرشده'.tr,
  'sent': 'ارسال‌شده'.tr,
  'negotiating': 'در حال مذاکره'.tr,
  'won': 'موفق'.tr,
  'rejected': 'ردشده'.tr,
  'expired': 'منقضی'.tr,
};

class ProposalsPage extends StatefulWidget {
  const ProposalsPage({
    super.key,
    required this.projectId,
    required this.canEdit,
  });
  final String projectId;
  final bool canEdit;
  @override
  State<ProposalsPage> createState() => _ProposalsPageState();
}

class _ProposalsPageState extends State<ProposalsPage> {
  Future<Map<String, dynamic>>? data;
  int offset = 0;
  bool busy = false;
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() => setState(() {
    data = context.read<Api>().tool('list_proposals', {
      'project_id': widget.projectId,
      'limit': 50,
      'offset': offset,
    });
  });
  Future<void> _action(String tool, Map<String, dynamic> args) async {
    setState(() => busy = true);
    try {
      await context.read<Api>().tool(tool, args);
      if (mounted) _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _create() async {
    final title = TextEditingController(),
        amount = TextEditingController(),
        client = TextEditingController();
    String kind = 'PF', currency = 'IRR';
    final form = GlobalKey<FormState>();
    final route = DialogRoute<Map<String, dynamic>>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('پیشنهاد مالی جدید'.tr),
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
                      decoration: InputDecoration(labelText: 'عنوان'.tr),
                      validator: (v) => v == null || v.trim().isEmpty
                          ? 'این فیلد الزامی است.'.tr
                          : null,
                    ),
                    TextFormField(
                      controller: client,
                      decoration: InputDecoration(labelText: 'کارفرما'.tr),
                    ),
                    TextFormField(
                      controller: amount,
                      keyboardType: const TextInputType.numberWithOptions(
                        decimal: true,
                      ),
                      decoration: InputDecoration(labelText: 'مبلغ'.tr),
                      validator: (v) =>
                          !RegExp(r'^\d{1,20}(\.\d{1,4})?$').hasMatch(v ?? '')
                          ? 'عدد معتبر وارد کنید.'.tr
                          : null,
                    ),
                    DropdownButtonFormField<String>(
                      initialValue: kind,
                      decoration: InputDecoration(labelText: 'نوع پیشنهاد'.tr),
                      items: [
                        DropdownMenuItem(
                          value: 'PF',
                          child: Text('پیش‌فاکتور'.tr),
                        ),
                        DropdownMenuItem(
                          value: 'PR',
                          child: Text('پیشنهاد مالی'.tr),
                        ),
                      ],
                      onChanged: (v) => set(() => kind = v!),
                    ),
                    DropdownButtonFormField<String>(
                      initialValue: currency,
                      decoration: InputDecoration(labelText: 'واحد پول'.tr),
                      items: const [
                        DropdownMenuItem(value: 'IRR', child: Text('IRR')),
                        DropdownMenuItem(value: 'USD', child: Text('USD')),
                        DropdownMenuItem(value: 'EUR', child: Text('EUR')),
                      ],
                      onChanged: (v) => set(() => currency = v!),
                    ),
                  ],
                ),
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: Text('لغو'.tr),
            ),
            FilledButton(
              onPressed: () {
                if (form.currentState!.validate()) {
                  Navigator.pop(ctx, {
                    'project_id': widget.projectId,
                    'title': title.text.trim(),
                    'client_name': client.text.trim(),
                    'amount': amount.text.trim(),
                    'currency': currency,
                    'kind': kind,
                  });
                }
              },
              child: Text('ذخیره'.tr),
            ),
          ],
        ),
      ),
    );
    final result = await Navigator.of(context).push(route);
    await route.completed;
    title.dispose();
    amount.dispose();
    client.dispose();
    if (result != null && mounted) await _action('save_proposal', result);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text('پیشنهادات مالی'.tr),
      actions: [
        IconButton(
          onPressed: busy ? null : _load,
          icon: const Icon(Icons.refresh),
          tooltip: 'تازه‌سازی'.tr,
        ),
      ],
    ),
    floatingActionButton: widget.canEdit
        ? FloatingActionButton(
            onPressed: busy ? null : _create,
            child: const Icon(Icons.add),
          )
        : null,
    body: FutureBuilder<Map<String, dynamic>>(
      future: data,
      builder: (context, snapshot) {
        if (snapshot.hasError) return Center(child: Text('${snapshot.error}'));
        if (!snapshot.hasData) {
          return const Center(child: CircularProgressIndicator());
        }
        final r = snapshot.data!;
        final rows = (r['proposals'] as List? ?? []).whereType<Map>();
        return ListView(
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
          children: [
            Text(
              'شماره پیشنهاد در کل فضای کاری یکتا است؛ پیشنهاد موفق به پروژه مستقل متصل می‌شود.'
                  .tr,
            ),
            if (rows.isEmpty)
              Padding(
                padding: const EdgeInsets.all(24),
                child: Text('موردی یافت نشد.'.tr),
              ),
            for (final row in rows)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        '${row['title'] ?? ''}',
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      SelectableText(
                        '${row['number'] ?? row['proposal_number'] ?? row['id']}',
                      ),
                      Text(
                        '${row['client_name'] ?? ''} · ${row['amount'] ?? ''} ${row['currency'] ?? ''}',
                      ),
                      Text(
                        proposalStates[row['status']] ??
                            '${row['status'] ?? ''}',
                      ),
                      if (row['converted_project_id'] != null)
                        SelectableText(
                          '${'پروژه مرتبط'.tr}: ${row['converted_project_id']}',
                        ),
                      if (widget.canEdit)
                        Wrap(
                          spacing: 12,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          children: [
                            if ((proposalTransitions[row['status']] ?? [])
                                .isNotEmpty)
                              PopupMenuButton<String>(
                                enabled: !busy,
                                tooltip: 'تغییر وضعیت'.tr,
                                itemBuilder: (_) => [
                                  for (final e in proposalStates.entries)
                                    if ((proposalTransitions[row['status']] ??
                                            [])
                                        .contains(e.key))
                                      PopupMenuItem(
                                        value: e.key,
                                        child: Text(e.value),
                                      ),
                                ],
                                onSelected: (v) =>
                                    _action('transition_proposal', {
                                      'proposal_id': row['id'],
                                      'base_version':
                                          row['version'] ?? row['version_no'],
                                      'status': v,
                                    }),
                                child: Chip(label: Text('تغییر وضعیت'.tr)),
                              ),
                            if (row['status'] == 'won' &&
                                row['converted_project_id'] == null)
                              TextButton.icon(
                                icon: const Icon(
                                  Icons.create_new_folder_outlined,
                                ),
                                label: Text('تبدیل به پروژه'.tr),
                                onPressed: busy
                                    ? null
                                    : () => _action('convert_proposal', {
                                        'proposal_id': row['id'],
                                        'base_version':
                                            row['version'] ?? row['version_no'],
                                      }),
                              ),
                          ],
                        ),
                    ],
                  ),
                ),
              ),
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
                  onPressed: offset + 50 >= (r['total'] as num? ?? 0)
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
