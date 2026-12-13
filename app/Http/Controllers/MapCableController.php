<?php

namespace App\Http\Controllers;

use App\Models\FtthCable;
use App\Models\SnmpOlt;
use App\Services\Ftth\FtthCableService;
use App\Services\Ftth\FtthPathTraceService;
use App\Services\Ftth\FtthSpliceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Kabel FTTH bergeometri di Peta ONU.
 *
 * Tulis (store/update/destroy) = penulisan massal koordinat, jadi rutenya bergerbang
 * `role:admin,operator,partner` + `BlockDemoWrites` (lihat `routes/web.php`). Membaca detail
 * kabel terbuka untuk semua pengguna yang bisa melihat peta — `FtthCable` membawa
 * `PartnerOltScope`, jadi kabel partner lain 404.
 */
class MapCableController extends Controller
{
    public function __construct(
        private readonly FtthCableService $service,
        private readonly FtthSpliceService $splices,
        private readonly FtthPathTraceService $trace,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, creating: true);
        $data = $this->service->resolveNodes($data);
        $data['snmp_olt_id'] = $this->resolveOlt($data['snmp_olt_id'] ?? null);
        if ($data['snmp_olt_id'] === null) {
            $data['owner_user_id'] = $request->user()?->workspaceOwnerId();
        }

        try {
            $cable = $this->service->create($data, $request->user()?->id);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['geometry' => __('map.cable_error_'.$exception->getMessage())]);
        }

        return back()->with('success', __('flash.cable_created', ['code' => $cable->code]));
    }

    public function update(Request $request, FtthCable $cable): RedirectResponse
    {
        $data = $this->validated($request, creating: false, cable: $cable);

        if (array_key_exists('from_node_id', $data) || array_key_exists('to_node_id', $data)) {
            $data = $this->service->resolveNodes($data + [
                'from_node_id' => $cable->from_node_id,
                'to_node_id' => $cable->to_node_id,
            ]);
        }

        if (array_key_exists('snmp_olt_id', $data)) {
            $data['snmp_olt_id'] = $this->resolveOlt($data['snmp_olt_id']);
            if ($data['snmp_olt_id'] === null) {
                $data['owner_user_id'] = $cable->owner_user_id ?? $cable->olt?->owner_user_id ?? $request->user()?->workspaceOwnerId();
            }
        }

        try {
            $this->service->update($cable, $data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['geometry' => __('map.cable_error_'.$exception->getMessage())]);
        }

        // Geser simpul rute dari peta sengaja tanpa flash — sama dengan geser pin (lihat
        // OnuMapController::update) supaya tiap geser tak memunculkan notifikasi.
        if (! $request->hasAny(['code', 'name', 'kind', 'core_count', 'fiber_type', 'status', 'color', 'notes', 'slack_percent'])) {
            return back();
        }

        return back()->with('success', __('flash.cable_updated', ['code' => $cable->code]));
    }

    public function destroy(FtthCable $cable): RedirectResponse
    {
        $code = $cable->code;
        $this->service->delete($cable);

        return back()->with('success', __('flash.cable_deleted', ['code' => $code]));
    }

    /**
     * Detail kabel untuk kartu di peta: atribut + isi core + tautan yang memakainya.
     */
    public function show(FtthCable $cable): JsonResponse
    {
        return response()->json([
            'cable' => $this->serialize($cable),
            'cores' => $this->service->cores($cable),
        ]);
    }

    /**
     * Peta konektivitas kabel: ujung perangkat, core yang dipakai tautan topologi, dan semua
     * titik temu (closure) beserta core + warna serat di kedua sisi.
     */
    public function connectivity(FtthCable $cable): JsonResponse
    {
        return response()->json([
            'ok' => true,
            ...$this->splices->connectivity($cable),
        ]);
    }

    /**
     * Kandidat pelanggan (ONU) untuk ditautkan ke sebuah core: ONU di ODP ujung kabel ini,
     * ditambah pin peta yang cocok dengan kata kunci.
     */
    public function customers(Request $request, FtthCable $cable): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json([
            'ok' => true,
            'customers' => $this->service->customerOptions($cable, (string) ($data['q'] ?? '')),
        ]);
    }

    /**
     * Telusur satu core dari ujung ke ujung: PON OLT → perangkat → kabel → closure → … → ONU.
     *
     * Dipakai tombol «Telusur jalur» di halaman Kabel; hasilnya rantai dua arah (hulu/hilir)
     * beserta closure yang dilewati dan ONU di ODP ujung.
     */
    public function trace(Request $request, FtthCable $cable): JsonResponse
    {
        $data = $request->validate([
            'core' => ['required', 'integer', 'min:1', 'max:288'],
        ]);

        $core = (int) $data['core'];
        if ($cable->core_count !== null && $core > (int) $cable->core_count) {
            return response()->json([
                'ok' => false,
                'error' => 'core_out_of_range',
                'message' => __('map.cable_error_core_out_of_range'),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'cable' => [
                'id' => $cable->id,
                'code' => $cable->code,
                'name' => $cable->name,
                'core_count' => $cable->core_count,
            ],
            ...$this->trace->trace($cable, $core),
        ]);
    }

    /**
     * Tandai satu core secara manual (dipakai / dibooking / dikosongkan).
     *
     * Dipanggil dari kartu kabel di peta & halaman Kabel (axios). Menulis, jadi rutenya
     * bergerbang peran lapangan + `BlockDemoWrites` seperti rute kabel lainnya.
     */
    public function markCore(Request $request, FtthCable $cable): JsonResponse
    {
        $data = $request->validate([
            'core' => ['required', 'integer', 'min:1', 'max:288'],
            'status' => ['nullable', 'string', 'in:used,reserved,free'],
            'label' => ['nullable', 'string', 'max:120'],
            // Tautan pelanggan (ONU) ke core ini. Dikirim lengkap untuk menautkan,
            // atau `clear_onu=1` untuk melepas tanpa mengubah status.
            'onu' => ['nullable', 'array'],
            'onu.snmp_olt_id' => ['nullable', 'integer'],
            'onu.slot' => ['nullable', 'integer', 'min:0'],
            'onu.port' => ['nullable', 'integer', 'min:0'],
            'onu.onu_id' => ['nullable', 'integer', 'min:0'],
            'onu.serial_number' => ['nullable', 'string', 'max:64'],
            'onu.customer_name' => ['nullable', 'string', 'max:120'],
            'onu.interface' => ['nullable', 'string', 'max:64'],
            'clear_onu' => ['nullable', 'boolean'],
        ]);

        try {
            $cores = $this->service->markCore(
                $cable,
                (int) $data['core'],
                $data['status'] ?? null,
                $data['label'] ?? null,
                $data['onu'] ?? null,
                $request->has('onu') || $request->boolean('clear_onu'),
            );
        } catch (InvalidArgumentException $exception) {
            $code = $exception->getMessage();

            return response()->json([
                'ok' => false,
                'error' => $code,
                'message' => __('map.cable_error_'.$code),
            ], in_array($code, ['core_connected', 'core_onu_invalid'], true) ? 409 : 422);
        }

        return response()->json(['ok' => true, 'cores' => $cores]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(FtthCable $cable): array
    {
        $cable->loadMissing(['olt:id,name', 'fromNode:id,name,type', 'toNode:id,name,type']);

        return [
            'id' => $cable->id,
            'code' => $cable->code,
            'name' => $cable->name,
            'kind' => $cable->kind,
            'kind_label' => FtthCable::KINDS[$cable->kind] ?? $cable->kind,
            'core_count' => $cable->core_count,
            'fiber_type' => $cable->fiber_type,
            'status' => $cable->status,
            'status_label' => FtthCable::STATUSES[$cable->status] ?? $cable->status,
            'color' => $cable->color,
            'length_m' => $cable->length_m,
            'slack_percent' => $cable->slack_percent,
            'notes' => $cable->notes,
            'olt_name' => $cable->olt?->name,
            'from_node' => $cable->fromNode?->name,
            'to_node' => $cable->toNode?->name,
            'geometry' => $cable->geometry,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating, ?FtthCable $cable = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $rules = [
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:128'],
            'kind' => ['nullable', Rule::in(array_keys(FtthCable::KINDS))],
            'core_count' => ['nullable', 'integer', 'min:1', 'max:288'],
            'fiber_type' => ['nullable', 'string', 'max:16'],
            'snmp_olt_id' => ['nullable', 'integer'],
            'from_node_id' => ['nullable', 'integer'],
            'to_node_id' => ['nullable', 'integer'],
            'geometry' => [$required, 'array', 'min:2'],
            'slack_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'status' => ['nullable', Rule::in(array_keys(FtthCable::STATUSES))],
            'color' => ['nullable', 'string', 'max:16'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];

        $oltId = $request->input('snmp_olt_id', $cable?->snmp_olt_id) ?: null;
        $uniqueCode = Rule::unique('ftth_cables', 'code')->where('snmp_olt_id', $oltId);
        if ($oltId === null) {
            $owner = $cable?->owner_user_id ?? $cable?->olt?->owner_user_id ?? $request->user()?->workspaceOwnerId();
            $uniqueCode->where('owner_user_id', $owner);
        }
        if ($cable !== null) {
            $uniqueCode->ignore($cable->id);
        }
        $rules['code'][] = $uniqueCode;

        return $request->validate($rules);
    }

    private function resolveOlt(mixed $oltId): ?int
    {
        if ($oltId === null || $oltId === '' || (int) $oltId <= 0) {
            return null;
        }

        // findOrFail kena PartnerOltScope → OLT di luar cakupan pengguna 404.
        return SnmpOlt::query()->findOrFail((int) $oltId)->id;
    }
}
