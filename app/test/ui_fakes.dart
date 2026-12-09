// Test helpers: an AppState over a fake database (writes are accepted and dropped).

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';
import 'package:taskman/db.dart';
import 'package:taskman/store.dart';
import 'package:taskman/store17.dart';

class FakeDb implements AppDb {
  final rows = <String, List<Map<String, Object?>>>{};

  @override
  Future<void> upsert(String table, Map<String, Object?> row, {bool dirty = true}) async {
    (rows[table] ??= []).add(row);
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError('FakeDb: ${invocation.memberName}');
}

/// AppState with an admin identity (person 1) and two people.
AppState fakeState() {
  return AppState(FakeDb())
    ..seedPeople(const [Person(id: 1, name: 'مدیر', initials: 'م'), Person(id: 2, name: 'علی رضایی', initials: 'ع')], me: 1)
    ..setIdentity({
      'user_id': 1,
      'username': 'admin',
      'is_admin': true,
      'permissions': {
        'modules': ['projects', 'tasks', 'search', 'ai', 'settings'],
        'create_project': true,
      },
      'levels': <String, String>{},
    });
}

Widget wrap(AppState state, Widget child) => MultiProvider(
  providers: [ChangeNotifierProvider.value(value: state)],
  child: MaterialApp(
    locale: const Locale('fa'),
    supportedLocales: const [Locale('fa'), Locale('en')],
    localizationsDelegates: const [
      GlobalMaterialLocalizations.delegate,
      GlobalWidgetsLocalizations.delegate,
      GlobalCupertinoLocalizations.delegate,
    ],
    home: child,
  ),
);
