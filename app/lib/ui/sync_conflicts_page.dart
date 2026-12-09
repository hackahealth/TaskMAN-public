import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../sync.dart';
import '../models.dart';

import 'package:sqflite/sqflite.dart' show ConflictAlgorithm;

import '../save_file.dart';
import 'common.dart';
import '../l10n.dart';

class SyncConflictsPage extends StatefulWidget {
  const SyncConflictsPage({super.key});
  @override
  State<SyncConflictsPage> createState() => _SyncConflictsPageState();
}

class _SyncConflictsPageState extends State<SyncConflictsPage> {
  Future<void> _merge(Map<String, Object?> row) async {
    final sync = context.read<SyncService>();
    final table = row['table_name'] as String;
    final id = row['row_id'] as String;
    try {
      final server = await sync.api.get('/api/sync/row/$table/$id');
      final drafts = await sync.db.db.query(
        table,
        where: 'id=?',
        whereArgs: [id],
      );
      if (drafts.isEmpty || !mounted) return;
      final labels = {
        'name': 'نام'.tr,
        'title': 'عنوان'.tr,
        'description': 'توضیحات'.tr,
        'content': 'محتوا'.tr,
      };
      final fields = {
        for (final key in labels.keys)
          if (drafts.first.containsKey(key))
            key: TextEditingController(
              text: (drafts.first[key] ?? '').toString(),
            ),
      };
      final accepted = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('ادغام تغییر محلی با نسخه سرور'.tr),
          content: SizedBox(
            width: 700,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  for (final e in fields.entries)
                    Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('{0} در سرور'.trArgs([labels[e.key]])),
                        SelectableText((server[e.key] ?? '').toString()),
                        TextField(
                          controller: e.value,
                          minLines: 2,
                          maxLines: 8,
                          decoration: InputDecoration(
                            labelText: '{0} ادغام‌شده'.trArgs([labels[e.key]]),
                          ),
                        ),
                      ],
                    ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: Text('انصراف'.tr),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text('ذخیره ادغام'.tr),
            ),
          ],
        ),
      );
      if (accepted == true) {
        await sync.db.db.update(
          table,
          {
            for (final e in fields.entries) e.key: e.value.text,
            'updated_at': nowMs(),
            'dirty': 1,
            'deleted': 0,
          },
          where: 'id=?',
          whereArgs: [id],
        );
        await sync.db.db.insert('sync_bases', {
          'table_name': table,
          'row_id': id,
          'rev': server['rev'],
        }, conflictAlgorithm: ConflictAlgorithm.replace);
        await sync.db.db.delete(
          'sync_conflicts',
          where: 'table_name=? AND row_id=?',
          whereArgs: [table, id],
        );
        await sync.sync();
      }
      for (final c in fields.values) {
        c.dispose();
      }
      if (mounted) setState(() {});
    } catch (e) {
      if (mounted) toast(context, 'ادغام ممکن نشد: {0}'.trArgs([e]));
    }
  }

  @override
  Widget build(BuildContext context) {
    final sync = context.read<SyncService>();
    return Scaffold(
      appBar: AppBar(title: Text('تغییرات نیازمند بررسی'.tr)),
      body: FutureBuilder(
        future: sync.db.db.query('sync_conflicts'),
        builder: (_, s) {
          if (!s.hasData) {
            return const Center(child: CircularProgressIndicator());
          }
          return ListView(
            children: [
              ListTile(
                title: Text(
                  'این تغییرات ارسال نشده‌اند و نسخه محلی نگهداری شده است. ابتدا نسخه محلی را ذخیره کنید؛ سپس می‌توانید نسخه سرور را دریافت کنید.'.tr,
                ),
              ),
              for (final row in s.data!)
                ListTile(
                  title: Text('${row['table_name']} · ${row['row_id']}'),
                  subtitle: Text('${row['reason']}'),
                  trailing: Wrap(
                    children: [
                      IconButton(
                        tooltip: 'ادغام با نسخه سرور'.tr,
                        icon: const Icon(Icons.merge),
                        onPressed: () => _merge(row),
                      ),
                      IconButton(
                        tooltip: 'ذخیره نسخه محلی'.tr,
                        icon: const Icon(Icons.save_alt),
                        onPressed: () async {
                          final local = await sync.db.db.query(
                            row['table_name'] as String,
                            where: 'id=?',
                            whereArgs: [row['row_id']],
                          );
                          await saveBytes(
                            utf8.encode(jsonEncode(local)),
                            'taskman-local-change.json',
                          );
                        },
                      ),
                      IconButton(
                        tooltip: 'پذیرفتن نسخه سرور'.tr,
                        icon: const Icon(Icons.cloud_download),
                        onPressed: () async {
                          if (!await confirm(
                            context,
                            'تغییر محلی کنار گذاشته شود و نسخه سرور دریافت شود؟'.tr,
                          )) {
                            return;
                          }
                          await sync.db.db.delete(
                            row['table_name'] as String,
                            where: 'id=?',
                            whereArgs: [row['row_id']],
                          );
                          await sync.db.db.delete(
                            'sync_conflicts',
                            where: 'table_name=? AND row_id=?',
                            whereArgs: [row['table_name'], row['row_id']],
                          );
                          sync.settings.syncCursor = 0;
                          await sync.sync();
                          if (mounted) setState(() {});
                        },
                      ),
                    ],
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}
