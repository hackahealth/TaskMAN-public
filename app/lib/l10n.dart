import 'package:flutter/foundation.dart';

import 'l10n_en.dart';

/// Interface language (fa / en), calendar and digit style. The interface text is written in Persian in the code and
/// looked up here; content written by people (task titles, documents, briefs) is never translated.
class L10n {
  static String lang = 'fa';

  /// jalali | gregorian — independent of the language.
  static String calendar = 'jalali';

  /// fa | latin — independent of the language.
  static String digits = 'fa';

  /// Bumped on every change so the app rebuilds.
  static final ValueNotifier<int> changes = ValueNotifier(0);

  static bool get rtl => lang == 'fa';

  static void apply({String? lang, String? calendar, String? digits}) {
    L10n.lang = lang == 'en' ? 'en' : (lang == null ? L10n.lang : 'fa');
    if (calendar != null) L10n.calendar = calendar == 'gregorian' ? 'gregorian' : 'jalali';
    if (digits != null) L10n.digits = digits == 'latin' ? 'latin' : 'fa';
    changes.value++;
  }

  static String t(String fa) {
    final s = lang == 'fa' ? fa : (l10nEn[fa] ?? fa);
    return digits == 'fa' ? s : latinDigits(s);
  }

  static const _fa = '۰۱۲۳۴۵۶۷۸۹';

  /// Persian digits -> 0-9.
  static String latinDigits(String s) =>
      s.replaceAllMapped(RegExp('[۰-۹]'), (m) => '${_fa.indexOf(m[0]!)}');

  /// Numbers in the digit style the person chose.
  static String num(Object? v) {
    final s = v.toString();
    if (digits != 'fa') return latinDigits(s);
    return s.replaceAllMapped(RegExp(r'\d'), (m) => _fa[int.parse(m[0]!)]);
  }

  static String args(String fa, List<Object?> a) {
    var s = t(fa);
    for (var i = 0; i < a.length; i++) {
      s = s.replaceAll('{$i}', '${a[i]}');
    }
    return s;
  }
}

extension L10nString on String {
  String get tr => L10n.t(this);
  String trArgs(List<Object?> a) => L10n.args(this, a);
}
