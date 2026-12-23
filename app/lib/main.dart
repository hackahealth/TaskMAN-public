import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';
import 'package:receive_sharing_intent/receive_sharing_intent.dart';

import 'api.dart';
import 'capture.dart';
import 'db.dart';
import 'mobile/mobile_hooks.dart';
import 'quick_capture.dart';
import 'settings.dart';
import 'store.dart';
import 'sync.dart';
import 'ui/ai_page.dart';
import 'ui/attachment_hooks.dart';
import 'ui/call_notes_page.dart';
import 'ui/common.dart';
import 'ui/dashboard_page.dart';
import 'ui/deep_link.dart';
import 'ui/inbox_page.dart';
import 'ui/login_page.dart';
import 'ui/projects_page.dart';
import 'ui/search_page.dart';
import 'ui/settings_page.dart';
import 'ui/sync_conflicts_page.dart';
import 'ui/task_page.dart';
import 'ui/share_page.dart';
import 'ui/timer_widgets.dart';
import 'update.dart';
import 'ui/server_update_page.dart';
import 'l10n.dart';

final navigatorKey = GlobalKey<NavigatorState>();

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final settings = await Settings.load();
  settings.applyInterface();
  final db = await AppDb.open();
  if (AppDb.takeResetCursor()) settings.syncCursor = 0;
  AttachmentHooks.picker = pickAttachment;
  final state = AppState(db)..userName = settings.username ?? 'من'.tr;
  await state.load();
  final api = Api(settings);
  final sync = SyncService(db, api, settings, state)..start();
  Capture.init(state, settings, api, sync);
  runApp(
    MultiProvider(
      providers: [
        Provider.value(value: settings),
        Provider.value(value: api),
        ChangeNotifierProvider.value(value: state),
        ChangeNotifierProvider.value(value: sync),
      ],
      child: const TaskManApp(),
    ),
  );
}

class TaskManApp extends StatelessWidget {
  const TaskManApp({super.key});

  @override
  Widget build(BuildContext context) {
    const seed = Color(0xFF2E6B5E);
    return ValueListenableBuilder<int>(
      valueListenable: L10n.changes,
      builder: (context, rev, _) => MaterialApp(
      title: 'TaskMAN',
      navigatorKey: navigatorKey,
      debugShowCheckedModeBanner: false,
      locale: Locale(L10n.lang),
      supportedLocales: const [Locale('fa'), Locale('en')],
      localizationsDelegates: const [
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      theme: ThemeData(
        colorSchemeSeed: seed,
        useMaterial3: true,
        fontFamily: 'Vazirmatn',
      ),
      darkTheme: ThemeData(
        colorSchemeSeed: seed,
        brightness: Brightness.dark,
        useMaterial3: true,
        fontFamily: 'Vazirmatn',
      ),
      home: HomeShell(key: ValueKey('home-$rev')),
      // Quick-add home-screen widget (/quick-capture?mode=…) and deep links ({baseUrl}/app#/task/{id}, bots' «باز کن»).
      onGenerateRoute: (s) => quickCaptureRouteFor(s) ?? deepLinkRoute(s),
      ),
    );
  }
}

class HomeShell extends StatefulWidget {
  const HomeShell({super.key});
  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> with WidgetsBindingObserver {
  int index = 0;
  int pendingCalls = 0;
  StreamSubscription? _shareSub;
  static const _channel = MethodChannel('ir.tapik.taskman/intent');

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    if (Capture.supported) {
      _shareSub = ReceiveSharingIntent.instance.getMediaStream().listen(
        _onShared,
      );
      ReceiveSharingIntent.instance.getInitialMedia().then((items) {
        _onShared(items);
        ReceiveSharingIntent.instance.reset();
      });
      _channel.setMethodCallHandler((call) async {
        if (call.method == 'openCallNotes') _openCallNotes(latest: true);
      });
      _channel
          .invokeMethod<bool>('launchedFromCallNote')
          .then((v) {
            if (v == true) _openCallNotes(latest: true);
          })
          .catchError((_) {});
      _scan();
    }
    WidgetsBinding.instance.addPostFrameCallback((_) => _checkUpdate());
    // Android: home-screen widgets, reminder notifications (no-op elsewhere).
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => MobileHooks.attach(
        context.read<AppState>(),
        openTask: (id) => navigatorKey.currentState?.push(
          MaterialPageRoute(builder: (_) => TaskPage(taskId: id)),
        ),
        openCapture: (mode) => navigatorKey.currentState?.pushNamed(
          '$quickCaptureRoute?mode=$mode',
        ),
      ),
    );
  }

  Future<void> _checkUpdate() async {
    final api = context.read<Api>();
    final ctx = navigatorKey.currentContext;
    if (ctx == null) return;
    await AppUpdater.offer(ctx, api);
    // Admins: a newer server release on GitHub (notes + their choice to update).
    final ctx2 = navigatorKey.currentContext;
    if (ctx2 != null && ctx2.mounted) await ServerUpdateNotice.offer(ctx2, api);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _shareSub?.cancel();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState s) {
    if (s == AppLifecycleState.resumed) {
      _scan();
      MobileHooks.resumed();
      context.read<SyncService>().sync();
      _checkUpdate();
    }
  }

  Future<void> _scan() async {
    final cap = Capture.instance;
    if (cap == null) return;
    await cap.scan();
    final n = (await cap.pendingCalls()).length;
    if (mounted) setState(() => pendingCalls = n);
  }

  void _openCallNotes({bool latest = false}) {
    navigatorKey.currentState
        ?.push(
          MaterialPageRoute(builder: (_) => CallNotesPage(openLatest: latest)),
        )
        .then((_) => _scan());
  }

  void _onShared(List<SharedMediaFile> items) {
    if (items.isEmpty) return;
    navigatorKey.currentState?.push(
      MaterialPageRoute(builder: (_) => SharePage(items: items)),
    );
  }

  static List<(IconData, IconData, String)> get _dest => [
    (Icons.dashboard_outlined, Icons.dashboard, 'داشبورد'.tr),
    (Icons.folder_outlined, Icons.folder, 'پروژه‌ها'.tr),
    (Icons.inbox_outlined, Icons.inbox, 'ورودی'.tr),
    (Icons.search, Icons.search, 'جستجو'.tr),
    (Icons.smart_toy_outlined, Icons.smart_toy, 'هوش مصنوعی'.tr),
    (Icons.settings_outlined, Icons.settings, 'تنظیمات'.tr),
  ];

  @override
  Widget build(BuildContext context) {
    final state = context.watch<AppState>();
    final sync = context.watch<SyncService>();
    if (!context.read<Api>().loggedIn) return const LoginPage();
    final inboxCount = state.inbox().where((t) => !t.isDone).length;
    final pages = const [
      DashboardPage(),
      ProjectsPage(),
      InboxPage(),
      SearchPage(),
      AiPage(),
      SettingsPage(),
    ];
    const modules = ['tasks', 'projects', 'tasks', 'search', 'ai', 'settings'];
    final visible = [
      for (var i = 0; i < modules.length; i++)
        if (state.moduleAllowed(modules[i]) ||
            (i == 1 &&
                [
                  'tasks',
                  'documents',
                  'contracts',
                  'finance',
                  'memories',
                  'contacts',
                  'reports',
                  'portal',
                ].any(state.moduleAllowed)))
          i,
    ];
    if (visible.isEmpty) {
      return Scaffold(
        body: Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text('هیچ ماژولی برای این حساب فعال نیست.'.tr),
              TextButton(
                onPressed: () => context.read<SyncService>().signOut(),
                child: Text('خروج از حساب'.tr),
              ),
            ],
          ),
        ),
      );
    }
    final selected = visible.contains(index) ? index : visible.first;
    final navIndex = visible.indexOf(selected);
    final wide = MediaQuery.sizeOf(context).width >= 840;
    Widget icon(int i, bool selected) {
      final ic = Icon(selected ? _dest[i].$2 : _dest[i].$1);
      if (i == 2 && inboxCount > 0) {
        return Badge(label: Text(faDigits(inboxCount)), child: ic);
      }
      return ic;
    }

    final body = Column(
      children: [
        if (!state.moduleAllowed('settings'))
          Align(
            alignment: AlignmentDirectional.centerEnd,
            child: TextButton.icon(
              icon: const Icon(Icons.logout),
              label: Text('خروج از حساب'.tr),
              onPressed: () => context.read<SyncService>().signOut(),
            ),
          ),
        if (sync.running) const LinearProgressIndicator(minHeight: 2),
        const RunningTimerBar(),
        if (sync.lastError != null)
          MaterialBanner(
            content: Text(sync.lastError!),
            actions: [
              TextButton(
                onPressed: () => Navigator.push(
                  context,
                  MaterialPageRoute(builder: (_) => const SyncConflictsPage()),
                ),
                child: Text('بررسی'.tr),
              ),
            ],
          ),
        if (sync.pendingUploads > 0)
          Material(
            color: Theme.of(context).colorScheme.secondaryContainer,
            child: ListTile(
              dense: true,
              leading: const Icon(Icons.cloud_upload_outlined),
              title: Text(
                '{0} ویس/فایل منتظر اتصال برای ارسال'.trArgs([faDigits(sync.pendingUploads)]),
              ),
              trailing: IconButton(
                icon: const Icon(Icons.sync),
                onPressed: sync.running ? null : sync.sync,
              ),
            ),
          ),
        if (pendingCalls > 0)
          MaterialBanner(
            leading: const Icon(Icons.call),
            content: Text('{0} تماس منتظر توضیحات شماست'.trArgs([faDigits(pendingCalls)])),
            actions: [
              TextButton(
                onPressed: _openCallNotes,
                child: Text('ثبت توضیحات'.tr),
              ),
            ],
          ),
        Expanded(child: pages[selected]),
      ],
    );

    if (visible.length == 1) return Scaffold(body: body);
    if (wide) {
      return Scaffold(
        body: Row(
          children: [
            NavigationRail(
              selectedIndex: navIndex,
              labelType: NavigationRailLabelType.all,
              onDestinationSelected: (i) => setState(() => index = visible[i]),
              destinations: [
                for (final i in visible)
                  NavigationRailDestination(
                    icon: icon(i, false),
                    selectedIcon: icon(i, true),
                    label: Text(_dest[i].$3),
                  ),
              ],
            ),
            const VerticalDivider(width: 1),
            Expanded(child: body),
          ],
        ),
      );
    }
    return Scaffold(
      body: body,
      bottomNavigationBar: NavigationBar(
        selectedIndex: navIndex,
        onDestinationSelected: (i) => setState(() => index = visible[i]),
        destinations: [
          for (final i in visible)
            NavigationDestination(
              icon: icon(i, false),
              selectedIcon: icon(i, true),
              label: _dest[i].$3,
            ),
        ],
      ),
    );
  }
}
