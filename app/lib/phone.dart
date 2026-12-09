/// Phone number helpers: Persian/Arabic digits, +98 / 0098 / 0 prefixes.
String phoneKey(String? raw) {
  if (raw == null) return '';
  final fa = '۰۱۲۳۴۵۶۷۸۹';
  final ar = '٠١٢٣٤٥٦٧٨٩';
  final b = StringBuffer();
  for (final ch in raw.split('')) {
    final i = fa.indexOf(ch);
    final j = ar.indexOf(ch);
    if (i >= 0) {
      b.write(i);
    } else if (j >= 0) {
      b.write(j);
    } else if (RegExp(r'\d').hasMatch(ch)) {
      b.write(ch);
    }
  }
  final d = b.toString();
  return d.length > 10 ? d.substring(d.length - 10) : d;
}

bool samePhone(String? a, String? b) {
  final ka = phoneKey(a), kb = phoneKey(b);
  return ka.length >= 6 && ka == kb;
}

/// Finds phone-number-like sequences in free text (chat messages, file names).
List<String> extractPhones(String text) {
  final normalized = text.replaceAllMapped(RegExp('[۰-۹٠-٩]'), (m) => phoneKey(m[0]));
  return RegExp(r'(?:\+?98|0098|0)?9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}|(?:\+?98|0)\d{2,3}[\s\-]?\d{7,8}')
      .allMatches(normalized)
      .map((m) => m[0]!)
      .toList();
}
