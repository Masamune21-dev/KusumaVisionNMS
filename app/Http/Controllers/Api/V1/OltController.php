<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateOltSystemNameRequest;
use App\Models\SmartOltInterfaceStatus;
use App\Models\SnmpOlt;
use App\Services\OltPortLabelService;
use App\Services\Zte\OltSystemNameService;
use App\Support\SmartOltSupport;
use Illuminate\Http\JsonResponse;

/**
 * API inventaris, status, dan pengelolaan identitas OLT.
 */
class OltController extends Controller
{
    /**
     * GET /api/v1/olts — daftar seluruh OLT dengan ringkasan status.
     */
    public function index(): JsonResponse
    {
        $olts = SnmpOlt::query()->orderBy('name')->get();

        return response()->json([
            'data' => $olts->map(fn (SnmpOlt $olt) => $this->summary($olt))->all(),
        ]);
    }

    /**
     * GET /api/v1/olts/{olt} — detail satu OLT: info sistem, daftar port, ringkasan ONU.
     */
    public function show(SnmpOlt $olt, OltPortLabelService $labels): JsonResponse
    {
        $result = $olt->last_test_result ?? [];
        $portOnus = collect($result['port_onus'] ?? []);

        // Deskripsi port PON hasil parse CLI (SmartOltInterfaceStatus), sama seperti grid web.
        // Di C600 `if_descr` SNMP sudah berisi deskripsi bebas — dipakai fallback bila CLI belum ditarik.
        $descByKey = SmartOltInterfaceStatus::descriptionsBySlotPort($olt->id);
        $isC600 = SmartOltSupport::isC600($olt);
        // Family non-ZTE menamai portnya di NMS (tabel olt_port_labels), bukan di perangkat —
        // dikirim lewat field `description` yang sama supaya tampil di APK yang sudah terpasang.
        $labelByKey = $labels->forOlt($olt);

        $ports = collect($result['ports'] ?? [])->map(function (array $port) use ($portOnus, $descByKey, $isC600, $labelByKey) {
            $key = ($port['slot'] ?? 0).'_'.($port['port'] ?? 0);
            $bucket = collect($portOnus->get($key)['onus'] ?? []);

            $description = $descByKey[($port['slot'] ?? 0).'/'.($port['port'] ?? 0)] ?? null;
            if ($description === null && $isC600) {
                $ifDescr = trim((string) ($port['if_descr'] ?? ''));
                $description = $ifDescr !== '' ? $ifDescr : null;
            }
            $description ??= $labelByKey[$key] ?? null;

            return [
                'if_index' => $port['if_index'] ?? null,
                'name' => $port['name'] ?? null,
                'description' => $description,
                'slot' => (int) ($port['slot'] ?? 0),
                'port' => (int) ($port['port'] ?? 0),
                'oper_status' => $port['oper_status'] ?? null,
                'onu_total' => $bucket->count(),
                'onu_online' => $bucket->where('online', true)->count(),
            ];
        })->values();

        $driver = SmartOltSupport::driverKey(
            $olt,
            data_get($result, 'system.sys_descr'),
            data_get($result, 'system.sys_object_id'),
        );

        $capabilities = SmartOltSupport::capabilities($driver, $olt);

        return response()->json([
            'data' => array_merge($this->summary($olt), [
                // Peta kapabilitas per-driver — klien pakai untuk menampilkan/menyembunyikan
                // aksi (registrasi ZTE-only, reboot/rename, unconfigured discovery, dll).
                'capabilities' => $capabilities,
                'can_write_system_name' => (bool) request()->user()?->canEditOltConnection($olt)
                    && ($capabilities['supports_system_name_write'] ?? false),
                'system' => [
                    'sys_name' => data_get($result, 'system.sys_name'),
                    'sys_descr' => data_get($result, 'system.sys_descr'),
                    'sys_object_id' => data_get($result, 'system.sys_object_id'),
                    'sys_uptime' => data_get($result, 'system.sys_uptime'),
                ],
                'ports' => $ports->all(),
            ]),
        ]);
    }

    public function updateSystemName(UpdateOltSystemNameRequest $request, SnmpOlt $olt, OltSystemNameService $service): JsonResponse
    {
        $driver = SmartOltSupport::driverKey(
            $olt,
            data_get($olt->last_test_result, 'system.sys_descr'),
            data_get($olt->last_test_result, 'system.sys_object_id'),
        );
        abort_unless(SmartOltSupport::capabilities($driver, $olt)['supports_system_name_write'] ?? false, 403, __('olt.driver_action_unsupported'));

        $name = $request->validated('sys_name');
        $changed = $service->update($olt, $name);

        return response()->json(['data' => ['sys_name' => $name, 'changed' => $changed]]);
    }

    /**
     * Ringkasan satu OLT yang dipakai bersama index & show.
     *
     * @return array<string, mixed>
     */
    private function summary(SnmpOlt $olt): array
    {
        $result = $olt->last_test_result ?? [];
        $reachable = (bool) ($result['ok'] ?? false);
        $ports = collect($result['ports'] ?? []);
        $portOnus = collect($result['port_onus'] ?? []);
        $onuTotal = (int) $portOnus->sum('count');
        $onuOnline = $portOnus->flatMap(fn ($p) => $p['onus'] ?? [])->where('online', true)->count();

        $driver = SmartOltSupport::driverKey(
            $olt,
            data_get($result, 'system.sys_descr'),
            data_get($result, 'system.sys_object_id'),
        );

        return [
            'id' => $olt->id,
            'name' => $olt->name,
            'ip' => $olt->ip,
            'vendor' => $olt->vendor,
            'driver' => $driver,
            'is_cdata' => SmartOltSupport::isCData($driver),
            'reachable' => $reachable,
            'polling_enabled' => (bool) $olt->polling_enabled,
            'ports_total' => $ports->count(),
            'ports_up' => $ports->where('oper_status', 'up')->count(),
            'ports_down' => $ports->where('oper_status', 'down')->count(),
            'onu_total' => $onuTotal,
            'onu_online' => $onuOnline,
            'onu_offline' => max($onuTotal - $onuOnline, 0),
            'last_polled_at' => $olt->last_polled_at?->toIso8601String(),
            'last_tested_at' => $olt->last_tested_at?->toIso8601String(),
        ];
    }
}
