import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/json.dart';
import '../../core/odp_colors.dart';
import '../../core/providers.dart';
import '../../core/widgets/async_view.dart';
import '../../core/widgets/odp_photo.dart';
import '../../models/ftth.dart';

final _detail = FutureProvider.autoDispose.family<Map<String, dynamic>, (FtthKind, int)>(
  (ref, key) => ref.watch(nmsApiProvider).ftthDetail(key.$1, key.$2),
);

class FtthDetailScreen extends ConsumerWidget {
  const FtthDetailScreen({super.key, required this.kind, required this.id});

  final FtthKind kind;
  final int id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = _detail((kind, id));
    return Scaffold(
      appBar: AppBar(title: Text('Detail ${kind.label}')),
      body: AsyncView<Map<String, dynamic>>(
        value: ref.watch(provider),
        onRetry: () => ref.invalidate(provider),
        data: (d) {
          final item = FtthAsset(kind, (d['node'] ?? d['cable'] ?? d) as Map<String, dynamic>);
          final isCable = kind == FtthKind.cable;
          final connections = _rows(d[isCable ? 'cores' : 'ports']);
          final trace = _rows(d['trace']);
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text(item.title, style: Theme.of(context).textTheme.headlineSmall),
              for (final (label, key) in const [
                ('Kode', 'code'),
                ('OLT', 'olt_name'),
                ('Jenis', 'kind_label'),
                ('Kategori', 'category_label'),
                ('Status', 'status_label'),
                ('Sumber', 'upstream_label'),
                ('Dari', 'from_node'),
                ('Ke', 'to_node'),
                ('Panjang (m)', 'length_m'),
                ('Rasio splitter', 'splitter_ratio'),
                ('Alamat', 'address'),
              ])
                if (J.asStrN(item.data[key]) case final value?)
                  Padding(padding: const EdgeInsets.only(top: 6), child: Text('$label · $value')),
              if (item.details case final notes?)
                Padding(padding: const EdgeInsets.symmetric(vertical: 10), child: Text(notes)),
              if (item.photo != null)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 10),
                  child: OdpPhoto(url: item.photo),
                ),
              if (trace.isNotEmpty) ...[
                const Divider(height: 32),
                Text('Penelusuran jalur', style: Theme.of(context).textTheme.titleMedium),
                for (final step in trace)
                  ListTile(
                    dense: true,
                    leading: const Icon(Icons.route_outlined),
                    title: Text(J.asStr(step['name'])),
                    subtitle: Text(
                      [J.asStr(step['type_label']), if (step['port_no'] != null) 'Port ${step['port_no']}'].join(' · '),
                    ),
                  ),
              ],
              if (connections.isNotEmpty) ...[
                const Divider(height: 32),
                Text(isCable ? 'Core kabel' : 'Port perangkat', style: Theme.of(context).textTheme.titleMedium),
                for (final row in connections) _ConnectionTile(row: row, isCore: isCable),
              ],
            ],
          );
        },
      ),
    );
  }

  List<Map<String, dynamic>> _rows(dynamic data) =>
      (data as List? ?? const []).whereType<Map<String, dynamic>>().toList();
}

class _ConnectionTile extends StatelessWidget {
  const _ConnectionTile({required this.row, required this.isCore});

  final Map<String, dynamic> row;
  final bool isCore;

  @override
  Widget build(BuildContext context) {
    final status = J.asStr(row['status_label'] ?? row['status'], '—');
    final targets = [
      for (final key in ['source_label', 'to_node', 'label'])
        if (J.asStrN(row[key]) case final value?) value,
      for (final child in (row['children'] as List? ?? const []).whereType<Map<String, dynamic>>())
        if (J.asStrN(child['name']) case final value?) value,
    ];
    return ListTile(
      dense: true,
      contentPadding: EdgeInsets.zero,
      leading: isCore
          ? CircleAvatar(radius: 9, backgroundColor: odpColorOf(J.asStrN(row['color'])))
          : const Icon(Icons.settings_ethernet_rounded),
      title: Text(isCore ? 'Core ${row['core']}' : 'Port ${row['port_no']}'),
      subtitle: Text([status, ...targets.toSet()].join(' · ')),
    );
  }
}
