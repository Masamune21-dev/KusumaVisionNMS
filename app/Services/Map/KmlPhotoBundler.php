<?php

namespace App\Services\Map;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Menyiapkan foto dokumentasi (ODP/OTB/ODC & catatan penjaluran) untuk dibundel ke KMZ.
 *
 * Foto asli disimpan di disk privat (`odp-photos/…`) dengan sisi terpanjang 1600 px dan
 * rata-rata ±200 KB; membundel semuanya apa adanya membuat KMZ ±31 MB. Jadi tiap foto
 * diperkecil ke {@see MAX_DIMENSION} px dan di-encode WebP lewat `cwebp` (biner yang sama
 * dengan pengunggah foto — tak butuh GD/Imagick di PHP-FPM).
 *
 * Dua hal yang membuat ekspor tetap cepat:
 *  1. **Cache** di `storage/app/private/kml-thumbs/<hash>.webp` — ekspor kedua dan
 *     seterusnya hanya membaca berkas (tanpa decode/encode ulang).
 *  2. **Paralel** ({@see CONCURRENCY} proses `cwebp` sekaligus): ±250 ms/foto bila satu-satu
 *     berarti 40+ detik untuk 170 foto — cukup untuk memicu timeout PHP-FPM.
 */
class KmlPhotoBundler
{
    public const DISK = 'local';

    /** Folder cache thumbnail di disk `local`. */
    public const CACHE_DIR = 'kml-thumbs';

    /** Sisi terpanjang thumbnail (px) — cukup tajam di balon Google Earth. */
    public const MAX_DIMENSION = 640;

    /** Mutu WebP thumbnail. */
    public const QUALITY = 72;

    /** Jumlah proses cwebp yang dijalankan bersamaan. */
    public const CONCURRENCY = 8;

    /** Batas waktu satu proses cwebp (detik). */
    private const PROCESS_TIMEOUT = 30.0;

    /** Nama berkas di dalam KMZ untuk sebuah foto. */
    public function zipName(string $kind, int $id, string $sourcePath): string
    {
        // Nama deterministik: isi foto yang sama → nama sama (tak menduplikasi di arsip).
        return 'foto/'.$kind.'-'.$id.'-'.substr(md5($sourcePath), 0, 8).'.webp';
    }

    /**
     * Pastikan thumbnail untuk semua foto sudah tersedia (sekaligus, paralel).
     *
     * @param  list<string>  $sourcePaths  path relatif di disk `local`
     */
    public function warm(array $sourcePaths): void
    {
        $pending = [];

        foreach (array_unique($sourcePaths) as $sourcePath) {
            $source = $this->absoluteSource($sourcePath);
            if ($source === null) {
                continue;
            }

            $target = $this->cachePath($sourcePath);
            if (is_file($target) && filesize($target) > 0) {
                continue;
            }

            $pending[] = [$source, $target];
        }

        if ($pending === []) {
            return;
        }

        $binary = $this->binary();
        if ($binary === null) {
            // Tanpa cwebp: biarkan apa adanya — `thumbnail()` memakai foto aslinya.
            return;
        }

        foreach (array_chunk($pending, self::CONCURRENCY) as $batch) {
            $this->runBatch($binary, $batch);
        }
    }

    /**
     * Path absolut thumbnail (dibuat bila belum ada), atau null bila berkas sumber hilang.
     */
    public function thumbnail(?string $sourcePath): ?string
    {
        if ($sourcePath === null || $sourcePath === '') {
            return null;
        }

        $source = $this->absoluteSource($sourcePath);
        if ($source === null) {
            return null;
        }

        $target = $this->cachePath($sourcePath);
        if (is_file($target) && filesize($target) > 0) {
            return $target;
        }

        // Belum ada di cache (mis. `warm()` tak dipanggil): buat satu ini saja.
        if ($this->binary() !== null && $this->resize($this->binary(), $source, $target)) {
            return $target;
        }

        return $source;
    }

    /**
     * Jalankan cwebp untuk satu batch secara paralel, lalu tunggu semuanya.
     *
     * @param  list<array{0: string, 1: string}>  $batch  [sumber absolut, target absolut]
     */
    private function runBatch(string $binary, array $batch): void
    {
        $directory = dirname($batch[0][1]);
        if (! is_dir($directory)) {
            @mkdir($directory, 0770, true);
        }

        /** @var list<array{process: Process, target: string, temporary: string}> $running */
        $running = [];

        foreach ($batch as [$source, $target]) {
            // Berkas sementara di folder cache supaya rename() tetap satu filesystem.
            $temporary = $directory.'/'.Str::random(16).'.tmp.webp';

            $command = [$binary, '-quiet', '-metadata', 'none', '-q', (string) self::QUALITY];

            // `-resize` juga MEMPERBESAR gambar kecil → hanya dikirim bila memang lebih besar.
            $size = @getimagesize($source);
            if (is_array($size) && max($size[0], $size[1]) > self::MAX_DIMENSION) {
                $command = array_merge($command, $size[0] >= $size[1]
                    ? ['-resize', (string) self::MAX_DIMENSION, '0']
                    : ['-resize', '0', (string) self::MAX_DIMENSION]);
            }

            $command = array_merge($command, [$source, '-o', $temporary]);

            try {
                $process = new Process($command, null, null, null, self::PROCESS_TIMEOUT);
                $process->start();
                $running[] = ['process' => $process, 'target' => $target, 'temporary' => $temporary];
            } catch (ProcessException) {
                // Dilewati: `thumbnail()` akan memakai foto aslinya.
            }
        }

        foreach ($running as $item) {
            try {
                $item['process']->wait();
            } catch (ProcessException) {
                // Sama seperti di atas.
            }

            if ($item['process']->isSuccessful()
                && is_file($item['temporary'])
                && filesize($item['temporary']) > 0
                && @rename($item['temporary'], $item['target'])) {
                continue;
            }

            @unlink($item['temporary']);
        }
    }

    private function resize(string $binary, string $source, string $target): bool
    {
        $directory = dirname($target);
        if (! is_dir($directory)) {
            @mkdir($directory, 0770, true);
        }

        $temporary = $directory.'/'.Str::random(16).'.tmp.webp';
        $command = [$binary, '-quiet', '-metadata', 'none', '-q', (string) self::QUALITY];

        $size = @getimagesize($source);
        if (is_array($size) && max($size[0], $size[1]) > self::MAX_DIMENSION) {
            $command = array_merge($command, $size[0] >= $size[1]
                ? ['-resize', (string) self::MAX_DIMENSION, '0']
                : ['-resize', '0', (string) self::MAX_DIMENSION]);
        }

        $command = array_merge($command, [$source, '-o', $temporary]);

        try {
            $process = new Process($command, null, null, null, self::PROCESS_TIMEOUT);
            $process->run();

            if ($process->isSuccessful() && is_file($temporary) && filesize($temporary) > 0) {
                return @rename($temporary, $target);
            }
        } catch (ProcessException) {
            // Jatuh ke foto asli.
        }

        @unlink($temporary);

        return false;
    }

    private function absoluteSource(string $sourcePath): ?string
    {
        $disk = Storage::disk(self::DISK);

        return $disk->exists($sourcePath) ? $disk->path($sourcePath) : null;
    }

    private function cachePath(string $sourcePath): string
    {
        return Storage::disk(self::DISK)->path(self::CACHE_DIR.'/'.$this->cacheKey($sourcePath).'.webp');
    }

    private function cacheKey(string $sourcePath): string
    {
        $absolute = Storage::disk(self::DISK)->path($sourcePath);
        $stamp = @filemtime($absolute) ?: 0;
        $size = @filesize($absolute) ?: 0;

        return md5($sourcePath.'|'.$stamp.'|'.$size.'|'.self::MAX_DIMENSION.'|'.self::QUALITY);
    }

    private function binary(): ?string
    {
        static $cached = false;

        if ($cached !== false) {
            return $cached;
        }

        $configured = config('services.cwebp.binary');
        $candidates = array_filter([
            is_string($configured) ? $configured : null,
            (new ExecutableFinder)->find('cwebp'),
            '/usr/bin/cwebp',
            '/usr/local/bin/cwebp',
        ]);

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && is_file($candidate) && is_executable($candidate)) {
                return $cached = $candidate;
            }
        }

        return $cached = null;
    }
}
