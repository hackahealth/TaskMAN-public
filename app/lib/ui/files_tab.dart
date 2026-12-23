import 'dart:async';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../api.dart';
import '../models.dart';
import '../save_file.dart';
import '../sync.dart';
import 'common.dart';
import 'contracts_page.dart' show contractDay;
import 'doc_register_page.dart';
import 'upgrade16_pages.dart';
import 'document_qa_page.dart';
import '../store.dart';
import 'portal_page.dart';
import 'signers_page.dart';
import 'storage_page.dart';
import 'file_preview.dart';
import 'doc_parts.dart';
import 'reorganize_page.dart';
import '../l10n.dart';

int? _i(Object? v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}');

/// get_mdl pages its rows (2.1: 200 by default, at most 1000 per call); this reads every page and returns one answer
/// with all `documents`. Servers without paging answer once (no has_more) and are read as before.
Future<Map<String, dynamic>> getMdlAll(
  Api api,
  Map<String, dynamic> args,
) async {
  final docs = <dynamic>[];
  Map<String, dynamic> last = {};
  var offset = 0;
  for (var page = 0; page < 100; page++) {
    last = await api.tool('get_mdl', {
      ...args,
      'limit': 1000,
      'offset': offset,
    });
    final rows = last['documents'] is List
        ? last['documents'] as List
        : const [];
    docs.addAll(rows);
    final next = _i(last['next_offset']) ?? offset + rows.length;
    if (last['has_more'] != true || rows.isEmpty || next <= offset) break;
    offset = next;
  }
  return {...last, 'documents': docs, 'has_more': false, 'next_offset': null};
}

/// Views of browse_files (server FileBrowser::VIEWS).
abstract final class FileViews {
  static const all = [
    'auto',
    'flat',
    'mdl',
    'category',
    'path',
    'daily',
    'monthly',
    'yearly',
  ];
}

/// File manager of a project: files by category, letters (in/out, open/closed) and review comments kept apart.
/// Reads the server live (register fields, comments and history are server-side).
class FilesTab extends StatefulWidget {
  const FilesTab(this.p, {super.key});
  final Project p;
  @override
  State<FilesTab> createState() => _FilesTabState();
}

class _FilesTabState extends State<FilesTab> {
  /// all, cat:CATEGORY, letters_open or comments
  String section = 'all';
  List<String> folder = [];
  String view = 'auto';
  bool viewLoaded = false;
  String dateBasis = 'uploaded', projectTimezone = 'UTC';
  String letterView = ''; // '', letters_in, letters_out, letters_open
  bool commentsAll = false;
  String sort = 'recent', workspaceRole = 'official';
  bool pinnedOnly = false;
  Timer? searchDelay;

  /// 2.1: quick bar (recent documents, things that need attention) from the root of browse_files.
  List<Map<String, dynamic>> recent = [];
  Map<String, dynamic> attention = {};
  bool quickOpen = true, showRecent = false;

  /// The AI workspace (helper files) instead of the documents.
  bool workspaceView = false;

  /// What the server actually showed (auto → mdl or category).
  String resolvedView = '';

  /// Documents whose parts are open.
  final expanded = <String>{};

  /// A row to scroll to and highlight for a moment (after an upload, «نمایش»).
  String? highlightId;
  bool _scrolledToHighlight = false;
  Timer? highlightTimer;
  final highlightKey = GlobalKey();
  final scroll = ScrollController();

  /// get_doc_rules result (null until loaded or when not allowed).
  Map<String, dynamic>? docRules;
  bool docRulesForbidden = false;

  /// Language of server folder names (browse_files root `lang`, else the document rules).
  String docLang = '';

  static const mainViews = ['flat', 'path', 'mdl', 'category'];
  String get _viewPref => 'files.view.${widget.p.id}';

  @override
  void dispose() {
    searchDelay?.cancel();
    highlightTimer?.cancel();
    search.dispose();
    scroll.dispose();
    super.dispose();
  }

  final search = TextEditingController();
  int limit = 100;
  Map<String, dynamic>? overview;
  Future<Map<String, dynamic>>? list;
  bool busy = false;
  String? upName;
  int upIndex = 0, upTotal = 0;
  double upFraction = 0;

  Api get api => context.read<Api>();

  @override
  void initState() {
    super.initState();
    _prefs().whenComplete(() {
      if (mounted) _reload();
    });
  }

  /// The view chosen on this device for this project wins over the project default; the quick bar remembers
  /// whether it was collapsed.
  Future<void> _prefs() async {
    try {
      final p = await SharedPreferences.getInstance();
      final v = p.getString(_viewPref);
      if (v != null && FileViews.all.contains(v)) {
        view = v;
        viewLoaded = true;
      }
      quickOpen = p.getBool('files.quickbar') ?? true;
    } catch (_) {}
  }

  Future<void> _savePref(String key, Object value) async {
    try {
      final p = await SharedPreferences.getInstance();
      if (value is bool) {
        await p.setBool(key, value);
      } else {
        await p.setString(key, '$value');
      }
    } catch (_) {}
  }

  void _setView(String v) {
    view = v;
    viewLoaded = true;
    folder = [];
    if (v == 'flat') sort = 'recent';
    _savePref(_viewPref, v);
    _reload();
  }

  void _setWorkspace(bool on) {
    workspaceView = on;
    folder = [];
    section = 'all';
    letterView = '';
    limit = 100;
    _reload();
  }

  void _reload() {
    api
        .tool('files_overview', {'project_id': widget.p.id})
        .then((o) {
          if (mounted) setState(() => overview = o);
        })
        .catchError((_) {});
    setState(() {
      list = _fetch();
    });
  }

  Future<Map<String, dynamic>> _fetch() {
    if (section == 'comments') {
      return api.tool('list_project_comments', {
        'project_id': widget.p.id,
        'status': commentsAll ? 'all' : 'open',
        'limit': limit,
      });
    }
    final args = <String, dynamic>{
      'project_id': widget.p.id,
      'limit': limit,
      'folder': folder,
      'sort': sort,
      if (pinnedOnly) 'pinned': true,
      if (workspaceRole.isNotEmpty && !workspaceView)
        'workspace_role': workspaceRole,
      if (viewLoaded) 'view': view,
      if (workspaceView) 'workspace': true,
    };
    if (section.startsWith('cat:')) args['category'] = section.substring(4);
    if (section == 'letters_open') args['filter'] = 'letters_open';
    if (section == 'cat:letter' && letterView.isNotEmpty) {
      args['filter'] = letterView;
    }

    if (search.text.trim().isNotEmpty) args['q'] = search.text.trim();
    return api.tool('browse_files', args).then((r) {
      if (mounted) {
        setState(() {
          if (!viewLoaded) {
            final v = '${r['configured_view'] ?? 'auto'}';
            view = FileViews.all.contains(v) ? v : 'auto';
            viewLoaded = true;
          }
          dateBasis = '${r['date_basis'] ?? 'uploaded'}';
          projectTimezone = '${r['timezone'] ?? 'UTC'}';
          resolvedView = '${r['view'] ?? view}';
          if (r['lang'] is String) docLang = r['lang'] as String;
          // only the root answer carries these; keep the last ones while browsing folders
          if (r['recent'] is List) {
            recent = (r['recent'] as List)
                .whereType<Map>()
                .map((m) => m.cast<String, dynamic>())
                .toList();
          }
          if (r['attention'] is Map) {
            attention = (r['attention'] as Map).cast<String, dynamic>();
          }
        });
      }
      return r;
    });
  }

  void _go(String s) {
    section = s;
    folder = [];
    letterView = '';
    limit = 100;
    _reload();
  }

  /// get_doc_rules; a 403 (or an older server without the tool) hides the document-rules settings.
  Future<Map<String, dynamic>?> _loadDocRules() async {
    if (docRulesForbidden) return null;
    try {
      final r = await api.tool('get_doc_rules', {'project_id': widget.p.id});
      final rules = r['rules'] is Map
          ? (r['rules'] as Map).cast<String, dynamic>()
          : null;
      if (mounted) setState(() => docRules = rules);
      return rules;
    } on ApiException catch (e) {
      if (e.status == 403 || e.status == 404) docRulesForbidden = true;
      return null;
    } catch (_) {
      return null;
    }
  }

  Future<void> _saveView() async {
    final tz = TextEditingController(text: projectTimezone);
    var basis = dateBasis;
    final rules = await _loadDocRules();
    if (!mounted) return;
    final template = TextEditingController(
      text: '${rules?['path_template'] ?? ''}',
    );
    final workspace = TextEditingController(
      text: '${rules?['workspace'] ?? ''}',
    );
    var lang = rules?['lang'] == 'en' ? 'en' : 'fa';
    var enforce = rules?['enforce_paths'] != false;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('تنظیم دسته‌بندی اسناد پروژه'.tr),
          content: SizedBox(
            width: 480,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  DropdownButtonFormField<String>(
                    initialValue: basis,
                    decoration: InputDecoration(
                      labelText: 'مبنای تاریخ پوشه‌ها'.tr,
                    ),
                    items: [
                      DropdownMenuItem(
                        value: 'uploaded',
                        child: Text('تاریخ بارگذاری'.tr),
                      ),
                      DropdownMenuItem(
                        value: 'document',
                        child: Text('تاریخ خود سند'.tr),
                      ),
                    ],
                    onChanged: (v) => set(() => basis = v!),
                  ),
                  TextField(
                    controller: tz,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(
                      labelText: 'منطقه زمانی'.tr,
                      hintText: 'UTC یا Asia/Tehran'.tr,
                    ),
                  ),
                  if (rules != null) ...[
                    const SizedBox(height: 16),
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: Text(
                        'قواعد اسناد (برای همهٔ AIها یکسان)'.tr,
                        style: Theme.of(ctx).textTheme.titleSmall,
                      ),
                    ),
                    TextField(
                      key: const ValueKey('doc-rules-template'),
                      controller: template,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(
                        labelText: 'الگوی مسیر اسناد رسمی'.tr,
                        helperText:
                            '{discipline} {type} {code} {title} {revision}',
                        hintText: '02.Design/{discipline}/{code} - {title}',
                      ),
                    ),
                    DropdownButtonFormField<String>(
                      initialValue: lang,
                      decoration: InputDecoration(
                        labelText: 'زبان نام پوشه‌ها'.tr,
                      ),
                      items: [
                        DropdownMenuItem(value: 'fa', child: Text('فارسی'.tr)),
                        DropdownMenuItem(
                          value: 'en',
                          child: Text('انگلیسی'.tr),
                        ),
                      ],
                      onChanged: (v) => set(() => lang = v ?? lang),
                    ),
                    TextField(
                      controller: workspace,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(
                        labelText: 'نام پوشهٔ فضای کار AI'.tr,
                        helperText: 'اسکریپت‌ها و فایل‌های کمکی AI اینجا می‌روند، نه میان اسناد.'
                            .tr,
                      ),
                    ),
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text('مسیر اسناد رسمی را سرور تعیین کند'.tr),
                      subtitle: Text(
                        'پوشه‌ای که AI یا کاربر هنگام آپلود می‌دهد نادیده گرفته می‌شود.'
                            .tr,
                      ),
                      value: enforce,
                      onChanged: (v) => set(() => enforce = v),
                    ),
                  ],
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
              child: Text('ذخیره'.tr),
            ),
          ],
        ),
      ),
    );
    if (ok == true) {
      await api.tool('set_file_view', {
        'project_id': widget.p.id,
        'view': view,
        'date_basis': basis,
        'timezone': tz.text.trim(),
      });
      dateBasis = basis;
      projectTimezone = tz.text.trim();
      if (rules != null) {
        final changed = <String, dynamic>{
          if (template.text.trim() != '${rules['path_template'] ?? ''}')
            'path_template': template.text.trim(),
          if (workspace.text.trim() != '${rules['workspace'] ?? ''}')
            'workspace': workspace.text.trim(),
          if (lang != (rules['lang'] == 'en' ? 'en' : 'fa')) 'lang': lang,
          if (enforce != (rules['enforce_paths'] != false))
            'enforce_paths': enforce,
        };
        if (changed.isNotEmpty) {
          try {
            final r = await api.tool('save_doc_rules', {
              'project_id': widget.p.id,
              ...changed,
            });
            if (mounted && r['rules'] is Map) {
              setState(
                () => docRules = (r['rules'] as Map).cast<String, dynamic>(),
              );
            }
          } on ApiException catch (e) {
            if (e.status != 403) rethrow;
            docRulesForbidden = true;
            if (mounted) {
              toast(context, 'تغییر قواعد اسناد فقط برای مدیر پروژه است.'.tr);
            }
          }
        }
      }
    }
    tz.dispose();
    template.dispose();
    workspace.dispose();
  }

  Future<void> _run(Future<void> Function() f) async {
    setState(() => busy = true);
    try {
      await f();
      if (mounted) await context.read<SyncService>().sync();
    } on ApiException catch (e) {
      if (mounted) toast(context, e.message);
    } catch (e) {
      if (mounted) toast(context, 'خطا: {0}'.trArgs([e]));
    } finally {
      if (mounted) {
        setState(() => busy = false);
        _reload();
      }
    }
  }

  int _count(String cat) =>
      _i((overview?['categories'] as Map?)?[cat]?['count']) ?? 0;

  Widget _chip(
    String key,
    String label,
    IconData icon,
    int? n, {
    Color? color,
  }) {
    final sel = section == key;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 3),
      child: ChoiceChip(
        selected: sel,
        avatar: Icon(icon, size: 18, color: color),
        label: Text(n == null ? label : '$label (${faDigits(n)})'),
        onSelected: (_) => _go(key),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final o = overview;
    final cats = docCategories.keys.where((c) => _count(c) > 0).toList();
    return Scaffold(
      floatingActionButton:
          context.watch<AppState>().canEditProject(widget.p.id)
          ? FloatingActionButton.small(
              heroTag: 'file',
              tooltip: 'آپلود فایل (چندتایی)'.tr,
              onPressed: busy ? null : () => _run(_upload),
              child: const Icon(Icons.upload_file),
            )
          : null,
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(8, 8, 8, 4),
            child: Row(
              children: [
                if (section != 'comments')
                  Expanded(
                    child: TextField(
                      controller: search,
                      decoration: InputDecoration(
                        isDense: true,
                        prefixIcon: Icon(Icons.search),
                        hintText: 'جستجو در نام، کد، عنوان، فرستنده/گیرنده'.tr,
                      ),
                      onChanged: (_) {
                        searchDelay?.cancel();
                        searchDelay = Timer(
                          const Duration(milliseconds: 300),
                          () {
                            if (mounted) _reload();
                          },
                        );
                      },
                      onSubmitted: (_) => _reload(),
                    ),
                  )
                else
                  Expanded(
                    child: SwitchListTile(
                      dense: true,
                      title: Text('نمایش کامنت‌های حل‌شده هم'.tr),
                      value: commentsAll,
                      onChanged: (v) {
                        commentsAll = v;
                        _reload();
                      },
                    ),
                  ),
                if ((_i(o?['uncategorized']) ?? 0) > 0)
                  IconButton(
                    tooltip: 'دسته‌بندی خودکار فایل‌های دسته‌بندی‌نشده'.tr,
                    icon: const Icon(Icons.auto_fix_high),
                    onPressed: busy
                        ? null
                        : () => _run(() async {
                            final r = await api.tool('auto_categorize_files', {
                              'project_id': widget.p.id,
                            });
                            if (mounted) {
                              toast(
                                this.context,
                                '{0} فایل دسته‌بندی شد'.trArgs([
                                  faDigits(r['count']),
                                ]),
                              );
                            }
                          }),
                  ),
                IconButton(
                  tooltip: 'تازه‌سازی'.tr,
                  icon: const Icon(Icons.refresh),
                  onPressed: _reload,
                ),
                IconButton(
                  tooltip: 'گزارش فضای ذخیره‌سازی'.tr,
                  icon: const Icon(Icons.storage),
                  onPressed: () => Navigator.push(
                    context,
                    MaterialPageRoute(
                      builder: (_) => StoragePage(projectId: widget.p.id),
                    ),
                  ),
                ),
                if (context.read<AppState>().canManageProject(widget.p.id))
                  IconButton(
                    key: const ValueKey('reorganize-open'),
                    tooltip: 'ساماندهی پرونده'.tr,
                    icon: const Icon(Icons.cleaning_services_outlined),
                    onPressed: () => Navigator.push(
                      context,
                      MaterialPageRoute(
                        builder: (_) => ReorganizePage(
                          projectId: widget.p.id,
                          projectName: widget.p.name,
                        ),
                      ),
                    ).then((_) => mounted ? _reload() : null),
                  ),
              ],
            ),
          ),
          if (section != 'comments') _quickBar(),
          if (workspaceView) _workspaceBanner(),
          if (section != 'comments')
            Padding(
              padding: const EdgeInsets.fromLTRB(8, 0, 8, 0),
              child: Row(
                children: [
                  IconButton(
                    tooltip: 'پوشه بالاتر'.tr,
                    icon: const Icon(Icons.arrow_upward),
                    onPressed: folder.isEmpty
                        ? null
                        : () {
                            folder = folder.sublist(0, folder.length - 1);
                            _reload();
                          },
                  ),
                  Expanded(
                    child: Text(
                      'فایل‌ها / {0}'.trArgs([folder.join(' / ')]),
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  PopupMenuButton<String>(
                    tooltip: 'نماهای دیگر'.tr,
                    icon: const Icon(Icons.calendar_view_month_outlined),
                    onSelected: _setView,
                    itemBuilder: (_) => [
                      for (final e in {
                        'auto': 'خودکار (MDL در اولویت)'.tr,
                        'daily': 'روزانه'.tr,
                        'monthly': 'ماهانه'.tr,
                        'yearly': 'سالانه'.tr,
                      }.entries)
                        CheckedPopupMenuItem(
                          value: e.key,
                          checked: view == e.key,
                          child: Text(e.value),
                        ),
                    ],
                  ),
                  IconButton(
                    tooltip: 'تنظیمات اسناد پروژه و نمای پیش‌فرض'.tr,
                    icon: const Icon(Icons.settings_outlined),
                    onPressed:
                        context.read<AppState>().canManageProject(widget.p.id)
                        ? () => _run(_saveView)
                        : null,
                  ),
                ],
              ),
            ),
          if (section != 'comments') _viewSwitcher(),
          SizedBox(
            height: 48,
            child: ListView(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 6),
              children: [
                _chip('all', 'همه'.tr, Icons.folder_outlined, _i(o?['total'])),
                _chip(
                  'letters_open',
                  'نامه‌های باز'.tr,
                  Icons.mark_email_unread_outlined,
                  _i(o?['open_letters']),
                  color: (_i(o?['overdue_letters']) ?? 0) > 0
                      ? Colors.red
                      : null,
                ),
                _chip(
                  'comments',
                  'کامنت‌های باز'.tr,
                  Icons.rate_review_outlined,
                  _i(o?['open_comments']),
                ),
                const VerticalDivider(),
                // files nobody has categorized; "other" chosen on purpose is a normal category
                _chip(
                  'cat:uncategorized',
                  'دسته‌بندی‌نشده'.tr,
                  Icons.help_outline,
                  _i(o?['uncategorized']),
                  color: (_i(o?['uncategorized']) ?? 0) > 0
                      ? Colors.orange
                      : null,
                ),
                for (final c in cats)
                  _chip(
                    'cat:$c',
                    docCategories[c]!,
                    docCategoryIcon(c),
                    _count(c),
                  ),
              ],
            ),
          ),
          if (section != 'comments')
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 12),
              child: Wrap(
                spacing: 12,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  FilterChip(
                    label: Text('سنجاق‌شده‌ها'.tr),
                    selected: pinnedOnly,
                    onSelected: (v) {
                      pinnedOnly = v;
                      _reload();
                    },
                  ),
                  DropdownButton<String>(
                    value: sort,
                    items: [
                      DropdownMenuItem(
                        value: 'recent',
                        child: Text('آخرین تغییر'.tr),
                      ),
                      DropdownMenuItem(value: 'name', child: Text('نام'.tr)),
                      DropdownMenuItem(
                        value: 'code',
                        child: Text('کد مدرک'.tr),
                      ),
                      DropdownMenuItem(value: 'size', child: Text('حجم'.tr)),
                    ],
                    onChanged: (v) {
                      sort = v!;
                      _reload();
                    },
                  ),
                  DropdownButton<String>(
                    value: workspaceRole,
                    items: [
                      DropdownMenuItem(
                        value: 'official',
                        child: Text('اسناد رسمی'.tr),
                      ),
                      DropdownMenuItem(
                        value: 'working_draft',
                        child: Text('فضای کار موقت'.tr),
                      ),
                      DropdownMenuItem(
                        value: '',
                        child: Text('همه فایل‌ها'.tr),
                      ),
                    ],
                    onChanged: (v) {
                      workspaceRole = v!;
                      _reload();
                    },
                  ),
                ],
              ),
            ),
          if (section == 'cat:letter')
            Padding(
              padding: const EdgeInsets.only(bottom: 4),
              child: SegmentedButton<String>(
                segments: [
                  ButtonSegment(value: '', label: Text('همه'.tr)),
                  ButtonSegment(value: 'letters_in', label: Text('وارده'.tr)),
                  ButtonSegment(value: 'letters_out', label: Text('صادره'.tr)),
                  ButtonSegment(value: 'letters_open', label: Text('باز'.tr)),
                ],
                selected: {letterView},
                showSelectedIcon: false,
                onSelectionChanged: (v) {
                  letterView = v.first;
                  _reload();
                },
              ),
            ),
          if (upName != null)
            ListTile(
              dense: true,
              title: Text(
                'آپلود {0} از {1}: {2}'.trArgs([
                  faDigits(upIndex),
                  faDigits(upTotal),
                  upName,
                ]),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
              subtitle: LinearProgressIndicator(value: upFraction),
              trailing: Text(
                '{0}٪'.trArgs([faDigits((upFraction * 100).round())]),
              ),
            )
          else if (busy)
            const LinearProgressIndicator(),
          Expanded(
            child: FutureBuilder<Map<String, dynamic>>(
              future: list,
              builder: (_, s) {
                if (s.hasError) {
                  return EmptyHint(
                    'دریافت فهرست از سرور ممکن نشد: {0}\nاتصال را بررسی کنید و دوباره بزنید.'
                        .trArgs([s.error]),
                    icon: Icons.cloud_off,
                  );
                }
                if (!s.hasData) {
                  return const Center(child: CircularProgressIndicator());
                }
                final more = s.data!['has_more'] == true;
                final incompleteSearch =
                    search.text.trim().isNotEmpty &&
                    (s.data!['search_has_more'] == true ||
                        s.data!['query_truncated'] == true);
                final rows =
                    ((section == 'comments'
                                    ? s.data!['comments']
                                    : s.data!['documents'])
                                as List? ??
                            [])
                        .cast<Map<String, dynamic>>();
                final folders = ((s.data!['folders'] ?? []) as List)
                    .cast<Map<String, dynamic>>();
                if (rows.isEmpty && folders.isEmpty && !incompleteSearch) {
                  return EmptyHint(_emptyText(), icon: Icons.folder_open);
                }
                if (highlightId != null &&
                    !_scrolledToHighlight &&
                    section != 'comments') {
                  final at = rows.indexWhere(_isHighlighted);
                  if (at >= 0) _scrollToHighlight(folders.length + at);
                }
                return ListView.separated(
                  controller: scroll,
                  padding: const EdgeInsets.only(bottom: 80),
                  itemCount:
                      folders.length +
                      rows.length +
                      (more ? 1 : 0) +
                      (incompleteSearch ? 1 : 0),
                  separatorBuilder: (_, _) => const Divider(height: 1),
                  itemBuilder: (_, i) {
                    if (incompleteSearch) {
                      if (i == 0) {
                        return ListTile(
                          leading: const Icon(Icons.info_outline),
                          title: Text(
                            'جستجو محدود است؛ همه فایل‌ها یا متن کامل پرسش بررسی نشده‌اند.'
                                .tr,
                          ),
                        );
                      }
                      i--;
                    }
                    if (i < folders.length) {
                      final f = folders[i];
                      return ListTile(
                        leading: const Icon(Icons.folder, color: Colors.amber),
                        title: Text(
                          docCategories[f['name']] ??
                              '${f['label'] ?? f['name']}',
                        ),
                        subtitle: Text('{0} سند'.trArgs([f['count']])),
                        trailing: const Icon(Icons.chevron_left),
                        onTap: () {
                          folder = (f['folder'] as List).cast<String>();
                          limit = 100;
                          _reload();
                        },
                      );
                    }
                    i -= folders.length;
                    if (i == rows.length) {
                      return Center(
                        child: TextButton.icon(
                          onPressed: () {
                            limit += 100;
                            _reload();
                          },
                          icon: const Icon(Icons.expand_more),
                          label: Text('بیشتر'.tr),
                        ),
                      );
                    }
                    if (section == 'comments') return _commentTile(rows[i]);
                    final hl = _isHighlighted(rows[i]);
                    return AnimatedContainer(
                      key: ValueKey('file-${rows[i]['id']}'),
                      duration: const Duration(milliseconds: 500),
                      color: hl
                          ? Theme.of(context).colorScheme.primaryContainer
                          : Colors.transparent,
                      child: Material(
                        key: hl ? highlightKey : null,
                        type: MaterialType.transparency,
                        child: _fileTile(rows[i]),
                      ),
                    );
                  },
                );
              },
            ),
          ),
        ],
      ),
    );
  }

  /// همه / پوشه‌ای / دفتر مدارک / دسته‌بندی; the date views and auto live in the menu next to the breadcrumb.
  Widget _viewSwitcher() {
    final shown = view == 'auto' && resolvedView.isNotEmpty
        ? resolvedView
        : view;
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      child: SegmentedButton<String>(
        key: const ValueKey('files-view-switcher'),
        segments: [
          ButtonSegment(
            value: 'flat',
            icon: const Icon(Icons.view_list_outlined),
            label: Text('همه'.tr),
          ),
          ButtonSegment(
            value: 'path',
            icon: const Icon(Icons.account_tree_outlined),
            label: Text('پوشه‌ای'.tr),
          ),
          ButtonSegment(
            value: 'mdl',
            icon: const Icon(Icons.menu_book_outlined),
            label: Text('دفتر مدارک'.tr),
          ),
          ButtonSegment(
            value: 'category',
            icon: const Icon(Icons.category_outlined),
            label: Text('دسته‌بندی'.tr),
          ),
        ],
        selected: {if (mainViews.contains(shown)) shown},
        emptySelectionAllowed: true,
        showSelectedIcon: false,
        onSelectionChanged: (v) {
          if (v.isNotEmpty) _setView(v.first);
        },
      ),
    );
  }

  static int _attnCount(Object? v) => v is Map
      ? (_i(v['count']) ?? 0)
      : (v is bool ? (v ? 1 : 0) : (_i(v) ?? 0));

  ({String label, IconData icon, Color? color}) _attnLook(String key) =>
      switch (key) {
        'uncategorized' => (
          label: 'دسته‌بندی‌نشده'.tr,
          icon: Icons.help_outline,
          color: Colors.orange,
        ),
        'open_comments' => (
          label: 'کامنت باز'.tr,
          icon: Icons.rate_review_outlined,
          color: null,
        ),
        'no_discipline' => (
          label: 'بدون دیسیپلین'.tr,
          icon: Icons.engineering_outlined,
          color: Colors.orange,
        ),
        'workspace' => (
          label: 'فضای کار AI'.tr,
          icon: Icons.smart_toy_outlined,
          color: null,
        ),
        _ => (label: key, icon: Icons.flag_outlined, color: null),
      };

  /// A chip of «نیازمند توجه» filters the list to the files it counts.
  void _openAttention(String key, Object? v) {
    if (v is Map && v['folder'] is List) {
      workspaceView = false;
      section = 'all';
      if (v['view'] is String && FileViews.all.contains(v['view'])) {
        view = v['view'] as String;
        viewLoaded = true;
      }
      folder = (v['folder'] as List).map((x) => '$x').toList();
      limit = 100;
      _reload();
      return;
    }
    switch (key) {
      case 'uncategorized':
        workspaceView = false;
        _go('cat:uncategorized');
      case 'open_comments':
        workspaceView = false;
        _go('comments');
      case 'workspace':
        _setWorkspace(true);
      case 'no_discipline':
        // documents without a discipline: the MDL view, folder «اسناد / بدون دیسیپلین» (names localized by the server)
        final en = (docLang.isNotEmpty ? docLang : docRules?['lang']) == 'en';
        workspaceView = false;
        section = 'all';
        view = 'mdl';
        viewLoaded = true;
        folder = [
          en ? 'Documents' : 'اسناد',
          en ? 'No discipline' : 'بدون دیسیپلین',
        ];
        limit = 100;
        _reload();
      default:
        _go('all');
    }
  }

  Widget _quickBar() {
    final attn = attention.entries
        .where((e) => _attnCount(e.value) > 0)
        .toList();
    if (recent.isEmpty && attn.isEmpty) return const SizedBox.shrink();
    final scheme = Theme.of(context).colorScheme;
    return Container(
      key: const ValueKey('files-quick-bar'),
      margin: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      child: Material(
        color: scheme.surfaceContainerLow,
        borderRadius: BorderRadius.circular(12),
        clipBehavior: Clip.antiAlias,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            InkWell(
              borderRadius: BorderRadius.circular(12),
              onTap: () {
                setState(() => quickOpen = !quickOpen);
                _savePref('files.quickbar', quickOpen);
              },
              child: Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 6,
                ),
                child: Row(
                  children: [
                    const Icon(Icons.bolt_outlined, size: 18),
                    const SizedBox(width: 6),
                    Expanded(
                      child: Text(
                        attn.isEmpty
                            ? 'دسترسی سریع'.tr
                            : 'دسترسی سریع · {0} مورد نیازمند توجه'.trArgs([
                                faDigits(
                                  attn.fold<int>(
                                    0,
                                    (a, e) => a + _attnCount(e.value),
                                  ),
                                ),
                              ]),
                        style: Theme.of(context).textTheme.labelLarge,
                      ),
                    ),
                    Icon(
                      quickOpen ? Icons.expand_less : Icons.expand_more,
                      size: 20,
                    ),
                  ],
                ),
              ),
            ),
            if (quickOpen)
              SizedBox(
                height: 44,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.symmetric(horizontal: 8),
                  children: [
                    if (recent.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 3),
                        child: FilterChip(
                          key: const ValueKey('quick-recent'),
                          avatar: const Icon(Icons.history, size: 18),
                          label: Text(
                            'اخیر ({0})'.trArgs([faDigits(recent.length)]),
                          ),
                          selected: showRecent,
                          onSelected: (v) => setState(() => showRecent = v),
                        ),
                      ),
                    if (attn.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 6),
                        child: Center(
                          child: Text(
                            'نیازمند توجه:'.tr,
                            style: Theme.of(context).textTheme.labelMedium,
                          ),
                        ),
                      ),
                    for (final e in attn)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 3),
                        child: ActionChip(
                          key: ValueKey('attention-${e.key}'),
                          avatar: Icon(
                            _attnLook(e.key).icon,
                            size: 18,
                            color: _attnLook(e.key).color,
                          ),
                          label: Text(
                            '${_attnLook(e.key).label} (${faDigits(_attnCount(e.value))})',
                          ),
                          onPressed: () => _openAttention(e.key, e.value),
                        ),
                      ),
                  ],
                ),
              ),
            if (quickOpen && showRecent && recent.isNotEmpty)
              ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 220),
                child: ListView(
                  shrinkWrap: true,
                  padding: const EdgeInsets.only(bottom: 6),
                  children: [for (final f in recent.take(10)) _recentTile(f)],
                ),
              ),
          ],
        ),
      ),
    );
  }

  Widget _recentTile(Map<String, dynamic> f) {
    final name = '${f['path'] ?? ''}'.split('/').last;
    final title = (f['doc_title'] as String?)?.isNotEmpty == true
        ? f['doc_title'] as String
        : name;
    return ListTile(
      key: ValueKey('recent-${f['id']}'),
      dense: true,
      visualDensity: VisualDensity.compact,
      leading: Icon(docCategoryIcon('${f['category'] ?? 'other'}'), size: 20),
      title: Text(title, maxLines: 1, overflow: TextOverflow.ellipsis),
      subtitle: Text(
        [
          if ((f['doc_code'] ?? '') != '') '${f['doc_code']}',
          if (f['version_no'] != null)
            'نسخهٔ {0}'.trArgs([faDigits(f['version_no'])]),
          relTime(_i(f['updated_at'])),
        ].join(' · '),
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      onTap: () => _run(() => previewFile(context, f)),
      trailing: IconButton(
        tooltip: 'نمایش در پوشه'.tr,
        icon: const Icon(Icons.folder_open_outlined, size: 20),
        onPressed: f['id'] == null
            ? null
            : () => _reveal('${f['id']}', f['path'] as String?),
      ),
    );
  }

  Widget _workspaceBanner() => Material(
    color: Theme.of(context).colorScheme.tertiaryContainer,
    child: ListTile(
      key: const ValueKey('workspace-banner'),
      dense: true,
      leading: const Icon(Icons.smart_toy_outlined),
      title: Text(
        '{0}: فایل‌های کمکی AI (اسکریپت، داده، لاگ)؛ جزو اسناد رسمی نیستند.'
            .trArgs([docRules?['workspace'] ?? 'فضای کار AI'.tr]),
      ),
      trailing: IconButton(
        tooltip: 'بازگشت به اسناد'.tr,
        icon: const Icon(Icons.close),
        onPressed: () => _setWorkspace(false),
      ),
    ),
  );

  bool _inWorkspace(String path) {
    final w = '${docRules?['workspace'] ?? '_workspace'}'.trim();
    return w.isNotEmpty && (path == w || path.startsWith('$w/'));
  }

  /// Open the folder holding [id] (path view) and highlight its row for a moment.
  Future<void> _reveal(String id, String? path) async {
    if (path == null || path.isEmpty) {
      try {
        path =
            (await api.tool('file_history', {'file_id': id}))['path']
                as String?;
      } catch (_) {}
    }
    if (!mounted) return;
    final segs = (path ?? '').split('/').where((x) => x.isNotEmpty).toList();
    if (segs.isNotEmpty) segs.removeLast();
    highlightTimer?.cancel();
    setState(() {
      section = 'all';
      letterView = '';
      search.clear();
      pinnedOnly = false;
      workspaceRole = '';
      workspaceView = path != null && _inWorkspace(path);
      view = 'path';
      viewLoaded = true;
      folder = segs;
      limit = 500;
      highlightId = id;
      _scrolledToHighlight = false;
    });
    _reload();
    highlightTimer = Timer(const Duration(seconds: 6), () {
      if (mounted) setState(() => highlightId = null);
    });
  }

  bool _isHighlighted(Map<String, dynamic> f) =>
      highlightId != null &&
      (f['id'] == highlightId ||
          docParts(f).any((p) => p['id'] == highlightId));

  void _scrollToHighlight(int index) {
    _scrolledToHighlight = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || !scroll.hasClients) return;
      final pos = scroll.position;
      scroll.jumpTo((index * 72.0).clamp(0.0, pos.maxScrollExtent));
      WidgetsBinding.instance.addPostFrameCallback((_) {
        final ctx = highlightKey.currentContext;
        if (ctx != null && ctx.mounted) {
          Scrollable.ensureVisible(
            ctx,
            alignment: 0.3,
            duration: const Duration(milliseconds: 300),
          );
        }
      });
    });
  }

  /// Snackbar after an upload: where the file landed, with «نمایش» opening its folder and highlighting it.
  void showUploadLanding(
    Map<String, dynamic> r, {
    int count = 1,
    Set<String> duplicatePaths = const {},
  }) {
    final l = uploadLanding(r);
    final plain =
        r['duplicate_of'] == null &&
        r['merged_into'] == null &&
        r['routed_to'] == null;
    var text = plain && duplicatePaths.isNotEmpty
        ? 'فایل ذخیره شد؛ محتوای یکسان در این مسیرها هم وجود دارد: {0}'.trArgs([
            duplicatePaths.join(', '),
          ])
        : l.text;
    if (count > 1) {
      text = '{0} فایل آپلود شد. آخرین: {1}'.trArgs([faDigits(count), text]);
    }
    final id = l.id;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        key: const ValueKey('upload-landing'),
        duration: const Duration(seconds: 8),
        content: Text(text),
        action: id == null
            ? null
            : SnackBarAction(
                label: 'نمایش'.tr,
                onPressed: () {
                  if (mounted) _reveal(id, l.path);
                },
              ),
      ),
    );
  }

  String _emptyText() => switch (section) {
    'letters_open' =>
      'نامهٔ بازی نیست. نامهٔ وارده تا وقتی «بسته» نشود باز می‌ماند.'.tr,
    'comments' => 'کامنت بازی نیست.'.tr,
    'cat:uncategorized' => 'همهٔ فایل‌ها دسته‌بندی شده‌اند.'.tr,
    'all' =>
      'فایلی نیست. هر بار که فایل عوض شود نسخهٔ قبلی نگه داشته می‌شود.'.tr,
    _ => 'در این دسته فایلی نیست.'.tr,
  };

  Widget _fileTile(Map<String, dynamic> f) {
    final cat = f['category'] as String? ?? 'other';
    final isLetter = cat == 'letter';
    final planned =
        f['planned_only'] == true || (_i(f['version_no']) ?? 0) == 0;
    final catLabel = f['uncategorized'] == true
        ? 'دسته‌بندی‌نشده'.tr
        : (docCategories[cat] ?? cat);
    final name = (f['path'] as String).split('/').last;
    final title = (f['doc_title'] as String?)?.isNotEmpty == true
        ? f['doc_title'] as String
        : name;
    final open = _i(f['open_comments']) ?? 0;
    final line1 = isLetter
        ? [
            if (f['direction'] != null)
              letterDirections[f['direction']] ?? f['direction'],
            f['doc_code'],
            if ((f['party'] ?? '') != '')
              (f['direction'] == 'out' ? 'به: '.tr : 'از: '.tr) +
                  (f['party'] as String),
            if (f['doc_date'] != null) jDate(_i(f['doc_date'])),
            if (f['letter_state'] == 'open')
              'باز{0}'.trArgs([
                f['reply_due'] != null
                    ? ' · مهلت پاسخ {0}'.trArgs([jDate(_i(f['reply_due']))])
                    : '',
              ])
            else if (f['letter_state'] == 'closed')
              'بسته'.tr,
          ]
        : [
            f['doc_code'],
            docStatuses[f['doc_status']] ?? f['doc_status'],
            if ((f['client_doc_code'] ?? '') != '')
              'کارفرما: {0}'.trArgs([f['client_doc_code']]),
          ];
    final l1 = line1.whereType<String>().where((x) => x.isNotEmpty).join(' · ');
    final overdue =
        isLetter &&
        f['letter_state'] == 'open' &&
        (_i(f['reply_due']) ?? 1 << 62) < DateTime.now().millisecondsSinceEpoch;
    final id = '${f['id']}';
    final expandable = !planned && docHasParts(f);
    final isOpen = expandable && expanded.contains(id);
    final tile = ListTile(
      leading: Icon(
        planned
            ? Icons.event_note
            : (f['locked_by'] != null ? Icons.lock : docCategoryIcon(cat)),
        color: overdue
            ? Colors.red
            : (isLetter && f['letter_state'] == 'open' ? Colors.orange : null),
      ),
      title: Text(title, maxLines: 2, overflow: TextOverflow.ellipsis),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            [
              if (l1.isNotEmpty) l1,
              if (f['search_source'] is Map)
                'تطابق متن · نسخه {0}: {1}'.trArgs([
                  (f['search_source'] as Map)['version'],
                  (f['search_source'] as Map)['snippet'] ?? '',
                ]),
              planned
                  ? '{0} · برنامه‌ریزی‌شده در MDL، هنوز فایلی ندارد'.trArgs([
                      catLabel,
                    ])
                  : ('{0} · {1} · نسخهٔ {2} · {3} · {4}'
                            '{5}')
                        .trArgs([
                          catLabel,
                          f['path'],
                          faDigits(f['version_no']),
                          fileSize(_i(f['size']) ?? 0),
                          relTime(_i(f['updated_at'])),
                          f['locked_by'] != null
                              ? ' · قفل: {0}'.trArgs([f['locked_by']])
                              : '',
                        ]),
            ].join('\n'),
          ),
          if (!isLetter) DocBadges(f, expanded: expandable ? isOpen : null),
        ],
      ),
      isThreeLine: l1.isNotEmpty,
      onTap: () => expandable
          ? setState(() => isOpen ? expanded.remove(id) : expanded.add(id))
          : !planned
          ? _run(() => previewFile(context, f))
          : showDocumentDetail(context, f['id'] as String),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (open > 0)
            Tooltip(
              message: 'کامنت باز'.tr,
              child: Badge(
                label: Text(faDigits(open)),
                child: const Icon(Icons.chat_bubble_outline),
              ),
            ),
          PopupMenuButton<String>(
            onSelected: (v) => _run(() => _fileAction(v, f)),
            itemBuilder: (_) => [
              PopupMenuItem(
                value: 'pin',
                child: Text(
                  f['pinned'] == true || f['pinned'] == 1
                      ? 'برداشتن سنجاق'.tr
                      : 'سنجاق کردن'.tr,
                ),
              ),
              PopupMenuItem(
                value: 'workspace',
                child: Text(
                  f['workspace_role'] == 'working_draft'
                      ? 'انتقال به اسناد رسمی'.tr
                      : 'انتقال به فضای موقت'.tr,
                ),
              ),
              PopupMenuItem(value: 'info', child: Text('دسته و مشخصات'.tr)),
              if (isLetter)
                PopupMenuItem(
                  value: 'toggle_letter',
                  child: Text(
                    f['letter_state'] == 'open'
                        ? 'بستن نامه (پاسخ داده شد)'.tr
                        : 'باز کردن نامه'.tr,
                  ),
                ),
              PopupMenuItem(
                value: 'detail',
                child: Text('تاریخچه، ریویژن‌ها و کامنت‌ها'.tr),
              ),
              PopupMenuItem(value: 'qa', child: Text('کنترل کیفیت سند'.tr)),
              PopupMenuItem(value: 'issue', child: Text('درخواست صدور'.tr)),
              PopupMenuItem(
                value: 'issues',
                child: Text('وضعیت صدور این فایل'.tr),
              ),
              PopupMenuItem(
                value: 'ocr',
                child: Text('خواندن متن صفحه اول (OCR)'.tr),
              ),
              PopupMenuItem(
                value: 'preview',
                child: Text('پیش‌نمایش آنلاین'.tr),
              ),
              PopupMenuItem(value: 'view', child: Text('مشاهده (متن)'.tr)),
              PopupMenuItem(value: 'download', child: Text('دانلود'.tr)),
              PopupMenuItem(
                value: 'move',
                child: Text('انتقال به مسیر دیگر'.tr),
              ),
              PopupMenuItem(
                value: 'versions',
                child: Text('نسخه‌ها و بازیابی'.tr),
              ),
              PopupMenuItem(
                value: f['locked_by'] != null ? 'unlock' : 'lock',
                child: Text(
                  f['locked_by'] != null ? 'باز کردن قفل'.tr : 'قفل'.tr,
                ),
              ),
              PopupMenuItem(value: 'delete', child: Text('حذف'.tr)),
            ],
          ),
        ],
      ),
    );
    if (!isOpen) return tile;
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        tile,
        DocPartsList(f, key: ValueKey('parts-$id')),
      ],
    );
  }

  Widget _commentTile(Map<String, dynamic> c) {
    final resolved = c['status'] == 'resolved';
    final doc = [
      c['doc_code'],
      c['doc_title'] ?? (c['path'] as String).split('/').last,
    ].whereType<String>().where((x) => x.isNotEmpty).join(' — ');
    return CheckboxListTile(
      value: resolved,
      controlAffinity: ListTileControlAffinity.leading,
      title: Text(
        c['body'] as String,
        maxLines: 4,
        overflow: TextOverflow.ellipsis,
      ),
      subtitle: Text(
        ('{0}\n{1} · نسخهٔ {2}'
                '{3} · {4}')
            .trArgs([
              doc,
              c['author'] ?? '',
              faDigits(c['version_no']),
              (c['revision'] ?? '') != '' ? ' · Rev ${c['revision']}' : '',
              jDate(_i(c['created_at']), time: true),
            ]),
      ),
      isThreeLine: true,
      secondary: IconButton(
        tooltip: 'باز کردن مدرک'.tr,
        icon: const Icon(Icons.open_in_new),
        onPressed: () => showDocumentDetail(
          context,
          c['file_id'] as String,
        ).then((_) => _reload()),
      ),
      onChanged: (v) => _run(() async {
        await api.tool('set_document_comment_status', {
          'comment_id': c['id'],
          'status': v == true ? 'resolved' : 'open',
        });
      }),
    );
  }

  Future<void> _upload() async {
    final files = await FilePicker.pickFiles();
    if (files.isEmpty || !mounted) return;
    final opts = await _uploadOptions(files.length);
    if (opts == null) return;
    var path = opts.folder.trim();
    if (path.isNotEmpty && !path.endsWith('/')) path += '/';
    final failed = <String>[];
    Map<String, dynamic>? lastUploaded;
    final duplicatePaths = <String>{};
    setState(() => upTotal = files.length);
    for (var i = 0; i < files.length; i++) {
      final f = files[i];
      setState(() {
        upIndex = i + 1;
        upName = f.name;
        upFraction = 0;
      });
      try {
        final bytes = await f.readAsBytes();
        final r = await api.uploadProjectFile(
          widget.p.id,
          '$path${f.name}',
          bytes,
          f.name,
          onProgress: (x) => mounted ? setState(() => upFraction = x) : null,
        );
        lastUploaded = r;
        for (final duplicate
            in (r['duplicate_content'] as List? ?? []).whereType<Map>()) {
          duplicatePaths.add('${duplicate['path']}');
        }
        if (opts.category != null && r['file_id'] != null) {
          await api.tool('set_file_info', {
            'file_id': r['file_id'],
            'category': opts.category,
            if (opts.category == 'letter' && opts.direction != null)
              'direction': opts.direction,
          });
        }
      } catch (e) {
        failed.add('${f.name}: $e');
      }
    }
    if (mounted) {
      setState(() => upName = null);
      final uploaded = lastUploaded;
      if (uploaded != null) {
        showUploadLanding(
          uploaded,
          count: files.length - failed.length,
          duplicatePaths: duplicatePaths,
        );
      }
    }
    if (failed.isNotEmpty && mounted) {
      toast(context, 'آپلود نشد: {0}'.trArgs([failed.join(' | ')]));
    }
  }

  Future<({String folder, String? category, String? direction})?>
  _uploadOptions(int n) async {
    final folder = TextEditingController();
    String? category =
        section.startsWith('cat:') && section != 'cat:uncategorized'
        ? section.substring(4)
        : null;
    String? direction = category == 'letter' ? 'in' : null;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, set) => AlertDialog(
          title: Text('آپلود {0} فایل'.trArgs([faDigits(n)])),
          content: SizedBox(
            width: 420,
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                TextField(
                  controller: folder,
                  decoration: InputDecoration(
                    labelText: 'پوشه در پروژه (اختیاری)'.tr,
                    hintText: 'مثلاً letters/'.tr,
                  ),
                ),
                DropdownButtonFormField<String?>(
                  initialValue: category,
                  decoration: InputDecoration(labelText: 'دسته'.tr),
                  items: [
                    DropdownMenuItem(
                      value: null,
                      child: Text('خودکار (از روی نام فایل)'.tr),
                    ),
                    for (final e in docCategories.entries)
                      if (e.key != 'other')
                        DropdownMenuItem(value: e.key, child: Text(e.value)),
                  ],
                  onChanged: (v) => set(() {
                    category = v;
                    direction = v == 'letter' ? (direction ?? 'in') : null;
                  }),
                ),
                if (category == 'letter')
                  DropdownButtonFormField<String>(
                    initialValue: direction,
                    decoration: InputDecoration(labelText: 'نوع نامه'.tr),
                    items: [
                      for (final e in letterDirections.entries)
                        DropdownMenuItem(value: e.key, child: Text(e.value)),
                    ],
                    onChanged: (v) => set(() => direction = v),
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
              child: Text('آپلود'.tr),
            ),
          ],
        ),
      ),
    );
    return ok == true
        ? (folder: folder.text, category: category, direction: direction)
        : null;
  }

  Future<void> _fileAction(String v, Map<String, dynamic> f) async {
    final ref = {'file_id': f['id']};
    final path = f['path'] as String;
    switch (v) {
      case 'qa':
        await Navigator.push(
          context,
          MaterialPageRoute(
            builder: (_) => DocumentQaPage(
              fileId: f['id'] as String,
              projectId: widget.p.id,
            ),
          ),
        );
      case 'pin':
        await api.tool('set_file_presentation', {
          ...ref,
          'pinned': !(f['pinned'] == true || f['pinned'] == 1),
        });
      case 'workspace':
        await api.tool('set_file_presentation', {
          ...ref,
          'workspace_role': f['workspace_role'] == 'working_draft'
              ? 'official'
              : 'working_draft',
        });
      case 'issue':
        await requestIssue(
          context,
          projectId: widget.p.id,
          fileId: f['id'] as String,
        );
      case 'issues':
        await Navigator.push(
          context,
          MaterialPageRoute(
            builder: (_) => IssuesPage(
              projectId: widget.p.id,
              fileId: f['id'] as String,
              canDecide: context.read<AppState>().canManageProject(widget.p.id),
            ),
          ),
        );
      case 'ocr':
        final lang = await promptText(
          context,
          'زبان OCR: eng یا fas یا fas+eng'.tr,
          initial: 'fas+eng',
        );
        if (lang != null) {
          await api.tool('ocr_document', {
            'file_id': f['id'],
            'language': lang,
          });
        }
      case 'preview':
        await previewFile(context, f);
      case 'info':
        await editFileInfo(context, f);
      case 'toggle_letter':
        await api.tool('set_file_info', {
          ...ref,
          'letter_state': f['letter_state'] == 'open' ? 'closed' : 'open',
        });
      case 'detail':
        await showDocumentDetail(context, f['id'] as String);
      case 'view':
        final r = await api.tool('read_file', ref);
        if (!mounted) return;
        await showDialog(
          context: context,
          builder: (_) => AlertDialog(
            title: Text(path, textDirection: TextDirection.ltr),
            content: SizedBox(
              width: 700,
              child: SingleChildScrollView(
                child: SelectableText(
                  (r['content'] ?? r['note'] ?? '') as String,
                ),
              ),
            ),
          ),
        );
      case 'download':
        final bytes = await api.download('/api/files/${f['id']}/download');
        final where = await saveBytes(bytes, path.split('/').last);
        if (mounted && !kIsWeb) toast(context, 'ذخیره شد: {0}'.trArgs([where]));
      case 'versions':
        final r = await api.tool('file_history', ref);
        if (!mounted) return;
        final versions = (r['versions'] as List).cast<Map<String, dynamic>>();
        final pick = await showDialog<int>(
          context: context,
          builder: (ctx) => SimpleDialog(
            title: Text('بازیابی کدام نسخه؟'.tr),
            children: [
              for (final ver in versions)
                SimpleDialogOption(
                  onPressed: () =>
                      Navigator.pop(ctx, (ver['version'] as num).toInt()),
                  child: Text(
                    ('نسخهٔ {0} · {1} · '
                            '{2}{3}')
                        .trArgs([
                          faDigits(ver['version']),
                          ver['author'],
                          jDate((ver['created_at'] as num).toInt(), time: true),
                          ver['message'] == null ? '' : ' — ${ver['message']}',
                        ]),
                  ),
                ),
            ],
          ),
        );
        if (pick != null && pick != _i(f['version_no'])) {
          await api.tool('restore_file', {...ref, 'version': pick});
        }
      case 'move':
        final to = await promptText(
          context,
          'مسیر جدید فایل در پروژه'.tr,
          initial: path,
          ok: 'انتقال'.tr,
        );
        if (to != null && to.trim().isNotEmpty && to.trim() != path) {
          await api.tool('move_file', {...ref, 'new_path': to.trim()});
        }
      case 'lock':
        await api.tool('lock_file', ref);
      case 'unlock':
        await api.tool('unlock_file', ref);
      case 'delete':
        if (await confirm(context, 'فایل {0} حذف شود؟'.trArgs([path]))) {
          await api.tool('delete_file', ref);
        }
    }
  }
}

/// Where an uploaded file landed, from the 2.1 upload answer (every field optional).
({String text, String? id, String? path}) uploadLanding(
  Map<String, dynamic> r,
) {
  String? idOf(Object? v) =>
      v is Map ? (v['id'] ?? v['file_id'])?.toString() : v?.toString();
  String? pathOf(Object? v) => v is Map ? v['path'] as String? : null;
  final reason = (r['reason'] ?? '') != '' ? ' (${r['reason']})' : '';
  final dup = r['duplicate_of'];
  if (dup != null && dup != false) {
    final where = pathOf(dup);
    return (
      text: where == null
          ? 'این فایل قبلاً وجود داشت'.tr
          : 'این فایل قبلاً وجود داشت: {0}'.trArgs([where]),
      id: idOf(dup),
      path: where,
    );
  }
  final merged = r['merged_into'];
  if (merged != null && merged != false) {
    final uuid = RegExp(r'^[0-9a-fA-F-]{32,36}$');
    final code = merged is Map
        ? (merged['doc_code'] ?? r['doc_code'] ?? '')
        : (merged is String && !uuid.hasMatch(merged)
              ? merged
              : (r['doc_code'] ?? ''));
    final id = merged is Map || (merged is String && uuid.hasMatch(merged))
        ? idOf(merged)
        : r['file_id']?.toString();
    return (
      text: 'نسخهٔ جدید سند {0} شد'.trArgs([code]) + reason,
      id: id,
      path: pathOf(merged),
    );
  }
  final routed = r['routed_to'];
  if (routed != null && routed != false && '$routed'.isNotEmpty) {
    final where = routed is Map ? '${routed['path'] ?? ''}' : '$routed';
    return (
      text: 'فایل در «{0}» قرار گرفت'.trArgs([where]) + reason,
      id: (routed is Map ? idOf(routed) : null) ?? r['file_id']?.toString(),
      // a folder answer: the exact path comes from file_history when «نمایش» is pressed
      path: where.split('/').last.contains('.') ? where : null,
    );
  }
  return (
    text: 'فایل ذخیره شد: {0}'.trArgs([r['path'] ?? r['file_id']]),
    id: r['file_id']?.toString(),
    path: r['path'] as String?,
  );
}

/// Edit category and register fields of a file (document or letter). Returns true when saved.
Future<bool> editFileInfo(BuildContext context, Map<String, dynamic> f) async {
  final api = context.read<Api>();
  var category = (f['category'] as String?) ?? 'other';
  var status = (f['doc_status'] as String?) ?? 'draft';
  String? direction = f['direction'] as String?;
  var letterState = (f['letter_state'] as String?) ?? '';
  var lang =
      (f.containsKey('doc_lang_set') ? f['doc_lang_set'] : f['doc_lang'])
          as String? ??
      '';
  int? docDate = _i(f['doc_date']),
      replyDue = _i(f['reply_due']),
      plannedAt = _i(f['planned_at']);
  final code = TextEditingController(text: f['doc_code'] as String?);
  final client = TextEditingController(text: f['client_doc_code'] as String?);
  final title = TextEditingController(text: f['doc_title'] as String?);
  final rev = TextEditingController(text: f['revision'] as String?);
  final party = TextEditingController(text: f['party'] as String?);
  final discipline = TextEditingController(text: f['discipline'] as String?);
  final transmittal = TextEditingController();
  final note = TextEditingController();
  Future<int?> pickDate(BuildContext ctx, int? cur) async {
    final d = await showDatePicker(
      context: ctx,
      firstDate: DateTime(2000),
      lastDate: DateTime(2100),
      initialDate: cur == null
          ? DateTime.now()
          : DateTime.fromMillisecondsSinceEpoch(cur),
    );
    return d?.millisecondsSinceEpoch ?? cur;
  }

  Widget dateField(
    BuildContext ctx,
    String label,
    int? v,
    void Function(int?) on,
  ) => ListTile(
    contentPadding: EdgeInsets.zero,
    dense: true,
    leading: const Icon(Icons.event),
    title: Text(label),
    subtitle: Text(v == null ? '—' : jDate(v)),
    trailing: v == null
        ? null
        : IconButton(icon: const Icon(Icons.clear), onPressed: () => on(null)),
    onTap: () async => on(await pickDate(ctx, v)),
  );

  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) {
        final isLetter = category == 'letter';
        return AlertDialog(
          title: Text('دسته و مشخصات فایل'.tr),
          content: SizedBox(
            width: 480,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    f['path'] as String,
                    textDirection: TextDirection.ltr,
                    style: Theme.of(ctx).textTheme.bodySmall,
                  ),
                  DropdownButtonFormField<String>(
                    initialValue: docCategories.containsKey(category)
                        ? category
                        : 'other',
                    decoration: InputDecoration(labelText: 'دسته'.tr),
                    items: [
                      for (final e in docCategories.entries)
                        DropdownMenuItem(value: e.key, child: Text(e.value)),
                    ],
                    onChanged: (v) => set(() => category = v ?? category),
                  ),
                  TextField(
                    controller: title,
                    decoration: InputDecoration(
                      labelText: isLetter ? 'موضوع نامه'.tr : 'عنوان'.tr,
                    ),
                  ),
                  DropdownButtonFormField<String>(
                    initialValue: const ['', 'fa', 'en'].contains(lang)
                        ? lang
                        : '',
                    decoration: InputDecoration(
                      labelText:
                          'زبان سند (نام امضاکنندگان به همین زبان نوشته می‌شود)'
                              .tr,
                    ),
                    items: [
                      DropdownMenuItem(
                        value: '',
                        child: Text('خودکار (از روی عنوان)'.tr),
                      ),
                      DropdownMenuItem(value: 'fa', child: Text('فارسی'.tr)),
                      DropdownMenuItem(value: 'en', child: Text('انگلیسی'.tr)),
                    ],
                    onChanged: (v) => set(() => lang = v ?? ''),
                  ),
                  TextField(
                    controller: code,
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(
                      labelText: isLetter
                          ? 'شمارهٔ نامه'.tr
                          : 'کد داخلی (یکتا در پروژه)'.tr,
                    ),
                  ),
                  if (isLetter) ...[
                    DropdownButtonFormField<String?>(
                      initialValue: direction,
                      decoration: InputDecoration(labelText: 'نوع'.tr),
                      items: [
                        const DropdownMenuItem(value: null, child: Text('—')),
                        for (final e in letterDirections.entries)
                          DropdownMenuItem(value: e.key, child: Text(e.value)),
                      ],
                      onChanged: (v) => set(() => direction = v),
                    ),
                    TextField(
                      controller: party,
                      decoration: InputDecoration(
                        labelText: direction == 'out'
                            ? 'گیرنده'.tr
                            : 'فرستنده / طرف نامه'.tr,
                      ),
                    ),
                    dateField(
                      ctx,
                      'تاریخ نامه'.tr,
                      docDate,
                      (v) => set(() => docDate = v),
                    ),
                    DropdownButtonFormField<String>(
                      initialValue: letterState,
                      decoration: InputDecoration(labelText: 'وضعیت'.tr),
                      items: [
                        DropdownMenuItem(value: '', child: Text('—')),
                        DropdownMenuItem(
                          value: 'open',
                          child: Text('باز (نیاز به اقدام/پاسخ)'.tr),
                        ),
                        DropdownMenuItem(
                          value: 'closed',
                          child: Text('بسته'.tr),
                        ),
                      ],
                      onChanged: (v) => set(() => letterState = v ?? ''),
                    ),
                    dateField(
                      ctx,
                      'مهلت پاسخ'.tr,
                      replyDue,
                      (v) => set(() => replyDue = v),
                    ),
                  ] else ...[
                    TextField(
                      controller: client,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(labelText: 'کد کارفرما'.tr),
                    ),
                    TextField(
                      controller: discipline,
                      decoration: InputDecoration(
                        labelText: 'دیسیپلین (برق، سیویل، …)'.tr,
                      ),
                    ),
                    TextField(
                      controller: rev,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(
                        labelText: 'ریویژن نسخهٔ {0} (مثلاً 00، 01)'.trArgs([
                          faDigits(f['version_no']),
                        ]),
                      ),
                    ),
                    DropdownButtonFormField<String>(
                      initialValue: docStatuses.containsKey(status)
                          ? status
                          : 'draft',
                      decoration: InputDecoration(labelText: 'وضعیت'.tr),
                      items: [
                        for (final e in docStatuses.entries)
                          DropdownMenuItem(value: e.key, child: Text(e.value)),
                      ],
                      onChanged: (v) => set(() => status = v ?? status),
                    ),
                    dateField(
                      ctx,
                      'تاریخ برنامه‌ای ارسال (MDL)'.tr,
                      contractDay(plannedAt),
                      (v) => set(() => plannedAt = v),
                    ),
                    TextField(
                      controller: transmittal,
                      textDirection: TextDirection.ltr,
                      decoration: InputDecoration(
                        labelText:
                            'شمارهٔ ترنسمیتال / نامهٔ ارسال (اگر ارسال شد)'.tr,
                      ),
                    ),
                  ],
                  TextField(
                    controller: note,
                    decoration: InputDecoration(
                      labelText: 'یادداشت برای تاریخچه (اختیاری)'.tr,
                    ),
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
        );
      },
    ),
  );
  if (ok != true) return false;
  final isLetter = category == 'letter';
  final args = <String, dynamic>{
    'file_id': f['id'],
    'category': category,
    'doc_code': code.text.trim(),
    'doc_title': title.text.trim(),
    'doc_lang': lang,
    if (isLetter) ...{
      'direction': direction,
      'party': party.text.trim(),
      'doc_date': docDate,
      'letter_state': letterState,
      'reply_due': replyDue,
    } else ...{
      'client_doc_code': client.text.trim(),
      'discipline': discipline.text.trim(),
      'revision': rev.text.trim(),
      'doc_status': status,
      'planned_at': plannedAt,
      if (transmittal.text.trim().isNotEmpty)
        'transmittal': transmittal.text.trim(),
    },
    if (note.text.trim().isNotEmpty) 'note': note.text.trim(),
  };
  final r = await api.tool('set_file_info', args);
  final w = r['warnings'];
  if (w is List && w.isNotEmpty && context.mounted) {
    toast(context, w.join(' | '));
  }
  return true;
}

/// Full record of one document/letter: register fields, timeline (MDR), versions with revisions, comments.
Future<void> showDocumentDetail(BuildContext context, String fileId) async {
  final api = context.read<Api>();
  Map<String, dynamic> r;
  try {
    r = await api.tool('get_document', {'file_id': fileId});
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return;
  }
  if (!context.mounted) return;
  final comment = TextEditingController();
  await showDialog(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) {
        final f = (r['file'] as Map).cast<String, dynamic>();
        final versions = ((r['versions'] ?? []) as List)
            .cast<Map<String, dynamic>>();
        final comments = ((r['comments'] ?? []) as List)
            .cast<Map<String, dynamic>>();
        final events = ((r['events'] ?? []) as List)
            .cast<Map<String, dynamic>>();
        final links = ((r['links'] ?? {}) as Map).cast<String, dynamic>();
        final dependsOn = ((links['depends_on'] ?? []) as List)
            .cast<Map<String, dynamic>>();
        final dependents = ((links['dependents'] ?? []) as List)
            .cast<Map<String, dynamic>>();
        final usage = ((r['usage'] ?? {}) as Map).cast<String, dynamic>();
        final usageRows = ((usage['records'] ?? []) as List)
            .cast<Map<String, dynamic>>();
        final draft = (f['reply_draft'] ?? '') as String;
        final signers = ((r['signers'] ?? {}) as Map).cast<String, dynamic>();
        final signerLabels = ((r['signer_labels'] ?? {}) as Map)
            .cast<String, dynamic>();
        Future<void> reload() async {
          r = await api.tool('get_document', {'file_id': fileId});
          set(() {});
        }

        final tt = Theme.of(ctx).textTheme;
        final isLetter = f['category'] == 'letter';
        final facts = <(String, String?)>[
          ('دسته'.tr, docCategories[f['category']] ?? f['category'] as String?),
          (isLetter ? 'شماره'.tr : 'کد داخلی'.tr, f['doc_code'] as String?),
          if (!isLetter) ('کد کارفرما'.tr, f['client_doc_code'] as String?),
          if (!isLetter) ('دیسیپلین'.tr, f['discipline'] as String?),
          if (!isLetter) ('ریویژن'.tr, f['revision'] as String?),
          if (!isLetter)
            (
              'وضعیت'.tr,
              docStatuses[f['doc_status']] ?? f['doc_status'] as String?,
            ),
          if (!isLetter && f['planned_at'] != null)
            ('برنامهٔ ارسال'.tr, jDate(contractDay(f['planned_at']))),
          if (isLetter)
            (
              'نوع'.tr,
              letterDirections[f['direction']] ?? f['direction'] as String?,
            ),
          if (isLetter) ('طرف نامه'.tr, f['party'] as String?),
          if (isLetter && f['doc_date'] != null)
            ('تاریخ'.tr, jDate(_i(f['doc_date']))),
          if (isLetter)
            (
              'وضعیت'.tr,
              f['letter_state'] == 'open'
                  ? 'باز'.tr
                  : (f['letter_state'] == 'closed' ? 'بسته'.tr : null),
            ),
          if (isLetter && f['reply_due'] != null)
            ('مهلت پاسخ'.tr, jDate(_i(f['reply_due']))),
          (
            'فایل'.tr,
            '{0} · نسخهٔ {1}'.trArgs([f['path'], faDigits(f['version_no'])]),
          ),
        ];
        return AlertDialog(
          title: Text(
            (f['doc_title'] as String?)?.isNotEmpty == true
                ? f['doc_title'] as String
                : (f['path'] as String).split('/').last,
          ),
          content: SizedBox(
            width: 720,
            child: DefaultTabController(
              length: 4,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Wrap(
                    spacing: 6,
                    runSpacing: 4,
                    children: [
                      for (final (k, v) in facts)
                        if (v != null && v.isNotEmpty)
                          Chip(
                            visualDensity: VisualDensity.compact,
                            label: Text('$k: $v'),
                          ),
                      if (f['needs_review'] == true || f['needs_review'] == 1)
                        Chip(
                          visualDensity: VisualDensity.compact,
                          avatar: Icon(
                            Icons.sync_problem,
                            color: Colors.orange.shade800,
                            size: 18,
                          ),
                          label: Text(
                            'نیاز به بازنگری: {0}'.trArgs([
                              f['needs_review_reason'] ??
                                  'سند مبنا تغییر کرده'.tr,
                            ]),
                          ),
                        ),
                      for (final role in ['author', 'reviewer', 'approver'])
                        if (signers[role] != null)
                          Chip(
                            visualDensity: VisualDensity.compact,
                            avatar: const Icon(Icons.draw_outlined, size: 16),
                            label: Text(
                              '${signerLabels[role] ?? role}: ${signerText(signers[role] as Map<String, dynamic>)}',
                            ),
                          ),
                      if ((_i(usage['total']) ?? 0) > 0)
                        Chip(
                          visualDensity: VisualDensity.compact,
                          avatar: const Icon(Icons.token_outlined, size: 18),
                          label: Text(
                            'توکن: {0}'.trArgs([faDigits(usage['total'])]),
                          ),
                        ),
                    ],
                  ),
                  if (draft.isNotEmpty)
                    Card(
                      color: Colors.blue.withValues(alpha: 0.06),
                      child: ListTile(
                        leading: const Icon(Icons.drafts_outlined),
                        title: Text('پیش‌نویس پاسخ آماده است'.tr),
                        subtitle: Text(
                          draft,
                          maxLines: 3,
                          overflow: TextOverflow.ellipsis,
                        ),
                        trailing: FilledButton.tonal(
                          onPressed: () async {
                            if (await _approveDraft(ctx, fileId, draft)) {
                              await reload();
                            }
                          },
                          child: Text('بازبینی و تأیید'.tr),
                        ),
                      ),
                    ),
                  TabBar(
                    isScrollable: true,
                    tabAlignment: TabAlignment.start,
                    tabs: [
                      Tab(
                        text: 'تاریخچه ({0})'.trArgs([faDigits(events.length)]),
                      ),
                      Tab(
                        text: 'ریویژن‌ها ({0})'.trArgs([
                          faDigits(versions.length),
                        ]),
                      ),
                      Tab(
                        text: 'کامنت‌ها ({0} باز)'.trArgs([
                          faDigits(
                            comments.where((c) => c['status'] == 'open').length,
                          ),
                        ]),
                      ),
                      Tab(
                        text: 'وابستگی و توکن ({0})'.trArgs([
                          faDigits(dependsOn.length + dependents.length),
                        ]),
                      ),
                    ],
                  ),
                  SizedBox(
                    height: 380,
                    child: TabBarView(
                      children: [
                        events.isEmpty
                            ? EmptyHint('رویدادی ثبت نشده.'.tr)
                            : ListView(
                                children: [
                                  for (final e in events)
                                    docEventTile(ctx, e, showDoc: false),
                                ],
                              ),
                        ListView(
                          children: [
                            for (final v in versions)
                              ListTile(
                                dense: true,
                                leading: Text(
                                  'Rev ${v['revision'] ?? '—'}',
                                  textDirection: TextDirection.ltr,
                                ),
                                title: Text(
                                  'نسخهٔ {0} · {1} · {2}'.trArgs([
                                    faDigits(v['version_no']),
                                    v['author'] ?? '',
                                    fileSize(_i(v['size']) ?? 0),
                                  ]),
                                ),
                                subtitle: Text(
                                  '${jDate(_i(v['created_at']), time: true)}${v['message'] == null ? '' : ' — ${v['message']}'}',
                                ),
                              ),
                          ],
                        ),
                        ListView(
                          children: [
                            if (comments.isEmpty)
                              Padding(
                                padding: EdgeInsets.all(8),
                                child: Text('کامنتی نیست.'.tr),
                              ),
                            for (final c in comments)
                              CheckboxListTile(
                                dense: true,
                                value: c['status'] == 'resolved',
                                title: Text(c['body'] as String),
                                secondary: IconButton(
                                  icon: const Icon(Icons.reply),
                                  tooltip: 'پاسخ به کامنت'.tr,
                                  onPressed: () async {
                                    await showCommentReplies(
                                      ctx,
                                      Map<String, dynamic>.from(c as Map),
                                    );
                                    await reload();
                                  },
                                ),
                                subtitle: Text(
                                  '{0} · نسخهٔ {1} · {2}'.trArgs([
                                    c['author'] ?? '',
                                    faDigits(c['version_no']),
                                    jDate(_i(c['created_at']), time: true),
                                  ]),
                                ),
                                onChanged: (v) async {
                                  try {
                                    await api.tool(
                                      'set_document_comment_status',
                                      {
                                        'comment_id': c['id'],
                                        'status': v == true
                                            ? 'resolved'
                                            : 'open',
                                      },
                                    );
                                    await reload();
                                  } on ApiException catch (e) {
                                    if (ctx.mounted) toast(ctx, e.message);
                                  }
                                },
                              ),
                            TextField(
                              controller: comment,
                              maxLines: 3,
                              minLines: 1,
                              decoration: InputDecoration(
                                labelText: 'کامنت جدید'.tr,
                              ),
                            ),
                          ],
                        ),
                        ListView(
                          children: [
                            ListTile(
                              dense: true,
                              title: Text('این سند بر مبنای این مدارک است'.tr),
                              subtitle: Text(
                                'اگر یکی از آن‌ها نسخهٔ جدید بگیرد، این سند «نیاز به بازنگری» می‌شود.'
                                    .tr,
                              ),
                              trailing: TextButton.icon(
                                icon: const Icon(Icons.link),
                                label: Text('ویرایش'.tr),
                                onPressed: () async {
                                  if (await _editLinks(ctx, f, dependsOn)) {
                                    await reload();
                                  }
                                },
                              ),
                            ),
                            for (final d in dependsOn)
                              ListTile(
                                dense: true,
                                leading: const Icon(
                                  Icons.subdirectory_arrow_left,
                                ),
                                title: Text(
                                  [
                                    d['doc_code'],
                                    d['doc_title'] ??
                                        (d['path'] as String).split('/').last,
                                  ].whereType<String>().join(' — '),
                                ),
                                subtitle: Text('Rev ${d['revision'] ?? '—'}'),
                              ),
                            if (dependents.isNotEmpty) const Divider(),
                            if (dependents.isNotEmpty)
                              ListTile(
                                dense: true,
                                title: Text(
                                  'مدارکی که به این سند وابسته‌اند'.tr,
                                ),
                              ),
                            for (final d in dependents)
                              ListTile(
                                dense: true,
                                leading: Icon(
                                  d['needs_review'] == 1 ||
                                          d['needs_review'] == true
                                      ? Icons.sync_problem
                                      : Icons.subdirectory_arrow_right,
                                  color:
                                      d['needs_review'] == 1 ||
                                          d['needs_review'] == true
                                      ? Colors.orange.shade800
                                      : null,
                                ),
                                title: Text(
                                  [
                                    d['doc_code'],
                                    d['doc_title'] ??
                                        (d['path'] as String).split('/').last,
                                  ].whereType<String>().join(' — '),
                                ),
                              ),
                            const Divider(),
                            ListTile(
                              dense: true,
                              title: Text(
                                'توکن مصرفی برای این سند: {0}'.trArgs([
                                  faDigits(usage['total'] ?? 0),
                                ]),
                              ),
                            ),
                            for (final u in usageRows)
                              ListTile(
                                dense: true,
                                leading: const Icon(
                                  Icons.token_outlined,
                                  size: 18,
                                ),
                                title: Text(
                                  '${u['agent']}${u['model'] != null ? ' (${u['model']})' : ''} · ${u['tool'] ?? ''}',
                                ),
                                subtitle: Text(
                                  ('ورودی {0} · خروجی {1} · '
                                          '{2}')
                                      .trArgs([
                                        faDigits(u['input_tokens']),
                                        faDigits(u['output_tokens']),
                                        jDate(_i(u['created_at']), time: true),
                                      ]),
                                ),
                              ),
                          ],
                        ),
                      ],
                    ),
                  ),
                  Text(
                    'همهٔ تغییرات (نسخه، ریویژن، وضعیت، ارسال، کامنت) با نام انجام‌دهنده و زمان ثبت می‌شود.'
                        .tr,
                    style: tt.bodySmall,
                  ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: () async {
                if (await editDocumentSigners(ctx, fileId)) await reload();
              },
              child: Text('امضاکنندگان'.tr),
            ),
            TextButton(
              onPressed: () async {
                final pid = '${f['project_id']}';
                final edit = ctx.read<AppState>().canEditProject(pid);
                await Navigator.push(ctx, MaterialPageRoute<void>(builder: (_) => DocRegisterPage(projectId: pid, fileId: fileId, canEdit: edit)));
                if (ctx.mounted) await reload();
              },
              child: Text('دفتر ویرایش‌ها'.tr),
            ),
            Builder(
              builder: (_) {
                final proj = ctx.read<AppState>().project(
                  f['project_id'] as String?,
                );
                if (proj == null || proj.type != 'engineering') {
                  return const SizedBox.shrink();
                }
                return TextButton(
                  onPressed: () async {
                    if (await publishDocuments(ctx, proj, fileIds: [fileId])) {
                      await reload();
                    }
                  },
                  child: Text('انتشار در درگاه'.tr),
                );
              },
            ),
            TextButton(
              onPressed: () async {
                if (await editFileInfo(ctx, f)) await reload();
              },
              child: Text('ویرایش مشخصات'.tr),
            ),
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: Text('بستن'.tr),
            ),
            FilledButton(
              onPressed: () async {
                if (comment.text.trim().isEmpty) return;
                try {
                  await api.tool('add_document_comment', {
                    'file_id': fileId,
                    'body': comment.text.trim(),
                  });
                  comment.clear();
                  await reload();
                } on ApiException catch (e) {
                  if (ctx.mounted) toast(ctx, e.message);
                }
              },
              child: Text('ثبت کامنت'.tr),
            ),
          ],
        );
      },
    ),
  );
}

/// One line of the MDR timeline.
Widget docEventTile(
  BuildContext context,
  Map<String, dynamic> e, {
  bool showDoc = true,
  VoidCallback? onTap,
}) {
  final ev = e['event'] as String;
  final icon = switch (ev) {
    'version' => Icons.upload_file,
    'revision' => Icons.tag,
    'status' => Icons.flag_outlined,
    'transmittal' => Icons.send_outlined,
    'comment' => Icons.chat_bubble_outline,
    'comment_resolved' => Icons.check_circle_outline,
    'comment_reopened' => Icons.replay,
    'planned' => Icons.event_note,
    'letter_state' => Icons.mark_email_read_outlined,
    _ => Icons.edit_note,
  };
  final change = switch (ev) {
    'version' => 'نسخهٔ {0} ({1})'.trArgs([
      faDigits(e['version_no']),
      docEventValue(ev, e['to_value']),
    ]),
    'comment' => '',
    'transmittal' => 'شماره {0}{1}'.trArgs([
      e['transmittal'] ?? '',
      e['to_value'] != null
          ? ' · وضعیت: {0}'.trArgs([docEventValue('status', e['to_value'])])
          : '',
    ]),
    'info' => '${e['to_value'] ?? ''}',
    'comment_resolved' || 'comment_reopened' || 'note' || 'linked' => '',
    _ =>
      '${docEventValue(ev, e['from_value'])} ← ${docEventValue(ev, e['to_value'])}',
  };
  final doc = showDoc
      ? [
          e['doc_code'],
          e['doc_title'] ?? (e['path'] as String?)?.split('/').last,
        ].whereType<String>().join(' — ')
      : '';
  final rev = (e['revision'] ?? '') != '' ? 'Rev ${e['revision']}' : '';
  return ListTile(
    dense: true,
    leading: Icon(icon),
    title: Text(
      [docEvents[ev] ?? ev, change].where((x) => x.isNotEmpty).join(': '),
    ),
    subtitle: Text(
      [
        if (doc.isNotEmpty) doc,
        if ((e['note'] ?? '') != '') '«${e['note']}»',
        [
          e['author'] ?? '',
          jDate(_i(e['created_at']), time: true),
          rev,
        ].where((x) => x.isNotEmpty).join(' · '),
      ].join('\n'),
    ),
    onTap: onTap,
  );
}

/// The AI's draft reply to an open incoming letter: edit, then approve → an outgoing letter; the incoming one is closed.
Future<bool> _approveDraft(
  BuildContext context,
  String fileId,
  String draft,
) async {
  final text = TextEditingController(text: draft);
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text('پیش‌نویس پاسخ'.tr),
      content: SizedBox(
        width: 640,
        child: TextField(
          controller: text,
          maxLines: 18,
          minLines: 8,
          decoration: const InputDecoration(border: OutlineInputBorder()),
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(ctx, false),
          child: Text('انصراف'.tr),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(ctx, true),
          child: Text('تأیید و ثبت نامهٔ صادره'.tr),
        ),
      ],
    ),
  );
  if (ok != true || !context.mounted) return false;
  try {
    final r = await context.read<Api>().tool('approve_reply_draft', {
      'file_id': fileId,
      'text': text.text,
    });
    if (context.mounted) toast(context, 'پاسخ ثبت شد: {0}'.trArgs([r['path']]));
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}

/// Choose the documents this one is based on (same project).
Future<bool> _editLinks(
  BuildContext context,
  Map<String, dynamic> f,
  List<Map<String, dynamic>> current,
) async {
  final api = context.read<Api>();
  Map<String, dynamic> mdl;
  try {
    mdl = await getMdlAll(api, {'project_id': f['project_id']});
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
  if (!context.mounted) return false;
  final docs = (mdl['documents'] as List)
      .cast<Map<String, dynamic>>()
      .where((d) => d['id'] != f['id'] && d['planned_only'] != true)
      .toList();
  final sel = {for (final d in current) d['id'] as String};
  final q = TextEditingController();
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) {
        final term = q.text.trim().toLowerCase();
        final shown = docs
            .where(
              (d) =>
                  term.isEmpty ||
                  [d['doc_code'], d['doc_title'], d['path']]
                      .whereType<String>()
                      .any((v) => v.toLowerCase().contains(term)),
            )
            .toList();
        return AlertDialog(
          title: Text('مدارک مبنا'.tr),
          content: SizedBox(
            width: 560,
            height: 460,
            child: Column(
              children: [
                TextField(
                  controller: q,
                  decoration: InputDecoration(
                    prefixIcon: Icon(Icons.search),
                    hintText: 'کد یا عنوان'.tr,
                  ),
                  onChanged: (_) => set(() {}),
                ),
                Expanded(
                  child: ListView(
                    children: [
                      for (final d in shown)
                        CheckboxListTile(
                          dense: true,
                          value: sel.contains(d['id']),
                          title: Text(
                            [
                              d['doc_code'],
                              d['doc_title'] ??
                                  (d['path'] as String).split('/').last,
                            ].whereType<String>().join(' — '),
                          ),
                          onChanged: (v) => set(
                            () => v == true
                                ? sel.add(d['id'] as String)
                                : sel.remove(d['id']),
                          ),
                        ),
                    ],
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
        );
      },
    ),
  );
  if (ok != true || !context.mounted) return false;
  try {
    await api.tool('set_document_dependencies', {
      'file_id': f['id'],
      'depends_on': sel.toList(),
    });
    return true;
  } on ApiException catch (e) {
    if (context.mounted) toast(context, e.message);
    return false;
  }
}
