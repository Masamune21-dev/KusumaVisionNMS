import 'package:latlong2/latlong.dart';

import '../core/json.dart';

enum FtthKind {
  otb('OTB', '/ftth/otbs', '/ftth/nodes'),
  odc('ODC', '/ftth/odcs', '/ftth/nodes'),
  cable('Kabel', '/ftth/cables', '/ftth/cables'),
  record('Catatan', '/ftth-records', '/ftth-records'),
  splice('Titik Sambung', '', '');

  const FtthKind(this.label, this.listPath, this.detailPath);

  final String label, listPath, detailPath;
  String location(int id) => '/ftth/$name/$id';
}

class FtthAsset {
  FtthAsset(this.kind, this.data);

  final FtthKind kind;
  final Map<String, dynamic> data;

  int get id => J.asInt(data['id']);
  int? get oltId => J.asIntN(data['snmp_olt_id']);
  String get title =>
      J.asStrN(data['name']) ??
      J.asStrN(data['title']) ??
      J.asStrN(data['closure_name']) ??
      J.asStrN(data['code']) ??
      '${kind.label} $id';
  String? get code => J.asStrN(data['code']);
  String? get color => J.asStrN(data['color']);
  String? get details => J.asStrN(data['description']) ?? J.asStrN(data['notes']);
  String? get photo => J.asStrN(data['photo_url']);

  LatLng? get position {
    final lat = J.asDoubleN(data['latitude']);
    final lng = J.asDoubleN(data['longitude']);
    if (lat == null || lng == null) return null;
    return LatLng(lat, lng);
  }

  /// Payload kabel memakai pasangan koordinat GeoJSON [bujur, lintang].
  List<LatLng> get points => [
    for (final point in (data['geometry'] as List? ?? const []))
      if (point is List && point.length >= 2 && point[0] is num && point[1] is num)
        LatLng((point[1] as num).toDouble(), (point[0] as num).toDouble()),
  ];
}

typedef FtthPage = ({List<FtthAsset> items, int lastPage});
