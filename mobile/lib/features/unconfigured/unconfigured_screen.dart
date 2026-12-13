import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_staggered_animations/flutter_staggered_animations.dart';
import 'package:go_router/go_router.dart';
import 'package:kusumavision_nms/core/icons.dart';

import '../../core/api/api_exception.dart';
import '../../core/format.dart';
import '../../core/json.dart';
import '../../core/providers.dart';
import '../../core/widgets/async_view.dart';
import '../../core/widgets/kv_art.dart';
import '../../core/widgets/glass_card.dart';
import '../../core/widgets/stagger.dart';
import '../../data/read_providers.dart';
import '../../theme/app_theme.dart';
import '../auth/auth_controller.dart';

/// ONU unconfigured (autofind) sebuah OLT ZTE — dengan discovery live & CTA Register.
class UnconfiguredScreen extends ConsumerStatefulWidget {
  const UnconfiguredScreen({super.key, required this.oltId});
  final int oltId;

  @override
  ConsumerState<UnconfiguredScreen> createState() => _UnconfiguredScreenState();
}

enum _RegistrationFilter {
  all('Semua'),
  newCandidate('Kandidat Baru'),
  registered('Sudah Terdaftar');

  const _RegistrationFilter(this.label);
  final String label;
}

class _UnconfiguredScreenState extends ConsumerState<UnconfiguredScreen> {
  bool _busy = false;
  _RegistrationFilter _filter = _RegistrationFilter.all;

  Future<void> _discover() async {
    setState(() => _busy = true);
    try {
      final res = await ref.read(nmsApiProvider).refreshUnconfigured(widget.oltId);
      if (!mounted) return;
      ref.invalidate(unconfiguredProvider(widget.oltId));
      ref.invalidate(portOnusProvider);
      ref.invalidate(onuDetailProvider);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Discovery selesai: ${res['count'] ?? 0} ONU ditemukan.'),
            backgroundColor: AppColors.success.withValues(alpha: 0.9),
          ),
        );
      }
    } on ApiException catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(e.message), backgroundColor: AppColors.danger.withValues(alpha: 0.9)));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final data = ref.watch(unconfiguredProvider(widget.oltId));
    final canWrite = ref.watch(authControllerProvider).user?.canWrite ?? false;

    return Scaffold(
      appBar: AppBar(
        title: const Text('Unconfigured ONU'),
        actions: [
          if (canWrite)
            IconButton(
              tooltip: 'Discovery live',
              onPressed: _busy ? null : _discover,
              icon: _busy
                  ? const SizedBox(height: 18, width: 18, child: CircularProgressIndicator(strokeWidth: 2))
                  : const Icon(LucideIcons.refreshCw, size: 20),
            ),
        ],
      ),
      body: KvBackdrop(
        intensity: 0.5,
        child: RefreshIndicator(
          onRefresh: () async => ref.refresh(unconfiguredProvider(widget.oltId).future),
          child: AsyncView<({List<Map<String, dynamic>> onus, bool ok, String? refreshedAt})>(
            value: data,
            onRetry: () => ref.refresh(unconfiguredProvider(widget.oltId)),
            data: (res) {
              if (res.onus.isEmpty) {
                return ListView(
                  children: const [
                    SizedBox(height: 80),
                    EmptyState(
                      message: 'Tidak ada ONU unconfigured.\nTekan tombol refresh untuk discovery live.',
                      art: KvArt.clear,
                    ),
                  ],
                );
              }
              final hasRegistrationStatus = res.onus.any((row) => row['registered'] is bool);
              final rows = switch (hasRegistrationStatus ? _filter : _RegistrationFilter.all) {
                _RegistrationFilter.all => res.onus,
                _RegistrationFilter.newCandidate => res.onus.where((row) => row['registered'] == false).toList(),
                _RegistrationFilter.registered => res.onus.where((row) => row['registered'] == true).toList(),
              };
              return AnimationLimiter(
                child: ListView.separated(
                  padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
                  itemCount: rows.isEmpty ? 2 : rows.length + 1,
                  separatorBuilder: (_, _) => const SizedBox(height: 10),
                  itemBuilder: (_, index) {
                    if (index == 0) {
                      return Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          if (hasRegistrationStatus)
                            DropdownButtonFormField<_RegistrationFilter>(
                              initialValue: _filter,
                              decoration: const InputDecoration(labelText: 'Status Registrasi'),
                              items: [
                                for (final filter in _RegistrationFilter.values)
                                  DropdownMenuItem(value: filter, child: Text(filter.label)),
                              ],
                              onChanged: (filter) => setState(() => _filter = filter ?? _RegistrationFilter.all),
                            ),
                          const SizedBox(height: 8),
                          Text(
                            '${rows.length} ONU · refresh ${Fmt.relative(res.refreshedAt)}',
                            style: TextStyle(color: AppColors.muted, fontSize: 12.5),
                          ),
                        ],
                      );
                    }
                    if (rows.isEmpty) {
                      return const EmptyState(message: 'Tidak ada ONU untuk filter ini.', art: KvArt.clear);
                    }
                    return staggeredItem(
                      index,
                      _UnconfiguredCard(oltId: widget.oltId, data: rows[index - 1], canRegister: canWrite),
                    );
                  },
                ),
              );
            },
          ),
        ),
      ),
    );
  }
}

class _UnconfiguredCard extends StatelessWidget {
  const _UnconfiguredCard({required this.oltId, required this.data, required this.canRegister});
  final int oltId;
  final Map<String, dynamic> data;
  final bool canRegister;

  @override
  Widget build(BuildContext context) {
    final sn = J.asStrN(data['serial_number']) ?? J.asStrN(data['sn']) ?? '-';
    final slot = J.asIntN(data['slot']);
    final port = J.asIntN(data['port']);
    final model = J.asStrN(data['model']) ?? J.asStrN(data['type_name']);
    final registered = data['registered'] == true;
    final disabled = (data['disabled_registrations'] as List?)?.whereType<Map<String, dynamic>>().toList() ?? [];

    return GlassCard(
      child: Row(
        children: [
          Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: AppColors.warning.withValues(alpha: 0.12),
              borderRadius: BorderRadius.circular(12),
            ),
            child: Icon(LucideIcons.plugZap, color: AppColors.warning, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(sn, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14)),
                const SizedBox(height: 3),
                Text(
                  [if (slot != null && port != null) 'Port $slot/$port', if (model != null) model].join(' · '),
                  style: TextStyle(color: AppColors.muted, fontSize: 12),
                ),
                if (registered)
                  Text(
                    disabled.isEmpty ? 'Sudah Terdaftar' : 'Terdaftar · Disable',
                    style: TextStyle(color: AppColors.warning, fontSize: 12, fontWeight: FontWeight.w600),
                  ),
                for (final entry in disabled)
                  TextButton(
                    onPressed: () =>
                        context.push('/olts/$oltId/ports/${entry['slot']}/${entry['port']}?focus=${entry['onu_id']}'),
                    child: Text("Slot ${entry['slot']} Port ${entry['port']} · ONU ID ${entry['onu_id']}"),
                  ),
              ],
            ),
          ),
          if (canRegister && disabled.isEmpty)
            FilledButton(
              onPressed: () {
                final q = <String, String>{
                  if (sn != '-') 'sn': sn,
                  if (slot != null) 'slot': '$slot',
                  if (port != null) 'port': '$port',
                };
                final query = q.entries.map((e) => '${e.key}=${Uri.encodeComponent(e.value)}').join('&');
                context.push('/olts/$oltId/register${query.isEmpty ? '' : '?$query'}');
              },
              style: FilledButton.styleFrom(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                textStyle: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w700),
              ),
              child: const Text('Register'),
            ),
        ],
      ),
    );
  }
}
