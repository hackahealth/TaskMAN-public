// 2.1 files experience: view switcher, quick bar, document parts, reveal/highlight, upload landing text and the
// «ساماندهی پرونده» screen, against a fake server (Api over a MockClient).
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/models.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/store.dart';
import 'package:taskman/ui/doc_parts.dart';
import 'package:taskman/ui/files_tab.dart';
import 'package:taskman/ui/reorganize_page.dart';

import 'ui_fakes.dart';

typedef Call = ({String tool, Map<String, dynamic> args});

class FakeTools {
  FakeTools(this.answer);
  final Map<String, dynamic> Function(String tool, Map<String, dynamic> args)
  answer;
  final calls = <Call>[];
  List<Map<String, dynamic>> argsOf(String tool) => [
    for (final c in calls)
      if (c.tool == tool) c.args,
  ];

  Future<Api> api() async => Api(
    await Settings.load(),
    client: MockClient((request) async {
      final tool = request.url.pathSegments.last;
      final args = request.body.isEmpty
          ? <String, dynamic>{}
          : (jsonDecode(request.body) as Map).cast<String, dynamic>();
      calls.add((tool: tool, args: args));
      return http.Response(
        jsonEncode(answer(tool, args)),
        200,
        headers: {'content-type': 'application/json; charset=utf-8'},
      );
    }),
  );
}

final project = Project(id: 'p1', name: 'Taft 2', createdAt: 0, updatedAt: 0);

Widget app(Api api, AppState state, Widget child) => Provider<Api>.value(
  value: api,
  child: wrap(state, Scaffold(body: child)),
);

Map<String, dynamic> doc(String id, {Map<String, dynamic> extra = const {}}) =>
    {
      'id': id,
      'path': '02.Design/Civil/$id.pdf',
      'category': 'drawing',
      'doc_code': 'C-DR-$id',
      'doc_title': 'Title $id',
      'version_no': 1,
      'size': 1000,
      'updated_at': 1700000000000,
      ...extra,
    };

/// Settles without waiting for an indeterminate progress bar (shown while a dialog of a busy action is open).
Future<void> settle(WidgetTester tester) async {
  for (var i = 0; i < 10; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}

void main() {
  setUp(
    () => SharedPreferences.setMockInitialValues({
      'serverUrl': 'https://task.example.com',
    }),
  );

  void bigScreen(WidgetTester tester) {
    tester.view.physicalSize = const Size(1200, 1600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
  }

  Map<String, dynamic> browse(
    Map<String, dynamic> args, {
    List<Map<String, dynamic>>? documents,
  }) => {
    'folders': <Map<String, dynamic>>[],
    'documents': documents ?? [doc('063')],
    'view': args['view'] == null || args['view'] == 'auto'
        ? 'mdl'
        : args['view'],
    'configured_view': 'auto',
    'date_basis': 'uploaded',
    'timezone': 'UTC',
    'has_more': false,
    if ((args['folder'] as List? ?? []).isEmpty) ...{
      'recent': [doc('r1')],
      'attention': {
        'uncategorized': 3,
        'open_comments': 0,
        'no_discipline': 2,
        'workspace': 5,
      },
    },
  };

  Map<String, dynamic> common(String tool, Map<String, dynamic> args) =>
      switch (tool) {
        'files_overview' => {'total': 1, 'categories': {}},
        'browse_files' => browse(args),
        _ => {},
      };

  testWidgets('view switcher sends the view and remembers it per project', (
    tester,
  ) async {
    bigScreen(tester);
    final fake = FakeTools(common);
    final api = await fake.api();
    await tester.pumpWidget(app(api, fakeState(), FilesTab(project)));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('files-view-switcher')), findsOneWidget);
    // auto resolved by the server to mdl → «دفتر مدارک» selected
    final seg = tester.widget<SegmentedButton<String>>(
      find.byKey(const ValueKey('files-view-switcher')),
    );
    expect(seg.selected, {'mdl'});

    await tester.tap(find.text('پوشه‌ای'));
    await tester.pumpAndSettle();
    expect(fake.argsOf('browse_files').last['view'], 'path');
    final prefs = await SharedPreferences.getInstance();
    expect(prefs.getString('files.view.p1'), 'path');

    await tester.tap(find.byIcon(Icons.view_list_outlined));
    await tester.pumpAndSettle();
    expect(fake.argsOf('browse_files').last['view'], 'flat');
    expect(fake.argsOf('browse_files').last['sort'], 'recent');

    // a new tab for the same project starts in the remembered view
    fake.calls.clear();
    await tester.pumpWidget(const SizedBox());
    await tester.pumpWidget(
      app(api, fakeState(), FilesTab(project, key: UniqueKey())),
    );
    await tester.pumpAndSettle();
    expect(fake.argsOf('browse_files').first['view'], 'flat');
    expect(tester.takeException(), isNull);
  });

  testWidgets('quick bar: recent list and attention chips filter the list', (
    tester,
  ) async {
    bigScreen(tester);
    final fake = FakeTools(common);
    await tester.pumpWidget(
      app(await fake.api(), fakeState(), FilesTab(project)),
    );
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('files-quick-bar')), findsOneWidget);
    // zero counts are not shown
    expect(find.byKey(const ValueKey('attention-open_comments')), findsNothing);

    await tester.tap(find.byKey(const ValueKey('quick-recent')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('recent-r1')), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('attention-uncategorized')));
    await tester.pumpAndSettle();
    expect(fake.argsOf('browse_files').last['category'], 'uncategorized');

    await tester.tap(find.byKey(const ValueKey('attention-workspace')));
    await tester.pumpAndSettle();
    expect(fake.argsOf('browse_files').last['workspace'], true);
    expect(
      fake.argsOf('browse_files').last.containsKey('workspace_role'),
      false,
    );
    expect(find.byKey(const ValueKey('workspace-banner')), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('attention-no_discipline')));
    await tester.pumpAndSettle();
    final last = fake.argsOf('browse_files').last;
    expect(last['view'], 'mdl');
    expect(last['folder'], ['اسناد', 'بدون دیسیپلین']);
    expect(last.containsKey('workspace'), false);

    // collapsing hides the chips and is remembered
    await tester.tap(find.text('دسترسی سریع · ۱۰ مورد نیازمند توجه'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('attention-uncategorized')), findsNothing);
    expect(
      (await SharedPreferences.getInstance()).getBool('files.quickbar'),
      false,
    );
    expect(tester.takeException(), isNull);
  });

  testWidgets(
    'document row shows formats, sheets and revision; tap expands parts',
    (tester) async {
      bigScreen(tester);
      final withParts = doc(
        '063',
        extra: {
          'revision': 'B1',
          'parts': [
            {
              'id': 's1',
              'path': '02.Design/Civil/063 - Sheet 1.dxf',
              'ext': 'dxf',
              'part_kind': 'sheet',
              'sheet_no': 1,
              'version_no': 1,
            },
            {
              'id': 's2',
              'path': '02.Design/Civil/063 - Sheet 2.dxf',
              'ext': 'dxf',
              'part_kind': 'sheet',
              'sheet_no': 2,
              'version_no': 2,
            },
          ],
        },
      );
      final onlyFormats = doc(
        '064',
        extra: {
          'formats': ['pdf', 'dwg'],
          'sheets': 0,
        },
      );
      final fake = FakeTools(
        (tool, args) => switch (tool) {
          'browse_files' => browse(args, documents: [withParts, onlyFormats]),
          'document_parts' => {
            'parts': [
              {
                'id': 'n1',
                'path': '02.Design/Civil/064.dwg',
                'part_kind': 'native',
                'version_no': 1,
              },
            ],
          },
          _ => common(tool, args),
        },
      );
      await tester.pumpWidget(
        app(await fake.api(), fakeState(), FilesTab(project)),
      );
      await tester.pumpAndSettle();
      expect(find.text('PDF · DXF ×۲'), findsOneWidget);
      expect(find.text('Rev B1'), findsOneWidget);
      expect(find.text('۲ شیت'), findsOneWidget);
      expect(find.text('PDF · DWG'), findsOneWidget);
      expect(find.byKey(const ValueKey('part-s1')), findsNothing);

      await tester.tap(find.text('Title 063'));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('part-s1')), findsOneWidget);
      expect(find.byKey(const ValueKey('part-s2')), findsOneWidget);
      expect(find.text('شیت ۲ · نسخهٔ ۲'), findsOneWidget);
      expect(fake.argsOf('document_parts'), isEmpty);

      // a row without parts in the answer asks the server
      await tester.tap(find.text('Title 064'));
      await tester.pumpAndSettle();
      expect(fake.argsOf('document_parts').single['file_id'], '064');
      expect(find.byKey(const ValueKey('part-n1')), findsOneWidget);

      // tap again collapses
      await tester.tap(find.text('Title 063'));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('part-s1')), findsNothing);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    '«نمایش در پوشه» opens the folder in path view and highlights the row',
    (tester) async {
      bigScreen(tester);
      final fake = FakeTools(
        (tool, args) => switch (tool) {
          'file_history' => {
            'file_id': 'r1',
            'path': '02.Design/Civil/r1.pdf',
            'versions': [],
          },
          'browse_files' => browse(args, documents: [doc('063'), doc('r1')]),
          _ => common(tool, args),
        },
      );
      await tester.pumpWidget(
        app(await fake.api(), fakeState(), FilesTab(project)),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('quick-recent')));
      await tester.pumpAndSettle();
      await tester.tap(
        find.descendant(
          of: find.byKey(const ValueKey('recent-r1')),
          matching: find.byIcon(Icons.folder_open_outlined),
        ),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      final last = fake.argsOf('browse_files').last;
      expect(last['view'], 'path');
      expect(last['folder'], ['02.Design', 'Civil']);
      final row = tester.widget<AnimatedContainer>(
        find.byKey(const ValueKey('file-r1')),
      );
      final other = tester.widget<AnimatedContainer>(
        find.byKey(const ValueKey('file-063')),
      );
      expect(
        (row.decoration as BoxDecoration?)?.color,
        isNot(Colors.transparent),
      );
      expect((other.decoration as BoxDecoration?)?.color, Colors.transparent);
      // the highlight goes away by itself
      await tester.pump(const Duration(seconds: 7));
      await tester.pumpAndSettle();
      final after = tester.widget<AnimatedContainer>(
        find.byKey(const ValueKey('file-r1')),
      );
      expect((after.decoration as BoxDecoration?)?.color, Colors.transparent);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'document settings: only changed rules are saved; a 403 hides them',
    (tester) async {
      bigScreen(tester);
      final fake = FakeTools((tool, args) {
        return switch (tool) {
          'get_doc_rules' => {
            'rules': {
              'path_template': '02.Design/{discipline}/{code} - {title}',
              'lang': 'fa',
              'workspace': '_workspace',
              'enforce_paths': true,
            },
          },
          'save_doc_rules' => {
            'ok': true,
            'rules': {'lang': 'en', 'workspace': '_workspace'},
          },
          'set_file_view' => {'ok': true},
          _ => common(tool, args),
        };
      });
      await tester.pumpWidget(
        app(await fake.api(), fakeState(), FilesTab(project)),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byIcon(Icons.settings_outlined));
      await settle(tester);
      expect(find.byKey(const ValueKey('doc-rules-template')), findsOneWidget);
      await tester.tap(find.text('فارسی'));
      await settle(tester);
      await tester.tap(find.text('انگلیسی').last);
      await settle(tester);
      await tester.tap(find.text('ذخیره'));
      await settle(tester);
      expect(fake.argsOf('set_file_view').single['project_id'], 'p1');
      expect(fake.argsOf('save_doc_rules').single, {
        'project_id': 'p1',
        'lang': 'en',
      });

      // a server that refuses get_doc_rules: the dialog has no rules section
      final denied = Api(
        await Settings.load(),
        client: MockClient((request) async {
          final tool = request.url.pathSegments.last;
          if (tool == 'get_doc_rules') {
            return http.Response(jsonEncode({'error': 'forbidden'}), 403);
          }
          return http.Response(
            jsonEncode(
              common(
                tool,
                (jsonDecode(request.body) as Map).cast<String, dynamic>(),
              ),
            ),
            200,
            headers: {'content-type': 'application/json; charset=utf-8'},
          );
        }),
      );
      await tester.pumpWidget(const SizedBox());
      await tester.pumpWidget(
        app(denied, fakeState(), FilesTab(project, key: UniqueKey())),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byIcon(Icons.settings_outlined));
      await settle(tester);
      expect(find.text('مبنای تاریخ پوشه‌ها'), findsOneWidget);
      expect(find.byKey(const ValueKey('doc-rules-template')), findsNothing);
      await tester.tap(find.text('انصراف'));
      await settle(tester);
    },
  );

  test('getMdlAll reads every page of get_mdl', () async {
    final fake = FakeTools((tool, args) {
      final offset = args['offset'] as int;
      return {
        'documents': [
          for (var i = offset; i < (offset + 2).clamp(0, 5); i++) {'id': 'd$i'},
        ],
        'has_more': offset + 2 < 5,
        'next_offset': offset + 2 < 5 ? offset + 2 : null,
        'summary': {'total': 5},
      };
    });
    final r = await getMdlAll(await fake.api(), {'project_id': 'p1'});
    expect((r['documents'] as List).map((d) => d['id']), [
      'd0',
      'd1',
      'd2',
      'd3',
      'd4',
    ]);
    expect(r['has_more'], false);
    expect(r['summary'], {'total': 5});
    expect(fake.argsOf('get_mdl').map((a) => a['offset']), [0, 2, 4]);
    expect(fake.argsOf('get_mdl').first['limit'], 1000);
  });

  test('upload answer → where the file landed', () {
    var l = uploadLanding({
      'file_id': 'a',
      'duplicate_of': 'b',
      'unchanged': true,
    });
    expect(l.text, 'این فایل قبلاً وجود داشت');
    expect(l.id, 'b');
    l = uploadLanding({
      'file_id': 'a',
      'merged_into': {
        'id': 'p',
        'doc_code': 'C-DR-063',
        'path': 'x/C-DR-063.pdf',
      },
    });
    expect(l.text, 'نسخهٔ جدید سند C-DR-063 شد');
    expect(l.id, 'p');
    expect(l.path, 'x/C-DR-063.pdf');
    l = uploadLanding({
      'file_id': 'a',
      'merged_into': '0f8c2b1e-1111-2222-3333-444455556666',
      'doc_code': 'E-DR-006',
    });
    expect(l.text, 'نسخهٔ جدید سند E-DR-006 شد');
    expect(l.id, '0f8c2b1e-1111-2222-3333-444455556666');
    l = uploadLanding({
      'file_id': 'a',
      'path': 'in/a.py',
      'routed_to': '_workspace/scripts',
      'reason': 'helper',
    });
    expect(l.text, 'فایل در «_workspace/scripts» قرار گرفت (helper)');
    expect(l.id, 'a');
    expect(l.path, isNull);
    l = uploadLanding({'file_id': 'a', 'path': 'docs/a.pdf'});
    expect(l.text, 'فایل ذخیره شد: docs/a.pdf');
    expect(l.path, 'docs/a.pdf');
  });

  test('formats from parts or from the formats field', () {
    expect(
      formatsLabel(
        docFormats({
          'path': 'a.pdf',
          'parts': [
            {'path': 'a.dxf'},
            {'path': 'b.DXF'},
          ],
        }),
      ),
      'PDF · DXF ×۲',
    );
    expect(
      formatsLabel(
        docFormats({
          'path': 'a.pdf',
          'formats': ['pdf', 'dxf'],
        }),
      ),
      'PDF · DXF',
    );
    expect(docHasParts({'path': 'a.pdf'}), false);
    expect(docHasParts({'path': 'a.pdf', 'sheets': 3}), true);
  });

  testWidgets('reorganize: summary, grouped items, apply selected ids, undo', (
    tester,
  ) async {
    bigScreen(tester);
    final fake = FakeTools(
      (tool, args) => switch (tool) {
        'reorganize_preview' => {
          'plan_id': 'plan-1',
          'summary': {'move': 2, 'workspace': 1},
          'items': [
            {
              'id': 'i1',
              'file_id': 'f1',
              'path': 'taft2-docs/C-DR-063.pdf',
              'action': 'move',
              'to': '02.Design/Civil/C-DR-063 - Pole/C-DR-063.pdf',
              'reason': 'official path',
            },
            {
              'id': 'i2',
              'file_id': 'f2',
              'path': 'taft2-batch2/E-DR-006.pdf',
              'action': 'move',
              'to': '02.Design/Electrical/E-DR-006.pdf',
            },
            {
              'id': 'i3',
              'file_id': 'f3',
              'path': 'taft2-docs/gen.py',
              'action': 'workspace',
              'to': '_workspace/gen.py',
              'reason': 'helper',
            },
          ],
          'has_more': false,
        },
        'reorganize_apply' => {
          'applied': 2,
          'skipped': [
            {'id': 'i3', 'reason': 'locked'},
          ],
        },
        'reorganize_undo' => {'undone': 2},
        _ => {},
      },
    );
    await tester.pumpWidget(
      Provider<Api>.value(
        value: await fake.api(),
        child: wrap(fakeState(), const ReorganizePage(projectId: 'p1')),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('هیچ فایلی حذف نمی‌شود.'), findsOneWidget);
    expect(find.text('انتقال به مسیر استاندارد: ۲'), findsOneWidget);
    expect(find.byKey(const ValueKey('group-move')), findsOneWidget);
    expect(find.byKey(const ValueKey('group-workspace')), findsOneWidget);
    expect(find.text('اعمال (۳)'), findsOneWidget);

    // unselect one item; the group becomes partly selected
    await tester.tap(find.byKey(const ValueKey('item-i2')));
    await tester.pump();
    expect(
      tester
          .widget<CheckboxListTile>(find.byKey(const ValueKey('group-move')))
          .value,
      isNull,
    );
    expect(find.text('اعمال (۲)'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('reorganize-apply')));
    await tester.pumpAndSettle();
    final apply = fake.argsOf('reorganize_apply').single;
    expect(apply['plan_id'], 'plan-1');
    expect(apply['project_id'], 'p1');
    expect((apply['item_ids'] as List).toSet(), {'i1', 'i3'});
    expect(find.byKey(const ValueKey('reorganize-result')), findsOneWidget);
    expect(find.text('۲ مورد اعمال شد.'), findsOneWidget);
    expect(find.textContaining('locked'), findsOneWidget);

    await tester.tap(find.text('بازگردانی'));
    await tester.pumpAndSettle();
    // confirm dialog
    await tester.tap(find.widgetWithText(FilledButton, 'بازگردانی'));
    await tester.pumpAndSettle();
    expect(fake.argsOf('reorganize_undo').single, {
      'project_id': 'p1',
      'plan_id': 'plan-1',
    });
    expect(find.text('تغییرات برگردانده شد.'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('reorganize: a 403 explains it is for managers', (tester) async {
    final api = Api(
      await Settings.load(),
      client: MockClient(
        (_) async => http.Response(jsonEncode({'error': 'forbidden'}), 403),
      ),
    );
    await tester.pumpWidget(
      Provider<Api>.value(
        value: api,
        child: wrap(fakeState(), const ReorganizePage(projectId: 'p1')),
      ),
    );
    await tester.pumpAndSettle();
    expect(
      find.text('ساماندهی پرونده فقط برای مدیر پروژه است.'),
      findsOneWidget,
    );
    expect(find.byKey(const ValueKey('reorganize-apply')), findsNothing);
  });
}
