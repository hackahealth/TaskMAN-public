import 'package:flutter/material.dart';
import 'package:shamsi_date/shamsi_date.dart';

import '../models.dart';
import '../store.dart';
import '../l10n.dart';

/// Numbers in the digit style chosen in the settings (Persian or 0-9).
String faDigits(Object? v) => L10n.num(v);

/// Date (and optional time) from a ms timestamp, in the calendar chosen in the settings.
String jDate(int? ms, {bool time = false}) {
  if (ms == null || ms <= 0) return '';
  final d = DateTime.fromMillisecondsSinceEpoch(ms);
  String two(int n) => n.toString().padLeft(2, '0');
  String s;
  if (L10n.calendar == 'gregorian') {
    s = '${d.year}-${two(d.month)}-${two(d.day)}';
  } else {
    final f = Jalali.fromDateTime(d).formatter;
    s = '${f.yyyy}/${f.mm}/${f.dd}';
  }
  if (time) s += ' ${two(d.hour)}:${two(d.minute)}';
  return faDigits(s);
}

String relTime(int? ms) {
  if (ms == null || ms <= 0) return '';
  final diff = DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ms));
  if (diff.inMinutes < 1) return 'همین الان'.tr;
  if (diff.inMinutes < 60) return '{0} دقیقه پیش'.trArgs([faDigits(diff.inMinutes)]);
  if (diff.inHours < 24) return '{0} ساعت پیش'.trArgs([faDigits(diff.inHours)]);
  if (diff.inDays < 7) return '{0} روز پیش'.trArgs([faDigits(diff.inDays)]);
  return jDate(ms);
}

String fileSize(int bytes) {
  if (bytes < 1024) return '{0} بایت'.trArgs([faDigits(bytes)]);
  if (bytes < 1024 * 1024) return '${faDigits((bytes / 1024).toStringAsFixed(1))} KB';
  return '${faDigits((bytes / 1024 / 1024).toStringAsFixed(1))} MB';
}

Map<String, String> get projectTypes => {
  'general': 'عمومی'.tr,
  'engineering': 'پروژهٔ مهندسی'.tr,
  'software': 'نرم‌افزار'.tr,
  'skill': 'Skill / پلاگین'.tr,
  'other': 'سایر'.tr,
};

Map<String, String> get memoryKinds => {
  'fact': 'واقعیت'.tr,
  'decision': 'تصمیم'.tr,
  'preference': 'ترجیح'.tr,
  'note': 'یادداشت'.tr,
  'summary': 'خلاصه'.tr,
  'instruction': 'دستورالعمل'.tr,
};

Map<String, String> get historyActions => {
  'document_comment': 'کامنت مدرک'.tr,
  'document_updated': 'مشخصات مدرک'.tr,
  'agent_job': 'کار زمان‌بندی‌شده'.tr,
  'agent_job_run': 'اجرای کار خودکار'.tr,
  'project_created': 'ساخت پروژه'.tr,
  'project_updated': 'ویرایش پروژه'.tr,
  'project_deleted': 'حذف پروژه'.tr,
  'task_created': 'تسک جدید'.tr,
  'task_updated': 'ویرایش تسک'.tr,
  'task_deleted': 'حذف تسک'.tr,
  'task_moved': 'انتقال تسک'.tr,
  'task_claimed': 'برداشتن تسک'.tr,
  'status': 'تغییر وضعیت'.tr,
  'contact_added': 'افزودن مخاطب'.tr,
  'contact_removed': 'حذف مخاطب'.tr,
  'memory_added': 'حافظهٔ جدید'.tr,
  'memory_updated': 'ویرایش حافظه'.tr,
  'memory_removed': 'حذف حافظه'.tr,
  'brief_updated': 'به‌روزرسانی خلاصه'.tr,
  'file_created': 'فایل جدید'.tr,
  'file_updated': 'نسخهٔ جدید فایل'.tr,
  'file_deleted': 'حذف فایل'.tr,
  'file_locked': 'قفل فایل'.tr,
  'file_unlocked': 'باز کردن قفل'.tr,
  'call_note': 'توضیحات تماس'.tr,
  'agent_token': 'کلید ایجنت'.tr,
  'note': 'گزارش'.tr,
};

IconData sourceIcon(String source) => switch (source) {
      'call' => Icons.call,
      'sms' => Icons.sms,
      'share' => Icons.forward_to_inbox,
      'audio' => Icons.mic,
      'agent' => Icons.smart_toy,
      _ => Icons.edit_note,
    };

Color statusColor(BuildContext c, String status) => switch (status) {
      'done' => Colors.green,
      'doing' => Colors.orange,
      _ => Theme.of(c).colorScheme.outline,
    };

void toast(BuildContext context, String msg) {
  ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg)));
}

Future<String?> promptText(BuildContext context, String title,
    {String initial = '', String? hint, int maxLines = 1, String? ok}) {
  final okText = ok ?? 'ذخیره'.tr;
  final c = TextEditingController(text: initial);
  return showDialog<String>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(title),
      content: SizedBox(
        width: 500,
        child: TextField(
          controller: c,
          autofocus: true,
          maxLines: maxLines,
          minLines: 1,
          decoration: InputDecoration(hintText: hint),
          onSubmitted: maxLines == 1 ? (v) => Navigator.pop(ctx, v) : null,
        ),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx), child: Text('انصراف'.tr)),
        FilledButton(onPressed: () => Navigator.pop(ctx, c.text), child: Text(okText)),
      ],
    ),
  );
}

Future<bool> confirm(BuildContext context, String text, {String? ok}) async =>
    await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        content: Text(text),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('خیر'.tr)),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(ok ?? 'بله'.tr)),
        ],
      ),
    ) ??
    false;

/// Choose a project (or the Inbox when allowInbox).
Future<String?> pickProject(BuildContext context, AppState state, {bool allowInbox = false, String? title}) {
  return showDialog<String>(
    context: context,
    builder: (ctx) => SimpleDialog(
      title: Text(title ?? 'انتخاب پروژه'.tr),
      children: [
        if (allowInbox)
          SimpleDialogOption(
            onPressed: () => Navigator.pop(ctx, ''),
            child: ListTile(leading: Icon(Icons.inbox), title: Text('صندوق ورودی (بدون پروژه)'.tr)),
          ),
        for (final p in state.projects)
          SimpleDialogOption(
            onPressed: () => Navigator.pop(ctx, p.id),
            child: ListTile(leading: const Icon(Icons.folder), title: Text(p.name)),
          ),
      ],
    ),
  );
}

class EmptyHint extends StatelessWidget {
  const EmptyHint(this.text, {super.key, this.icon = Icons.inbox_outlined});
  final String text;
  final IconData icon;
  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Icon(icon, size: 48, color: Theme.of(context).colorScheme.outline),
            const SizedBox(height: 12),
            Text(text, textAlign: TextAlign.center, style: TextStyle(color: Theme.of(context).colorScheme.outline)),
          ]),
        ),
      );
}

class HistoryList extends StatelessWidget {
  const HistoryList(this.items, {super.key, this.state, this.onMore});
  final List<HistoryEntry> items;
  final AppState? state;
  /// When set, a «بیشتر» row at the end loads the next page.
  final VoidCallback? onMore;
  @override
  Widget build(BuildContext context) {
    if (items.isEmpty) return EmptyHint('هنوز چیزی ثبت نشده'.tr, icon: Icons.history);
    return ListView.separated(
      itemCount: items.length + (onMore == null ? 0 : 1),
      separatorBuilder: (_, _) => const Divider(height: 1),
      itemBuilder: (_, i) {
        if (i == items.length) {
          return Center(child: TextButton.icon(onPressed: onMore, icon: const Icon(Icons.expand_more), label: Text('بیشتر'.tr)));
        }
        final h = items[i];
        final agent = h.actorType == 'agent';
        return ListTile(
          dense: true,
          leading: Icon(agent ? Icons.smart_toy_outlined : Icons.person_outline, size: 20),
          title: Text('${historyActions[h.action] ?? h.action}${h.details == null ? '' : ' — ${h.details}'}',
              maxLines: 3, overflow: TextOverflow.ellipsis),
          subtitle: Text('${h.actorName ?? ''} · ${jDate(h.createdAt, time: true)}'),
        );
      },
    );
  }
}

Map<String, String> get docCategories => {
  'document': 'مدرک'.tr,
  'drawing': 'نقشه'.tr,
  'letter': 'نامه'.tr,
  'minutes': 'صورتجلسه'.tr,
  'report': 'گزارش'.tr,
  'calculation': 'محاسبات'.tr,
  'datasheet': 'دیتاشیت/کاتالوگ'.tr,
  'contract': 'قرارداد'.tr,
  'invoice': 'فاکتور/صورت‌وضعیت'.tr,
  'photo': 'عکس'.tr,
  'other': 'سایر'.tr,
};

IconData docCategoryIcon(String? c) => switch (c) {
      'document' => Icons.assignment_outlined,
      'drawing' => Icons.architecture,
      'letter' => Icons.mail_outline,
      'minutes' => Icons.groups_outlined,
      'report' => Icons.summarize_outlined,
      'calculation' => Icons.calculate_outlined,
      'datasheet' => Icons.menu_book_outlined,
      'contract' => Icons.handshake_outlined,
      'invoice' => Icons.receipt_long_outlined,
      'photo' => Icons.photo_outlined,
      _ => Icons.insert_drive_file_outlined,
    };

Map<String, String> get docStatuses => {
  'planned': 'برنامه‌ریزی‌شده'.tr,
  'draft': 'پیش‌نویس'.tr,
  'issued': 'ارسال‌شده'.tr,
  'for_review': 'در بررسی'.tr,
  'commented': 'کامنت‌دار'.tr,
  'approved': 'تأیید‌شده'.tr,
  'rejected': 'رد‌شده'.tr,
  'superseded': 'جایگزین‌شده'.tr,
  'void': 'باطل'.tr,
};

Map<String, String> get letterDirections => {'in': 'وارده'.tr, 'out': 'صادره'.tr, 'internal': 'داخلی'.tr};

Map<String, String> get aiEfforts => {'low': 'کم'.tr, 'medium': 'متوسط'.tr, 'high': 'زیاد'.tr, 'max': 'حداکثر'.tr};

Map<String, String> get docEvents => {
  'version': 'نسخهٔ جدید فایل'.tr,
  'revision': 'تغییر ریویژن'.tr,
  'status': 'تغییر وضعیت'.tr,
  'transmittal': 'ارسال (ترنسمیتال)'.tr,
  'note': 'یادداشت'.tr,
  'comment': 'کامنت'.tr,
  'comment_resolved': 'کامنت بسته شد'.tr,
  'comment_reopened': 'کامنت دوباره باز شد'.tr,
  'code': 'کد داخلی'.tr,
  'client_code': 'کد کارفرما'.tr,
  'category': 'تغییر دسته'.tr,
  'letter_state': 'وضعیت نامه'.tr,
  'planned': 'برنامه‌ریزی'.tr,
  'linked': 'اتصال فایل به ردیف MDL'.tr,
  'info': 'ویرایش مشخصات'.tr,
};

/// Value shown for an event's from/to (statuses and letter states in Persian).
String docEventValue(String event, Object? v) {
  if (v == null) return '—';
  final s = v.toString();
  return switch (event) {
    'status' => docStatuses[s] ?? s,
    'letter_state' => s == 'open' ? 'باز'.tr : (s == 'closed' ? 'بسته'.tr : s),
    'category' => docCategories[s] ?? s,
    'version' => fileSize(int.tryParse(s) ?? 0),
    'comment' => s == 'open' ? 'باز'.tr : 'حل‌شده'.tr,
    _ => s,
  };
}
