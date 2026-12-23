import 'package:flutter/foundation.dart'
    show kIsWeb, defaultTargetPlatform, TargetPlatform;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../capture.dart';
import '../update.dart';
import 'admin_pages.dart';
import '../settings.dart';
import '../store.dart';
import '../sync.dart';
import 'call_notes_page.dart';
import 'common.dart';
import 'health_page.dart';
import 'ai_engine_page.dart';
import 'workflow_policy_page.dart';
import 'upgrade16_pages.dart';
import 'knowledge_settings_page.dart';
import 'sync_conflicts_page.dart';
import 'portal_page.dart';
import 'storage_places_page.dart';
import 'storage_page.dart';
import '../l10n.dart';
import 'contracts_page.dart';
import 'finance_pages.dart';
import 'v22_pages.dart';
import 'server_update_page.dart';

bool get isAndroid =>
    !kIsWeb && defaultTargetPlatform == TargetPlatform.android;

class SettingsPage extends StatefulWidget {
  const SettingsPage({super.key});
  @override
  State<SettingsPage> createState() => _SettingsPageState();
}

class _SettingsPageState extends State<SettingsPage> {
  Future<Map<String, dynamic>>? me;

  @override
  void initState() {
    super.initState();
    me = context.read<Api>().get('/api/me');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.watch<Settings>();
    final sync = context.watch<SyncService>();
    return Scaffold(
      appBar: AppBar(title: Text('تنظیمات'.tr)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          ListTile(
            leading: const Icon(Icons.sync_problem),
            title: Text('بررسی تغییرات ارسال‌نشده'.tr),
            onTap: () => Navigator.push(
              context,
              MaterialPageRoute(builder: (_) => const SyncConflictsPage()),
            ),
          ),
          Text('زبان و نمایش'.tr, style: Theme.of(context).textTheme.titleMedium),
          ListTile(
            leading: const Icon(Icons.language),
            title: Text('زبان رابط'.tr),
            subtitle: Text('متن‌هایی که خودتان نوشته‌اید ترجمه نمی‌شوند'.tr),
            trailing: DropdownButton<String>(
              value: s.language,
              items: const [
                DropdownMenuItem(value: 'fa', child: Text('فارسی')),
                DropdownMenuItem(value: 'en', child: Text('English')),
              ],
              onChanged: (v) => s.setInterface(language: v),
            ),
          ),
          ListTile(
            leading: const Icon(Icons.calendar_month),
            title: Text('تقویم'.tr),
            trailing: DropdownButton<String>(
              value: s.calendar,
              items: [
                DropdownMenuItem(value: 'jalali', child: Text('شمسی'.tr)),
                DropdownMenuItem(value: 'gregorian', child: Text('میلادی'.tr)),
              ],
              onChanged: (v) => s.setInterface(calendar: v),
            ),
          ),
          ListTile(
            leading: const Icon(Icons.pin),
            title: Text('ارقام'.tr),
            trailing: DropdownButton<String>(
              value: s.digits,
              items: const [
                DropdownMenuItem(value: 'fa', child: Text('۱۲۳')),
                DropdownMenuItem(value: 'latin', child: Text('123')),
              ],
              onChanged: (v) => s.setInterface(digits: v),
            ),
          ),
          Text('سرور'.tr, style: Theme.of(context).textTheme.titleMedium),
          ...[
            ListTile(
              leading: const Icon(Icons.cloud_done_outlined),
              title: Text(
                '${s.username ?? ''} @ ${s.serverUrl}',
                textDirection: TextDirection.ltr,
                textAlign: TextAlign.right,
              ),
              subtitle: Text(
                sync.running
                    ? 'در حال همگام‌سازی…'.tr
                    : sync.lastError ??
                          'آخرین همگام‌سازی: {0}'.trArgs([relTime(s.lastSyncAt)]),
              ),
              trailing: IconButton(
                icon: const Icon(Icons.sync),
                onPressed: sync.running ? null : sync.sync,
              ),
            ),
            ListTile(
              leading: const Icon(Icons.storage),
              title: Text('گزارش فضای ذخیره‌سازی'.tr),
              subtitle: Text(
                'حجم فایل‌ها، نسخه‌های قدیمی، حذف‌شده‌ها و پیوست‌ها به تفکیک پروژه'.tr,
              ),
              onTap: () => Navigator.push(
                context,
                MaterialPageRoute(builder: (_) => const StoragePage()),
              ),
            ),
            ListTile(
              leading: const Icon(Icons.forum_outlined),
              title: Text('اتصال به ربات بله / تلگرام'.tr),
              subtitle: Text(
                'گزارش روزانه، سؤال از اسناد، ثبت تسک و ویس از پیام‌رسان'.tr,
              ),
              onTap: () => linkMyBot(context),
            ),
            if (AppUpdater.supported)
              ListTile(
                leading: const Icon(Icons.system_update),
                title: Text('بررسی نسخهٔ جدید برنامه'.tr),
                subtitle: Text(
                  'با به‌روزرسانی سرور، نسخهٔ متناظر اپ از همان سرور یا از گیت‌هاب نصب می‌شود'.tr,
                ),
                onTap: () => AppUpdater.offer(
                  context,
                  context.read<Api>(),
                  manual: true,
                ),
              ),
            if (context.read<AppState>().moduleAllowed('contracts'))
              ListTile(
                leading: const Icon(Icons.handshake_outlined),
                title: Text('قراردادها'.tr),
                subtitle: Text('قراردادها و سررسیدهای همهٔ پروژه‌ها'.tr),
                onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => ContractsPage(canEdit: context.read<AppState>().canEditProject))),
              ),
            if (context.read<AppState>().moduleAllowed('contracts') && context.read<AppState>().moduleAllowed('finance'))
              ListTile(
                leading: const Icon(Icons.payments_outlined),
                title: Text('مالی'.tr),
                subtitle: Text('تراز مشتریان، سررسیدها، فاکتورها و چک‌ها'.tr),
                onTap: () {
                  final state = context.read<AppState>();
                  Navigator.push(
                    context,
                    MaterialPageRoute(
                      builder: (_) => FinancePage(canEdit: state.canEditProject, projects: {for (final p in state.projects) if (state.canEditProject(p.id)) p.id: p.name}),
                    ),
                  );
                },
              ),
            ListTile(
              leading: const Icon(Icons.business),
              title: Text('بانک شرکت‌ها'.tr),
              subtitle: Text('نام و لوگوی کارفرماها، مشاوران و پیمانکاران برای همهٔ پروژه‌ها'.tr),
              onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const CompaniesPage())),
            ),
            ListTile(
              leading: const Icon(Icons.architecture),
              title: Text('پارادایم طراحی'.tr),
              subtitle: Text('مرجع مشترک طراحی و نگارش اسناد مهندسی'.tr),
              onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const DesignParadigmPage())),
            ),
            FutureBuilder<Map<String, dynamic>>(
              future: me,
              builder: (_, snap) {
                if (snap.data?['is_admin'] != true) {
                  return const SizedBox.shrink();
                }
                return Column(
                  children: [
                    ListTile(
                      leading: const Icon(Icons.system_update_alt),
                      title: Text('به‌روزرسانی سرور'.tr),
                      subtitle: Text('نسخهٔ جدید از گیت‌هاب، فهرست تغییرات و نصب با تأیید شما'.tr),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const ServerUpdatePage()),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.monitor_heart_outlined),
                      title: Text('سلامت سیستم'.tr),
                      subtitle: Text('کرون، ربات‌ها، ایمیل، فضاهای ذخیره، یادآوری‌ها، نسخه‌ها'.tr),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const HealthPage()),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.policy_outlined),
                      title: Text('مجوز پیش‌فرض هوش مصنوعی'.tr),
                      onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const WorkflowPolicyPage())),
                    ),
                    ListTile(
                      leading: const Icon(Icons.api),
                      title: Text('موتور API هوش مصنوعی'.tr),
                      subtitle: Text('اتصال‌های مدل، بودجه و صف مشترک کارها'.tr),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const AiEnginePage()),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.alt_route),
                      title: Text('مسیریابی مدل‌ها'.tr),
                      subtitle: Text('فهرست مدل‌ها، قیمت و کیفیت، مصرف توکن'.tr),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const ModelRoutingPage(isAdmin: true)),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.psychology),
                      title: Text('حافظه هوشمند و محدودیت اتصال مدل‌ها'.tr),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const KnowledgeSettingsPage(),
                        ),
                      ),
                    ),
                    const Divider(height: 24),
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: Text(
                        'مدیریت'.tr,
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.group_outlined),
                      title: Text('کاربران و دسترسی به پروژه‌ها'.tr),
                      subtitle: Text(
                        'تعریف کاربر، نقش، و سطح دسترسی هر کاربر به هر پروژه'.tr,
                      ),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const UsersPage()),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.smart_toy_outlined),
                      title: Text('کدام هوش مصنوعی، چه کاری'.tr),
                      subtitle: Text(
                        'مدل پیش‌فرض برای هر نوع کار و محتوا، و بازبینی با مدل دوم'.tr,
                      ),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(builder: (_) => const AiRulesPage()),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.hub_outlined),
                      title: Text('گزارش روزانه، ربات‌ها و ایمیل'.tr),
                      subtitle: Text(
                        'ساعت گزارش، ربات بله و تلگرام، صندوق ایمیل → نامه'.tr,
                      ),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const ConnectionsPage(),
                        ),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.cloud_sync_outlined),
                      title: Text('محل نگهداری فایل‌ها'.tr),
                      subtitle: Text(
                        'لپ‌تاپ (برنامهٔ ویندوزی)، FTP، WebDAV، S3، Google Drive، Dropbox'.tr,
                      ),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const StoragePlacesPage(),
                        ),
                      ),
                    ),
                    ListTile(
                      leading: const Icon(Icons.public_outlined),
                      title: Text('درگاه کارفرما، ایمیل و پیامک'.tr),
                      subtitle: Text(
                        'آدرس درگاه، سرور ایمیل (SMTP) و سامانه پیامک'.tr,
                      ),
                      onTap: () => Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const PortalServerSettingsPage(),
                        ),
                      ),
                    ),
                  ],
                );
              },
            ),
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: TextButton.icon(
                icon: const Icon(Icons.logout),
                label: Text('خروج از حساب'.tr),
                onPressed: () async {
                  if (!await confirm(
                    context,
                    'از حساب خارج شوید؟ همهٔ داده‌های ذخیره‌شده روی این دستگاه پاک می‌شود.'.tr,
                  )) {
                    return;
                  }
                  await sync.signOut();
                },
              ),
            ),
          ],
          if (isAndroid) ...[
            const Divider(height: 32),
            Text(
              'گوشی (اندروید)'.tr,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            SwitchListTile(
              title: Text('ثبت تماس‌ها'.tr),
              subtitle: Text(
                'تماس با شماره‌های پروژه، تسک در همان پروژه می‌سازد'.tr,
              ),
              value: s.callsEnabled,
              onChanged: (v) async {
                if (v && !await Capture.requestCallPermissions()) return;
                setState(() => s.callsEnabled = v);
                if (v) {
                  await Capture.instance?.enableCallWatcher(s.callNotesPrompt);
                }
              },
            ),
            SwitchListTile(
              title: Text('پرسیدن توضیحات بعد از هر تماس'.tr),
              subtitle: Text('اعلانی که توضیحات تماس را می‌خواهد'.tr),
              value: s.callNotesPrompt,
              onChanged: !s.callsEnabled
                  ? null
                  : (v) async {
                      if (v) await Capture.requestNotificationPermission();
                      setState(() => s.callNotesPrompt = v);
                      await Capture.instance?.enableCallWatcher(v);
                    },
            ),
            ListTile(
              leading: const Icon(Icons.history),
              title: Text('تاریخچهٔ تماس‌ها و توضیحات'.tr),
              subtitle: Text(
                'همهٔ تماس‌های ۳۰ روز اخیر؛ برای هر کدام می‌توانید توضیح بنویسید'.tr,
              ),
              enabled: s.callsEnabled,
              onTap: () => Navigator.of(
                context,
              ).push(MaterialPageRoute(builder: (_) => const CallNotesPage())),
            ),
            SwitchListTile(
              title: Text('ثبت پیامک‌ها'.tr),
              subtitle: Text('پیامک از شماره‌های پروژه، تسک می‌سازد'.tr),
              value: s.smsEnabled,
              onChanged: (v) async {
                if (v && !await Capture.requestSmsPermission()) return;
                setState(() => s.smsEnabled = v);
              },
            ),
            SwitchListTile(
              title: Text('شماره‌های ناشناس هم ثبت شوند'.tr),
              subtitle: Text(
                'در صندوق ورودی، تا شما یا هوش مصنوعی پروژه‌اش را تعیین کنید'.tr,
              ),
              value: s.unknownToInbox,
              onChanged: (v) => setState(() => s.unknownToInbox = v),
            ),
            SwitchListTile(
              title: Text('پیوست فایل ضبط مکالمه'.tr),
              subtitle: Text(
                s.recordingsDir,
                textDirection: TextDirection.ltr,
                textAlign: TextAlign.right,
              ),
              value: s.recordingsEnabled,
              onChanged: (v) async {
                if (v && !await Capture.requestStoragePermission()) return;
                setState(() => s.recordingsEnabled = v);
              },
            ),
            ListTile(
              leading: const Icon(Icons.folder_outlined),
              title: Text('پوشهٔ ضبط مکالمه'.tr),
              onTap: () async {
                final v = await promptText(
                  context,
                  'مسیر پوشهٔ ضبط مکالمه'.tr,
                  initial: s.recordingsDir,
                );
                if (v != null && v.trim().isNotEmpty) {
                  setState(() => s.recordingsDir = v.trim());
                }
              },
            ),
            ListTile(
              leading: const Icon(Icons.sync_alt),
              title: Text('بررسی همین حالا'.tr),
              subtitle: Text('تماس‌ها، پیامک‌ها و ضبط‌های جدید'.tr),
              onTap: () async {
                final n = await Capture.instance?.scan() ?? 0;
                if (context.mounted) {
                  toast(context, '{0} مورد جدید ثبت شد'.trArgs([faDigits(n)]));
                }
              },
            ),
          ],
        ],
      ),
    );
  }
}
