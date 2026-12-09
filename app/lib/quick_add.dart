// Quick add: one line of Persian or English text → a task draft (pure; no Flutter, no I/O).
//
// Tokens (anywhere in the line, Persian / Arabic / Latin digits):
//   dates     امروز · فردا · پس‌فردا · شنبه … جمعه (next one) · هفته بعد · «۱۵ آذر [۱۴۰۴]» · 1403/09/15 · 09/15
//             today · tomorrow · monday … sunday · next week · 2026-11-20
//   time      ساعت ۱۰ · ساعت ۱۰:۳۰ · ۱۰:۳۰ · صبح / ظهر / عصر / بعدازظهر / شب · 10am · 5:30pm · at 10
//   project   #CODE or #name (underscores for spaces)
//   person    @name (underscores for spaces) · @initials · @من / @me
//   priority  !فوری !بالا !مهم !عادی !کم · !3 !2 !1 !0 · !urgent !high !normal !low
//   star      *  or ⭐
//   tags      +tag
//   repeat    هر روز · هر هفته · هر ماه · هر شنبه [و سه‌شنبه] · هر ۲ روز / هفته / ماه · every day/week/month · daily …

import 'package:shamsi_date/shamsi_date.dart';

import 'models.dart';
import 'store17.dart';

class QuickAddResult {
  String title = '';

  /// ms epoch; a date without a time is 00:00 of that day (a whole-day due date).
  int? dueAt;
  bool hasTime = false;
  String? projectId;

  /// #token that matched no project.
  String? projectQuery;
  List<int> assigneeIds = [];

  /// @tokens that matched nobody.
  List<String> unknownPeople = [];
  int? priority;
  bool starred = false;
  List<String> tags = [];
  Map<String, dynamic>? recurrence;

  bool get isEmpty => title.isEmpty && dueAt == null && projectId == null && assigneeIds.isEmpty;
}

const _faDigits = '۰۱۲۳۴۵۶۷۸۹';
const _arDigits = '٠١٢٣٤٥٦٧٨٩';

/// Same length as the input: Persian/Arabic digits → 0-9, Arabic ي/ك → ی/ک, lower-case Latin.
String normalizeQuickAdd(String s) {
  final b = StringBuffer();
  for (final ch in s.split('')) {
    var i = _faDigits.indexOf(ch);
    if (i < 0) i = _arDigits.indexOf(ch);
    if (i >= 0) {
      b.write('$i');
    } else if (ch == 'ي') {
      b.write('ی');
    } else if (ch == 'ك') {
      b.write('ک');
    } else {
      b.write(ch.toLowerCase().length == 1 ? ch.toLowerCase() : ch);
    }
  }
  return b.toString();
}

const _jMonths = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];

/// Persian weekday names → 0 = Saturday … 6 = Friday. Longer spellings first.
const _faWeekdays = <String, int>{
  'سه[\\s‌]?شنبه': 3,
  'یک[\\s‌]?شنبه': 1,
  'دو[\\s‌]?شنبه': 2,
  'چهار[\\s‌]?شنبه': 4,
  'پنج[\\s‌]?شنبه': 5,
  'شنبه': 0,
  'جمعه': 6,
};
const _enWeekdays = <String, int>{
  'saturday': 0,
  'sunday': 1,
  'monday': 2,
  'tuesday': 3,
  'wednesday': 4,
  'thursday': 5,
  'friday': 6,
};

const _b = r'(?<![^\s])'; // token start: line start or whitespace
const _e = r'(?![^\s.,،؛!?])'; // token end: line end, whitespace or punctuation

String get _faWeekdayAlt => _faWeekdays.keys.join('|');
String get _enWeekdayAlt => _enWeekdays.keys.join('|');

int _faWeekdayIndex(String word) {
  for (final e in _faWeekdays.entries) {
    if (RegExp('^(?:${e.key})\$').hasMatch(word)) return e.value;
  }
  return -1;
}

int _satIndex(DateTime d) => (d.weekday + 1) % 7;
DateTime _day(DateTime d) => DateTime(d.year, d.month, d.day);

/// The next [weekday] strictly after today (on a Saturday, «شنبه» means next Saturday).
DateTime _nextWeekday(DateTime now, int weekday) {
  var diff = (weekday - _satIndex(now)) % 7;
  if (diff == 0) diff = 7;
  return _day(now).add(Duration(days: diff));
}

QuickAddResult parseQuickAdd(
  String text, {
  DateTime? now,
  List<Project>? projects,
  List<Person>? people,
  int? meId,
}) {
  final r = QuickAddResult();
  final n = now ?? DateTime.now();
  final orig = text;
  final norm = normalizeQuickAdd(text);
  final removed = List<bool>.filled(orig.length, false);

  String masked() {
    final b = StringBuffer();
    for (var i = 0; i < norm.length; i++) {
      b.write(removed[i] ? ' ' : norm[i]);
    }
    return b.toString();
  }

  void cut(Match m) {
    for (var i = m.start; i < m.end; i++) {
      removed[i] = true;
    }
  }

  /// Runs [pattern] over the not-yet-consumed text; [f] returns true to consume the match.
  void each(String pattern, bool Function(Match m) f, {bool once = false}) {
    for (final m in RegExp(pattern, caseSensitive: false).allMatches(masked()).toList()) {
      if (f(m)) {
        cut(m);
        if (once) return;
      }
    }
  }

  DateTime? date;
  int? hour, minute;
  String? dayPart;

  // ---------- recurrence ----------
  Map<String, dynamic> rec(String freq, {int every = 1, List<int>? weekdays, int? monthDay}) => {
    'freq': freq,
    'every': every,
    'weekdays': weekdays ?? <int>[],
    'month_day': monthDay,
    'mode': 'calendar',
    'until': null,
    'count': null,
  };
  final wdList = '(?:$_faWeekdayAlt)(?:[\\s‌]*(?:و|،|,)[\\s‌]*(?:$_faWeekdayAlt))*';
  each('$_bهر[\\s‌]+($wdList)$_e', (m) {
    final days = <int>{};
    for (final w in RegExp(_faWeekdayAlt).allMatches(m[1]!)) {
      final i = _faWeekdayIndex(w[0]!);
      if (i >= 0) days.add(i);
    }
    final list = days.toList()..sort();
    r.recurrence = rec('weekly', weekdays: list);
    date ??= _nextWeekdayOrToday(n, list);
    return true;
  }, once: true);
  each('$_b(?:every|each)\\s+($_enWeekdayAlt)$_e', (m) {
    final i = _enWeekdays[m[1]!.toLowerCase()]!;
    r.recurrence = rec('weekly', weekdays: [i]);
    date ??= _nextWeekdayOrToday(n, [i]);
    return true;
  }, once: true);
  each('$_bهر[\\s‌]+(?:(\\d{1,3})[\\s‌]*)?(روز|هفته|ماه)$_e', (m) {
    if (r.recurrence != null) return false;
    final every = int.tryParse(m[1] ?? '') ?? 1;
    r.recurrence = switch (m[2]) {
      'روز' => rec('daily', every: every),
      'هفته' => rec('weekly', every: every),
      _ => rec('monthly', every: every),
    };
    return true;
  }, once: true);
  each('$_b(?:every\\s+(?:(\\d{1,3})\\s+)?(days?|weeks?|months?)|(daily|weekly|monthly))$_e', (m) {
    if (r.recurrence != null) return false;
    final every = int.tryParse(m[1] ?? '') ?? 1;
    final unit = (m[2] ?? m[3])!.toLowerCase();
    r.recurrence = unit.startsWith('d')
        ? rec('daily', every: every)
        : unit.startsWith('w')
        ? rec('weekly', every: every)
        : rec('monthly', every: every);
    return true;
  }, once: true);

  // ---------- explicit dates ----------
  each('$_b(\\d{4})[/\\-.](\\d{1,2})[/\\-.](\\d{1,2})$_e', (m) {
    final y = int.parse(m[1]!), mo = int.parse(m[2]!), d = int.parse(m[3]!);
    try {
      date = y > 1700 ? DateTime(y, mo, d) : Jalali(y, mo, d).toDateTime();
      return true;
    } catch (_) {
      return false;
    }
  }, once: true);
  if (date == null) {
    each('$_b(\\d{1,2})/(\\d{1,2})$_e', (m) {
      final mo = int.parse(m[1]!), d = int.parse(m[2]!);
      final dt = _jalaliUpcoming(n, mo, d);
      if (dt == null) return false;
      date = dt;
      return true;
    }, once: true);
  }
  if (date == null) {
    each('$_b(\\d{1,2})[\\s‌]*(?:ام|م)?[\\s‌]+(${_jMonths.join('|')})(?:[\\s‌]+(\\d{4}))?$_e', (m) {
      final d = int.parse(m[1]!), mo = _jMonths.indexOf(m[2]!) + 1;
      DateTime? dt;
      if (m[3] != null) {
        try {
          dt = Jalali(int.parse(m[3]!), mo, d).toDateTime();
        } catch (_) {}
      } else {
        dt = _jalaliUpcoming(n, mo, d);
      }
      if (dt == null) return false;
      date = dt;
      return true;
    }, once: true);
  }

  // ---------- relative dates ----------
  if (date == null) {
    each('$_b(امروز|today|پس[\\s‌]?فردا|day after tomorrow|فردا|tomorrow)$_e', (m) {
      final w = m[1]!.toLowerCase();
      final add = (w == 'امروز' || w == 'today')
          ? 0
          : (w == 'فردا' || w == 'tomorrow')
          ? 1
          : 2;
      date = _day(n).add(Duration(days: add));
      return true;
    }, once: true);
  }
  if (date == null) {
    each('$_b(?:هفته[\\s‌]*(?:ی|ٔ)?[\\s‌]+(?:بعد|آینده|دیگه|دیگر)|next week)$_e', (m) {
      date = _nextWeekday(n, 0);
      return true;
    }, once: true);
  }
  if (date == null) {
    each('$_b(?:(?:next|this|on)\\s+)?($_enWeekdayAlt|$_faWeekdayAlt)(?:[\\s‌]+(?:بعد|آینده))?$_e', (m) {
      final w = m[1]!.toLowerCase();
      final i = _enWeekdays[w] ?? _faWeekdayIndex(w);
      if (i < 0) return false;
      date = _nextWeekday(n, i);
      return true;
    }, once: true);
  }

  // ---------- time ----------
  each('$_b(?:ساعت|at)[\\s‌]*(\\d{1,2})(?::(\\d{2}))?$_e', (m) {
    final h = int.parse(m[1]!), mi = int.tryParse(m[2] ?? '') ?? 0;
    if (h > 23 || mi > 59) return false;
    hour = h;
    minute = mi;
    return true;
  }, once: true);
  each('$_b(\\d{1,2})(?::(\\d{2}))?[\\s]*(am|pm)$_e', (m) {
    if (hour != null) return false;
    var h = int.parse(m[1]!);
    final mi = int.tryParse(m[2] ?? '') ?? 0;
    if (h < 1 || h > 12 || mi > 59) return false;
    if (m[3]!.toLowerCase() == 'pm' && h < 12) h += 12;
    if (m[3]!.toLowerCase() == 'am' && h == 12) h = 0;
    hour = h;
    minute = mi;
    return true;
  }, once: true);
  each('$_b(\\d{1,2}):(\\d{2})$_e', (m) {
    if (hour != null) return false;
    final h = int.parse(m[1]!), mi = int.parse(m[2]!);
    if (h > 23 || mi > 59) return false;
    hour = h;
    minute = mi;
    return true;
  }, once: true);
  each('$_b(صبح|ظهر|بعد[\\s‌]?از[\\s‌]?ظهر|عصر|شب|morning|noon|afternoon|evening|tonight)$_e', (m) {
    dayPart = m[1]!.replaceAll(RegExp('[\\s‌]'), '').toLowerCase();
    return true;
  }, once: true);
  if (dayPart != null) {
    final pm = ['بعدازظهر', 'عصر', 'شب', 'afternoon', 'evening', 'tonight'].contains(dayPart);
    if (hour == null) {
      hour = switch (dayPart) {
        'صبح' || 'morning' => 9,
        'ظهر' || 'noon' => 12,
        'بعدازظهر' || 'afternoon' => 15,
        'عصر' || 'evening' => 17,
        _ => 20,
      };
      minute = 0;
    } else if (pm && hour! < 12) {
      hour = hour! + 12;
    } else if ((dayPart == 'ظهر' || dayPart == 'noon') && hour! < 5) {
      hour = hour! + 12;
    }
  }

  if (date != null || hour != null) {
    final d = date ?? _day(n);
    r.dueAt = DateTime(d.year, d.month, d.day, hour ?? 0, minute ?? 0).millisecondsSinceEpoch;
    r.hasTime = hour != null;
  }
  if (r.recurrence != null) {
    final base = r.dueAt == null ? n : DateTime.fromMillisecondsSinceEpoch(r.dueAt!);
    if (r.recurrence!['freq'] == 'monthly') r.recurrence!['month_day'] = Jalali.fromDateTime(base).day;
    if (r.recurrence!['freq'] == 'weekly' && (r.recurrence!['weekdays'] as List).isEmpty) {
      r.recurrence!['weekdays'] = [_satIndex(base)];
    }
  }

  // ---------- project ----------
  each('$_b#(\\S+)', (m) {
    final q = m[1]!;
    final p = _matchProject(q, projects ?? const []);
    if (p != null) {
      r.projectId = p.id;
    } else {
      r.projectQuery = q;
    }
    return true;
  }, once: true);

  // ---------- people ----------
  each('$_b@(\\S+)', (m) {
    final q = m[1]!;
    int? id;
    if ((q == 'من' || q == 'me') && meId != null) {
      id = meId;
    } else {
      id = _matchPerson(q, people ?? const [])?.id;
    }
    if (id != null) {
      if (!r.assigneeIds.contains(id)) r.assigneeIds.add(id);
    } else {
      r.unknownPeople.add(orig.substring(m.start + 1, m.end));
    }
    return true;
  });

  // ---------- priority / star / tags ----------
  each('$_b!(\\S+)', (m) {
    final p = switch (m[1]!.toLowerCase()) {
      '3' || 'فوری' || 'urgent' => 3,
      '2' || 'بالا' || 'مهم' || 'high' => 2,
      '1' || 'عادی' || 'normal' => 1,
      '0' || 'کم' || 'پایین' || 'low' => 0,
      _ => -1,
    };
    if (p < 0) return false;
    r.priority = p;
    return true;
  }, once: true);
  each('$_b(?:\\*|⭐)$_e', (m) {
    r.starred = true;
    return true;
  });
  each('$_b\\+([^\\s+]+)', (m) {
    final tag = orig.substring(m.start + 1, m.end).replaceAll('_', ' ');
    if (!r.tags.contains(tag)) r.tags.add(tag);
    return true;
  });

  // ---------- title: what is left, in the original spelling ----------
  final b = StringBuffer();
  for (var i = 0; i < orig.length; i++) {
    b.write(removed[i] ? ' ' : orig[i]);
  }
  r.title = b.toString().replaceAll(RegExp(r'\s+'), ' ').trim();
  return r;
}

DateTime _nextWeekdayOrToday(DateTime now, List<int> weekdays) {
  if (weekdays.isEmpty) return _day(now);
  final today = _satIndex(now);
  var best = 8;
  for (final w in weekdays) {
    final diff = (w - today) % 7;
    if (diff < best) best = diff;
  }
  return _day(now).add(Duration(days: best));
}

/// Jalali month/day in the current Jalali year, or next year when it has already passed.
DateTime? _jalaliUpcoming(DateTime now, int month, int day) {
  if (month < 1 || month > 12 || day < 1 || day > 31) return null;
  final j = Jalali.fromDateTime(now);
  try {
    var dt = Jalali(j.year, month, day).toDateTime();
    if (dt.isBefore(_day(now))) dt = Jalali(j.year + 1, month, day).toDateTime();
    return dt;
  } catch (_) {
    return null;
  }
}

String _key(String s) => normalizeQuickAdd(s).replaceAll(RegExp('[\\s_\\-‌]'), '');

Project? _matchProject(String q, List<Project> projects) {
  final k = _key(q);
  if (k.isEmpty) return null;
  final live = projects.where((p) => !p.deleted).toList();
  return live.where((p) => p.code != null && _key(p.code!) == k).firstOrNull ??
      live.where((p) => _key(p.name) == k).firstOrNull ??
      live.where((p) => _key(p.name).startsWith(k)).firstOrNull;
}

Person? _matchPerson(String q, List<Person> people) {
  final k = _key(q);
  if (k.isEmpty) return null;
  return people.where((p) => _key(p.name) == k).firstOrNull ??
      people.where((p) => p.initials.isNotEmpty && _key(p.initials) == k).firstOrNull ??
      people.where((p) => _key(p.name).startsWith(k)).firstOrNull ??
      people.where((p) => p.name.split(RegExp(r'\s+')).any((w) => _key(w) == k)).firstOrNull;
}
