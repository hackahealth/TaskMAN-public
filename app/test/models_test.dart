import 'package:flutter_test/flutter_test.dart';
import 'package:taskman/models.dart';

void main() {
  test('project profile and codes round-trip through the local row', () {
    final p = Project.fromMap({
      'id': 'p1',
      'name': 'X',
      'code': 'RST-01',
      'client_name': 'کارفرما',
      'profile': {'address': 'تهران', 'companies': [{'name': 'A', 'role': 'مشاور'}]},
      'created_at': 1,
      'updated_at': 1,
    });
    expect(p.profileMap['address'], 'تهران');
    expect((p.profileMap['companies'] as List).first['name'], 'A');
    final back = Project.fromMap(p.toMap());
    expect(back.code, 'RST-01');
    expect(back.clientName, 'کارفرما');
    expect(back.profileMap['address'], 'تهران');
    expect(Project.fromMap({'id': 'p2', 'name': 'Y', 'profile': 'not json'}).profileMap, isEmpty);
  });

  test('files with a code or category are documents', () {
    ProjectFile f(Map<String, Object?> m) => ProjectFile.fromMap({'id': 'f', 'project_id': 'p', 'path': 'a.pdf', ...m});
    expect(f({}).isDocument, isFalse);
    expect(f({'category': 'other'}).isDocument, isFalse);
    expect(f({'category': 'letter'}).isDocument, isTrue);
    expect(f({'doc_code': 'RST-DOC-001', 'revision': '01'}).isDocument, isTrue);
  });
}
