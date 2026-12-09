import 'package:flutter/material.dart';

import 'task_page.dart';

/// Task id from a route name such as `/task/{id}` (the web app is opened at `{baseUrl}/app#/task/{id}`).
String? taskIdFromRoute(String? name) {
  if (name == null) return null;
  final m = RegExp(r'^/task/([^/?#]+)/?(?:[?#].*)?$').firstMatch(name);
  return m == null ? null : Uri.decodeComponent(m[1]!);
}

/// MaterialApp.onGenerateRoute: deep links into the app. Unknown names fall back to the home screen.
Route<dynamic>? deepLinkRoute(RouteSettings s) {
  final id = taskIdFromRoute(s.name);
  if (id == null) return null;
  return MaterialPageRoute(settings: s, builder: (_) => TaskPage(taskId: id));
}
