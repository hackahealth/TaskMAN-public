import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/ui/contracts_page.dart';

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({'serverUrl': 'https://task.example.com'}));

  Map<String, dynamic> contract({int version = 3, String status = 'active'}) => {
    'contract': {
      'id': 'c1', 'project_id': 'p1', 'number': 'TAPIK-CTR-0510-01', 'title': 'طراحی نیروگاه', 'kind': 'design',
      'status': status, 'version': version, 'amount': '1500000.5000', 'currency': 'IRR', 'advance_pct': '20.00',
      'retention_pct': '0.00', 'vat_pct': '10.00', 'pay_days': 10, 'extension_days': 0, 'sign_at': 1774384200000,
    },
    'obligations': [
      {'id': 'o1', 'title': 'پرداخت پیش‌پرداخت', 'owner': 'client', 'status': 'open', 'due_at': 1774989000000, 'overdue': true,
        'due_base': 'sign', 'due_days': 5, 'due_workdays': true},
    ],
  };

  Future<List<(String, Map)>> show(WidgetTester tester, Widget page, {http.Response? Function(String, Map)? answer}) async {
    tester.view.physicalSize = const Size(1000, 1800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final calls = <(String, Map)>[];
    final api = Api(await Settings.load(), client: MockClient((r) async {
      final name = r.url.pathSegments.last, args = jsonDecode(r.body) as Map;
      calls.add((name, args));
      final custom = answer?.call(name, args);
      if (custom != null) return custom;
      final body = switch (name) {
        'list_contracts' => {'contracts': [{...contract()['contract'] as Map, 'overdue_obligations': 1}], 'has_more': false},
        'list_contract_deadlines' => {'deadlines': []},
        'list_companies' => {'companies': []},
        'list_proposals' => {'proposals': []},
        'list_contract_kinds' => {'kinds': [{'key': 'general', 'title': 'عمومی'}, {'key': 'design', 'title': 'طراحی'}]},
        _ => contract(version: 4),
      };
      return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json; charset=utf-8'});
    }));
    await tester.pumpWidget(Provider<Api>.value(value: api, child: MaterialApp(home: page)));
    await tester.pumpAndSettle();
    return calls;
  }

  test('typed amounts with Persian digits and separators become plain decimals', () {
    expect(plainNumber('۱٬۵۰۰٬۰۰۰٫۵'), '1500000.5');
    expect(plainNumber(' 1,200 '), '1200');
    expect(moneyText('1500000.5000'), '۱,۵۰۰,۰۰۰.۵');
    expect(moneyText('100.0000'), '۱۰۰');
  });

  test('a contract day is the Tehran day on every device', () {
    final midnight = DateTime.utc(2026, 12, 9, 20, 30).millisecondsSinceEpoch; // 2026-12-10 00:00 in Tehran
    expect(contractDayText(contractDay(midnight)), '2026-12-10');
    expect(contractDayText(contractDay(midnight + 86399000)), '2026-12-10');
    expect(contractDay(null), isNull);
  });

  testWidgets('list opens a contract and marking an obligation sends the read version', (tester) async {
    final calls = await show(tester, ContractsPage(projectId: 'p1', canEdit: (_) => true));
    await tester.tap(find.text('طراحی نیروگاه'));
    await tester.pumpAndSettle();
    expect(find.text('پرداخت پیش‌پرداخت'), findsOneWidget);
    expect(find.text('۲۰٪'), findsOneWidget);
    await tester.tap(find.byType(Checkbox));
    await tester.pumpAndSettle();
    final (_, args) = calls.firstWhere((c) => c.$1 == 'save_contract_obligation');
    expect(args, {'contract_id': 'c1', 'base_version': 3 + 1, 'obligation_id': 'o1', 'status': 'done'});
    expect(tester.takeException(), isNull);
  });

  testWidgets('viewers and terminated contracts have no edit controls', (tester) async {
    await show(tester, const ContractPage(contractId: 'c1', canEdit: false));
    expect(find.byType(FloatingActionButton), findsNothing);
    expect(tester.widget<Checkbox>(find.byType(Checkbox)).onChanged, isNull);
    expect(find.byIcon(Icons.edit_outlined), findsNothing);
    expect(find.text('تغییر وضعیت'), findsNothing);
  });

  testWidgets('a new contract needs a title and sends clean numbers', (tester) async {
    final calls = await show(tester, const ContractFormPage(projectId: 'p1'));
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    expect(calls.where((c) => c.$1 == 'save_contract'), isEmpty);
    await tester.enterText(find.widgetWithText(TextFormField, 'عنوان'), 'قرارداد نمونه');
    await tester.enterText(find.widgetWithText(TextFormField, 'مبلغ بدون مالیات'), '۱٬۰۰۰');
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    final (_, args) = calls.firstWhere((c) => c.$1 == 'save_contract');
    expect(args['project_id'], 'p1');
    expect(args['title'], 'قرارداد نمونه');
    expect(args['amount'], '1000');
    expect(args['kind'], 'general');
    expect(args['pay_days'], '10');
    expect(args.containsKey('number'), false);
  });

  testWidgets('a rejected save keeps the form open', (tester) async {
    await show(tester, ContractFormPage(projectId: 'p1', contract: contract()['contract'] as Map),
      answer: (n, _) => n == 'save_contract' ? http.Response('{"error":"contract changed"}', 409) : null);
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    expect(find.text('ویرایش قرارداد'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
