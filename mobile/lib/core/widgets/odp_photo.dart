import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:kusumavision_nms/core/icons.dart';

import '../../theme/app_theme.dart';
import '../providers.dart';

final _photo = FutureProvider.autoDispose.family<Uint8List, String>(
  (ref, url) => ref.watch(nmsApiProvider).photo(url),
);

/// Foto dokumentasi dari API terautentikasi pada server NMS yang dipilih.
class OdpPhoto extends ConsumerWidget {
  const OdpPhoto({super.key, required this.url, this.height = 150, this.onTap});

  final String? url;
  final double height;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final src = url;
    if (src == null || src.isEmpty) return const SizedBox.shrink();
    return ref.watch(_photo(src)).when(
      loading: () => SizedBox(
        height: height,
        child: const Center(child: CircularProgressIndicator()),
      ),
      error: (_, _) => SizedBox(
        height: height,
        child: Icon(LucideIcons.imageOff, size: 22, color: AppColors.faint),
      ),
      data: (bytes) => GestureDetector(
        onTap: onTap ?? () => showDialog<void>(
          context: context,
          builder: (_) => Dialog(
            child: InteractiveViewer(
              maxScale: 5,
              child: Image.memory(bytes, fit: BoxFit.contain),
            ),
          ),
        ),
        child: ClipRRect(
          borderRadius: BorderRadius.circular(AppRadius.chip),
          child: Image.memory(
            bytes,
            height: height,
            width: double.infinity,
            fit: BoxFit.cover,
            errorBuilder: (_, _, _) => SizedBox(
              height: height,
              child: Icon(LucideIcons.imageOff, size: 22, color: AppColors.faint),
            ),
          ),
        ),
      ),
    );
  }
}
