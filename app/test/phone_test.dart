import 'package:flutter_test/flutter_test.dart';
import 'package:taskman/phone.dart';

void main() {
  test('phoneKey normalizes Iranian formats and Persian digits', () {
    expect(phoneKey('09121234567'), '9121234567');
    expect(phoneKey('+98 912 123 4567'), '9121234567');
    expect(phoneKey('0098-912-123-4567'), '9121234567');
    expect(phoneKey('۰۹۱۲۱۲۳۴۵۶۷'), '9121234567');
    expect(samePhone('+989121234567', '۰۹۱۲ ۱۲۳ ۴۵۶۷'), isTrue);
    expect(samePhone('123', '123'), isFalse); // too short to match
  });

  test('extractPhones finds numbers in messages and file names', () {
    expect(extractPhones('سلام، با ۰۹۱۲۱۲۳۴۵۶۷ تماس بگیرید').map(phoneKey), ['9121234567']);
    expect(extractPhones('call_+989351112233_20261101.m4a').map(phoneKey), ['9351112233']);
    expect(extractPhones('تلفن دفتر 021-88776655').map(phoneKey), ['2188776655']);
  });
}
