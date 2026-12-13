import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../core/providers.dart';
import '../../core/widgets/async_view.dart';
import '../../core/widgets/glass_card.dart';
import '../../models/ftth.dart';

const _kinds = [FtthKind.otb, FtthKind.odc, FtthKind.cable, FtthKind.record];
final _inventory = FutureProvider.autoDispose.family<FtthPage, (FtthKind, int)>(
  (ref, key) => ref.watch(nmsApiProvider).ftthInventory(key.$1, key.$2),
);

class FtthInventoryScreen extends StatelessWidget {
  const FtthInventoryScreen({super.key});

  @override
  Widget build(BuildContext context) => DefaultTabController(
    length: _kinds.length,
    child: Scaffold(
      appBar: AppBar(
        title: const Text('Inventaris FTTH'),
        bottom: TabBar(isScrollable: true, tabs: [for (final kind in _kinds) Tab(text: kind.label)]),
      ),
      body: TabBarView(children: [for (final kind in _kinds) _InventoryList(kind)]),
    ),
  );
}

class _InventoryList extends ConsumerStatefulWidget {
  const _InventoryList(this.kind);

  final FtthKind kind;

  @override
  ConsumerState<_InventoryList> createState() => _InventoryListState();
}

class _InventoryListState extends ConsumerState<_InventoryList> {
  int _page = 1;

  @override
  Widget build(BuildContext context) {
    final provider = _inventory((widget.kind, _page));
    return AsyncView<FtthPage>(
      value: ref.watch(provider),
      onRetry: () => ref.invalidate(provider),
      data: (result) => RefreshIndicator(
        onRefresh: () async => ref.refresh(provider.future),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          children: [
            if (result.items.isEmpty) Center(child: Text('Belum ada ${widget.kind.label}.')),
            for (final item in result.items)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: GlassCard(
                  padding: EdgeInsets.zero,
                  child: ListTile(
                    title: Text(item.title),
                    subtitle: Text(
                      [
                        if (item.code != null && item.code != item.title) item.code!,
                        if (item.data['olt_name'] != null) '${item.data['olt_name']}',
                        if (item.data['port_count'] != null)
                          '${item.data['used_ports_count'] ?? 0}/${item.data['port_count']} port',
                        if (item.data['core_count'] != null)
                          '${item.data['used_cores'] ?? 0}/${item.data['core_count']} core',
                        if (item.data['category_label'] != null) '${item.data['category_label']}',
                      ].join(' · '),
                    ),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => context.push(item.kind.location(item.id)),
                  ),
                ),
              ),
            if (result.lastPage > 1)
              Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  IconButton(
                    tooltip: 'Halaman sebelumnya',
                    onPressed: _page > 1 ? () => setState(() => _page--) : null,
                    icon: const Icon(Icons.chevron_left),
                  ),
                  Text('$_page / ${result.lastPage}'),
                  IconButton(
                    tooltip: 'Halaman berikutnya',
                    onPressed: _page < result.lastPage ? () => setState(() => _page++) : null,
                    icon: const Icon(Icons.chevron_right),
                  ),
                ],
              ),
          ],
        ),
      ),
    );
  }
}
