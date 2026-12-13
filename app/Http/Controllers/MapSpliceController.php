<?php

namespace App\Http\Controllers;

use App\Models\FtthRecord;
use App\Models\FtthSplice;
use App\Services\Ftth\FtthRecordPhotoService;
use App\Services\Ftth\FtthSplicePhotoService;
use App\Services\Ftth\FtthSpliceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Titik temu fiber (splice closure / patch / splitter) di Peta ONU.
 *
 * Menulis sambungan = mengubah topologi, jadi rutenya bergerbang peran lapangan + `BlockDemoWrites`
 * (lihat `routes/web.php`). Membaca detail terbuka untuk pengguna peta; model membawa
 * `PartnerOltScope` sehingga sambungan milik partner lain 404.
 *
 * Respons selalu JSON karena dipakai tombol di peta & halaman Kabel (axios), bukan form Inertia.
 */
class MapSpliceController extends Controller
{
    public function __construct(
        private readonly FtthSpliceService $service,
        private readonly FtthSplicePhotoService $photos,
        private readonly FtthRecordPhotoService $recordPhotos,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());

        try {
            $splice = $this->service->create($data, $request->user());
        } catch (InvalidArgumentException $exception) {
            return $this->error($exception->getMessage());
        }

        // Foto dokumentasi pekerjaan bisa menempel ke catatan FTTH yang baru dibuat sekalian.
        // Berkas foto titik temu sendiri diunggah terpisah (kartu closure), supaya satu
        // permintaan tidak mengurus dua berkas sekaligus.
        if ($request->hasFile('record_photo') && $splice->record instanceof FtthRecord) {
            $this->recordPhotos->store($splice->record, $request->file('record_photo'));
        }

        return response()->json([
            'ok' => true,
            'splice' => $this->serialize($splice->fresh(['aCable', 'bCable', 'aNode', 'bNode', 'record'])),
        ], 201);
    }

    public function update(Request $request, FtthSplice $splice): JsonResponse
    {
        $data = $request->validate($this->rules(creating: false));

        try {
            $splice = $this->service->update($splice, $data);
        } catch (InvalidArgumentException $exception) {
            return $this->error($exception->getMessage());
        }

        return response()->json(['ok' => true, 'splice' => $this->serialize($splice)]);
    }

    public function destroy(FtthSplice $splice): JsonResponse
    {
        // Foto dokumentasi ikut dibuang — tanpa sambungannya, berkas itu tak bisa dijangkau lagi.
        $this->photos->delete($splice);
        $this->service->delete($splice);

        return response()->json(['ok' => true]);
    }

    /**
     * Unggah / ganti foto dokumentasi titik temu (dipakai kartu closure di peta & halaman Kabel).
     */
    public function storePhoto(Request $request, FtthSplice $splice): JsonResponse
    {
        $request->validate(FtthSplicePhotoService::rules());
        $this->photos->store($splice, $request->file('photo'));

        return response()->json(['ok' => true, 'photo_url' => $this->photos->url($splice->fresh())]);
    }

    public function destroyPhoto(FtthSplice $splice): JsonResponse
    {
        $this->photos->delete($splice);

        return response()->json(['ok' => true, 'photo_url' => null]);
    }

    /**
     * Sajikan foto titik temu. Rute ber-auth — `FtthSplice` membawa `PartnerOltScope`, jadi
     * sambungan di luar cakupan pengguna 404 sebelum berkasnya disentuh.
     */
    public function photo(FtthSplice $splice): BinaryFileResponse
    {
        $path = $this->photos->absolutePath($splice);
        abort_if($path === null, 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=604800']);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating = true): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'kind' => ['nullable', 'string', 'in:'.implode(',', array_keys(FtthSplice::KINDS))],
            'closure_name' => ['nullable', 'string', 'max:128'],
            'point_kind' => ['nullable', 'string', 'in:'.implode(',', array_keys(FtthSplice::POINT_KINDS))],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'loss_db' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'notes' => ['nullable', 'string', 'max:2000'],

            // Sisi A & B: core kabel atau port perangkat (aturan "tepat satu" dijaga service).
            'a' => [$required, 'array'],
            'a.cable_id' => ['nullable', 'integer'],
            'a.core_no' => ['nullable', 'integer', 'min:1', 'max:288'],
            'a.node_id' => ['nullable', 'integer'],
            'a.node_port_no' => ['nullable', 'integer', 'min:1', 'max:1024'],
            'b' => [$required, 'array'],
            'b.cable_id' => ['nullable', 'integer'],
            'b.core_no' => ['nullable', 'integer', 'min:1', 'max:288'],
            'b.node_id' => ['nullable', 'integer'],
            'b.node_port_no' => ['nullable', 'integer', 'min:1', 'max:1024'],

            // Catatan FTTH di titik temu (opsional, satu paket dengan pembuatan sambungan).
            'create_record' => ['nullable', 'boolean'],
            'record_title' => ['nullable', 'string', 'max:200'],
            'record_description' => ['nullable', 'string', 'max:5000'],
            // Foto pekerjaan untuk catatan FTTH (opsional, hanya bila create_record aktif).
            'record_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:12288'],
        ];
    }

    private function error(string $code): JsonResponse
    {
        $status = in_array($code, ['splice_cable_not_found', 'splice_node_not_found'], true) ? 404 : 422;

        return response()->json([
            'ok' => false,
            'error' => $code,
            'message' => __('map.'.$code),
        ], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(FtthSplice $splice): array
    {
        return [
            'id' => $splice->id,
            'kind' => $splice->kind,
            'kind_label' => $splice->kindLabel(),
            'closure_name' => $splice->closure_name,
            'point_kind' => $splice->point_kind,
            'point_kind_label' => $splice->pointKindLabel(),
            'photo_url' => $this->photos->url($splice),
            'latitude' => $splice->latitude,
            'longitude' => $splice->longitude,
            'loss_db' => $splice->loss_db,
            'notes' => $splice->notes,
            'record_id' => $splice->record_id,
            'record' => $splice->record === null ? null : [
                'id' => $splice->record->id,
                'title' => $splice->record->title,
                'photo_url' => $splice->record->photo_path !== null
                    ? route('ftth-records.photo', ['record' => $splice->record->id, 'v' => substr(md5($splice->record->photo_path), 0, 8)])
                    : null,
            ],
            'a' => [
                'cable_id' => $splice->a_cable_id,
                'core_no' => $splice->a_core_no,
                'node_id' => $splice->a_node_id,
                'node_port_no' => $splice->a_node_port_no,
            ],
            'b' => [
                'cable_id' => $splice->b_cable_id,
                'core_no' => $splice->b_core_no,
                'node_id' => $splice->b_node_id,
                'node_port_no' => $splice->b_node_port_no,
            ],
        ];
    }
}
