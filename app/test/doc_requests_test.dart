import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/ui/doc_requests_tab.dart';

void main() {
  testWidgets('a counter-offer can be accepted or answered, an agreed request goes to the MDL', (tester) async {
    SharedPreferences.setMockInitialValues({'serverUrl': 'https://task.example.com'});
    final calls = <(String, Map)>[];
    Map<String, dynamic> row(String id, String status) => {
      'id': id, 'number': 'DRQ-$id', 'title': 'سند', 'status': status, 'version': 3, 'currency': 'IRR', 'created_at': 1774384200000, 'file_id': null,
      'terms': [{'side': 'client', 'by': 'علی', 'action': 'counter', 'amount': '70000', 'days': 10, 'note': null}],
    };
    final api = Api(await Settings.load(), client: MockClient((r) async {
      calls.add((r.url.pathSegments.last, jsonDecode(r.body) as Map));
      final body = calls.last.$1 == 'list_document_requests' ? {'requests': [row('1', 'countered'), row('2', 'agreed'), row('3', 'declined')]} : {'doc_code': 'X-1'};
      return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json; charset=utf-8'});
    }));
    await tester.pumpWidget(Provider<Api>.value(value: api, child: const MaterialApp(home: Scaffold(body: DocRequestsTab(projectId: 'p1')))));
    await tester.pumpAndSettle();
    expect(find.text('پیشنهاد مبلغ و زمان'), findsOneWidget);
    expect(find.text('افزودن به فهرست مدارک'), findsOneWidget);
    await tester.tap(find.text('پیشنهاد مبلغ و زمان'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).at(0), '۸۰٬۰۰۰');
    await tester.enterText(find.byType(TextField).at(1), '۱۲');
    await tester.tap(find.text('ذخیره'));
    await tester.pumpAndSettle();
    final sent = calls.firstWhere((c) => c.$1 == 'answer_document_request').$2;
    expect((sent['request_id'], sent['base_version'], sent['action'], sent['amount'], sent['days']), ('1', 3, 'offer', '80000', 12));
  });
}
