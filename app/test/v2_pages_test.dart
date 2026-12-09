import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/ui/ai_engine_page.dart';
import 'package:taskman/ui/proposals_page.dart';
import 'package:taskman/ui/knowledge_graph_page.dart';

void main() {
  setUp(
    () => SharedPreferences.setMockInitialValues({
      'serverUrl': 'https://task.example.com',
    }),
  );

  Future<Api> apiFor(
    Future<http.Response> Function(http.Request) handler,
  ) async => Api(await Settings.load(), client: MockClient(handler));
  Widget wrap(Api api, Widget page) => Provider<Api>.value(
    value: api,
    child: MaterialApp(home: page),
  );

  testWidgets('graph nodes expose exact source reference on tap', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(1200, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    Map<String, dynamic>? selected;
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: SizedBox(
            height: 600,
            child: KnowledgeGraphCanvas(
              edges: [
                {
                  'source_ref': {'file_id': 'file-a', 'version': 2},
                  'target_ref': {'memory_id': 'memory-b', 'version': 3},
                  'relation_type': 'supports',
                  'usable': true,
                },
              ],
              onNodeTap: (ref) => selected = ref,
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('مدرک'));
    expect(selected, {'file_id': 'file-a', 'version': 2});
    expect(find.byType(InteractiveViewer), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('editing a provider keeps its existing API key write-only', (
    tester,
  ) async {
    final api = await apiFor((request) async {
      final name = request.url.pathSegments.last;
      return http.Response(
        jsonEncode(switch (name) {
          'list_ai_connections' => {
            'connections': [
              {
                'id': 'connection',
                'version': 3,
                'name': 'Test provider',
                'model': 'model',
                'base_url': 'https://example.com/v1',
                'enabled': true,
                'has_key': true,
                'capabilities': ['text'],
              },
            ],
          },
          'configure_ai_engine' => {'enabled': false},
          _ => {'jobs': []},
        }),
        200,
      );
    });
    await tester.pumpWidget(wrap(api, const AiEnginePage()));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Test provider'));
    await tester.pumpAndSettle();
    final secret = tester
        .widgetList<TextField>(find.byType(TextField))
        .singleWhere((f) => f.obscureText);
    expect(secret.controller!.text, isEmpty);
    expect(find.text('https://example.com/v1'), findsWidgets);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
    'proposal amount reaches API without floating point precision loss',
    (tester) async {
      tester.view.physicalSize = const Size(1000, 1600);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      Map<String, dynamic>? saved;
      final api = await apiFor((request) async {
        if (request.url.pathSegments.last == 'save_proposal') {
          saved = jsonDecode(request.body) as Map<String, dynamic>;
        }
        return http.Response(jsonEncode({'proposals': [], 'total': 0}), 200);
      });
      await tester.pumpWidget(
        wrap(api, const ProposalsPage(projectId: 'p', canEdit: true)),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byType(FloatingActionButton));
      await tester.pumpAndSettle();
      final fields = find.byType(TextFormField);
      await tester.enterText(fields.at(0), 'Engineering offer');
      await tester.enterText(fields.at(1), 'Client');
      await tester.enterText(fields.at(2), '12345678901234567890.1234');
      await tester.tap(find.widgetWithText(FilledButton, 'ذخیره'));
      await tester.pumpAndSettle();
      expect(saved?['amount'], '12345678901234567890.1234');
      expect(saved?['kind'], 'PF');
      expect(saved?['project_id'], 'p');
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets('terminal proposal cannot offer another status transition', (
    tester,
  ) async {
    final api = await apiFor(
      (request) async => http.Response(
        jsonEncode({
          'proposals': [
            {
              'id': 'proposal',
              'version': 1,
              'number': 'TAPIK-PF-2026-00001',
              'title': 'Closed offer',
              'status': 'rejected',
            },
          ],
          'total': 1,
        }),
        200,
      ),
    );
    await tester.pumpWidget(
      wrap(api, const ProposalsPage(projectId: 'p', canEdit: true)),
    );
    await tester.pumpAndSettle();
    expect(find.text('Closed offer'), findsOneWidget);
    expect(find.byType(PopupMenuButton<String>), findsNothing);
  });
}
