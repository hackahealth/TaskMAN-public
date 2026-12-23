import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../store.dart';
import 'common.dart';
import 'signers_page.dart';
import '../l10n.dart';

Map<String, String> get levelLabels => {
  'viewer': 'فقط مشاهده'.tr,
  'editor': 'ویرایش'.tr,
  'manager': 'مدیر پروژه'.tr,
};
Map<String, String> get roleLabels => {
  'owner': 'مالک'.tr,
  'admin': 'ادمین (همهٔ پروژه‌ها و تنظیمات)'.tr,
  'member': 'عضو (فقط پروژه‌های داده‌شده)'.tr,
};

/// Loads a tool once and shows a spinner / error until then.
class _Loader extends StatelessWidget {
  const _Loader({required this.future, required this.builder});
  final Future<Map<String, dynamic>>? future;
  final Widget Function(Map<String, dynamic>) builder;
  @override
  Widget build(BuildContext context) => FutureBuilder<Map<String, dynamic>>(
    future: future,
    builder: (_, s) {
      if (s.hasError) return EmptyHint('${s.error}', icon: Icons.cloud_off);
      if (!s.hasData) return const Center(child: CircularProgressIndicator());
      return builder(s.data!);
    },
  );
}

Future<bool> _run(
  BuildContext context,
  Future<Object?> Function() f, [
  String? ok,
]) async {
  try {
    await f();
    if (ok != null && context.mounted) toast(context, ok);
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

// ======================================================================= users

class UsersPage extends StatefulWidget {
  const UsersPage({super.key});
  @override
  State<UsersPage> createState() => _UsersPageState();
}

class _UsersPageState extends State<UsersPage> {
  Future<Map<String, dynamic>>? data;
  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _reload();
  }

  void _reload() => setState(() { data = api.tool('list_users'); });

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('کاربران و دسترسی‌ها'.tr)),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () async {
          if (await _editUser(context, null)) _reload();
        },
        icon: const Icon(Icons.person_add),
        label: Text('کاربر جدید'.tr),
      ),
      body: _Loader(
        future: data,
        builder: (d) {
          final users = (d['users'] as List).cast<Map<String, dynamic>>();
          return ListView(
            padding: const EdgeInsets.only(bottom: 90),
            children: [
              Padding(
                padding: EdgeInsets.all(12),
                child: Text(
                  ('هر کاربر با نام کاربری و رمز خودش وارد اپ و وب می‌شود و فقط پروژه‌هایی را می‌بیند که به او داده‌اید: ' 'مشاهده (فقط خواندن)، ویرایش (تسک، فایل، کامنت) یا مدیر پروژه (تنظیمات پروژه، حذف، واگذاری به هوش مصنوعی). ' 'ادمین همه‌چیز را می‌بیند و تنظیمات را تغییر می‌دهد. هوش مصنوعی‌ای که یک کاربر وصل کند، همان دسترسی کاربر را دارد.').tr,
                ),
              ),
              for (final u in users)
                Card(
                  margin: const EdgeInsets.symmetric(
                    horizontal: 12,
                    vertical: 4,
                  ),
                  child: ExpansionTile(
                    leading: Icon(
                      u['role'] == 'owner'
                          ? Icons.verified_user
                          : (u['disabled'] == true
                                ? Icons.person_off_outlined
                                : Icons.person_outline),
                    ),
                    title: Text(
                      '${u['display_name'] ?? u['username']}  (${u['username']})',
                    ),
                    subtitle: Text(
                      [
                        roleLabels[u['role']] ?? u['role'],
                        if (u['disabled'] == true) 'غیرفعال'.tr,
                        if (u['bale_linked'] == true) 'بله ✓'.tr,
                        if (u['telegram_linked'] == true) 'تلگرام ✓'.tr,
                      ].join(' · '),
                    ),
                    children: [
                      if (u['role'] == 'member')
                        for (final g
                            in ((u['projects'] ?? []) as List)
                                .cast<Map<String, dynamic>>())
                          ListTile(
                            dense: true,
                            leading: const Icon(Icons.folder_outlined),
                            title: Text(g['name'] as String),
                            trailing: Text(
                              levelLabels[g['level']] ?? g['level'],
                            ),
                          ),
                      if (u['role'] == 'member' &&
                          ((u['projects'] ?? []) as List).isEmpty)
                        ListTile(
                          dense: true,
                          title: Text('هنوز پروژه‌ای به این کاربر داده نشده.'.tr),
                        ),
                      OverflowBar(
                        alignment: MainAxisAlignment.end,
                        children: [
                          if (u['role'] != 'owner')
                            TextButton.icon(
                              icon: const Icon(Icons.folder_shared_outlined),
                              label: Text('پروژه‌ها و سطح دسترسی'.tr),
                              onPressed: () async {
                                await _editAccess(context, u);
                                _reload();
                              },
                            ),
                          if (u['role'] != 'owner')
                            TextButton.icon(
                              icon: const Icon(Icons.security),
                              label: Text('ماژول‌ها و اتصال مدل‌ها'.tr),
                              onPressed: () async {
                                await _editPermissions(context, u);
                                _reload();
                              },
                            ),
                          TextButton.icon(
                            icon: const Icon(Icons.edit),
                            label: Text('ویرایش / رمز'.tr),
                            onPressed: () async {
                              if (await _editUser(context, u)) _reload();
                            },
                          ),
                        ],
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

  Future<void> _editPermissions(
    BuildContext context,
    Map<String, dynamic> user,
  ) async {
    final models = await api.tool('list_connected_models');
    if (!context.mounted) return;
    final labels = {
      'projects': 'پروژه‌ها'.tr,
      'tasks': 'تسک‌ها و ورودی'.tr,
      'documents': 'فایل‌ها و اسناد'.tr,
      'contracts': 'قراردادها'.tr,
      'finance': 'مالی'.tr,
      'memories': 'حافظه'.tr,
      'contacts': 'مخاطبان'.tr,
      'ai': 'هوش مصنوعی'.tr,
      'search': 'جستجو'.tr,
      'reports': 'گزارش‌ها'.tr,
      'portal': 'درگاه کارفرما'.tr,
      'settings': 'تنظیمات'.tr,
    };
    final p = (user['permissions'] as Map?) ?? {};
    final modules = ((p['modules'] ?? labels.keys.toList()) as List)
        .cast<String>()
        .toSet();
    var create = p['create_project'] == true;
    var all = p['agents'] == null;
    final allowed = ((p['agents'] ?? []) as List)
        .map((v) => (v as num).toInt())
        .toSet();
    final agents = (models['agents'] ?? []) as List;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('دسترسی {0}'.trArgs([user['username']])),
          content: SizedBox(
            width: 520,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  SwitchListTile(
                    title: Text('اجازه ساخت پروژه'.tr),
                    value: create,
                    onChanged: (v) => set(() => create = v),
                  ),
                  for (final e in labels.entries)
                    CheckboxListTile(
                      title: Text(e.value),
                      value: modules.contains(e.key),
                      onChanged: (v) => set(() {
                        if (v == true) {
                          modules.add(e.key);
                        } else {
                          modules.remove(e.key);
                        }
                      }),
                    ),
                  const Divider(),
                  SwitchListTile(
                    title: Text('دسترسی به همه اتصال‌های مدل'.tr),
                    value: all,
                    onChanged: (v) => set(() => all = v),
                  ),
                  if (!all)
                    for (final agent in agents)
                      CheckboxListTile(
                        title: Text(
                          '${agent['name']} · ${agent['model'] ?? agent['kind']}',
                        ),
                        value: allowed.contains((agent['id'] as num).toInt()),
                        onChanged: (v) => set(() {
                          final id = (agent['id'] as num).toInt();
                          if (v == true) {
                            allowed.add(id);
                          } else {
                            allowed.remove(id);
                          }
                        }),
                      ),
                ],
              ),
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
    if (ok == true && context.mounted) {
      await _run(
        context,
        () => api.tool('save_user', {
          'user_id': user['user_id'],
          'permissions': {
            'create_project': create,
            'modules': modules.toList(),
            'agents': all ? null : allowed.toList(),
          },
        }),
        'دسترسی‌ها ذخیره شد'.tr,
      );
    }
  }

  Future<bool> _editUser(BuildContext context, Map<String, dynamic>? u) async {
    final username = TextEditingController(text: u?['username'] as String?);
    final name = TextEditingController(text: u?['display_name'] as String?);
    final first = TextEditingController(text: u?['first_name'] as String?);
    final last = TextEditingController(text: u?['last_name'] as String?);
    final jobTitle = TextEditingController(text: u?['title'] as String?);
    final nameEn = TextEditingController(text: u?['name_en'] as String?);
    final titleEn = TextEditingController(text: u?['title_en'] as String?);
    final initials = TextEditingController(text: u?['initials'] as String?);
    final pass = TextEditingController();
    var role = (u?['role'] ?? 'member') as String;
    var disabled = u?['disabled'] == true;
    final isOwner = role == 'owner';
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(u == null ? 'کاربر جدید'.tr : 'ویرایش {0}'.trArgs([u['username']])),
          content: SizedBox(
            width: 420,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  if (u == null)
                    TextField(
                      controller: username,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(
                        labelText: 'نام کاربری (انگلیسی)'.tr,
                      ),
                    ),
                  TextField(
                    controller: name,
                    decoration: InputDecoration(labelText: 'نام نمایشی'.tr),
                  ),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: first,
                          decoration: InputDecoration(labelText: 'نام'.tr),
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: TextField(
                          controller: last,
                          decoration: InputDecoration(
                            labelText: 'نام خانوادگی'.tr,
                          ),
                        ),
                      ),
                    ],
                  ),
                  TextField(
                    controller: jobTitle,
                    decoration: InputDecoration(
                      labelText: 'سمت (برای امضای اسناد)'.tr,
                    ),
                  ),
                  ...signerFormFields(nameEn, titleEn, initials),
                  TextField(
                    controller: pass,
                    obscureText: true,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(
                      labelText: u == null
                          ? 'رمز (حداقل ۸ حرف)'.tr
                          : 'رمز جدید (خالی = بدون تغییر)'.tr,
                    ),
                  ),
                  if (!isOwner)
                    DropdownButtonFormField<String>(
                      initialValue: role,
                      decoration: InputDecoration(labelText: 'نقش'.tr),
                      items: [
                        for (final r in ['member', 'admin'])
                          DropdownMenuItem(
                            value: r,
                            child: Text(roleLabels[r]!),
                          ),
                      ],
                      onChanged: (v) => set(() => role = v ?? role),
                    ),
                  if (u != null && !isOwner)
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text('غیرفعال (ورود ممکن نیست)'.tr),
                      value: disabled,
                      onChanged: (v) => set(() => disabled = v),
                    ),
                ],
              ),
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
    if (ok != true || !context.mounted) return false;
    return _run(
      context,
      () => api.tool('save_user', {
        if (u != null) 'user_id': u['user_id'],
        if (u == null) 'username': username.text.trim(),
        'display_name': name.text.trim(),
        'first_name': first.text.trim(),
        'last_name': last.text.trim(),
        'title': jobTitle.text.trim(),
        'name_en': nameEn.text.trim(),
        'title_en': titleEn.text.trim(),
        'initials': initials.text.trim(),
        if (pass.text.isNotEmpty) 'password': pass.text,
        if (!isOwner) 'role': role,
        if (u != null && !isOwner) 'disabled': disabled,
      }),
      'ذخیره شد'.tr,
    );
  }

  Future<void> _editAccess(BuildContext context, Map<String, dynamic> u) async {
    final state = context.read<AppState>();
    final current = {
      for (final g
          in ((u['projects'] ?? []) as List).cast<Map<String, dynamic>>())
        g['project_id'] as String: g['level'] as String,
    };
    final levels = Map<String, String>.from(current);
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text(
            'دسترسی {0} به پروژه‌ها'.trArgs([u['display_name'] ?? u['username']]),
          ),
          content: SizedBox(
            width: 520,
            height: 460,
            child: u['role'] == 'admin'
                ? Text('ادمین به همهٔ پروژه‌ها دسترسی کامل دارد.'.tr)
                : ListView(
                    children: [
                      for (final p in state.projects)
                        ListTile(
                          dense: true,
                          title: Text(p.name),
                          trailing: DropdownButton<String>(
                            value: levels[p.id] ?? 'none',
                            items: [
                              DropdownMenuItem(
                                value: 'none',
                                child: Text('بدون دسترسی'.tr),
                              ),
                              for (final e in levelLabels.entries)
                                DropdownMenuItem(
                                  value: e.key,
                                  child: Text(e.value),
                                ),
                            ],
                            onChanged: (v) => set(
                              () => v == null || v == 'none'
                                  ? levels.remove(p.id)
                                  : levels[p.id] = v,
                            ),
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
    if (ok != true || !context.mounted) return;
    final changes = <Map<String, dynamic>>[
      for (final p in state.projects)
        if ((levels[p.id] ?? 'none') != (current[p.id] ?? 'none'))
          {'project_id': p.id, 'level': levels[p.id] ?? 'none'},
    ];
    if (changes.isEmpty) return;
    await _run(
      context,
      () =>
          api.tool('save_user', {'user_id': u['user_id'], 'projects': changes}),
      'دسترسی‌ها ذخیره شد'.tr,
    );
  }
}

// ======================================================================= default AI per kind of work

class AiRulesPage extends StatefulWidget {
  const AiRulesPage({super.key});
  @override
  State<AiRulesPage> createState() => _AiRulesPageState();
}

class _AiRulesPageState extends State<AiRulesPage> {
  Map<String, dynamic>? s;
  Map<String, Map<String, dynamic>> rules = {};
  bool review = true;
  Map<String, dynamic>? scores;
  bool saving = false;
  String? error;
  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await Future.wait([
        api.tool('get_settings'),
        api.tool('get_model_scores'),
      ]);
      setState(() {
        s = r[0];
        scores = r[1];
        rules = {
          for (final e
              in ((s!['ai_rules'] is Map ? s!['ai_rules'] : {}) as Map).entries)
            e.key as String: (e.value as Map).cast<String, dynamic>(),
        };
        review = s!['ai_review'] != false;
      });
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
  }

  Future<void> _save() async {
    setState(() => saving = true);
    final ok = await _run(
      context,
      () => api.tool('save_settings', {'ai_rules': rules, 'ai_review': review}),
      'ذخیره شد'.tr,
    );
    if (mounted) setState(() => saving = false);
    if (ok) _load();
  }

  @override
  Widget build(BuildContext context) {
    if (s == null) {
      return Scaffold(
        appBar: AppBar(title: Text('کدام هوش مصنوعی، چه کاری'.tr)),
        body: error == null
            ? const Center(child: CircularProgressIndicator())
            : EmptyHint(error!, icon: Icons.cloud_off),
      );
    }
    final kinds = (s!['ai_kinds'] as Map).cast<String, dynamic>();
    final cats = ((s!['doc_categories'] ?? []) as List).cast<String>().where(
      (c) => c != 'other',
    );
    final agents = ((s!['connected'] ?? []) as List)
        .cast<Map<String, dynamic>>()
        .where((a) => a['connected'] == true)
        .toList();
    final efforts = ((s!['efforts'] ?? []) as List).cast<String>();
    final scoreRows = ((scores?['scores'] ?? []) as List)
        .cast<Map<String, dynamic>>();
    Widget row(String kind, String label) {
      final r = rules[kind] ?? {};
      return ListTile(
        title: Text(label),
        subtitle: Wrap(
          spacing: 8,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            DropdownButton<String?>(
              value: agents.any((a) => a['name'] == r['agent'])
                  ? r['agent'] as String?
                  : null,
              hint: Text('هر مدلی'.tr),
              items: [
                DropdownMenuItem(value: null, child: Text('هر مدلی'.tr)),
                for (final a in agents)
                  DropdownMenuItem(
                    value: a['name'] as String,
                    child: Text(
                      '${a['name']}${a['model'] != null ? ' (${a['model']})' : ''}',
                    ),
                  ),
              ],
              onChanged: (v) =>
                  setState(() => rules[kind] = {...r, 'agent': v}),
            ),
            DropdownButton<String?>(
              value: efforts.contains(r['effort'])
                  ? r['effort'] as String?
                  : null,
              hint: const Text('effort'),
              items: [
                DropdownMenuItem(
                  value: null,
                  child: Text('effort پیش‌فرض'.tr),
                ),
                for (final e in efforts)
                  DropdownMenuItem(value: e, child: Text(e)),
              ],
              onChanged: (v) =>
                  setState(() => rules[kind] = {...r, 'effort': v}),
            ),
            FilterChip(
              label: Text('خودکار انجام دهد'.tr),
              selected: r['auto'] == true,
              onSelected: (v) =>
                  setState(() => rules[kind] = {...r, 'auto': v}),
            ),
          ],
        ),
      );
    }

    return Scaffold(
      appBar: AppBar(
        title: Text('کدام هوش مصنوعی، چه کاری'.tr),
        actions: [
          IconButton(
            icon: const Icon(Icons.save),
            tooltip: 'ذخیره'.tr,
            onPressed: saving ? null : _save,
          ),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.only(bottom: 40),
        children: [
          Padding(
            padding: EdgeInsets.all(12),
            child: Text(
              ('برای هر نوع کار، مدل پیش‌فرض را انتخاب کنید. «خودکار» یعنی آن مدل بدون اجازهٔ جداگانه کار را برمی‌دارد. ' 'هر جا خودتان برای تسکی مدل یا اجازه تعیین کرده باشید، همان اجرا می‌شود و این قانون روی آن اثر ندارد.').tr,
            ),
          ),
          SwitchListTile(
            title: Text('کار هوش مصنوعی قبل از بستن بازبینی شود'.tr),
            subtitle: Text(
              'مدل دوم (کار «بازبینی») یا خودتان تأیید می‌کنید؛ هیچ مدلی کار خودش را تأیید نمی‌کند.'.tr,
            ),
            value: review,
            onChanged: (v) => setState(() => review = v),
          ),
          const Divider(),
          _h(context, 'انواع کار'.tr),
          for (final e in kinds.entries) row(e.key, e.value as String),
          const Divider(),
          _h(context, 'محتوای اسناد (بر اساس دستهٔ فایل)'.tr),
          for (final c in cats) row('doc:$c', docCategories[c] ?? c),
          if (scoreRows.isNotEmpty) ...[
            const Divider(),
            _h(context, 'کارنامهٔ مدل‌ها (برای انتخاب بهتر)'.tr),
            for (final r in scoreRows)
              ListTile(
                dense: true,
                leading: const Icon(Icons.insights),
                title: Text('${r['agent']}'),
                subtitle: Text(
                  [
                    'انجام‌شده: {0}'.trArgs([faDigits(r['done'] ?? 0)]),
                    'تأیید: {0}'.trArgs([faDigits(r['approved'] ?? 0)]),
                    'برگشتی: {0}'.trArgs([faDigits(r['rejected'] ?? 0)]),
                    if (r['approval_rate'] != null)
                      'نرخ تأیید: {0}٪'.trArgs([faDigits(((r['approval_rate'] as num) * 100).round())]),
                    if (r['tokens'] != null) 'توکن: {0}'.trArgs([faDigits(r['tokens'])]),
                  ].join(' · '),
                ),
              ),
          ],
          Padding(
            padding: const EdgeInsets.all(16),
            child: FilledButton.icon(
              onPressed: saving ? null : _save,
              icon: const Icon(Icons.save),
              label: Text('ذخیره'.tr),
            ),
          ),
        ],
      ),
    );
  }
}

Widget _h(BuildContext context, String t) => Padding(
  padding: const EdgeInsets.fromLTRB(16, 8, 16, 4),
  child: Text(t, style: Theme.of(context).textTheme.titleMedium),
);

// ======================================================================= digest, bots, mail

class ConnectionsPage extends StatefulWidget {
  const ConnectionsPage({super.key});
  @override
  State<ConnectionsPage> createState() => _ConnectionsPageState();
}

class _ConnectionsPageState extends State<ConnectionsPage> {
  Map<String, dynamic>? s;
  String? error;
  bool saving = false;
  final c = <String, TextEditingController>{};
  Api get api => context.read<Api>();

  TextEditingController t(String k, [Object? v]) => c.putIfAbsent(
    k,
    () => TextEditingController(text: v == null ? '' : '$v'),
  );

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final r = await api.tool('get_settings');
      c.clear();
      setState(() => s = r);
    } on ApiException catch (e) {
      setState(() => error = e.message);
    }
  }

  Map<String, dynamic> m(String k) =>
      ((s?[k] ?? {}) as Map).cast<String, dynamic>();

  Future<void> _save(String key, Map<String, dynamic> v) async {
    setState(() => saving = true);
    final ok = await _run(
      context,
      () => api.tool('save_settings', {key: v}),
      'ذخیره شد'.tr,
    );
    if (mounted) setState(() => saving = false);
    if (ok) _load();
  }

  @override
  Widget build(BuildContext context) {
    if (s == null) {
      return Scaffold(
        appBar: AppBar(title: Text('گزارش روزانه، ربات‌ها و ایمیل'.tr)),
        body: error == null
            ? const Center(child: CircularProgressIndicator())
            : EmptyHint(error!, icon: Icons.cloud_off),
      );
    }
    final digest = m('digest');
    final bale = m('bale');
    final tg = m('telegram');
    final mail = m('mail');
    final letters = m('letters');
    final channels = ((digest['channels'] ?? []) as List)
        .cast<String>()
        .toSet();
    final hooks = ((s!['bot_webhooks'] ?? {}) as Map).cast<String, dynamic>();
    return Scaffold(
      appBar: AppBar(title: Text('گزارش روزانه، ربات‌ها و ایمیل'.tr)),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(12, 8, 12, 40),
        children: [
          // ---- digest
          _section(context, Icons.summarize_outlined, 'گزارش روزانه'.tr, [
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: Text('ارسال خودکار هر روز'.tr),
              subtitle: Text(
                'نامه‌های منتظر پاسخ، تسک‌های عقب‌افتاده و گیرکرده، کار منتظر بازبینی، تعهدات، مدارک عقب از برنامه'.tr,
              ),
              value: digest['enabled'] == true,
              onChanged: (v) => _save('digest', {...digest, 'enabled': v}),
            ),
            Row(
              children: [
                Text('ساعت ارسال (تهران): '.tr),
                DropdownButton<int>(
                  value: (digest['hour'] as num?)?.toInt() ?? 8,
                  items: [
                    for (var h = 0; h < 24; h++)
                      DropdownMenuItem(value: h, child: Text(faDigits(h))),
                  ],
                  onChanged: (v) => _save('digest', {...digest, 'hour': v}),
                ),
                const SizedBox(width: 12),
                for (final ch in ['bale', 'telegram'])
                  Padding(
                    padding: const EdgeInsetsDirectional.only(end: 6),
                    child: FilterChip(
                      label: Text(ch == 'bale' ? 'بله'.tr : 'تلگرام'.tr),
                      selected: channels.contains(ch),
                      onSelected: (v) => _save('digest', {
                        ...digest,
                        'channels': v
                            ? {...channels, ch}.toList()
                            : (channels.toSet()..remove(ch)).toList(),
                      }),
                    ),
                  ),
              ],
            ),
            Wrap(
              spacing: 8,
              children: [
                OutlinedButton.icon(
                  icon: const Icon(Icons.visibility_outlined),
                  label: Text('مشاهدهٔ گزارش امروز'.tr),
                  onPressed: () => Navigator.push(
                    context,
                    MaterialPageRoute(builder: (_) => const DigestPage()),
                  ),
                ),
                OutlinedButton.icon(
                  icon: const Icon(Icons.send_outlined),
                  label: Text('ارسال همین حالا'.tr),
                  onPressed: () => _run(
                    context,
                    () => api.tool('send_daily_digest_now'),
                    'ارسال شد'.tr,
                  ),
                ),
              ],
            ),
          ]),
          // ---- bots
          _section(context, Icons.smart_toy_outlined, 'ربات بله'.tr, [
            Text(
              'در بله به @BotFather پیام دهید، رباتی بسازید و توکنش را اینجا بگذارید. بعد «ثبت وب‌هوک» و سپس از «اتصال حساب من» کد بگیرید.'.tr,
              style: TextStyle(fontSize: 12),
            ),
            TextField(
              controller: t('bale.token', bale['token']),
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(labelText: 'توکن ربات بله'.tr),
            ),
            Wrap(
              spacing: 8,
              children: [
                FilledButton(
                  onPressed: saving
                      ? null
                      : () => _save('bale', {
                          'token': t('bale.token').text.trim(),
                        }),
                  child: Text('ذخیره'.tr),
                ),
                OutlinedButton(
                  onPressed: () => _run(
                    context,
                    () => api.tool('bot_setup', {'platform': 'bale'}),
                    'وب‌هوک بله ثبت شد'.tr,
                  ),
                  child: Text('ثبت وب‌هوک'.tr),
                ),
              ],
            ),
            _copy(context, 'وب‌هوک'.tr, hooks['bale']),
          ]),
          _section(context, Icons.send, 'ربات تلگرام'.tr, [
            Text(
              ('تلگرام از سرور ایران در دسترس نیست؛ پیام‌ها از رلهٔ Cloudflare (همان رلهٔ هوش مصنوعی‌ها) عبور می‌کنند. ' 'آدرس رله را بدهید (https://….workers.dev).').tr,
              style: TextStyle(fontSize: 12),
            ),
            TextField(
              controller: t('tg.token', tg['token']),
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(labelText: 'توکن ربات تلگرام'.tr),
            ),
            TextField(
              controller: t('tg.relay', tg['relay_url']),
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(
                labelText: 'آدرس رله (اختیاری)'.tr,
              ),
            ),
            Wrap(
              spacing: 8,
              children: [
                FilledButton(
                  onPressed: saving
                      ? null
                      : () => _save('telegram', {
                          'token': t('tg.token').text.trim(),
                          'relay_url': t('tg.relay').text.trim(),
                        }),
                  child: Text('ذخیره'.tr),
                ),
                OutlinedButton(
                  onPressed: () => _run(
                    context,
                    () => api.tool('bot_setup', {'platform': 'telegram'}),
                    'وب‌هوک تلگرام ثبت شد'.tr,
                  ),
                  child: Text('ثبت وب‌هوک'.tr),
                ),
              ],
            ),
            _copy(context, 'وب‌هوک'.tr, hooks['telegram']),
          ]),
          // ---- mail
          _section(context, Icons.mail_outline, 'ایمیل → نامه'.tr, [
            Text(
              ('هر چند دقیقه صندوق ایمیل خوانده می‌شود: ایمیل هر پروژه (بر اساس فرستنده، کد پروژه یا عنوان) به‌صورت نامهٔ وارده با پیوست‌ها ' 'در همان پروژه ثبت می‌شود؛ بقیه به صندوق ورودی می‌روند.').tr,
              style: TextStyle(fontSize: 12),
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: Text('فعال'.tr),
              value: mail['enabled'] == true,
              onChanged: (v) =>
                  setState(() => s!['mail'] = {...mail, 'enabled': v}),
            ),
            Row(
              children: [
                Expanded(
                  flex: 3,
                  child: TextField(
                    controller: t('mail.host', mail['host']),
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(labelText: 'سرور IMAP'.tr),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: TextField(
                    controller: t('mail.port', mail['port']),
                    keyboardType: TextInputType.number,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(labelText: 'پورت'.tr),
                  ),
                ),
              ],
            ),
            TextField(
              controller: t('mail.user', mail['user']),
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(
                labelText: 'نام کاربری / ایمیل'.tr,
              ),
            ),
            TextField(
              controller: t('mail.pass', mail['pass']),
              obscureText: true,
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(labelText: 'رمز (رمز برنامه)'.tr),
            ),
            TextField(
              controller: t('mail.folder', mail['folder']),
              textDirection: TextDirection.ltr,
              decoration: InputDecoration(labelText: 'پوشه'.tr),
            ),
            CheckboxListTile(
              contentPadding: EdgeInsets.zero,
              title: const Text('SSL'),
              value: mail['ssl'] != false,
              onChanged: (v) =>
                  setState(() => s!['mail'] = {...mail, 'ssl': v}),
            ),
            if (mail['last_check'] != null)
              Text(
                'آخرین بررسی: {0} — {1}'.trArgs([relTime((mail['last_check'] as num).toInt()), mail['last_result'] ?? '']),
                style: const TextStyle(fontSize: 12),
              ),
            Wrap(
              spacing: 8,
              children: [
                FilledButton(
                  onPressed: saving
                      ? null
                      : () => _save('mail', {
                          'enabled': mail['enabled'] == true,
                          'host': t('mail.host').text.trim(),
                          'port':
                              int.tryParse(t('mail.port').text.trim()) ?? 993,
                          'ssl': mail['ssl'] != false,
                          'user': t('mail.user').text.trim(),
                          'pass': t('mail.pass').text,
                          'folder': t('mail.folder').text.trim(),
                        }),
                  child: Text('ذخیره'.tr),
                ),
                OutlinedButton(
                  onPressed: () async {
                    try {
                      final r = await api.tool('mail_test');
                      if (context.mounted) {
                        toast(
                          context,
                          'اتصال برقرار است — ایمیل خوانده‌نشده: {0}'.trArgs([faDigits(r['unseen'] ?? r['unread'] ?? 0)]),
                        );
                      }
                    } on ApiException catch (e) {
                      if (context.mounted) toast(context, e.message);
                    }
                  },
                  child: Text('آزمایش اتصال'.tr),
                ),
                OutlinedButton(
                  onPressed: () async {
                    try {
                      final r = await api.tool('mail_check_now');
                      final msg = r['skipped'] is String
                          ? 'صندوق ایمیل تنظیم نشده'.tr
                          : 'نامه: {0} · صندوق ورودی: {1}'.trArgs([faDigits(r['letters'] ?? 0), faDigits(r['inbox'] ?? 0)]);
                      if (context.mounted) toast(context, msg);
                      _load();
                    } on ApiException catch (e) {
                      if (context.mounted) toast(context, e.message);
                    }
                  },
                  child: Text('بررسی همین حالا'.tr),
                ),
              ],
            ),
          ]),
          // ---- letters
          _section(context, Icons.mark_email_unread_outlined, 'نامه‌ها'.tr, [
            Row(
              children: [
                Expanded(
                  child: Text('مهلت پیش‌فرض پاسخ به نامهٔ وارده (روز)'.tr),
                ),
                SizedBox(
                  width: 80,
                  child: TextField(
                    controller: t('letters.days', letters['reply_days']),
                    keyboardType: TextInputType.number,
                    textAlign: TextAlign.center,
                  ),
                ),
                IconButton(
                  icon: const Icon(Icons.save),
                  onPressed: () => _save('letters', {
                    'reply_days':
                        int.tryParse(t('letters.days').text.trim()) ?? 7,
                  }),
                ),
              ],
            ),
          ]),
          // ---- cron
          _section(context, Icons.schedule, 'زمان‌بند (Cron)'.tr, [
            Text(
              ('گزارش روزانه و خواندن ایمیل با هر بازدید از سرور اجرا می‌شوند. برای اجرای دقیق، این آدرس را در cPanel → Cron Jobs ' 'هر ۵ دقیقه صدا بزنید (wget -q -O- "آدرس").').tr,
              style: TextStyle(fontSize: 12),
            ),
            _copy(context, 'آدرس Cron'.tr, s!['cron_url']),
          ]),
        ],
      ),
    );
  }
}

Widget _section(
  BuildContext context,
  IconData icon,
  String title,
  List<Widget> children,
) => Card(
  margin: const EdgeInsets.symmetric(vertical: 6),
  child: Padding(
    padding: const EdgeInsets.all(12),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Icon(icon),
            const SizedBox(width: 8),
            Text(title, style: Theme.of(context).textTheme.titleMedium),
          ],
        ),
        const SizedBox(height: 6),
        ...children,
      ],
    ),
  ),
);

Widget _copy(BuildContext context, String label, Object? value) {
  if (value == null || '$value'.isEmpty) return const SizedBox.shrink();
  return ListTile(
    dense: true,
    contentPadding: EdgeInsets.zero,
    title: Text(label),
    subtitle: Text(
      '$value',
      textDirection: TextDirection.ltr,
      maxLines: 2,
      overflow: TextOverflow.ellipsis,
    ),
    trailing: IconButton(
      icon: const Icon(Icons.copy),
      onPressed: () {
        Clipboard.setData(ClipboardData(text: '$value'));
        toast(context, 'کپی شد'.tr);
      },
    ),
  );
}

// ======================================================================= my bot link

/// Link this person's Bale / Telegram chat: reports, questions, new tasks and voice notes from the messenger.
Future<void> linkMyBot(BuildContext context) async {
  final api = context.read<Api>();
  Map<String, dynamic> r;
  try {
    r = await api.tool('bot_link_code');
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return;
  }
  if (!context.mounted) return;
  final send = r['send'] as String;
  String bot(String p) {
    final b = r[p];
    return b is Map && b['username'] != null
        ? '@${b['username']}'
        : '(ربات {0} تنظیم نشده)'.trArgs([p]);
  }

  await showDialog(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text('اتصال بله / تلگرام'.tr),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'این پیام را به ربات بفرستید:\nبله: {0}\nتلگرام: {1}'.trArgs([bot('bale'), bot('telegram')]),
          ),
          const SizedBox(height: 12),
          SelectableText(
            send,
            textDirection: TextDirection.ltr,
            style: Theme.of(ctx).textTheme.headlineSmall,
          ),
          const SizedBox(height: 12),
          Text(
            ('بعد از اتصال: /report گزارش امروز، /tasks تسک‌های من، /ask سؤال از اسناد؛ هر متن یا ویس هم تسک می‌شود ' '(با #کد_پروژه در پروژهٔ مربوط).').tr,
            style: TextStyle(fontSize: 12),
          ),
        ],
      ),
      actions: [
        TextButton(
          onPressed: () {
            Clipboard.setData(ClipboardData(text: send));
            toast(ctx, 'کپی شد'.tr);
          },
          child: Text('کپی'.tr),
        ),
        TextButton(
          onPressed: () => Navigator.pop(ctx),
          child: Text('بستن'.tr),
        ),
      ],
    ),
  );
}

// ======================================================================= daily digest view

class DigestPage extends StatefulWidget {
  const DigestPage({super.key, this.projectId});
  final String? projectId;
  @override
  State<DigestPage> createState() => _DigestPageState();
}

class _DigestPageState extends State<DigestPage> {
  late Future<Map<String, dynamic>> data = context.read<Api>().tool(
    'get_daily_digest',
    {if (widget.projectId != null) 'project_id': widget.projectId},
  );

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('گزارش امروز'.tr)),
    body: _Loader(
      future: data,
      builder: (d) => ListView(
        padding: const EdgeInsets.all(16),
        children: [
          SelectableText(
            (d['text'] ?? '') as String,
            style: const TextStyle(height: 1.7),
          ),
        ],
      ),
    ),
  );
}
