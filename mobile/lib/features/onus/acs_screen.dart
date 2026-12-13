import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/api/api_exception.dart';
import '../../core/providers.dart';
import '../../core/widgets/async_view.dart';
import '../../data/read_providers.dart';

typedef _AcsData = ({List<Map<String, dynamic>> hosts, List<({int index, String ssid, String? security})> networks});

final _acs = FutureProvider.autoDispose.family<_AcsData, OnuArg>(
  (ref, onu) => ref.watch(nmsApiProvider).acsClients(onu.oltId, onu.slot, onu.port, onu.onuId),
);

class OnuAcsScreen extends ConsumerWidget {
  const OnuAcsScreen({super.key, required this.onu});
  final OnuArg onu;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = _acs(onu);
    return Scaffold(
      appBar: AppBar(title: const Text('GenieACS')),
      body: AsyncView<_AcsData>(
        value: ref.watch(provider),
        onRetry: () => ref.invalidate(provider),
        data: (data) => RefreshIndicator(
          onRefresh: () async => ref.refresh(provider.future),
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.all(16),
            children: [
              Text('Jaringan Wi-Fi', style: Theme.of(context).textTheme.titleMedium),
              if (data.networks.isEmpty) const ListTile(title: Text('Daftar SSID belum tersedia.')),
              for (final network in data.networks)
                ListTile(
                  leading: const Icon(Icons.wifi),
                  title: Text(network.ssid.isEmpty ? 'SSID ${network.index}' : network.ssid),
                  trailing: IconButton(
                    tooltip: 'Ubah Wi-Fi ${network.index}',
                    icon: const Icon(Icons.edit_outlined),
                    onPressed: () async {
                      final updated = await showDialog<bool>(
                        context: context,
                        barrierDismissible: false,
                        builder: (_) => _WifiDialog(onu: onu, network: network),
                      );
                      if (updated == true && context.mounted) {
                        ref.invalidate(provider);
                        ScaffoldMessenger.of(
                          context,
                        ).showSnackBar(const SnackBar(content: Text('Perintah pengaturan Wi-Fi diterima GenieACS.')));
                      }
                    },
                  ),
                ),
              const Divider(height: 28),
              Text('Perangkat klien', style: Theme.of(context).textTheme.titleMedium),
              if (data.hosts.isEmpty) const ListTile(title: Text('Data perangkat klien belum tersedia.')),
              for (final host in data.hosts)
                ListTile(
                  title: Text('${host['hostname'] ?? host['mac_address'] ?? 'Perangkat'}'),
                  subtitle: Text(
                    [
                      if (host['ip_address'] != null) host['ip_address'],
                      if (host['mac_address'] != null) host['mac_address'],
                      switch (host['active']) {
                        true => 'Terhubung',
                        false => 'Tidak terhubung',
                        _ => 'Status belum diketahui',
                      },
                    ].join(' · '),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _WifiDialog extends ConsumerStatefulWidget {
  const _WifiDialog({required this.onu, required this.network});
  final OnuArg onu;
  final ({int index, String ssid, String? security}) network;

  @override
  ConsumerState<_WifiDialog> createState() => _WifiDialogState();
}

class _WifiDialogState extends ConsumerState<_WifiDialog> {
  late final _ssid = TextEditingController(text: widget.network.ssid);
  final _password = TextEditingController();
  bool _busy = false;
  String? _error;

  Future<void> _save() async {
    final ssid = _ssid.text.trim();
    final password = _password.text;
    if (ssid.isEmpty || ssid.length > 32 || password.length < 8 || password.length > 63) {
      setState(() => _error = 'SSID harus 1–32 karakter dan kata sandi 8–63 karakter.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final onu = widget.onu;
      await ref
          .read(nmsApiProvider)
          .updateAcsWifi(
            onu.oltId,
            onu.slot,
            onu.port,
            onu.onuId,
            widget.network.index,
            ssid,
            password,
            security: widget.network.security,
          );
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (error) {
      if (!mounted) return;
      setState(() {
        _busy = false;
        _error = error.message;
      });
    }
  }

  @override
  void dispose() {
    _ssid.dispose();
    _password.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => PopScope(
    canPop: !_busy,
    child: AlertDialog(
      scrollable: true,
      title: Text('Ubah Wi-Fi ${widget.network.index}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(
            controller: _ssid,
            enabled: !_busy,
            decoration: const InputDecoration(labelText: 'SSID'),
          ),
          TextField(
            controller: _password,
            enabled: !_busy,
            obscureText: true,
            enableSuggestions: false,
            autocorrect: false,
            decoration: InputDecoration(labelText: 'Kata sandi baru', errorText: _error),
          ),
          const Padding(
            padding: EdgeInsets.only(top: 12),
            child: Text('Perangkat pengguna perlu menyambung ulang setelah Wi-Fi diperbarui.'),
          ),
        ],
      ),
      actions: [
        TextButton(onPressed: _busy ? null : () => Navigator.of(context).pop(), child: const Text('Batal')),
        FilledButton(onPressed: _busy ? null : _save, child: Text(_busy ? 'Mengirim…' : 'Terapkan')),
      ],
    ),
  );
}
