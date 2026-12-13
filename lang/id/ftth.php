<?php

// Pesan backend inventaris FTTH (OTB/ODC/ODP): FtthNodeService, FtthPortService,
// FtthNodeController. EN: lang/en/ftth.php.
return [
    'invalid_type' => 'Tipe perangkat FTTH tidak dikenal.',
    'olt_port_required' => 'PON port OLT wajib diisi bila sumber fiber-nya OLT.',
    'olt_change_blocked' => 'OLT tidak bisa diganti selama perangkat masih punya tautan. Lepas tautannya dulu.',
    'port_count_required' => 'Kapasitas port wajib diisi untuk OTB/ODC.',

    'parent_self' => 'Perangkat tidak boleh menjadi induk dirinya sendiri.',
    'parent_other_olt' => 'Induk harus berada di OLT yang sama.',
    'parent_cannot_be_odp' => 'ODP tidak bisa menjadi induk. Pilih OTB atau ODC.',
    'parent_wrong_order' => 'Urutan induk tidak valid (OTB → ODC → ODP).',
    'parent_cycle' => 'Pilihan induk membentuk siklus jalur.',
    'parent_port_out_of_range' => 'Port induk melebihi kapasitas (maksimal :max port).',
    'parent_port_occupied' => 'Port :port pada induk sudah dipakai perangkat lain.',
    'parent_port_unavailable' => 'Port :port pada induk sedang cadangan/rusak.',

    'port_shrink_blocked' => 'Kapasitas tidak bisa dikurangi: port :ports masih terpakai/cadangan.',
    'port_still_linked' => 'Port masih ditempati tautan. Lepas tautannya dulu sebelum menandai kosong.',

    'flash_saved' => ':type berhasil disimpan.',
    'flash_updated' => ':type diperbarui.',
    'flash_deleted' => ':type dihapus.',
    'flash_port_updated' => 'Port :port diperbarui.',
    'flash_photo_saved' => 'Foto dokumentasi tersimpan.',
    'flash_photo_deleted' => 'Foto dokumentasi dihapus.',
    'flash_color_updated' => 'Warna pin diperbarui.',
    'source_incomplete' => 'Isi OLT, slot, dan port PON sekaligus (atau kosongkan semuanya).',
    'invalid_olt' => 'OLT sumber tidak ditemukan atau di luar akses Anda.',
    'source_node_required' => 'Pilih perangkat sumbernya dulu.',
    'source_label_required' => 'Tulis keterangan sumbernya dulu.',
    'source_node_self' => 'Perangkat tidak bisa menjadi sumber dirinya sendiri.',
    'source_node_cycle' => 'Pilihan sumber membentuk siklus jalur.',
    'child_other_olt' => 'Perangkat ini berada di OLT lain — pilih perangkat pada OLT yang sama dengan sumber port.',
    'child_other_pon' => 'Perangkat ini di PON :child, sedangkan sumber port ini PON :parent.',
    'flash_child_added' => ':name ditambahkan di bawah :parent.',
    'flash_child_removed' => 'Perangkat dilepas dari induknya.',
];
