<?php

namespace App\Support;

/**
 * Kode warna serat optik standar (TIA-598-C / EIA-598) — 12 warna baku untuk core 1–12,
 * berulang tiap 12 core (grup berikutnya dibedakan binder/tracer).
 *
 * Satu-satunya sumber kebenaran: dipakai pilihan warna kabel di modal peta (dikirim sebagai
 * prop Inertia) dan pewarnaan daftar core di kartu kabel, jadi urutan & nilainya tak pernah
 * berbeda antara PHP dan JS.
 *
 * Warna sengaja diambil dari nilai TIA-598 yang lazim di lapangan (bukan palet tema): ini
 * warna KATEGORI data — teknisi mencocokkan warna kabel fisik dengan tampilan di layar.
 */
class FiberColors
{
    /** Urutan baku 1–12: biru, oranye, hijau, coklat, abu, putih, merah, hitam, kuning, violet, rose, aqua. */
    public const COLORS = [
        ['key' => 'blue', 'hex' => '#2563eb'],
        ['key' => 'orange', 'hex' => '#f97316'],
        ['key' => 'green', 'hex' => '#16a34a'],
        ['key' => 'brown', 'hex' => '#92400e'],
        ['key' => 'slate', 'hex' => '#64748b'],
        ['key' => 'white', 'hex' => '#e2e8f0'],
        ['key' => 'red', 'hex' => '#dc2626'],
        ['key' => 'black', 'hex' => '#111827'],
        ['key' => 'yellow', 'hex' => '#facc15'],
        ['key' => 'violet', 'hex' => '#7c3aed'],
        ['key' => 'rose', 'hex' => '#fb7185'],
        ['key' => 'aqua', 'hex' => '#22d3ee'],
    ];

    /**
     * Daftar untuk frontend: hex + kunci nama (diterjemahkan di klien lewat `map.fiber_color_<key>`).
     *
     * @return list<array{key: string, hex: string, core: int}>
     */
    public static function palette(): array
    {
        $palette = [];
        foreach (self::COLORS as $index => $color) {
            $palette[] = ['key' => $color['key'], 'hex' => $color['hex'], 'core' => $index + 1];
        }

        return $palette;
    }

    /**
     * Warna baku sebuah core (1-based). Core 13 kembali biru, 14 oranye, dst.
     *
     * @return array{key: string, hex: string, core: int, group: int}
     */
    public static function forCore(int $core): array
    {
        $core = max(1, $core);
        $color = self::COLORS[($core - 1) % count(self::COLORS)];

        return [
            'key' => $color['key'],
            'hex' => $color['hex'],
            'core' => $core,
            'group' => (int) ceil($core / count(self::COLORS)),
        ];
    }

    /** Hex warna baku core ke-`$core` (dipakai ekspor/legenda tanpa perlu struktur lengkap). */
    public static function hexForCore(int $core): string
    {
        return self::forCore($core)['hex'];
    }
}
