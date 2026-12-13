<?php

/**
 * Pembuat ikon KML (PNG) untuk ekspor Peta ONU.
 *
 * KML tidak bisa memakai `L.divIcon`/SVG milik halaman peta, jadi bentuknya digambar ulang
 * di sini memakai geometri yang SAMA dengan `resources/js/Components/Map/OnuMap.vue`:
 *
 *  - Pin ONU/ODP/catatan  → teardrop (path SVG Lucide "map-pin", viewBox 24×24):
 *      M20 10 c0 4.993-5.539 10.193-7.399 11.799 a1 1 0 0 1-1.202 0
 *      C9.539 20.193 4 14.993 4 10 a8 8 0 0 1 16 0
 *      + titik putih (12,10) r=3, garis tepi putih 1,5
 *  - Pin OTB/ODC          → kotak membulat berlabel (viewBox 30×30), rx 7 (OTB) / 3 (ODC)
 *
 * Keluarannya berkas statis di `public/kml-icons/` supaya bisa diambil Google Earth tanpa
 * autentikasi (ikon hanya gambar pin berwarna, tidak memuat data apa pun).
 *
 * Jalankan ulang bila `App\Support\OdpColors::PALETTE` berubah:
 *   php bin/make-kml-icons.php
 */

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Support\OdpColors;
use Illuminate\Contracts\Console\Kernel;

const OUT_DIR = __DIR__.'/../public/kml-icons';

/** Skala gambar kerja (supersampling) sebelum diperkecil ke ukuran akhir. */
const SUPERSAMPLE = 8;

/** Ukuran akhir berkas PNG (piksel persegi). */
const FINAL_SIZE = 48;

/** Warna status & perangkat — harus sama dengan konstanta di `Components/Map/OnuMap.vue`. */
const STATUS_ICONS = [
    'pin-online' => '#10b981',
    'pin-offline' => '#ef4444',
    'pin-ftth' => '#8b5cf6',
];

const NODE_ICONS = [
    'otb' => ['label' => 'OTB', 'radius' => 7, 'default' => '#06b6d4'],
    'odc' => ['label' => 'ODC', 'radius' => 3, 'default' => '#6366f1'],
];

/**
 * Titik-titik teardrop (koordinat viewBox 24×24), searah jarum jam mulai ujung kanan badan.
 *
 * @return list<array{0: float, 1: float}>
 */
function teardropPoints(): array
{
    $points = [];

    // Sisi kanan: (20,10) → (12.601,21.799)
    foreach (sampleBezier([20.0, 10.0], [20.0, 14.993], [14.461, 20.193], [12.601, 21.799], 90) as $p) {
        $points[] = $p;
    }
    // Lengkung kecil di ujung: (12.601,21.799) → (11.399,21.799), cembung ke bawah.
    foreach (sampleBezier([12.601, 21.799], [12.601, 22.9], [11.399, 22.9], [11.399, 21.799], 24) as $p) {
        $points[] = $p;
    }
    // Sisi kiri: (11.399,21.799) → (4,10)
    foreach (sampleBezier([11.399, 21.799], [9.539, 20.193], [4.0, 14.993], [4.0, 10.0], 90) as $p) {
        $points[] = $p;
    }
    // Busur atas: (4,10) → (20,10) lewat (12,2), r = 8.
    for ($i = 0; $i <= 90; $i++) {
        $angle = M_PI + ($i / 90) * M_PI; // 180° → 360°
        $points[] = [12.0 + 8.0 * cos($angle), 10.0 + 8.0 * sin($angle)];
    }

    return $points;
}

/**
 * @param  array{0: float, 1: float}  $p0
 * @param  array{0: float, 1: float}  $p1
 * @param  array{0: float, 1: float}  $p2
 * @param  array{0: float, 1: float}  $p3
 * @return list<array{0: float, 1: float}>
 */
function sampleBezier(array $p0, array $p1, array $p2, array $p3, int $steps): array
{
    $points = [];
    for ($i = 0; $i <= $steps; $i++) {
        $t = $i / $steps;
        $u = 1 - $t;
        $x = $u ** 3 * $p0[0] + 3 * $u ** 2 * $t * $p1[0] + 3 * $u * $t ** 2 * $p2[0] + $t ** 3 * $p3[0];
        $y = $u ** 3 * $p0[1] + 3 * $u ** 2 * $t * $p1[1] + 3 * $u * $t ** 2 * $p2[1] + $t ** 3 * $p3[1];
        $points[] = [$x, $y];
    }

    return $points;
}

/**
 * Geser setiap titik ke arah dalam sejauh $distance (untuk membuat garis tepi putih:
 * bentuk putih penuh digambar dulu, lalu bentuk berwarna yang lebih kecil di atasnya).
 *
 * Arah "dalam" ditentukan dengan membandingkan kedua kandidat normal terhadap titik acuan
 * di dalam badan pin — cukup untuk bentuk cembung seperti teardrop/kotak.
 *
 * @param  list<array{0: float, 1: float}>  $points
 * @param  array{0: float, 1: float}  $inside
 * @return list<array{0: float, 1: float}>
 */
function insetPolygon(array $points, array $inside, float $distance): array
{
    $count = count($points);
    $result = [];

    for ($i = 0; $i < $count; $i++) {
        $prev = $points[($i - 1 + $count) % $count];
        $next = $points[($i + 1) % $count];

        $tx = $next[0] - $prev[0];
        $ty = $next[1] - $prev[1];
        $len = sqrt($tx * $tx + $ty * $ty) ?: 1.0;

        // Dua kandidat normal (tegak lurus tangen).
        $nx = -$ty / $len;
        $ny = $tx / $len;

        // Pilih yang mengarah ke titik acuan di dalam bentuk.
        $toward = ($inside[0] - $points[$i][0]) * $nx + ($inside[1] - $points[$i][1]) * $ny;
        if ($toward < 0) {
            $nx = -$nx;
            $ny = -$ny;
        }

        $result[] = [$points[$i][0] + $nx * $distance, $points[$i][1] + $ny * $distance];
    }

    return $result;
}

function hexToRgb(string $hex): array
{
    $hex = ltrim($hex, '#');

    return [
        (int) hexdec(substr($hex, 0, 2)),
        (int) hexdec(substr($hex, 2, 2)),
        (int) hexdec(substr($hex, 4, 2)),
    ];
}

/**
 * @param  list<array{0: float, 1: float}>  $points
 * @return list<int>
 */
function flatten(array $points, float $scale): array
{
    $flat = [];
    foreach ($points as $p) {
        $flat[] = (int) round($p[0] * $scale);
        $flat[] = (int) round($p[1] * $scale);
    }

    return $flat;
}

function canvas(int $size): GdImage
{
    $image = imagecreatetruecolor($size, $size);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefilledrectangle($image, 0, 0, $size, $size, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagealphablending($image, true);
    imageantialias($image, true);

    return $image;
}

function color(GdImage $image, string $hex, int $alpha = 0): int
{
    [$r, $g, $b] = hexToRgb($hex);

    return imagecolorallocatealpha($image, $r, $g, $b, $alpha);
}

function finish(GdImage $image, int $work, string $path): void
{
    $final = imagecreatetruecolor(FINAL_SIZE, FINAL_SIZE);
    imagealphablending($final, false);
    imagesavealpha($final, true);
    imagecopyresampled($final, $image, 0, 0, 0, 0, FINAL_SIZE, FINAL_SIZE, $work, $work);

    imagepng($final, $path, 9);
    imagedestroy($final);
    imagedestroy($image);
}

/** Teardrop pin: putih penuh (tepi) → warna (isi) → titik putih. */
function writePin(string $hex, string $path): void
{
    $work = 24 * SUPERSAMPLE;
    $image = canvas($work);

    $outline = teardropPoints();
    $inside = [12.0, 12.0];
    $body = insetPolygon($outline, $inside, 1.5);

    imagefilledpolygon($image, flatten($outline, SUPERSAMPLE), color($image, '#ffffff'));
    imagefilledpolygon($image, flatten($body, SUPERSAMPLE), color($image, $hex));
    imagefilledellipse(
        $image,
        (int) round(12 * SUPERSAMPLE),
        (int) round(10 * SUPERSAMPLE),
        (int) round(6 * SUPERSAMPLE),
        (int) round(6 * SUPERSAMPLE),
        color($image, '#ffffff'),
    );

    finish($image, $work, $path);
}

/** Kotak membulat berlabel OTB/ODC (viewBox 30×30). */
function writeNode(string $label, int $radius, string $hex, string $path): void
{
    $work = 30 * SUPERSAMPLE;
    $image = canvas($work);

    $white = color($image, '#ffffff');
    $fill = color($image, $hex);

    // Tepi putih: kotak sedikit lebih besar, lalu kotak berwarna di atasnya.
    roundedRect($image, 2.1, 2.1, 25.8, 25.8, $radius + 0.9, SUPERSAMPLE, $white);
    roundedRect($image, 3.6, 3.6, 22.8, 22.8, max(1.0, $radius - 0.4), SUPERSAMPLE, $fill);

    // Label tengah (huruf putih) — font DejaVu Sans Bold bawaan distro.
    $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
    if (is_readable($font)) {
        $size = 9.2 * SUPERSAMPLE;
        $box = imagettfbbox($size, 0, $font, $label);
        $textWidth = $box[2] - $box[0];
        $textHeight = $box[1] - $box[7];
        $x = (15 * SUPERSAMPLE) - $textWidth / 2;
        $y = (15 * SUPERSAMPLE) + $textHeight / 2;
        imagettftext($image, $size, 0, (int) round($x), (int) round($y), $white, $font, $label);
    }

    finish($image, $work, $path);
}

function roundedRect(GdImage $image, float $x, float $y, float $w, float $h, float $r, float $scale, int $color): void
{
    $r = min($r, $w / 2, $h / 2);
    $s = $scale;

    imagefilledrectangle($image, (int) ($x * $s), (int) (($y + $r) * $s), (int) (($x + $w) * $s), (int) (($y + $h - $r) * $s), $color);
    imagefilledrectangle($image, (int) (($x + $r) * $s), (int) ($y * $s), (int) (($x + $w - $r) * $s), (int) (($y + $h) * $s), $color);

    foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
        imagefilledellipse($image, (int) ($cx * $s), (int) ($cy * $s), (int) ($r * 2 * $s), (int) ($r * 2 * $s), $color);
    }
}

// ------------------------------------------------------------------ eksekusi

if (! is_dir(OUT_DIR) && ! mkdir(OUT_DIR, 0755, true) && ! is_dir(OUT_DIR)) {
    fwrite(STDERR, 'Gagal membuat direktori '.OUT_DIR.PHP_EOL);
    exit(1);
}

$colors = array_values(array_unique(array_map(
    fn (string $hex) => strtolower($hex),
    [...OdpColors::PALETTE, ...array_values(STATUS_ICONS), ...array_map(fn (array $n) => $n['default'], NODE_ICONS)],
)));

$written = 0;

foreach ($colors as $hex) {
    writePin($hex, OUT_DIR.'/pin-'.ltrim($hex, '#').'.png');
    $written++;
}

// Nama khusus supaya pemanggil tak perlu tahu hex status: pin-online/pin-offline/pin-ftth.
foreach (STATUS_ICONS as $name => $hex) {
    copy(OUT_DIR.'/pin-'.ltrim($hex, '#').'.png', OUT_DIR.'/'.$name.'.png');
    $written++;
}

foreach (NODE_ICONS as $type => $config) {
    foreach ($colors as $hex) {
        writeNode($config['label'], $config['radius'], $hex, OUT_DIR.'/'.$type.'-'.ltrim($hex, '#').'.png');
        $written++;
    }
}

printf("Selesai: %d berkas di %s\n", $written, OUT_DIR);
