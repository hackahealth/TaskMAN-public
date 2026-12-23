import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/ui/finance_pages.dart';

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({'serverUrl': 'https://task.example.com'}));

  final totals = {'cumulative': '300000', 'previous': '0', 'current': '-1500', 'vat': '30000', 'advance': '60000', 'retention': '30000', 'other': '0', 'net': '240000'};
  Map<String, dynamic> statement(String status) => {
    'id': 's1', 'seq': 1, 'number': 'X-IPC-01', 'status': status, 'version': 4, 'date_at': 1774384200000, 'from_at': 1774384200000, 'to_at': 1774384200000, 'currency': 'IRR',
    'client': 'ACME', 'vat_pct': 10, 'retention_pct': 10, 'advance': null, 'invoice_id': null, 'totals': totals, 'extras': [],
    'lines': [{'title': 'نقشه', 'value': '600000', 'pct': 50, 'previous_pct': 0, 'current': '300000'}],
  };
  final invoice = {
    'id': 'i1', 'number': 'X-INV-01', 'kind': 'invoice', 'status': 'issued', 'version': 2, 'payment': 'partial', 'overdue': true, 'currency': 'IRR', 'client_name': 'ACME', 'contract_id': 'c1',
    'project_id': 'p1', 'date_at': 1774384200000, 'due_at': 1774384200000, 'balance': '200000', 'available': '150000', 'cleared': '40000', 'pending': '50000', 'vat_pct': 10,
    'totals': {'subtotal': '300000', 'discount': '0', 'vat': '30000', 'payable': '240000'}, 'items': [{'title': 'کار', 'qty': '1', 'price': '300000', 'total': '300000'}], 'deductions': [],
  };
  final cheque = {
    'id': 'r1', 'number': 'X-RC-01', 'amount': '90000', 'currency': 'IRR', 'method': 'cheque', 'cheque_status': 'pending', 'version': 3, 'date_at': 1774384200000, 'cheque_due_at': 1774384200000,
    'contract_id': 'c1', 'unallocated': '0', 'voided': false, 'is_advance': false, 'allocations': [{'invoice_id': 'i1', 'amount': '50000'}, {'invoice_id': 'hidden', 'amount': '40000'}],
  };
  final account = {
    'number': 'X-CTR-01', 'title': 'نیروگاه', 'currency': 'IRR', 'statements': [statement('draft')], 'invoices': [invoice], 'receipts': [cheque],
    'totals': {'amount': '1000000', 'invoiced': '300000', 'not_invoiced': '700000', 'received': '40000', 'pending': '50000', 'open_invoices': '200000', 'retention_held': '30000'},
    'advance': {'received': '200000', 'recovered': '60000'},
  };

  Future<List<(String, Map)>> show(WidgetTester tester, Widget page, {String status = 'draft'}) async {
    tester.view.physicalSize = const Size(1000, 2200);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final calls = <(String, Map)>[];
    final api = Api(await Settings.load(), client: MockClient((r) async {
      final name = r.url.pathSegments.last;
      calls.add((name, jsonDecode(r.body) as Map));
      final body = switch (name) {
        'get_contract_account' => account,
        'get_statement' || 'transition_statement' => {'statement': statement(status)},
        'get_invoice' => {'invoice': invoice},
        'list_customer_balances' => {'customers': [{'customer': 'name:acme', 'name': 'ACME', 'currency': 'IRR', 'debit': '10', 'credit': '30', 'balance': '-20', 'pending': '0'}]},
        'list_finance_dues' => {'dues': []},
        'list_invoices' => {'invoices': [invoice]},
        'list_receipts' => {'receipts': [cheque]},
        _ => <String, dynamic>{},
      };
      return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json; charset=utf-8'});
    }));
    await tester.pumpWidget(Provider<Api>.value(value: api, child: MaterialApp(home: page)));
    await tester.pumpAndSettle();
    return calls;
  }

  testWidgets('contract account: a cheque is cleared with its version', (tester) async {
    final calls = await show(tester, const ContractFinancePage(contractId: 'c1', canEdit: true));
    expect(find.text('۱,۰۰۰,۰۰۰ IRR'), findsOneWidget);
    await tester.tap(find.byType(PopupMenuButton<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('چک: وصول'));
    await tester.pumpAndSettle();
    expect(calls.firstWhere((c) => c.$1 == 'set_receipt_status').$2, {'receipt_id': 'r1', 'base_version': 3, 'status': 'cleared'});
  });

  testWidgets('editing a receipt keeps allocations to invoices that are not on the screen', (tester) async {
    final calls = await show(tester, const ContractFinancePage(contractId: 'c1', canEdit: true));
    await tester.tap(find.byType(PopupMenuButton<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ویرایش'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    final args = calls.firstWhere((c) => c.$1 == 'save_receipt').$2;
    expect(args['allocations'], [{'invoice_id': 'hidden', 'amount': '40000'}, {'invoice_id': 'i1', 'amount': '50000'}]);
    expect(args['base_version'], 3);
  });

  testWidgets('statement: negative amounts in parentheses, submit sends the version', (tester) async {
    final calls = await show(tester, const StatementPage(id: 's1', canEdit: true));
    expect(find.text('(۱,۵۰۰)'), findsOneWidget);
    await tester.tap(find.text('ارسال برای تأیید کارفرما'));
    await tester.pumpAndSettle();
    expect(calls.firstWhere((c) => c.$1 == 'transition_statement').$2, {'statement_id': 's1', 'base_version': 4, 'status': 'submitted'});
  });

  testWidgets('a reader has no actions', (tester) async {
    await show(tester, const StatementPage(id: 's1', canEdit: false), status: 'submitted');
    expect(find.text('ثبت تأیید کارفرما'), findsNothing);
  });

  testWidgets('paying an invoice proposes what is still open', (tester) async {
    final calls = await show(tester, const InvoicePage(id: 'i1', canEdit: true));
    await tester.tap(find.text('ثبت دریافت'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    final args = calls.firstWhere((c) => c.$1 == 'save_receipt').$2;
    expect(args['amount'], '150000');
    expect(args['allocations'], [{'invoice_id': 'i1', 'amount': '150000'}]);
  });

  testWidgets('workspace finance shows balances', (tester) async {
    await show(tester, FinancePage(canEdit: (_) => true));
    expect(find.text('(۲۰) IRR'), findsOneWidget);
  });
}
