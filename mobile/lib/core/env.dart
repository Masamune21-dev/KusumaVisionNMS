/// APK umum meminta alamat HTTPS saat pertama dibuka. Build khusus dapat mengunci server.
class Env {
  static const String apiBaseUrl = String.fromEnvironment('API_BASE_URL');

  static String? normalizeServerUrl(String value) {
    final input = value.trim();
    final uri = Uri.tryParse(input.contains('://') ? input : 'https://$input');
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty || uri.userInfo.isNotEmpty ||
        uri.hasQuery || uri.hasFragment || input.contains(RegExp(r'[\s\\]'))) {
      return null;
    }

    final path = uri.path.replaceFirst(RegExp(r'/+$'), '');
    return uri.replace(path: path.endsWith('/api/v1') ? path : '$path/api/v1').toString();
  }
}
