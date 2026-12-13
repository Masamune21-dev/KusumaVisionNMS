import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../app.dart';
import '../../core/env.dart';
import '../../core/providers.dart';
import '../../core/storage/secure_storage.dart';
import '../../theme/app_theme.dart';
import '../../theme/theme_controller.dart';

/// Pemilihan server dilakukan sebelum router, sesi, dan klien API dibuat.
class ServerSetup extends StatefulWidget {
  const ServerSetup({super.key, required this.initialThemeMode});

  final ThemeMode initialThemeMode;

  @override
  State<ServerSetup> createState() => _ServerSetupState();
}

class _ServerSetupState extends State<ServerSetup> {
  final _address = TextEditingController();
  final _store = SecureStore(kSecureStorage);
  String? _url, _error;
  bool _loading = true, _editing = false, _saving = false;

  bool get _fixed => Env.apiBaseUrl.trim().isNotEmpty;

  @override
  void initState() {
    super.initState();
    _restore();
  }

  Future<void> _restore() async {
    try {
      final saved = await _store.readServerUrl();
      final url = _fixed ? Env.apiBaseUrl.trim() : Env.normalizeServerUrl(saved ?? '');
      if (_fixed && saved != url) {
        if (saved != null) await _store.clear();
        await _store.writeServerUrl(url!);
      }
      if (mounted) setState(() => _url = url);
    } catch (_) {
      if (mounted) setState(() => _error = 'Pengaturan server gagal dibaca.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _edit() {
    _address.text = _url ?? '';
    setState(() {
      _editing = true;
      _error = null;
    });
  }

  Future<void> _save() async {
    final url = Env.normalizeServerUrl(_address.text);
    if (url == null) {
      setState(() => _error = 'Masukkan alamat server HTTPS yang valid.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      // Hapus token lama sebelum alamat baru disimpan atau dipakai oleh Dio.
      if (url != _url) await _store.clear();
      await _store.writeServerUrl(url);
      if (!mounted) return;
      setState(() {
        _url = url;
        _editing = false;
      });
    } catch (_) {
      if (mounted) setState(() => _error = 'Alamat server gagal disimpan. Coba lagi.');
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  void dispose() {
    _address.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final url = _url;
    if (url != null && !_editing) {
      return ProviderScope(
        key: ValueKey(url),
        overrides: [
          serverApiUrlProvider.overrideWithValue(url),
          changeServerProvider.overrideWithValue(_fixed ? null : _edit),
          initialThemeModeProvider.overrideWithValue(widget.initialThemeMode),
        ],
        child: const KusumaVisionApp(),
      );
    }

    return MaterialApp(
      debugShowCheckedModeBanner: false,
      theme: AppTheme.light(),
      darkTheme: AppTheme.dark(),
      themeMode: widget.initialThemeMode,
      home: Scaffold(
        appBar: AppBar(title: const Text('Hubungkan ke NMS')),
        body: SafeArea(
          child: _loading
              ? const Center(child: CircularProgressIndicator())
              : Center(
                  child: SingleChildScrollView(
                    padding: const EdgeInsets.all(24),
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 420),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          const Text('Masukkan alamat HTTPS server NMS Anda untuk membuka halaman login.'),
                          const SizedBox(height: 16),
                          TextField(
                            controller: _address,
                            keyboardType: TextInputType.url,
                            textInputAction: TextInputAction.go,
                            autocorrect: false,
                            enabled: !_saving,
                            onSubmitted: _saving ? null : (_) => _save(),
                            decoration: InputDecoration(
                              labelText: 'Alamat server',
                              hintText: 'https://nms.example.com',
                              errorText: _error,
                            ),
                          ),
                          const SizedBox(height: 16),
                          FilledButton(
                            onPressed: _saving ? null : _save,
                            child: Text(_saving ? 'Menyimpan…' : 'Lanjut ke Login'),
                          ),
                          if (url != null)
                            TextButton(
                              onPressed: _saving ? null : () => setState(() => _editing = false),
                              child: const Text('Batal'),
                            ),
                        ],
                      ),
                    ),
                  ),
                ),
        ),
      ),
    );
  }
}
