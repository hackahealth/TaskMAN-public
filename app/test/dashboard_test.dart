import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/store.dart';
import 'package:taskman/task_logic.dart';
import 'package:taskman/ui/dashboard_page.dart';

import 'ui_fakes.dart';

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  Future<AppState> seed() async {
    final state = fakeState();
    final today = dayStart(DateTime.now());
    final p = await state.addProject('برج مرکزی');
    await state.addTask(title: 'بتن‌ریزی دیروز', projectId: p.id, priority: 2, dueAt: today.subtract(const Duration(days: 1)).millisecondsSinceEpoch);
    await state.addTask(title: 'جلسهٔ امروز', projectId: p.id, dueAt: today.millisecondsSinceEpoch);
    final blocked = await state.addTask(title: 'منتظر مصالح', projectId: p.id);
    blocked
      ..status = 'blocked'
      ..blockedReason = 'نرسیدن میلگرد';
    final review = await state.addTask(title: 'گزارش برای بازبینی', projectId: p.id);
    review.status = 'review';
    final general = await state.addTask(title: 'تمدید بیمه');
    general.kind = 'general';
    final delegated = await state.addTask(title: 'پیگیری پیمانکار', projectId: p.id);
    delegated
      ..assigneeIds = [2]
      ..assignedById = 1;
    return state;
  }

  void bigScreen(WidgetTester tester) {
    tester.view.physicalSize = const Size(1000, 2400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
  }

  testWidgets('dashboard shows every section with counts', (tester) async {
    bigScreen(tester);
    final state = await seed();
    await tester.pumpWidget(wrap(state, const DashboardPage(longPressDrag: false)));
    await tester.pumpAndSettle();

    for (final s in [
      'امروز من',
      'مهم‌های هر پروژه',
      'تسک‌های عمومی',
      'ارجاع‌داده‌شده توسط من',
      'بار کاری هر نفر',
    ]) {
      expect(find.text(s), findsWidgets, reason: s);
    }
    String count(String key) => (tester.widget<Text>(find.byKey(ValueKey('count-$key')))).data!;
    expect(count('today'), '۱');
    expect(count('overdue'), '۱');
    expect(count('general'), '۱');
    expect(count('delegated'), '۱');
    expect(count('review'), '۱');
    expect(count('blocked'), '۱');
    expect(find.text('بتن‌ریزی دیروز'), findsWidgets);
    expect(find.text('⛔ نرسیدن میلگرد'), findsWidgets); // blocked section + its project's important list
    expect(find.byKey(const ValueKey('quick-add')), findsOneWidget);
  });

  testWidgets('quick add creates a task with parsed fields', (tester) async {
    bigScreen(tester);
    final state = await seed();
    await tester.pumpWidget(wrap(state, const DashboardPage(longPressDrag: false)));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('quick-add')), 'خرید سیمان فردا !فوری +خرید');
    await tester.pump();
    expect(find.text('فوری'), findsWidgets); // preview chip
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pumpAndSettle();
    final t = state.allTasks().firstWhere((t) => t.title == 'خرید سیمان');
    expect(t.priority, 3);
    expect(t.tags, ['خرید']);
    expect(t.kind, 'general');
    expect(t.dueAt, dayStart(DateTime.now()).add(const Duration(days: 1)).millisecondsSinceEpoch);
  });

  testWidgets('kanban: dragging a card to another column changes its status', (tester) async {
    bigScreen(tester);
    final state = await seed();
    await tester.pumpWidget(wrap(state, const DashboardPage(longPressDrag: false)));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('کانبان'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('kanban-todo')), findsOneWidget);

    final task = state.allTasks().firstWhere((t) => t.title == 'جلسهٔ امروز');
    expect(task.status, 'todo');
    final g = await tester.startGesture(tester.getCenter(find.text('جلسهٔ امروز')));
    await g.moveBy(const Offset(-30, 0));
    await tester.pump();
    await g.moveTo(tester.getCenter(find.byKey(const ValueKey('kanban-doing'))));
    await tester.pump();
    await g.up();
    await tester.pumpAndSettle();
    expect(task.status, 'doing');
  });

  testWidgets('Eisenhower: dropping into «do» makes the task urgent', (tester) async {
    bigScreen(tester);
    final state = await seed();
    final t = await state.addTask(title: 'بعداً شاید', priority: 0);
    await tester.pumpWidget(wrap(state, const DashboardPage(longPressDrag: false)));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('ماتریس آیزنهاور'));
    await tester.pumpAndSettle();
    expect(eisenhowerQuadrant(t), 'drop');
    final g = await tester.startGesture(tester.getCenter(find.text('بعداً شاید')));
    await g.moveBy(const Offset(0, -30));
    await tester.pump();
    await g.moveTo(tester.getCenter(find.byKey(const ValueKey('eisen-do'))));
    await tester.pump();
    await g.up();
    await tester.pumpAndSettle();
    expect(t.priority, 3);
    expect(eisenhowerQuadrant(t), 'do');
  });

  testWidgets('calendar view renders the Jalali month', (tester) async {
    bigScreen(tester);
    final state = await seed();
    await tester.pumpWidget(wrap(state, const DashboardPage(longPressDrag: false)));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('تقویم'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('cal-1')), findsOneWidget);
    expect(find.text('ش'), findsOneWidget);
  });

  testWidgets('narrow phone: list renders without overflow', (tester) async {
    tester.view.physicalSize = const Size(360, 740);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final state = await seed();
    await tester.pumpWidget(wrap(state, const DashboardPage(longPressDrag: false)));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('view-menu')), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
