import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api.dart';
import '../store.dart';
import '../sync.dart';
import 'common.dart';
import 'signers_page.dart';
import 'jobs_card.dart';
import '../l10n.dart';

/// Everything about AIs: pending work, agent keys + connection snippets, and the no-tools path
/// (copy context text → paste the model's JSON answer back).
class AiPage extends StatefulWidget {
  const AiPage({super.key});
  @override
  State<AiPage> createState() => _AiPageState();
}

class _AiPageState extends State<AiPage> {
  Map<String, dynamic>? pending;
  List<Map<String, dynamic>>? agents;
  bool? allowBase64;
  String? error;
  bool _loading = false;
  bool _wasLoggedIn = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final api = context.read<Api>();
    _wasLoggedIn = api.loggedIn;
    if (!api.loggedIn) {
      setState(() => error = 'برای این بخش ابتدا در تنظیمات وارد حساب شوید.'.tr);
      return;
    }
    _loading = true;
    try {
      final p = await api.tool('get_pending_work');
      final a = await api.agents();
      bool? b64;
      try {
        final st = await api.tool('get_settings');
        b64 =
            (st['files'] is Map) &&
            (st['files'] as Map)['allow_base64'] == true;
      } catch (_) {}
      if (mounted) {
        setState(() {
          pending = p;
          agents = a;
          allowBase64 = b64;
          error = null;
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => error = e.message);
    } catch (_) {
      if (mounted) setState(() => error = 'عدم اتصال به سرور'.tr);
    } finally {
      _loading = false;
    }
  }

  @override
  Widget build(BuildContext context) {
    // Reload after login/logout and after each sync (pending counts change).
    final sync = context.watch<SyncService>();
    final loggedIn = context.read<Api>().loggedIn;
    if (!_loading &&
        !sync.running &&
        (loggedIn != _wasLoggedIn ||
            (loggedIn && pending == null && error == null))) {
      WidgetsBinding.instance.addPostFrameCallback(
        (_) => mounted ? _load() : null,
      );
    }
    return Scaffold(
      appBar: AppBar(
        title: Text('هوش مصنوعی‌ها'.tr),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _load),
        ],
      ),
      body: error != null
          ? EmptyHint(error!, icon: Icons.cloud_off)
          : ListView(
              padding: const EdgeInsets.all(12),
              children: [
                _pendingCard(),
                const SizedBox(height: 8),
                const JobsCard(),
                const SizedBox(height: 8),
                _noToolsCard(),
                const SizedBox(height: 8),
                _webCard(),
                const SizedBox(height: 8),
                _agentsCard(),
                if (allowBase64 != null)
                  Card(
                    child: SwitchListTile(
                      secondary: const Icon(Icons.data_object),
                      title: Text('انتقال فایل با base64 در ابزارها'.tr),
                      subtitle: Text(
                        ('خاموش (پیشنهادی): هوش مصنوعی‌ها فایل را با توکن API از سندباکس خود می‌فرستند و می‌گیرند. ' 'یادداشت‌های صوتی تحت تأثیر نیستند.').tr,
                      ),
                      value: allowBase64!,
                      onChanged: (v) async {
                        final api = context.read<Api>();
                        try {
                          await api.tool('save_settings', {
                            'files': {'allow_base64': v},
                          });
                          if (mounted) setState(() => allowBase64 = v);
                        } on ApiException catch (e) {
                          if (mounted) toast(this.context, e.message);
                        }
                      },
                    ),
                  ),
              ],
            ),
    );
  }

  Widget _pendingCard() {
    final c = (pending?['counts'] as Map?) ?? {};
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('کارهای معوق'.tr, style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 8),
            Text(
              ('• بدون پروژه (تماس/پیامک/پیام): {0}\n' '• توضیحات پردازش‌نشده (برای ساخت زیرتسک): {1}\n' '• پروژه‌های با خلاصهٔ قدیمی: {2}').trArgs([faDigits(c['inbox'] ?? 0), faDigits(c['unprocessed_notes'] ?? 0), faDigits(c['stale_briefs'] ?? 0)]),
            ),
            const SizedBox(height: 8),
            Text('در هر مدل متصل (Claude، ChatGPT، Gemini، …) بنویسید:'.tr),
            _copyBox('کارهای معوق TaskMAN رو انجام بده'.tr),
          ],
        ),
      ),
    );
  }

  Widget _noToolsCard() {
    final api = context.read<Api>();
    final state = context.read<AppState>();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'مدل‌های بدون ابزار (فقط چت)'.tr,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 4),
            Text(
              ('۱. متن زمینه را کپی و در چت مدل بچسبانید و درخواستتان را بنویسید.\n' '۲. مدل یک بلوک JSON برمی‌گرداند؛ آن را در «اعمال خروجی AI» بچسبانید.').tr,
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                OutlinedButton.icon(
                  icon: const Icon(Icons.copy_all),
                  label: Text('کپی متن زمینه (همهٔ پروژه‌ها)'.tr),
                  onPressed: () => _copyContext(api, null),
                ),
                OutlinedButton.icon(
                  icon: const Icon(Icons.folder_copy_outlined),
                  label: Text('کپی متن زمینهٔ یک پروژه'.tr),
                  onPressed: () async {
                    final pid = await pickProject(context, state);
                    if (pid != null) await _copyContext(api, pid);
                  },
                ),
                FilledButton.icon(
                  icon: const Icon(Icons.playlist_add_check),
                  label: Text('اعمال خروجی AI'.tr),
                  onPressed: () => applyAiOutput(context),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _copyContext(Api api, String? projectId) async {
    try {
      final bytes = await api.download('/api/context.md', {
        'project_id': ?projectId,
      });
      await Clipboard.setData(ClipboardData(text: utf8.decode(bytes)));
      if (mounted) toast(context, 'متن زمینه کپی شد'.tr);
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  /// Web AIs (Gemini web, claude.ai, ChatGPT): OAuth connector + relay for servers hosted in Iran.
  Widget _webCard() {
    final api = context.read<Api>();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'اتصال نسخه‌های وب (Gemini، claude.ai، ChatGPT)'.tr,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 4),
            Text(
              ('در بخش Connectors / MCP آن سرویس، این آدرس را بدهید. صفحهٔ ورود TaskMAN باز می‌شود؛ ' 'نام کاربری و رمز را وارد کنید و «اجازه» را بزنید. اتصال در فهرست ایجنت‌ها دیده و قابل ابطال است.').tr,
            ),
            _copyBox('${api.base}/mcp'),
            const SizedBox(height: 8),
            Text(
              ('اگر سرویس اتصال برقرار نکرد (سرور داخل ایران از خارج در دسترس نیست)، از «رله» استفاده کنید و به‌جای آدرس بالا، ' 'آدرس رله + /mcp را بدهید.').tr,
              style: TextStyle(fontSize: 12),
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                OutlinedButton.icon(
                  icon: const Icon(Icons.download_outlined),
                  label: Text('افزونه‌ها و اسکیل‌ها (با آدرس همین سرور)'.tr),
                  onPressed: () => launchUrl(
                    Uri.parse('${api.base}/api/integrations'),
                    mode: LaunchMode.externalApplication,
                  ),
                ),
                OutlinedButton.icon(
                  icon: const Icon(Icons.vpn_key_outlined),
                  label: Text('Client ID و Secret (اگر سرویس خواست)'.tr),
                  onPressed: () async {
                    try {
                      final r = await api.post('/api/oauth-clients', {
                        'name': 'Gemini',
                      });
                      if (!mounted) return;
                      await _showSecrets('اطلاعات OAuth (فقط همین یک بار)'.tr, {
                        'Client ID': '${r['client_id']}',
                        'Client Secret': '${r['client_secret']}',
                        'Authorization URL': '${api.base}/oauth/authorize',
                        'Token URL': '${api.base}/oauth/token',
                      });
                    } on ApiException catch (e) {
                      if (mounted) toast(context, e.message);
                    }
                  },
                ),
                OutlinedButton.icon(
                  icon: const Icon(Icons.alt_route),
                  label: Text('رله (Cloudflare)'.tr),
                  onPressed: () async {
                    try {
                      final r = await api.get('/api/relay');
                      if (!mounted) return;
                      await _showSecrets(
                        'تنظیمات رله — راهنما: docs/RELAY.md'.tr,
                        {
                          'ORIGIN': '${r['origin']}',
                          'RELAY_SECRET (به‌صورت Secret)'.tr:
                              '${r['relay_secret']}',
                        },
                      );
                    } on ApiException catch (e) {
                      if (mounted) toast(context, e.message);
                    }
                  },
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _showSecrets(String title, Map<String, String> items) =>
      showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(title),
          content: SizedBox(
            width: 560,
            child: ListView(
              shrinkWrap: true,
              children: [
                for (final e in items.entries) ...[
                  Padding(
                    padding: const EdgeInsets.only(top: 8, bottom: 2),
                    child: Text(e.key),
                  ),
                  _copyBox(e.value),
                ],
              ],
            ),
          ),
          actions: [
            FilledButton(
              onPressed: () => Navigator.pop(ctx),
              child: Text('بستن'.tr),
            ),
          ],
        ),
      );

  Widget _agentsCard() {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    'ایجنت‌ها و کلیدها'.tr,
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                ),
                FilledButton.tonalIcon(
                  icon: const Icon(Icons.key),
                  label: Text('کلید جدید'.tr),
                  onPressed: _newKey,
                ),
              ],
            ),
            const SizedBox(height: 8),
            if (agents == null) const LinearProgressIndicator(),
            for (final a in agents ?? <Map<String, dynamic>>[])
              ExpansionTile(
                leading: const Icon(Icons.smart_toy_outlined),
                title: Text(
                  [
                    '${a['name']}',
                    if ('${a['first_name'] ?? ''}${a['last_name'] ?? ''}'
                        .isNotEmpty)
                      '— ${a['first_name'] ?? ''} ${a['last_name'] ?? ''}'
                          .trim(),
                  ].join(' '),
                ),
                subtitle: Text(
                  [
                    if ((a['title'] ?? '') != '') '${a['title']}',
                    if ((a['name_en'] ?? '') != '')
                      '${a['name_en']}${(a['title_en'] ?? '') != '' ? ' — ${a['title_en']}' : ''}',
                    if ((a['initials'] ?? '') != '') '${a['initials']}',
                    a['last_seen'] == null
                        ? 'هنوز وصل نشده'.tr
                        : 'آخرین فعالیت: {0}'.trArgs([relTime((a['last_seen'] as num).toInt())]),
                  ].join(' · '),
                ),
                children: [
                  ListTile(
                    dense: true,
                    leading: const Icon(Icons.badge_outlined),
                    title: Text('نام و نام خانوادگی (برای امضای اسناد)'.tr),
                    subtitle: Text(
                      'در اسناد، نامه‌ها و ترنسمیتال‌ها به جای نام مدل همین نام دیده می‌شود'.tr,
                    ),
                    trailing: const Icon(Icons.edit),
                    onTap: () async {
                      if (await editAiName(context, a)) await _load();
                    },
                  ),
                  ListTile(
                    dense: true,
                    leading: const Icon(Icons.lock_open_outlined),
                    title: Text('دسترسی'.tr),
                    subtitle: Text(_accessText(a)),
                    trailing: const Icon(Icons.edit),
                    onTap: () => _editAccess(a),
                  ),
                  for (final t
                      in (a['tokens'] as List).cast<Map<String, dynamic>>())
                    ListTile(
                      dense: true,
                      title: Text(
                        '${t['label'] ?? ''} — ${t['scopes']}${t['project_ids'] == null ? '' : ' (محدود به پروژه)'.tr}',
                      ),
                      subtitle: Text(
                        t['revoked'] == 1
                            ? 'باطل شده'.tr
                            : 'آخرین استفاده: {0}'.trArgs([relTime((t['last_used'] as num).toInt())]),
                      ),
                      trailing: t['revoked'] == 1
                          ? null
                          : TextButton(
                              child: Text('ابطال'.tr),
                              onPressed: () async {
                                final api = context.read<Api>();
                                if (!await confirm(
                                  context,
                                  'این کلید باطل شود؟'.tr,
                                )) {
                                  return;
                                }
                                await api.revokeToken((t['id'] as num).toInt());
                                await _load();
                              },
                            ),
                    ),
                ],
              ),
          ],
        ),
      ),
    );
  }

  String _accessText(Map<String, dynamic> a) {
    final scopes = ((a['scopes'] ?? []) as List).map((e) => '$e').toList();
    final pids = a['project_ids'] as List?;
    return [
      scopes.contains('write') ? 'خواندن و نوشتن'.tr : 'فقط خواندن'.tr,
      if (scopes.contains('admin')) 'مدیریت'.tr,
      pids == null ? 'همهٔ پروژه‌ها'.tr : '{0} پروژه'.trArgs([pids.length]),
    ].join(' · ');
  }

  /// Access of one AI connection: kept on the AI, so it holds for its API keys, its OAuth connector (whose token is
  /// renewed every hour) and the token its sandbox uses.
  Future<void> _editAccess(Map<String, dynamic> a) async {
    final state = context.read<AppState>();
    final scopes = ((a['scopes'] ?? []) as List).map((e) => '$e').toSet();
    var write = scopes.contains('write');
    var admin = scopes.contains('admin');
    final given = a['project_ids'] as List?;
    var all = given == null;
    final chosen = <String>{for (final p in given ?? const []) '$p'};
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('دسترسی {0}'.trArgs([a['name']])),
          content: SizedBox(
            width: 520,
            height: 460,
            child: ListView(
              children: [
                SwitchListTile(
                  title: Text('اجازهٔ نوشتن'.tr),
                  subtitle: Text('خاموش = فقط خواندن'.tr),
                  value: write,
                  onChanged: (v) => set(() => write = v),
                ),
                SwitchListTile(
                  title: Text('مدیریت'.tr),
                  subtitle: Text('تنظیمات، کاربران و کارهای مدیر'.tr),
                  value: admin,
                  onChanged: (v) => set(() => admin = v),
                ),
                SwitchListTile(
                  title: Text('همهٔ پروژه‌ها'.tr),
                  subtitle: Text('خاموش = فقط پروژه‌های انتخاب‌شده'.tr),
                  value: all,
                  onChanged: (v) => set(() => all = v),
                ),
                if (!all)
                  for (final p in state.projects)
                    CheckboxListTile(
                      dense: true,
                      title: Text(p.name),
                      value: chosen.contains(p.id),
                      onChanged: (v) => set(
                        () =>
                            v == true ? chosen.add(p.id) : chosen.remove(p.id),
                      ),
                    ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: Text('انصراف'.tr),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text('ذخیره'.tr),
            ),
          ],
        ),
      ),
    );
    if (ok != true || !mounted) return;
    try {
      await context.read<Api>().setAgentAccess((a['id'] as num).toInt(), [
        'read',
        if (write) 'write',
        if (admin) 'admin',
      ], all ? null : chosen.toList());
      if (mounted) toast(context, 'دسترسی ذخیره شد'.tr);
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Future<void> _newKey() async {
    final name = TextEditingController();
    var kind = 'claude';
    var write = true;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('کلید جدید برای یک هوش مصنوعی'.tr),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: name,
                decoration: InputDecoration(
                  labelText: 'نام (مثلاً Claude Code لپ‌تاپ)'.tr,
                ),
              ),
              DropdownButtonFormField<String>(
                initialValue: kind,
                decoration: InputDecoration(labelText: 'نوع'.tr),
                items: [
                  DropdownMenuItem(value: 'claude', child: Text('Claude')),
                  DropdownMenuItem(value: 'gpt', child: Text('ChatGPT')),
                  DropdownMenuItem(value: 'gemini', child: Text('Gemini')),
                  DropdownMenuItem(value: 'local', child: Text('مدل محلی'.tr)),
                  DropdownMenuItem(value: 'other', child: Text('سایر'.tr)),
                ],
                onChanged: (v) => set(() => kind = v ?? kind),
              ),
              SwitchListTile(
                title: Text('اجازهٔ نوشتن'.tr),
                subtitle: Text(
                  'خاموش = فقط خواندن (برای لینک مدل‌های بدون ابزار)'.tr,
                ),
                value: write,
                onChanged: (v) => set(() => write = v),
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: Text('انصراف'.tr),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text('ساخت'.tr),
            ),
          ],
        ),
      ),
    );
    if (ok != true || name.text.trim().isEmpty || !mounted) return;
    final api = context.read<Api>();
    try {
      final r = await api.createAgentToken(
        name.text.trim(),
        kind,
        write ? ['read', 'write'] : ['read'],
        null,
      );
      final token = r['token'] as String;
      if (!mounted) return;
      await showDialog(
        context: context,
        builder: (_) => _TokenDialog(api: api, token: token, readOnly: !write),
      );
      await _load();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    }
  }

  Widget _copyBox(String text) => Container(
    width: double.infinity,
    margin: const EdgeInsets.only(top: 6),
    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
    decoration: BoxDecoration(
      color: Theme.of(context).colorScheme.surfaceContainerHighest,
      borderRadius: BorderRadius.circular(8),
    ),
    child: Row(
      children: [
        Expanded(
          child: SelectableText(
            text,
            textDirection:
                text.startsWith('http') ||
                    !RegExp('[\u0600-\u06FF]').hasMatch(text)
                ? TextDirection.ltr
                : null,
          ),
        ),
        IconButton(
          icon: const Icon(Icons.copy, size: 18),
          onPressed: () {
            Clipboard.setData(ClipboardData(text: text));
            toast(context, 'کپی شد'.tr);
          },
        ),
      ],
    ),
  );
}

class _TokenDialog extends StatelessWidget {
  const _TokenDialog({
    required this.api,
    required this.token,
    required this.readOnly,
  });
  final Api api;
  final String token;
  final bool readOnly;

  @override
  Widget build(BuildContext context) {
    final b = api.base;
    final snippets = <String, String>{
      'کلید (فقط همین یک بار نمایش داده می‌شود)'.tr: token,
      if (readOnly)
        'لینک زمینه برای مدل‌هایی که فقط لینک باز می‌کنند'.tr: api.contextUrl(
          token,
          null,
        ),
      if (!readOnly) ...{
        'Claude Code':
            'claude mcp add --transport http taskman $b/mcp --header "Authorization: Bearer $token"',
        'Gemini CLI (~/.gemini/settings.json)':
            '{"mcpServers":{"taskman":{"httpUrl":"$b/mcp","headers":{"Authorization":"Bearer $token"}}}}',
        'Cursor (~/.cursor/mcp.json)':
            '{"mcpServers":{"taskman":{"url":"$b/mcp","headers":{"Authorization":"Bearer $token"}}}}',
        'Claude Desktop (claude_desktop_config.json)':
            '{"mcpServers":{"taskman":{"command":"npx","args":["-y","mcp-remote","$b/mcp","--header","Authorization: Bearer $token"]}}}',
        'ChatGPT (GPT Actions ← Import from URL؛ احراز هویت: API Key ← Bearer با کلید بالا)'.tr:
            '{0}/api/openapi.json?profile=gpt&token=<یک کلید فقط‌خواندنی>'.trArgs([b]),
        'API (هر مدل/اسکریپت)'.tr:
            'POST $b/api/tools/{name}  —  Authorization: Bearer $token',
      },
    };
    return AlertDialog(
      title: Text('کلید ساخته شد'.tr),
      content: SizedBox(
        width: 640,
        child: ListView(
          shrinkWrap: true,
          children: [
            for (final e in snippets.entries) ...[
              Padding(
                padding: const EdgeInsets.only(top: 10, bottom: 4),
                child: Text(
                  e.key,
                  style: Theme.of(context).textTheme.labelLarge,
                ),
              ),
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(
                  color: Theme.of(context).colorScheme.surfaceContainerHighest,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: SelectableText(
                        e.value,
                        textDirection: TextDirection.ltr,
                        style: const TextStyle(
                          fontFamily: 'monospace',
                          fontSize: 12,
                        ),
                      ),
                    ),
                    IconButton(
                      icon: const Icon(Icons.copy, size: 18),
                      onPressed: () {
                        Clipboard.setData(ClipboardData(text: e.value));
                        toast(context, 'کپی شد'.tr);
                      },
                    ),
                  ],
                ),
              ),
            ],
          ],
        ),
      ),
      actions: [
        FilledButton(
          onPressed: () => Navigator.pop(context),
          child: Text('بستن'.tr),
        ),
      ],
    );
  }
}

/// Paste a model's JSON change-list and apply it through /api/batch.
Future<void> applyAiOutput(BuildContext context) async {
  final text = await promptText(
    context,
    'خروجی JSON مدل را اینجا بچسبانید'.tr,
    maxLines: 14,
    ok: 'اعمال'.tr,
    hint: '{"model": "...", "report": "گزارش کار", "operations": [...]}'.tr,
  );
  if (text == null || text.trim().isEmpty || !context.mounted) return;
  final api = context.read<Api>();
  final sync = context.read<SyncService>();
  try {
    // Accept a fenced ```json block or surrounding prose.
    final start = text.indexOf('{');
    final end = text.lastIndexOf('}');
    if (start < 0 || end <= start) throw FormatException('JSON پیدا نشد'.tr);
    final body = jsonDecode(text.substring(start, end + 1));
    if (body is! Map<String, dynamic>) {
      throw FormatException('ساختار نامعتبر'.tr);
    }
    if ((body['model'] ?? '').toString().trim().isEmpty) {
      throw FormatException('نام مدل تهیه‌کننده خروجی لازم است.'.tr);
    }
    if (body['model'] != null &&
        body['agent_id'] == null &&
        context.read<AppState>().identity?['permissions']?['agents'] != null) {
      final models = await api.tool('list_connected_models');
      if (!context.mounted) return;
      final agents = (models['agents'] ?? []) as List;
      final id = await showDialog<int>(
        context: context,
        builder: (ctx) => SimpleDialog(
          title: Text('مدل تهیه‌کننده خروجی را انتخاب کنید'.tr),
          children: [
            for (final a in agents)
              SimpleDialogOption(
                onPressed: () => Navigator.pop(ctx, (a['id'] as num).toInt()),
                child: Text(a['name']),
              ),
          ],
        ),
      );
      if (id == null) return;
      body['agent_id'] = id;
    }
    await sync.pushNow();
    final r = await api.batch(body);
    await sync.sync();
    final results = (r['results'] as List).cast<Map<String, dynamic>>();
    if (!context.mounted) return;
    await showDialog(
      context: context,
      builder: (_) => AlertDialog(
        title: Text('{0} عملیات انجام شد'.trArgs([faDigits(r['completed'])])),
        content: SizedBox(
          width: 520,
          child: ListView(
            shrinkWrap: true,
            children: [
              for (final x in results)
                ListTile(
                  dense: true,
                  leading: Icon(
                    x['ok'] == true ? Icons.check : Icons.error_outline,
                    color: x['ok'] == true ? Colors.green : Colors.red,
                  ),
                  title: Text('${x['tool']}'),
                  subtitle: x['ok'] == true ? null : Text('${x['error']}'),
                ),
            ],
          ),
        ),
      ),
    );
  } on FormatException catch (e) {
    if (context.mounted) toast(context, 'JSON نامعتبر: {0}'.trArgs([e.message]));
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
  }
}
