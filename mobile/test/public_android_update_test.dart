import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:kusumavision_nms/core/env.dart';
import 'package:kusumavision_nms/core/providers.dart';
import 'package:kusumavision_nms/features/auth/server_setup.dart';
import 'package:kusumavision_nms/models/ftth.dart';
import 'package:kusumavision_nms/models/map_data.dart';

import 'support/fake_app.dart';

void main() {
  test('alamat server memakai HTTPS dan mempertahankan jalur instalasi', () {
    expect(Env.normalizeServerUrl('nms.example.test'), 'https://nms.example.test/api/v1');
    expect(Env.normalizeServerUrl('https://nms.example.test/nms/api/v1/'), 'https://nms.example.test/nms/api/v1');
    expect(Env.normalizeServerUrl('http://nms.example.test'), isNull);
    expect(Env.normalizeServerUrl('https://user@nms.example.test'), isNull);
    expect(Env.normalizeServerUrl('https://nms.example.test/?next=demo'), isNull);
  });

  test('peta memuat infrastruktur dan membalik pasangan koordinat GeoJSON', () {
    final data = MapData.fromJson({
      'ftth_nodes': [
        {'id': 1, 'type': 'otb', 'name': 'OTB Uji', 'latitude': -6.0, 'longitude': 110.0},
      ],
      'ftth_cables': [
        {
          'id': 2,
          'geometry': [
            [110.0, -6.0],
            [110.2, -6.3],
          ],
        },
      ],
      'ftth_splices': [
        {'id': 3},
      ],
      'ftth_records': [
        {'id': 4, 'title': 'Catatan Uji'},
      ],
      'ftth_node_links': [
        {'from_node_id': 1, 'to_node_id': 2},
      ],
    });
    expect(data.isEmpty, false);
    expect(data.ftth.map((asset) => asset.kind), [FtthKind.otb, FtthKind.cable, FtthKind.splice, FtthKind.record]);
    expect(data.ftth[1].points.last.latitude, -6.3);
    expect(data.ftth[1].points.last.longitude, 110.2);
    expect(data.nodeLinks.single, (from: 1, to: 2));
    expect(MapData.fromJson({}).isEmpty, true);
  });

  testWidgets('APK umum meminta alamat, menghapus sesi lama, dan dapat mengganti server', (tester) async {
    FlutterSecureStorage.setMockInitialValues({'api_token': 'token-uji-lama'});
    await tester.pumpWidget(const ServerSetup(initialThemeMode: ThemeMode.dark));
    await settle(tester);
    expect(find.text('Hubungkan ke NMS'), findsOneWidget);
    await tester.enterText(find.byType(TextField), 'nms-a.example.test');
    await tester.tap(find.text('Lanjut ke Login'));
    await settle(tester);
    expect(find.text('https://nms-a.example.test/api/v1'), findsOneWidget);
    expect(await kSecureStorage.read(key: 'api_token'), isNull);

    await tester.ensureVisible(find.text('Ubah server'));
    await tester.tap(find.text('Ubah server'));
    await settle(tester);
    await tester.enterText(find.byType(TextField), 'https://nms-b.example.test');
    await tester.tap(find.text('Lanjut ke Login'));
    await settle(tester);
    expect(find.text('https://nms-b.example.test/api/v1'), findsOneWidget);
    expect(await kSecureStorage.read(key: 'nms_server_url'), 'https://nms-b.example.test/api/v1');
  });

  testWidgets('inventaris membuka detail dan status core kabel', (tester) async {
    await pumpFakeApp(
      tester,
      fixtures: {
        '/ftth/cables': {
          'data': [
            {'id': 21, 'code': 'KBL-UJI', 'name': 'Kabel Uji', 'core_count': 2, 'used_cores': 1},
          ],
        },
        '/ftth/cables/21': {
          'cable': {'id': 21, 'name': 'Kabel Uji', 'from_node': 'OTB Uji', 'to_node': 'ODC Uji'},
          'cores': [
            {'core': 1, 'color': '#0000FF', 'status': 'used', 'to_node': 'ODC Uji'},
            {'core': 2, 'color': '#FF8800', 'status': 'free'},
          ],
        },
      },
    );
    tester.element(find.byType(Scaffold).last).push('/ftth');
    await settle(tester);
    await tester.tap(find.text('Kabel'));
    await settle(tester);
    await tester.tap(find.text('Kabel Uji'));
    await settle(tester);
    expect(find.text('Detail Kabel'), findsOneWidget);
    expect(find.text('Core 1'), findsOneWidget);
    expect(find.text('used · ODC Uji'), findsOneWidget);
    expect(find.text('Core 2'), findsOneWidget);
  });

  testWidgets('filter ONU dan Admin disable memakai hasil verifikasi API', (tester) async {
    await pumpFakeApp(
      tester,
      fixtures: {
        '/olts/1/unconfigured': {
          'data': [
            {
              'serial_number': 'ZTEG0800AAAA',
              'registered': true,
              'disabled_registrations': [
                {'slot': 3, 'port': 1, 'onu_id': 7},
              ],
            },
            {'serial_number': 'ZTEG0800BBBB', 'registered': false},
          ],
          'meta': {'ok': true},
        },
        '/olts/1/ports/3/1/onus': {
          'data': [
            {
              'olt_id': 1,
              'slot': 3,
              'port': 1,
              'onu_id': 7,
              'serial_number': 'ZTEG0800AAAA',
              'admin_state': 'disabled',
              'online': false,
            },
          ],
        },
      },
    );
    tester.element(find.byType(Scaffold).last).push('/olts/1/unconfigured');
    await settle(tester);
    expect(find.text('Terdaftar · Disable'), findsOneWidget);
    expect(find.text('Register'), findsOneWidget);
    await tester.tap(find.text('Semua'));
    await settle(tester);
    await tester.tap(find.text('Sudah Terdaftar').last);
    await settle(tester);
    expect(find.text('ZTEG0800BBBB'), findsNothing);
    await tester.tap(find.text('Slot 3 Port 1 · ONU ID 7'));
    await settle(tester);
    expect(find.text('Admin · disabled'), findsOneWidget);
  });
}
