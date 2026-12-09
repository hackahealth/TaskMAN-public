import 'package:flutter_test/flutter_test.dart';
import 'package:taskman/l10n.dart';
import 'package:taskman/l10n_en.dart';
import 'package:taskman/ui/common.dart';

void main() {
  tearDown(() => L10n.apply(lang: 'fa', calendar: 'jalali', digits: 'fa'));

  test('Persian is the source; English comes from the table', () {
    expect('تنظیمات'.tr, 'تنظیمات');
    L10n.apply(lang: 'en');
    expect('تنظیمات'.tr, 'Settings');
    expect('{0} دقیقه پیش'.trArgs([5]), '5 minutes ago');
    expect('متنی که در جدول نیست'.tr, 'متنی که در جدول نیست');
  });

  test('every English entry keeps the placeholders of its Persian text', () {
    final ph = RegExp(r'\{\d\}');
    for (final e in l10nEn.entries) {
      final a = ph.allMatches(e.key).map((m) => m[0]).toSet();
      final b = ph.allMatches(e.value).map((m) => m[0]).toSet();
      expect(b, a, reason: e.key);
      expect(RegExp('[؀-ۿ]').hasMatch(e.value), false, reason: e.key);
    }
  });

  test('digits and calendar are independent of the language', () {
    final ms = DateTime(2026, 3, 21, 9, 5).millisecondsSinceEpoch;
    expect(faDigits(120), '۱۲۰');
    expect(jDate(ms), '۱۴۰۵/۰۱/۰۱');
    L10n.apply(digits: 'latin');
    expect(faDigits(120), '120');
    expect(jDate(ms), '1405/01/01');
    expect('۳۰ روز اخیر'.tr, '30 روز اخیر');
    L10n.apply(lang: 'en', calendar: 'gregorian', digits: 'fa');
    expect(jDate(ms, time: true), '۲۰۲۶-۰۳-۲۱ ۰۹:۰۵');
    L10n.apply(lang: 'en', calendar: 'gregorian', digits: 'latin');
    expect(jDate(ms), '2026-03-21');
    expect(L10n.rtl, false);
  });
}
