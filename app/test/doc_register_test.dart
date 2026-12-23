import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/ui/contract_pricing_page.dart';
import 'package:taskman/ui/doc_register_page.dart';

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({'serverUrl': 'https://task.example.com'}));

  final register = {
    'file_id': 'f1', 'doc_code': 'PV1-05-E-DR-001', 'title': 'نقشهٔ تک‌خطی', 'revision': '01', 'status': 'for_review',
    'review_codes': [{'code': 'A', 'label': 'تأیید', 'effect': 'approved'}, {'code': 'C', 'label': 'اصلاح', 'effect': 'revise'}],
    'issues': [
      {'id': 'i2', 'revision': '01', 'purpose': 'for_approval', 'issued_at': 1774989000000, 'waiting': true, 'reply_overdue': true, 'current': true, 'review_files': []},
      {'id': 'i1', 'revision': '00', 'purpose': 'for_approval', 'issued_at': 1774384200000, 'review_code': 'C', 'review_label': 'اصلاح', 'review_effect': 'revise',
        'reviewed_at': 1774484200000, 'review_note': 'fix cables', 'current': false, 'review_files': ['x']},
    ],
  };
  final pricing = {
    'contract_id': 'c1', 'version': 7, 'pricing': 'lump', 'currency': 'IRR', 'warnings': ['items_differ_from_amount'], 'roles': [],
    'cbs': [{'code': 'EL', 'title': 'برق', 'pct': '70', 'budget': null, 'amount': '700'}],
    'steps': {'issued': 40, 'commented': 55, 'resubmitted': 75, 'approved': 90, 'final': 100},
    'items': [{'id': 'm1', 'title': 'نقشه', 'cbs_code': 'EL', 'weight': 1, 'value': '700', 'earned': '280', 'pct': 40, 'step': 'issued', 'file_id': 'f1', 'doc_code': 'PV1-05-E-DR-001'}],
    'totals': {'amount': '1000', 'value': '700', 'earned': '280', 'pct': 40},
  };
  final preview = {
    'counts': {'new': 1, 'update': 0, 'error': 1},
    'source': {'sheets': ['MDR'], 'sheet': 'MDR', 'header_row': 2, 'header': ['Code', 'Title'], 'columns': {'doc_code': 1, 'title': 2}},
    'rows': [{'line': 3, 'action': 'new', 'title': 'A', 'doc_code': 'X-1', 'generated_code': true}, {'line': 4, 'action': 'error', 'error': 'unknown type'}],
  };

  Future<List<(String, Map)>> show(WidgetTester tester, Widget page, {http.Response? Function(String, Map)? answer}) async {
    tester.view.physicalSize = const Size(1000, 1800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final calls = <(String, Map)>[];
    final api = Api(await Settings.load(), client: MockClient((r) async {
      final name = r.url.pathSegments.last, args = jsonDecode(r.body) as Map;
      calls.add((name, args));
      final body = switch (name) { 'get_document_revisions' || 'record_document_review' => register, 'import_document_list' => preview, _ => pricing };
      return answer?.call(name, args) ?? http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json; charset=utf-8'});
    }));
    await tester.pumpWidget(Provider<Api>.value(value: api, child: MaterialApp(home: page)));
    await tester.pumpAndSettle();
    return calls;
  }

  testWidgets('register shows issues and records the client answer; a refusal keeps the form', (tester) async {
    var refuse = true;
    final calls = await show(tester, const DocRegisterPage(projectId: 'p1', fileId: 'f1', canEdit: true), answer: (n, a) {
      if (n != 'record_document_review' || !refuse) return null;
      refuse = false;
      return http.Response(jsonEncode({'error': 'comments are required'}), 422, headers: {'content-type': 'application/json'});
    });
    expect(find.text('مهلت پاسخ گذشته'), findsOneWidget);
    expect(find.text('C – اصلاح'), findsOneWidget);
    await tester.tap(find.text('ثبت نتیجهٔ بررسی'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    expect(find.textContaining('comments are required'), findsOneWidget);
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    expect(find.byType(AlertDialog), findsNothing);
    expect(calls.last.$2['issue_id'], 'i2');
    expect(calls.last.$2['code'], 'A');
  });

  testWidgets('a reader cannot change the register', (tester) async {
    await show(tester, const DocRegisterPage(projectId: 'p1', fileId: 'f1', canEdit: false));
    expect(find.text('ثبت نتیجهٔ بررسی'), findsNothing);
    expect(find.byType(FloatingActionButton), findsNothing);
  });

  testWidgets('pricing shows totals and sends the contract version with an edited item', (tester) async {
    final calls = await show(tester, const ContractPricingPage(contractId: 'c1', projectId: 'p1', canEdit: true, active: true));
    expect(find.text('جمع ارزش ردیف‌ها با مبلغ قرارداد برابر نیست.'), findsOneWidget);
    await tester.tap(find.byType(PopupMenuButton<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ویرایش'));
    await tester.pumpAndSettle();
    await tester.enterText(find.widgetWithText(TextField, 'وزن'), '۲٫۵');
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    final (name, args) = calls.last;
    expect(name, 'save_contract_items');
    expect(args['base_version'], 7);
    expect((args['items'] as List).single, {'id': 'm1', 'title': 'نقشه', 'cbs_code': 'EL', 'weight': '2.5', 'manual_pct': null, 'due_at': null});
  });

  testWidgets('settings dialog sends CBS and steps', (tester) async {
    final calls = await show(tester, const ContractPricingPage(contractId: 'c1', projectId: 'p1', canEdit: true, active: true));
    await tester.tap(find.byIcon(Icons.tune));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    expect(calls.last.$2['cbs'], [{'code': 'EL', 'title': 'برق', 'pct': '70', 'budget': ''}]);
    expect((calls.last.$2['steps'] as Map)['approved'], '90');
  });

  testWidgets('import preview blocks writing while a row has an error', (tester) async {
    await show(tester, const DocListImportPage(projectId: 'p1', fileId: 'f1'));
    expect(find.text('unknown type'), findsOneWidget);
    expect(find.text('X-1 *'), findsOneWidget);
    expect(find.byType(FloatingActionButton), findsNothing);
  });
}
