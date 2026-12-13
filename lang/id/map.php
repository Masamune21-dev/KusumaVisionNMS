<?php

/**
 * Pesan galat rute kabel FTTH (dipakai MapCableController dari FtthCableService).
 *
 * Kuncinya mengikuti nama pengecualian service (`geometry_invalid`, `geometry_too_short`,
 * `geometry_too_long`) supaya pemetaan `__('map.cable_error_'.$exception->getMessage())`
 * tidak perlu daftar tambahan di controller.
 */
return [
    'cable_error_geometry_invalid' => 'Rute kabel tidak valid. Pastikan setiap simpul punya koordinat yang benar.',
    'cable_error_geometry_too_short' => 'Rute kabel butuh minimal 2 simpul.',
    'cable_error_geometry_too_long' => 'Rute kabel terlalu panjang (maksimal 2.000 simpul).',
    'cable_error_core_out_of_range' => 'Nomor core di luar kapasitas kabel ini.',
    'cable_error_core_connected' => 'Core ini sudah tersambung lewat topologi — lepas dari sisi topologi, bukan dari penanda manual.',
    'cable_error_core_status_invalid' => 'Status core tidak dikenal.',
    'cable_error_core_onu_invalid' => 'Data pelanggan (ONU) tidak valid atau di luar cakupan akses Anda.',

    // Titik temu fiber (splice closure / patch / splitter).
    'splice_end_ambiguous' => 'Satu sisi sambungan hanya boleh berupa core kabel ATAU port perangkat, tidak keduanya.',
    'splice_end_missing' => 'Setiap sisi sambungan harus diisi: core kabel atau port perangkat.',
    'splice_cable_not_found' => 'Kabel yang dipilih tidak ditemukan atau di luar cakupan akses Anda.',
    'splice_node_not_found' => 'Perangkat yang dipilih tidak ditemukan atau di luar cakupan akses Anda.',
    'splice_core_required' => 'Nomor core wajib diisi untuk sisi yang berupa kabel.',
    'splice_core_out_of_range' => 'Nomor core melebihi kapasitas kabel.',
    'splice_port_out_of_range' => 'Nomor port melebihi kapasitas perangkat.',
    'splice_needs_cable' => 'Sambungan harus melibatkan minimal satu core kabel. Hubungan antar perangkat dicatat lewat tautan topologi.',
    'splice_same_end' => 'Kedua sisi sambungan tidak boleh ujung yang sama.',
    'splice_duplicate' => 'Sambungan untuk pasangan ujung ini sudah tercatat.',
    'splice_core_full' => 'Core ini sudah punya dua sambungan (dua ujung fiber). Lepas salah satu dulu.',
];
