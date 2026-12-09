import 'package:flutter_test/flutter_test.dart';
import 'package:shamsi_date/shamsi_date.dart';
import 'package:taskman/models.dart';
import 'package:taskman/quick_add.dart';
import 'package:taskman/store17.dart';

void main() {
  // Sunday 15 Nov 2026, 10:00 (Jalali 1405/08/24). Saturday-first weekday index = 1.
  final now = DateTime(2026, 11, 15, 10);
  final projects = [
    Project(id: 'p1', name: 'پروژه نمونه', code: 'RST', createdAt: 0, updatedAt: 0),
    Project(id: 'p2', name: 'Tower B', createdAt: 0, updatedAt: 0),
  ];
  const people = [
    Person(id: 7, name: 'علی رضایی', initials: 'ع‌ر'),
    Person(id: 8, name: 'Sara Ahmadi', initials: 'SA'),
  ];
  QuickAddResult p(String s) => parseQuickAdd(s, now: now, projects: projects, people: people, meId: 1);
  int at(int y, int m, int d, [int h = 0, int mi = 0]) => DateTime(y, m, d, h, mi).millisecondsSinceEpoch;

  group('dates', () {
    test('today / tomorrow / day after', () {
      expect(p('خرید امروز').dueAt, at(2026, 11, 15));
      expect(p('خرید امروز').hasTime, isFalse);
      expect(p('خرید فردا').dueAt, at(2026, 11, 16));
      expect(p('خرید پس‌فردا').dueAt, at(2026, 11, 17));
      expect(p('خرید پس فردا').dueAt, at(2026, 11, 17));
      expect(p('buy milk tomorrow').dueAt, at(2026, 11, 16));
      expect(p('buy milk today').title, 'buy milk');
    });

    test('weekday names give the next one (Saturday-first week)', () {
      expect(p('جلسه شنبه').dueAt, at(2026, 11, 21));
      expect(p('جلسه سه‌شنبه').dueAt, at(2026, 11, 17));
      expect(p('جلسه سه شنبه').dueAt, at(2026, 11, 17));
      expect(p('جلسه سه شنبه').title, 'جلسه');
      expect(p('جلسه دوشنبه').dueAt, at(2026, 11, 16));
      expect(p('جلسه پنجشنبه').dueAt, at(2026, 11, 19));
      expect(p('جلسه جمعه').dueAt, at(2026, 11, 20));
      // today is Sunday: «یکشنبه» means next week's.
      expect(p('جلسه یکشنبه').dueAt, at(2026, 11, 22));
      expect(p('meeting friday').dueAt, at(2026, 11, 20));
    });

    test('next week = next Saturday', () {
      expect(p('گزارش هفته بعد').dueAt, at(2026, 11, 21));
      expect(p('گزارش هفته بعد').title, 'گزارش');
      expect(p('report next week').dueAt, at(2026, 11, 21));
    });

    test('Jalali day + month name, with and without year', () {
      final r = p('تحویل ۱۵ آذر');
      expect(r.dueAt, Jalali(1405, 9, 15).toDateTime().millisecondsSinceEpoch);
      expect(r.title, 'تحویل');
      // already passed this Jalali year → next year
      expect(p('تمدید ۱ مهر').dueAt, Jalali(1406, 7, 1).toDateTime().millisecondsSinceEpoch);
      expect(p('تمدید ۱ مهر ۱۴۰۵').dueAt, Jalali(1405, 7, 1).toDateTime().millisecondsSinceEpoch);
    });

    test('numeric dates with Persian, Arabic and Latin digits', () {
      final j = Jalali(1403, 9, 15).toDateTime().millisecondsSinceEpoch;
      expect(p('x 1403/09/15').dueAt, j);
      expect(p('x ۱۴۰۳/۰۹/۱۵').dueAt, j);
      expect(p('x ١٤٠٣/٠٩/١٥').dueAt, j);
      expect(p('x 1403-9-15').dueAt, j);
      expect(p('x 2026-12-01').dueAt, at(2026, 12, 1));
      expect(p('x ۰۹/۱۵').dueAt, Jalali(1405, 9, 15).toDateTime().millisecondsSinceEpoch);
      expect(p('x 1403/13/40').dueAt, isNull);
    });
  });

  group('time', () {
    test('ساعت and HH:MM', () {
      final r = p('تماس فردا ساعت ۱۰');
      expect(r.dueAt, at(2026, 11, 16, 10));
      expect(r.hasTime, isTrue);
      expect(r.title, 'تماس');
      expect(p('تماس فردا ساعت ۱۰:۳۰').dueAt, at(2026, 11, 16, 10, 30));
      expect(p('تماس ۱۴:۱۵').dueAt, at(2026, 11, 15, 14, 15));
    });

    test('day parts', () {
      expect(p('تماس ساعت ۵ عصر').dueAt, at(2026, 11, 15, 17));
      expect(p('تماس فردا صبح').dueAt, at(2026, 11, 16, 9));
      expect(p('تماس فردا عصر').dueAt, at(2026, 11, 16, 17));
      expect(p('تماس ساعت ۸ شب').dueAt, at(2026, 11, 15, 20));
      expect(p('تماس ساعت ۲ بعدازظهر').dueAt, at(2026, 11, 15, 14));
      expect(p('تماس ساعت ۹ صبح').dueAt, at(2026, 11, 15, 9));
    });

    test('English am/pm', () {
      expect(p('call 5pm tomorrow').dueAt, at(2026, 11, 16, 17));
      expect(p('call 9:30am').dueAt, at(2026, 11, 15, 9, 30));
      expect(p('call at 11').dueAt, at(2026, 11, 15, 11));
      expect(p('call 12am').dueAt, at(2026, 11, 15, 0));
    });

    test('invalid times stay in the title', () {
      final r = p('کد 25:99');
      expect(r.dueAt, isNull);
      expect(r.title, 'کد 25:99');
    });
  });

  group('project, people, priority, star, tags', () {
    test('#project by code, name or prefix; unknown kept as query', () {
      expect(p('x #RST').projectId, 'p1');
      expect(p('x #rst').projectId, 'p1');
      expect(p('x #پروژه_نمونه').projectId, 'p1');
      expect(p('x #Tower').projectId, 'p2');
      final r = p('x #nothing');
      expect(r.projectId, isNull);
      expect(r.projectQuery, 'nothing');
      expect(r.title, 'x');
    });

    test('@person by name, first name, initials, me; unknown reported', () {
      expect(p('x @علی').assigneeIds, [7]);
      expect(p('x @علی_رضایی').assigneeIds, [7]);
      expect(p('x @SA').assigneeIds, [8]);
      expect(p('x @sara @علی').assigneeIds, [8, 7]);
      expect(p('x @من').assigneeIds, [1]);
      expect(p('x @me').assigneeIds, [1]);
      final r = p('x @حسن');
      expect(r.assigneeIds, isEmpty);
      expect(r.unknownPeople, ['حسن']);
    });

    test('!priority words and numbers', () {
      expect(p('x !فوری').priority, 3);
      expect(p('x !بالا').priority, 2);
      expect(p('x !مهم').priority, 2);
      expect(p('x !عادی').priority, 1);
      expect(p('x !کم').priority, 0);
      expect(p('x !3').priority, 3);
      expect(p('x !۲').priority, 2);
      expect(p('x !0').priority, 0);
      expect(p('x !urgent').priority, 3);
      expect(p('x !low').priority, 0);
      final r = p('x !چیز');
      expect(r.priority, isNull);
      expect(r.title, 'x !چیز');
      expect(p('x').priority, isNull);
    });

    test('star and tags', () {
      expect(p('x *').starred, isTrue);
      expect(p('x ⭐').starred, isTrue);
      expect(p('x*y').starred, isFalse);
      final r = p('خرید +خرید +کارگاه_مرکزی +خرید');
      expect(r.tags, ['خرید', 'کارگاه مرکزی']);
      expect(r.title, 'خرید');
    });
  });

  group('recurrence', () {
    test('daily / weekly / monthly / every N', () {
      final d = p('ورزش هر روز');
      expect(d.recurrence!['freq'], 'daily');
      expect(d.recurrence!['every'], 1);
      expect(d.recurrence!['mode'], 'calendar');
      expect(d.title, 'ورزش');
      final w = p('گزارش هر هفته');
      expect(w.recurrence!['freq'], 'weekly');
      expect(w.recurrence!['weekdays'], [1]);
      final m = p('اجاره هر ماه');
      expect(m.recurrence!['freq'], 'monthly');
      expect(m.recurrence!['month_day'], 24);
      final n3 = p('آبیاری هر ۳ روز');
      expect(n3.recurrence!['freq'], 'daily');
      expect(n3.recurrence!['every'], 3);
      expect(p('x every 2 weeks').recurrence!['every'], 2);
      expect(p('x monthly').recurrence!['freq'], 'monthly');
    });

    test('weekday recurrence sets weekdays and the first due date', () {
      final r = p('جلسه هر شنبه ساعت ۹');
      expect(r.recurrence!['freq'], 'weekly');
      expect(r.recurrence!['weekdays'], [0]);
      expect(r.dueAt, at(2026, 11, 21, 9));
      expect(r.title, 'جلسه');
      final two = p('کلاس هر دوشنبه و چهارشنبه');
      expect(two.recurrence!['weekdays'], [2, 4]);
      expect(two.dueAt, at(2026, 11, 16));
      expect(p('x every monday').recurrence!['weekdays'], [2]);
    });

    test('monthly day follows the due date', () {
      final r = p('قسط هر ماه ۵ آذر');
      expect(r.recurrence!['month_day'], 5);
    });
  });

  test('everything together, original digits kept in the title', () {
    final r = p('خرید ۲ کیسه سیمان فردا ساعت ۱۰ #RST @علی !فوری * +خرید');
    expect(r.title, 'خرید ۲ کیسه سیمان');
    expect(r.dueAt, at(2026, 11, 16, 10));
    expect(r.projectId, 'p1');
    expect(r.assigneeIds, [7]);
    expect(r.priority, 3);
    expect(r.starred, isTrue);
    expect(r.tags, ['خرید']);
    final e = p('Call client tomorrow 9am #Tower @sara !high +sales');
    expect(e.title, 'Call client');
    expect(e.dueAt, at(2026, 11, 16, 9));
    expect(e.projectId, 'p2');
    expect(e.assigneeIds, [8]);
    expect(e.priority, 2);
    expect(e.tags, ['sales']);
  });

  test('plain text is just a title', () {
    final r = p('  یک کار ساده   بدون نشانه ');
    expect(r.title, 'یک کار ساده بدون نشانه');
    expect(r.dueAt, isNull);
    expect(r.recurrence, isNull);
    expect(r.tags, isEmpty);
    expect(parseQuickAdd('').isEmpty, isTrue);
  });
}
