import 'package:flutter_test/flutter_test.dart';
import 'package:taskman/models.dart';
import 'package:taskman/task_logic.dart';
import 'package:taskman/ui/deep_link.dart';

void main() {
  final now = DateTime(2026, 11, 15, 10); // Sunday
  Task task({int priority = 1, int? due, bool starred = false, String status = 'todo'}) =>
      Task(id: 't${DateTime.now().microsecondsSinceEpoch}', title: 'x', priority: priority, dueAt: due, status: status, createdAt: 0, updatedAt: 0)
        ..starred = starred;
  int at(int d, [int h = 0]) => DateTime(2026, 11, d, h).millisecondsSinceEpoch;

  test('weeks start on Saturday', () {
    expect(weekStart(now), DateTime(2026, 11, 14));
    expect(satIndex(DateTime(2026, 11, 14)), 0);
    expect(satIndex(DateTime(2026, 11, 20)), 6);
  });

  test('whole-day due dates are overdue only after the day', () {
    expect(isOverdue(task(due: at(15)), now: now), isFalse);
    expect(isOverdue(task(due: at(14)), now: now), isTrue);
    expect(isOverdue(task(due: at(15, 9)), now: now), isTrue);
    expect(isOverdue(task(due: at(14), status: 'done'), now: now), isFalse);
  });

  test('Eisenhower quadrants follow the contract', () {
    expect(eisenhowerQuadrant(task(priority: 3), now: now), 'do');
    expect(eisenhowerQuadrant(task(priority: 2, due: at(16)), now: now), 'do');
    expect(eisenhowerQuadrant(task(priority: 2, due: at(25)), now: now), 'plan');
    expect(eisenhowerQuadrant(task(starred: true), now: now), 'plan');
    expect(eisenhowerQuadrant(task(due: at(17)), now: now), 'delegate');
    expect(eisenhowerQuadrant(task(due: at(18)), now: now), 'drop');
    expect(eisenhowerQuadrant(task(), now: now), 'drop');
  });

  test('moving between quadrants lands in that quadrant', () {
    for (final q in ['do', 'plan', 'delegate', 'drop']) {
      final t = task(priority: 1, starred: true);
      moveToQuadrant(t, q, now: now);
      expect(eisenhowerQuadrant(t, now: now), q, reason: q);
    }
  });

  test('important ordering: overdue, priority, due, starred', () {
    final a = task(priority: 1, due: at(10));
    final b = task(priority: 3, due: at(20));
    final c = task(priority: 3, due: at(18));
    final d = task(priority: 3, due: at(18), starred: true);
    final l = [b, c, a, d]..sort((x, y) => importantCompare(x, y, now: now));
    expect(l.first, a);
    expect(l.last, b);
    expect(l.indexOf(d) < l.indexOf(b), isTrue);
  });

  test('filters round-trip through JSON', () {
    final f = TaskFilter(projectId: 'p', priorityMin: 2, tag: 'x', status: 'doing');
    final g = TaskFilter.fromJson(f.toJson());
    expect(g.toJson(), f.toJson());
    expect(TaskFilter().isEmpty, isTrue);
    final t = task(priority: 3, status: 'doing')
      ..projectId = 'p'
      ..tags = ['x'];
    expect(g.matches(t), isTrue);
    expect(g.matches(t..priority = 1), isFalse);
  });

  test('deep link route names', () {
    expect(taskIdFromRoute('/task/abc-123'), 'abc-123');
    expect(taskIdFromRoute('/task/abc-123/'), 'abc-123');
    expect(taskIdFromRoute('/task/a%20b'), 'a b');
    expect(taskIdFromRoute('/'), isNull);
    expect(taskIdFromRoute('/task'), isNull);
    expect(taskIdFromRoute(null), isNull);
  });
}
