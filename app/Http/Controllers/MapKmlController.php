<?php

namespace App\Http\Controllers;

use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\SnmpOlt;
use App\Services\Map\KmlImportException;
use App\Services\Map\KmlPhotoBundler;
use App\Services\Map\MapKmlExporter;
use App\Services\Map\MapKmlImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/**
 * Ekspor & impor Peta ONU dalam format KML (Google Earth / My Maps).
 *
 * Ekspor terbuka untuk semua pengguna terautentikasi (isinya sama dengan yang mereka lihat di
 * peta — sudah disaring `PartnerOltScope`). Impor = penulisan massal, jadi rutenya dibatasi
 * `role:admin` di `routes/web.php`.
 */
class MapKmlController extends Controller
{
    /** Batas unggahan KML/KMZ (KB) — file peta normal < 1 MB. */
    private const MAX_UPLOAD_KB = 8192;

    public function export(Request $request, MapKmlExporter $exporter): Response
    {
        $olts = SnmpOlt::query()->orderBy('name')->get();

        $oltId = (int) $request->query('olt', 0);
        if ($oltId > 0) {
            $olts = $olts->where('id', $oltId)->values();
            abort_if($olts->isEmpty(), 404);
        }

        // Bawaan KMZ: ikon pin ikut di dalam arsip, jadi Google Earth tak perlu mengambil
        // gambar dari server (gagal bila diblokir Cloudflare/proxy kantor). `?format=kml`
        // menghasilkan KML polos dengan URL ikon absolut — untuk yang memang butuh teks KML.
        $format = strtolower((string) $request->query('format', 'kmz'));
        $suffix = $oltId > 0 ? '-olt-'.$oltId : '';
        $withMedia = $request->boolean('media');

        if ($format === 'kml') {
            if ($withMedia) {
                @set_time_limit(180);
            }

            // Foto pada KML polos memakai URL bertanda tangan (Google Earth hanya menerima
            // gambar eksternal di balon), bukan berkas di dalam arsip seperti KMZ.
            $kml = $exporter->export($olts, $oltId > 0 ? $oltId : null, $withMedia);

            return response($kml, 200, [
                'Content-Type' => 'application/vnd.google-earth.kml+xml; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="peta-onu-'.now()->format('Ymd-His').$suffix.'.kml"',
                'Cache-Control' => 'no-store',
            ]);
        }

        if ($withMedia) {
            // Ekspor pertama memperkecil semua foto (paralel, ±8 dtk untuk 170 foto);
            // ekspor berikutnya memakai cache. Beri ruang agar tak kena batas PHP-FPM.
            @set_time_limit(180);
        }

        $kmz = $exporter->exportKmz($olts, $oltId > 0 ? $oltId : null, $withMedia);

        return response($kmz, 200, [
            'Content-Type' => 'application/vnd.google-earth.kmz',
            'Content-Disposition' => 'attachment; filename="peta-onu-'.now()->format('Ymd-His').$suffix.'.kmz"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Pratinjau: mengembalikan rencana perubahan tanpa menulis apa pun.
     */
    public function preview(Request $request, MapKmlImporter $importer): JsonResponse
    {
        return $this->handle($request, $importer, dryRun: true);
    }

    public function import(Request $request, MapKmlImporter $importer): JsonResponse
    {
        return $this->handle($request, $importer, dryRun: false);
    }

    private function handle(Request $request, MapKmlImporter $importer, bool $dryRun): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_UPLOAD_KB],
            'create_pins' => ['nullable', 'boolean'],
            'create_nodes' => ['nullable', 'boolean'],
            'create_cables' => ['nullable', 'boolean'],
            'default_olt_id' => ['nullable', 'integer'],
            // Pemetaan pilihan operator dari usulan AI/manual: {index: {type, id}} (array atau JSON).
        ]);

        // OLT bawaan harus OLT yang terlihat pengguna (findOrFail kena PartnerOltScope).
        $defaultOltId = isset($data['default_olt_id']) && (int) $data['default_olt_id'] > 0
            ? SnmpOlt::query()->findOrFail((int) $data['default_olt_id'])->id
            : null;

        try {
            $contents = $this->contents($request->file('file'));

            $result = $importer->run(
                $contents,
                [
                    'create_pins' => $request->boolean('create_pins', true),
                    'create_nodes' => $request->boolean('create_nodes', true),
                    'create_cables' => $request->boolean('create_cables', true),
                    'default_olt_id' => $defaultOltId,
                ],
                $request->user(),
                $dryRun,
            );
        } catch (KmlImportException $exception) {
            return response()->json([
                'ok' => false,
                'error' => $exception->errorCode,
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'dry_run' => $dryRun,
            ...$result,
        ]);
    }

    private function contents(?UploadedFile $file): string
    {
        if ($file === null) {
            throw new KmlImportException('empty_file');
        }

        $path = (string) $file->getRealPath();
        $extension = strtolower((string) $file->getClientOriginalExtension());

        if ($extension === 'kmz') {
            return $this->contentsFromKmz($path);
        }
        if (! in_array($extension, ['kml', 'xml'], true)) {
            throw new KmlImportException('bad_extension');
        }

        $contents = file_get_contents($path);

        return $contents === false ? '' : $contents;
    }

    /**
     * Sajikan thumbnail foto dokumentasi untuk balon Placemark KMZ (rute bertanda tangan).
     *
     * Google Earth menolak gambar relatif di dalam `<description>`, jadi URL ini yang dipakai.
     * Berkasnya thumbnail 640 px dari cache `KmlPhotoBundler` — bukan foto asli, dan tak
     * memerlukan sesi login (Google Earth tidak membawa cookie).
     */
    public function photo(string $kind, int $id, KmlPhotoBundler $bundler): BinaryFileResponse
    {
        $photoPath = match ($kind) {
            'catatan' => FtthRecord::query()->whereKey($id)->value('photo_path'),
            default => FtthNode::query()->whereKey($id)->where('type', $kind)->value('photo_path'),
        };

        abort_if($photoPath === null, 404);

        $file = $bundler->thumbnail($photoPath);
        abort_if($file === null || ! is_file($file), 404);

        return response()->file($file, [
            'Content-Type' => 'image/webp',
            // Nama berkas thumbnail ber-hash isi → aman di-cache lama oleh Google Earth.
            'Cache-Control' => 'public, max-age=2592000',
        ]);
    }

    private function contentsFromKmz(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new KmlImportException('unzip');
        }

        $index = $zip->locateName('doc.kml');
        if ($index === false) {
            // Sebagian KMZ menamai berkas utamanya lain — ambil .kml pertama.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && str_ends_with(strtolower($name), '.kml')) {
                    $index = $i;
                    break;
                }
            }
        }

        $contents = $index === false ? false : $zip->getFromIndex($index);
        $zip->close();

        if (! is_string($contents)) {
            throw new KmlImportException('unzip');
        }

        return $contents;
    }
}
