import 'dart:typed_data';

import 'package:dio/dio.dart';

import '../../models/alarm.dart';
import '../../models/ftth.dart';
import '../../models/map_data.dart';
import '../../models/odp.dart';
import '../../models/olt.dart';
import '../../models/onu.dart';
import '../../models/search_result.dart';
import '../../models/summary.dart';
import '../../models/user.dart';
import 'api_exception.dart';

/// Repository REST API v1 — semua panggilan HTTP terpusat di sini dan
/// mengembalikan model, bukan Map mentah. Error dibungkus [ApiException].
class NmsApi {
  NmsApi(this._dio);

  final Dio _dio;

  Future<T> _run<T>(Future<Response> Function() call, T Function(dynamic data) map) async {
    try {
      final res = await call();
      return map(res.data);
    } on DioException catch (e) {
      throw ApiException.fromDio(e);
    }
  }

  // ---- Auth ----------------------------------------------------------------

  /// Login → kembalikan (token, user).
  Future<({String token, AppUser user})> login({
    required String email,
    required String password,
    required String deviceName,
  }) {
    return _run(
      () => _dio.post('/auth/login', data: {
        'email': email,
        'password': password,
        'device_name': deviceName,
      }),
      (data) {
        final d = data['data'] as Map<String, dynamic>;
        return (
          token: d['token'] as String,
          user: AppUser.fromJson(d['user'] as Map<String, dynamic>),
        );
      },
    );
  }

  Future<AppUser> me() =>
      _run(() => _dio.get('/me'), (d) => AppUser.fromJson(d['data'] as Map<String, dynamic>));

  /// Cabut token login; [fcmToken] ikut dicabut supaya ponsel ini berhenti menerima alarm.
  Future<void> logout({String? fcmToken}) => _run(
        () => _dio.post('/auth/logout', data: {
          if (fcmToken != null && fcmToken.isNotEmpty) 'fcm_token': fcmToken,
        }),
        (_) {},
      );

  // ---- Perangkat FCM -------------------------------------------------------

  Future<void> registerDevice(String token, {String? deviceName}) => _run(
        () => _dio.post('/devices', data: {
          'token': token,
          if (deviceName != null) 'device_name': deviceName,
          'platform': 'android',
        }),
        (_) {},
      );

  Future<void> deleteDevice(String token) => _run(
        () => _dio.delete('/devices', data: {'token': token}),
        (_) {},
      );

  /// Kirim notifikasi tes ke perangkat user saat ini → {ok, message}.
  Future<({bool ok, String message})> testPush() => _run(
        () => _dio.post('/devices/test'),
        (d) => (
          ok: (d['data']?['ok'] ?? false) as bool,
          message: (d['data']?['message'] ?? '') as String,
        ),
      );

  Future<FtthPage> ftthInventory(FtthKind kind, int page) => _run(
    () => _dio.get(kind.listPath, queryParameters: {'page': page, 'per_page': 50}),
    (d) => (
      items: (d['data'] as List).cast<Map<String, dynamic>>().map((row) => FtthAsset(kind, row)).toList(),
      lastPage: d['meta']?['last_page'] as int? ?? 1,
    ),
  );

  Future<Map<String, dynamic>> ftthDetail(FtthKind kind, int id) => _run(
    () => _dio.get('${kind.detailPath}/$id'),
    (d) => (kind == FtthKind.cable ? d : d['data']) as Map<String, dynamic>,
  );

  // ---- Read ----------------------------------------------------------------

  Future<DashboardSummary> summary() => _run(
        () => _dio.get('/summary'),
        (d) => DashboardSummary.fromJson(d['data'] as Map<String, dynamic>),
      );

  Future<List<OltSummary>> olts() => _run(
        () => _dio.get('/olts'),
        (d) => ((d['data'] ?? []) as List)
            .map((e) => OltSummary.fromJson(e as Map<String, dynamic>))
            .toList(),
      );

  Future<OltDetail> olt(int id) => _run(
        () => _dio.get('/olts/$id'),
        (d) => OltDetail.fromJson(d['data'] as Map<String, dynamic>),
      );

  Future<String> updateOltSystemName(int id, String name) => _run(
    () => _dio.put('/olts/$id/system-name', data: {'sys_name': name}),
    (d) => d['data']['sys_name'] as String,
  );

  Future<({List<Onu> onus, String? refreshedAt})> portOnus(int oltId, int slot, int port) => _run(
        () => _dio.get('/olts/$oltId/ports/$slot/$port/onus'),
        (d) => (
          onus: ((d['data'] ?? []) as List)
              .map((e) => Onu.fromJson(e as Map<String, dynamic>))
              .toList(),
          refreshedAt: (d['meta']?['refreshed_at']) as String?,
        ),
      );

  Future<Onu> onu(int oltId, int slot, int port, int onuId) => _run(
        () => _dio.get('/olts/$oltId/onus/$slot/$port/$onuId'),
        (d) => Onu.fromJson(d['data'] as Map<String, dynamic>),
      );

  Future<Uint8List> photo(String url) async {
    final origin = Uri.parse(_dio.options.baseUrl);
    final target = origin.resolve(url);
    if (!origin.hasAuthority || !target.hasAuthority || target.origin != origin.origin) {
      throw ApiException('Alamat foto berbeda dari server NMS.');
    }
    return _run(
      () => _dio.getUri<List<int>>(target, options: Options(responseType: ResponseType.bytes)),
      (data) => Uint8List.fromList(data as List<int>),
    );
  }

  Future<({List<Map<String, dynamic>> hosts, List<({int index, String ssid, String? security})> networks})> acsClients(
    int olt, int slot, int port, int onu,
  ) => _run(
    () => _dio.get('/olts/$olt/onus/$slot/$port/$onu/acs-clients'),
    (d) => (
      hosts: (d['hosts'] as List? ?? const []).cast<Map<String, dynamic>>(),
      networks: [
        for (final network in (d['wifi_networks'] as List? ?? const []).whereType<Map<String, dynamic>>())
          if (int.tryParse('${network['index']}') case final index? when index >= 1 && index <= 8)
            (
              index: index,
              ssid: (network['ssid'] as String?) ?? '',
              security: (network['security'] as String?) == 'N/A' ? null : network['security'] as String?,
            ),
      ],
    ),
  );

  Future<void> updateAcsWifi(int olt, int slot, int port, int onu, int index, String ssid, String password, {String? security}) => _run(
    () => _dio.post('/olts/$olt/onus/$slot/$port/$onu/acs-wifi', data: {
      'wlan_index': index,
      'ssid': ssid,
      'password': password,
      if (security != null) 'security_mode': security,
    }),
    (_) {},
  );

  Future<({List<Map<String, dynamic>> onus, bool ok, String? refreshedAt})> unconfigured(int oltId) =>
      _run(
        () => _dio.get('/olts/$oltId/unconfigured'),
        (d) => (
          onus: ((d['data'] ?? []) as List).cast<Map<String, dynamic>>(),
          ok: (d['meta']?['ok'] ?? false) as bool,
          refreshedAt: (d['meta']?['refreshed_at']) as String?,
        ),
      );

  Future<List<SearchResult>> search(String q) => _run(
        () => _dio.get('/search', queryParameters: {'q': q}),
        (d) => ((d['data'] ?? []) as List)
            .map((e) => SearchResult.fromJson(e as Map<String, dynamic>))
            .toList(),
      );

  Future<({List<Alarm> alarms, int total})> alarms({String status = 'active', String? severity}) => _run(
        () => _dio.get('/alarms', queryParameters: {
          'status': status,
          if (severity != null) 'severity': severity,
          'per_page': 100,
        }),
        (d) => (
          alarms: ((d['data'] ?? []) as List)
              .map((e) => Alarm.fromJson(e as Map<String, dynamic>))
              .toList(),
          total: (d['meta']?['total'] ?? 0) as int,
        ),
      );

  // ---- ODP & Peta ----------------------------------------------------------

  /// Daftar ODP. `oltId` null = seluruh OLT dalam scope pengguna.
  Future<List<Odp>> odps({int? oltId}) async => (await odpsWithMeta(oltId: oltId)).items;

  /// Sama seperti [odps] tapi ikut mengembalikan palet warna pin ODP dari
  /// `meta.color_palette` (sumber tunggal ada di server).
  Future<({List<Odp> items, List<String> palette})> odpsWithMeta({int? oltId}) => _run(
        () => _dio.get('/odps', queryParameters: {if (oltId != null) 'olt_id': oltId}),
        (d) => (
          items: ((d['data'] ?? []) as List)
              .map((e) => Odp.fromJson(e as Map<String, dynamic>))
              .toList(),
          palette: ((d['meta']?['color_palette'] ?? []) as List)
              .map((e) => e.toString())
              .toList(),
        ),
      );

  Future<Odp> odp(int id) => _run(
        () => _dio.get('/odps/$id'),
        (d) => Odp.fromJson(d['data'] as Map<String, dynamic>),
      );

  /// ONU yang tersambung ke sebuah ODP (status live + RX).
  Future<List<OdpOnu>> odpOnus(int id) => _run(
        () => _dio.get('/odps/$id/onus'),
        (d) => ((d['data'] ?? []) as List)
            .map((e) => OdpOnu.fromJson(e as Map<String, dynamic>))
            .toList(),
      );

  /// Payload peta: pin ONU + pin ODP + titik tengah default, satu request.
  Future<MapData> mapData({int? oltId}) => _run(
        () => _dio.get('/map', queryParameters: {if (oltId != null) 'olt_id': oltId}),
        (d) => MapData.fromJson(d['data'] as Map<String, dynamic>),
      );

  // ---- Register options + aksi tulis ---------------------------------------

  Future<Map<String, dynamic>> registerOptions(int oltId, {int? slot, int? port, String? sn}) => _run(
        () => _dio.get('/olts/$oltId/register/options', queryParameters: {
          if (slot != null) 'slot': slot,
          if (port != null) 'port': port,
          if (sn != null) 'sn': sn,
        }),
        (d) => d['data'] as Map<String, dynamic>,
      );

  /// Preview script CLI dari form registrasi (tanpa menyentuh OLT).
  Future<String> registerPreview(int oltId, Map<String, dynamic> form) => _run(
        () => _dio.post('/olts/$oltId/register/preview', data: form),
        (d) => (d['data']?['script'] ?? '') as String,
      );

  /// Simpan audit & (bila execute) eksekusi registrasi ke OLT.
  Future<Map<String, dynamic>> register(int oltId, Map<String, dynamic> form, {required bool execute}) => _run(
        () => _dio.post('/olts/$oltId/register', data: {...form, 'execute': execute}),
        (d) => d['data'] as Map<String, dynamic>,
      );

  Future<Map<String, dynamic>> rebootOnu(int oltId, int slot, int port, int onuId) => _run(
        () => _dio.post('/olts/$oltId/onus/$slot/$port/$onuId/reboot'),
        (d) => d['data'] as Map<String, dynamic>,
      );

  Future<Map<String, dynamic>> renameOnu(int oltId, int slot, int port, int onuId, {String? name, String? description}) => _run(
        () => _dio.post('/olts/$oltId/onus/$slot/$port/$onuId/name', data: {
          if (name != null) 'name': name,
          if (description != null) 'description': description,
        }),
        (d) => d['data'] as Map<String, dynamic>,
      );

  /// Hapus (deregister) ONU dari OLT — destruktif, gated `supports_onu_delete`.
  Future<Map<String, dynamic>> deleteOnu(int oltId, int slot, int port, int onuId) => _run(
        () => _dio.delete('/olts/$oltId/onus/$slot/$port/$onuId'),
        (d) => d['data'] as Map<String, dynamic>,
      );

  Future<Map<String, dynamic>> refreshUnconfigured(int oltId) => _run(
        () => _dio.post('/olts/$oltId/unconfigured/refresh'),
        (d) => d['data'] as Map<String, dynamic>,
      );

  Future<Map<String, dynamic>> refreshPort(int oltId, int slot, int port) => _run(
        () => _dio.post('/olts/$oltId/ports/$slot/$port/refresh'),
        (d) => d['data'] as Map<String, dynamic>,
      );

  /// Unggah / ganti foto dokumentasi ODP (multipart). Server yang mengonversi ke
  /// WebP, jadi berkas dikirim apa adanya. Mengembalikan URL foto yang baru.
  Future<String?> uploadOdpPhoto(
    int odpId,
    String filePath, {
    void Function(int sent, int total)? onProgress,
  }) async {
    final form = FormData.fromMap({'photo': await MultipartFile.fromFile(filePath)});

    return _run(
      () => _dio.post('/odps/$odpId/photo', data: form, onSendProgress: onProgress),
      (d) => d['data']?['photo_url'] as String?,
    );
  }

  Future<void> deleteOdpPhoto(int odpId) =>
      _run(() => _dio.delete('/odps/$odpId/photo'), (_) {});

  /// Ganti warna pin ODP di peta.
  ///
  /// [color] null = kembali ke warna bawaan; [random] biar server memilih warna
  /// palet yang belum dipakai port lain; [applyToPort] (bawaan) mewarnai semua
  /// ODP di PON port yang sama.
  Future<({String? color, int updated})> setOdpColor(
    int odpId, {
    String? color,
    bool random = false,
    bool applyToPort = true,
  }) =>
      _run(
        () => _dio.post('/odps/$odpId/color', data: {
          'color': color,
          'random': random,
          'apply_to_port': applyToPort,
        }),
        (d) => (
          color: d['data']?['color'] as String?,
          updated: (d['data']?['updated'] ?? 0) as int,
        ),
      );
}
