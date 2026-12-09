import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import 'common.dart';

class WorkflowPolicyPage extends StatefulWidget {
  const WorkflowPolicyPage({super.key, this.projectId});
  final String? projectId;
  @override
  State<WorkflowPolicyPage> createState() => _WorkflowPolicyPageState();
}

class _WorkflowPolicyPageState extends State<WorkflowPolicyPage> {
  final agent = TextEditingController();
  String mode = 'any';
  bool loading = true, saving = false;
  String? error, scope;
  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    agent.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final r = await context.read<Api>().tool('get_workflow_policy', {
        if (widget.projectId != null) 'project_id': widget.projectId,
      });
      final p = r['policy'] as Map? ?? {};
      if (!mounted) return;
      scope = '${p['scope'] ?? ''}';
      mode = widget.projectId != null && scope != 'project'
          ? 'inherit'
          : '${p['default_ai_permission'] ?? 'any'}';
      agent.text = '${p['agent'] ?? ''}';
    } catch (e) {
      if (mounted) error = '$e';
    }
    if (mounted) setState(() => loading = false);
  }

  Future<void> _save() async {
    if (mode == 'agent' && agent.text.trim().isEmpty) {
      setState(() => error = 'نام اتصال هوش مصنوعی را وارد کنید.'.tr);
      return;
    }
    setState(() {
      saving = true;
      error = null;
    });
    try {
      await context.read<Api>().tool('save_workflow_policy', {
        if (widget.projectId != null) 'project_id': widget.projectId,
        'default_ai_permission': mode,
        if (mode == 'agent') 'agent': agent.text.trim(),
      });
      if (mounted) {
        toast(context, 'ذخیره شد'.tr);
        await _load();
      }
    } catch (e) {
      if (mounted) setState(() => error = '$e');
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('مجوز پیش‌فرض هوش مصنوعی'.tr)),
    body: loading
        ? const Center(child: CircularProgressIndicator())
        : ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text(
                widget.projectId == null
                    ? 'سیاست پیش‌فرض فضای کاری'.tr
                    : 'سیاست پیش‌فرض پروژه'.tr,
                style: Theme.of(context).textTheme.titleLarge,
              ),
              Text('مجوز اختصاصی تسک و محدودیت اتصال همواره رعایت می‌شوند.'.tr),
              if (error != null)
                Text(
                  error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              DropdownButtonFormField<String>(
                initialValue: mode,
                items: [
                  DropdownMenuItem(
                    value: 'any',
                    child: Text('همه اتصال‌های مجاز'.tr),
                  ),
                  DropdownMenuItem(
                    value: 'none',
                    child: Text('بدون اجرای خودکار'.tr),
                  ),
                  DropdownMenuItem(
                    value: 'agent',
                    child: Text('یک اتصال مشخص'.tr),
                  ),
                  if (widget.projectId != null)
                    DropdownMenuItem(
                      value: 'inherit',
                      child: Text('ارث‌بری از فضای کاری'.tr),
                    ),
                ],
                onChanged: saving ? null : (v) => setState(() => mode = v!),
              ),
              if (mode == 'agent')
                TextField(
                  controller: agent,
                  decoration: InputDecoration(
                    labelText: 'نام اتصال هوش مصنوعی'.tr,
                  ),
                ),
              const SizedBox(height: 16),
              FilledButton(
                onPressed: saving ? null : _save,
                child: Text('ذخیره'.tr),
              ),
            ],
          ),
  );
}
