import 'package:flutter/foundation.dart' show kIsWeb, defaultTargetPlatform, TargetPlatform;
import 'package:flutter/material.dart';
import 'package:flutter_contacts/flutter_contacts.dart';

/// Opens the phone's contact picker (Android only). Returns null on web or when cancelled.
Future<({String name, String phone})?> pickPhoneContact(BuildContext context) async {
  if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return null;
  try {
    final c = await FlutterContacts.native.showPicker(properties: {ContactProperty.name, ContactProperty.phone});
    if (c == null || c.phones.isEmpty) return null;
    return (name: c.displayName ?? '', phone: c.phones.first.number);
  } catch (_) {
    return null;
  }
}
