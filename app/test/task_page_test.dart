import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:taskman/api.dart';
import 'package:taskman/settings.dart';
import 'package:taskman/ui/task_page.dart';

import 'ui_fakes.dart';

void main() {
  testWidgets('task page shows the 1.7 sections and edits checklist / status / timer', (tester) async {
    SharedPreferences.setMockInitialValues({});
    tester.view.physicalSize = const Size(1000, 4000);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final settings = await tester.runAsync(Settings.load);
    final state = fakeState();
    final p = await state.addProject('برج');
    final t = await state.addTask(title: 'نصب پنجره', projectId: p.id);
    final dep = await state.addTask(title: 'تحویل پنجره‌ها', projectId: p.id);
    await state.addLink(t.id, dep.id);
    t.delayRisk = DateTime(2026, 12, 1).millisecondsSinceEpoch;

    await tester.pumpWidget(
      Provider.value(
        value: settings!,
        child: Provider.value(value: Api(settings), child: wrap(state, TaskPage(taskId: t.id))),
      ),
    );
    await tester.pump(const Duration(milliseconds: 100));

    for (final s in ['چک‌لیست', 'تکرار و یادآوری', 'وابستگی‌ها', 'زمان صرف‌شده', 'گفتگو', 'خطر تأخیر', 'تحویل پنجره‌ها']) {
      expect(find.text(s), findsWidgets, reason: s);
    }

    // checklist: add an item, then tick it
    await tester.enterText(find.widgetWithText(TextField, 'مورد جدید چک‌لیست'), 'اندازه‌گیری');
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pump();
    expect(t.checklist.single.t, 'اندازه‌گیری');
    await tester.tap(find.byType(Checkbox).first);
    await tester.pump();
    expect(t.checklist.single.d, isTrue);

    // status chip
    await tester.tap(find.byKey(const ValueKey('status-doing')));
    await tester.pump();
    expect(t.status, 'doing');

    // timer
    await tester.tap(find.text('شروع زمان‌سنج'));
    await tester.pump();
    expect(state.runningTimer()?.taskId, t.id);

    // comment
    await tester.enterText(find.widgetWithText(TextField, 'نوشتن پیام…'), 'سلام');
    await tester.tap(find.byTooltip('ارسال'));
    await tester.pump();
    expect(state.comments(t.id).single.body, 'سلام');
    await state.stopTimer();
    await tester.pumpWidget(const SizedBox());
  });
}
