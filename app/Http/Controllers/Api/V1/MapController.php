<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FtthNode;
use App\Models\Odp;
use App\Models\SnmpOlt;
use App\Services\Map\OnuMapPayloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/map — payload Peta ONU untuk aplikasi Android: pin ONU (hijau/merah),
 * pin ODP (kuning) beserta ONU terhubung (untuk garis ODP→ONU), dan titik tengah default.
 *
 * Sumber payload sama persis dengan halaman peta web (`OnuMapPayloadService`), hanya
 * dipangkas: field khusus web (nama rute Inertia, peta capabilities per pin) tidak dikirim
 * karena peta di aplikasi bersifat baca-saja dan aksi tulis dilakukan di layar detail ONU.
 */
class MapController extends Controller
{
    public function __construct(private readonly OnuMapPayloadService $payload) {}

    public function index(Request $request): JsonResponse
    {
        $oltId = $request->integer('olt_id') ?: null;

        // PartnerOltScope aktif di SnmpOlt & Odp → partner hanya melihat OLT miliknya.
        $olts = SnmpOlt::query()
            ->when($oltId !== null, fn ($query) => $query->whereKey($oltId))
            ->orderBy('name')
            ->get();

        $pins = $this->payload->pins($olts)->map(fn (array $pin) => [
            'id' => $pin['id'],
            'olt_id' => $pin['snmp_olt_id'],
            'olt_name' => $pin['olt_name'],
            'slot' => $pin['slot'],
            'port' => $pin['port'],
            'onu_id' => $pin['onu_id'],
            'interface' => $pin['interface'],
            'serial_number' => $pin['serial_number'],
            'latitude' => $pin['latitude'],
            'longitude' => $pin['longitude'],
            'customer_name' => $pin['customer_name'],
            'address' => $pin['address'],
            'phone' => $pin['phone'],
            'notes' => $pin['notes'],
            'rx_power_dbm' => $pin['rx_power_dbm'],
            'rx_power_label' => $pin['rx_power_label'],
            'online' => $pin['online'],
            'phase_state' => $pin['phase_state'],
            'last_down_cause' => $pin['last_down_cause'],
            'admin_state' => $pin['admin_state'],
            'has_live' => $pin['has_live'],
        ])->values();

        $odps = Odp::query()
            ->whereIn('snmp_olt_id', $olts->pluck('id')->all())
            ->orderBy('name')
            ->get();
        // true = URL foto ODP memakai rute Sanctum; token bearer aplikasi tak berlaku
        // di rute web ber-session.
        $odpRows = $this->payload->odps($odps, $olts, apiPhotoUrls: true);

        // Node FTTH bertipe (OTB/ODC/ODP) + tautan jalur. Bentuk baris sama dengan web
        // supaya aplikasi cukup menambah layer, bukan jalur kode baru.
        // ODP tetap punya payload sendiri (`odps`); di sini hanya OTB/ODC supaya
        // titik ODP tidak terhitung dua kali di `defaultCenter`.
        $nodes = FtthNode::query()
            ->whereIn('type', ['otb', 'odc'])
            ->withCount(['ports as used_ports_count' => fn ($query) => $query->where('status', 'used')])
            ->orderBy('name')
            ->get();
        $nodeRows = $this->payload->nodes($nodes, $olts, apiPhotoUrls: true);
        $nodeLinks = $this->payload->nodeLinks($nodes);

        // Catatan penjaluran FTTH dengan koordinat (URL foto privat ber-token Bearer API).
        $ftthRecords = $this->payload->ftthRecords($olts, apiPhotoUrls: true);

        // Kabel FTTH bergeometri + titik temu fiber (splice closure) — baca-saja, sama dengan
        // payload web (`OnuMapController`). Kabel boleh tanpa OLT; cakupan partner dijaga
        // `PartnerOltScope` di modelnya. Menggambar/mengubah kabel tetap di dashboard web.
        $cables = $this->payload->cables($olts);
        $splices = $this->payload->splices();

        return response()->json([
            'data' => [
                'pins' => $pins->all(),
                'odps' => $odpRows->all(),
                'ftth_nodes' => $nodeRows->all(),
                'ftth_node_links' => $nodeLinks,
                'ftth_cables' => $cables->all(),
                'ftth_splices' => $splices->all(),
                'ftth_records' => $ftthRecords->all(),
                'olts' => $olts->map(fn (SnmpOlt $olt) => [
                    'id' => $olt->id,
                    'name' => $olt->name,
                ])->values()->all(),
                // Titik tengah dihitung dari pin ONU, ODP, dan catatan FTTH: di lapangan sering
                // ODP/FTTH sudah dipetakan sementara ONU belum, jadi peta tetap membuka di area kerja.
                'default_center' => $this->payload->defaultCenter(
                    $pins->concat($odpRows->map(fn (array $odp) => [
                        'latitude' => $odp['latitude'],
                        'longitude' => $odp['longitude'],
                    ]))->concat($nodeRows->map(fn (array $n) => [
                        'latitude' => $n['latitude'],
                        'longitude' => $n['longitude'],
                    ]))->concat($ftthRecords->map(fn (array $r) => [
                        'latitude' => $r['latitude'],
                        'longitude' => $r['longitude'],
                    ]))->all(),
                ),
            ],
            'meta' => [
                'pins' => $pins->count(),
                'odps' => $odps->count(),
                'ftth_nodes' => $nodeRows->count(),
                'ftth_cables' => $cables->count(),
                'ftth_splices' => $splices->count(),
                'ftth_records' => $ftthRecords->count(),
            ],
        ]);
    }
}
