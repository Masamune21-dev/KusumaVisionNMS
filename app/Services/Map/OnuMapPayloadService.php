<?php

namespace App\Services\Map;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\FtthSplice;
use App\Models\Odp;
use App\Models\OnuMapPin;
use App\Models\SnmpOlt;
use App\Services\Ftth\FtthRecordPhotoService;
use App\Services\Ftth\FtthSplicePhotoService;
use App\Services\Ftth\FtthTopologyService;
use App\Services\Odp\OdpPhotoService;
use App\Services\OnuInventoryService;
use App\Services\OnuOdpService;
use App\Support\SmartOltSupport;
use App\Support\ZteEpon;
use Illuminate\Support\Collection;

/**
 * Perakit payload Peta ONU (pin ONU + pin ODP + titik tengah), dipakai bersama oleh
 * halaman web (`OnuMapController`) dan REST API v1 (`Api\V1\MapController`, aplikasi Android).
 *
 * Kinerja: enrich pin membaca snapshot `last_test_result` tiap OLT lewat `OnuInventoryService`
 * yang memo snapshot per-request — JANGAN membaca `$olt->last_test_result` langsung di dalam
 * loop (cast `array` men-decode ulang tiap akses; snapshot C300 ~1 MB). Metadata OLT
 * (driver/capabilities/route) juga di-memo di sini supaya `driverKey()` tak dihitung per pin.
 */
class OnuMapPayloadService
{
    /**
     * Metadata OLT ter-memo per instance (= per request), di-key id OLT.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $meta = [];

    public function __construct(
        private readonly OnuInventoryService $inventory,
        private readonly OnuOdpService $odpService,
        private readonly OdpPhotoService $odpPhotos,
        private readonly FtthRecordPhotoService $ftthPhotos,
        private readonly FtthTopologyService $topology,
        private readonly FtthSplicePhotoService $splicePhotos,
    ) {}

    /**
     * Metadata (driver, capabilities, prefix rute) untuk koleksi OLT yang diminta saja.
     *
     * @param  Collection<int, SnmpOlt>  $olts
     * @return array<int, array<string, mixed>>
     */
    public function oltMeta(Collection $olts): array
    {
        $result = [];

        foreach ($olts as $olt) {
            if (! isset($this->meta[$olt->id])) {
                // Ambil snapshot sekali ke variabel lokal (bukan 2x data_get($olt->...)).
                $snapshot = $olt->last_test_result ?? [];
                $driver = SmartOltSupport::driverKey(
                    $olt,
                    data_get($snapshot, 'system.sys_descr'),
                    data_get($snapshot, 'system.sys_object_id'),
                );

                $this->meta[$olt->id] = [
                    'olt' => $olt,
                    'driver' => $driver,
                    'capabilities' => SmartOltSupport::capabilities($driver, $olt),
                    'is_cdata' => SmartOltSupport::isNonZte($driver),
                    'port_route' => SmartOltSupport::inventoryRoutePrefix($driver).'.port-onus',
                ];
            }

            $result[$olt->id] = $this->meta[$olt->id];
        }

        return $result;
    }

    /**
     * Pin ONU (ter-enrich status live) untuk OLT yang diberikan.
     *
     * @param  Collection<int, SnmpOlt>  $olts
     * @return Collection<int, array<string, mixed>>
     */
    public function pins(Collection $olts): Collection
    {
        $meta = $this->oltMeta($olts);

        return OnuMapPin::query()
            ->whereIn('snmp_olt_id', array_keys($meta))
            ->orderByDesc('id')
            ->get()
            ->map(fn (OnuMapPin $pin) => $this->serializePin($pin, $meta))
            ->values();
    }

    /**
     * ODP + ONU terhubung (untuk pin ODP kuning + garis ODP→ONU).
     *
     * @param  Collection<int, Odp>  $odps
     * @param  Collection<int, SnmpOlt>  $olts
     * @param  bool  $apiPhotoUrls  true = URL foto memakai rute Sanctum (aplikasi Android),
     *                              false = rute web ber-session
     * @return Collection<int, array<string, mixed>>
     */
    public function odps(Collection $odps, Collection $olts, bool $apiPhotoUrls = false): Collection
    {
        $meta = $this->oltMeta($olts);
        $connected = $this->odpService->connectedOnus($odps);

        return $odps
            ->map(fn (Odp $odp) => [
                'id' => $odp->id,
                'snmp_olt_id' => $odp->snmp_olt_id,
                'olt_name' => $meta[$odp->snmp_olt_id]['olt']->name ?? null,
                'name' => $odp->name,
                'slot' => $odp->slot,
                'port' => $odp->port,
                'latitude' => (float) $odp->latitude,
                'longitude' => (float) $odp->longitude,
                // Warna pin (null = default amber; fallback ditangani klien web & mobile).
                'color' => $odp->color,
                // Foto dokumentasi (null = belum ada); dilayani rute ber-auth, bukan disk publik.
                'photo_url' => $this->odpPhotos->url($odp, $apiPhotoUrls),
                'locked' => (bool) $odp->locked,
                'notes' => $odp->notes,
                'onus' => $connected[$odp->id] ?? [],
            ])
            ->values();
    }

    /**
     * Node FTTH bertipe (OTB/ODC/ODP) untuk pin peta. Dipisah dari `odps()` supaya
     * payload API lama tetap stabil; bentuknya sengaja sama agar komponen peta bisa
     * menangani semua tipe dengan satu jalur.
     *
     * @param  Collection<int, FtthNode>  $nodes
     * @param  Collection<int, SnmpOlt>  $olts
     * @return Collection<int, array<string, mixed>>
     */
    public function nodes(Collection $nodes, Collection $olts, bool $apiPhotoUrls = false): Collection
    {
        $meta = $this->oltMeta($olts);
        $parents = $this->topology->parentMap($nodes);
        $children = $this->topology->childCounts();

        return $nodes
            ->map(function (FtthNode $node) use ($meta, $parents, $children, $apiPhotoUrls) {
                $parent = $parents[$node->id] ?? null;

                return [
                    'id' => $node->id,
                    'type' => $node->type,
                    'type_label' => $node->type_label,
                    'snmp_olt_id' => $node->snmp_olt_id,
                    // OTB standalone boleh tanpa OLT; jangan akses $meta[null].
                    'olt_name' => $node->snmp_olt_id !== null ? ($meta[$node->snmp_olt_id]['olt']->name ?? null) : null,
                    'name' => $node->name,
                    'code' => $node->code,
                    'slot' => $node->slot,
                    'port' => $node->port,
                    'upstream_kind' => $node->upstream_kind,
                    'upstream_label' => $node->upstream_label,
                    'port_count' => $node->port_count,
                    'used_ports_count' => (int) ($node->used_ports_count ?? 0),
                    'splitter_ratio' => $node->splitter_ratio,
                    'status' => $node->status,
                    'latitude' => $node->latitude !== null ? (float) $node->latitude : null,
                    'longitude' => $node->longitude !== null ? (float) $node->longitude : null,
                    'color' => $node->color,
                    'photo_url' => $this->odpPhotos->url($node, $apiPhotoUrls),
                    'locked' => (bool) $node->locked,
                    'notes' => $node->notes,
                    'parent' => $parent === null ? null : [
                        'id' => $parent['node']?->id,
                        'name' => $parent['node']?->name,
                        'type_label' => $parent['node']?->type_label,
                        'port_no' => $parent['port_no'],
                    ],
                    'children_count' => $children[$node->id] ?? 0,
                ];
            })
            ->filter(fn (array $node) => $node['latitude'] !== null && $node['longitude'] !== null)
            ->values();
    }

    /**
     * Tautan antar-node untuk garis jalur di peta (OTB→ODC→ODP). Garis ODP→ONU tetap
     * berasal dari `odps.onus` agar warna status ONU tidak hilang.
     *
     * @param  Collection<int, FtthNode>  $nodes
     * @return list<array<string, mixed>>
     */
    /**
     * Kabel FTTH bergeometri (rute kabel fisik di peta).
     *
     * Kabel boleh berdiri sendiri (tanpa OLT), jadi query tidak dibatasi `whereIn snmp_olt_id`
     * — penyaringan per OLT dilakukan klien seperti node OTB/ODC. Nama OLT diambil dari
     * koleksi yang sudah dimuat (tanpa query tambahan per kabel).
     *
     * @param  Collection<int, SnmpOlt>  $olts
     * @return Collection<int, array<string, mixed>>
     */
    public function cables(Collection $olts): Collection
    {
        $oltNames = $olts->pluck('name', 'id');

        return FtthCable::query()
            ->orderBy('code')
            ->get()
            ->map(fn (FtthCable $cable) => [
                'id' => $cable->id,
                'code' => $cable->code,
                'name' => $cable->name,
                'kind' => $cable->kind,
                'kind_label' => FtthCable::KINDS[$cable->kind] ?? $cable->kind,
                'core_count' => $cable->core_count,
                'fiber_type' => $cable->fiber_type,
                'status' => $cable->status,
                'color' => $cable->color,
                'length_m' => $cable->length_m,
                'slack_percent' => $cable->slack_percent,
                'notes' => $cable->notes,
                'snmp_olt_id' => $cable->snmp_olt_id,
                'olt_name' => $cable->snmp_olt_id !== null ? ($oltNames[$cable->snmp_olt_id] ?? null) : null,
                'from_node_id' => $cable->from_node_id,
                'to_node_id' => $cable->to_node_id,
                'locked' => (bool) $cable->locked,
                // GeoJSON LineString [[lng, lat], …] — klien membalik urutannya untuk Leaflet.
                'geometry' => $cable->geometry,
            ])
            ->values();
    }

    /**
     * Titik temu fiber (splice closure / patch / splitter) untuk penanda di peta.
     *
     * Hanya yang punya koordinat — sambungan tanpa titik (mis. dicatat dari halaman Kabel tanpa
     * klik peta) tetap ada di data kabel, tapi tak bisa digambar. Label ringkas dipakai tooltip.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function splices(): Collection
    {
        return FtthSplice::query()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->with(['aCable:id,code', 'bCable:id,code', 'aNode:id,name', 'bNode:id,name', 'record:id,title'])
            ->orderBy('id')
            ->get()
            ->map(function (FtthSplice $splice) {
                $a = $splice->aCable !== null
                    ? $splice->aCable->code.' #'.$splice->a_core_no
                    : ($splice->aNode?->name ?? '—');
                $b = $splice->bCable !== null
                    ? $splice->bCable->code.' #'.$splice->b_core_no
                    : ($splice->bNode?->name ?? '—');

                return [
                    'id' => $splice->id,
                    'kind' => $splice->kind,
                    'kind_label' => $splice->kindLabel(),
                    'point_kind' => $splice->point_kind,
                    'point_kind_label' => $splice->pointKindLabel(),
                    'photo_url' => $this->splicePhotos->url($splice),
                    'latitude' => (float) $splice->latitude,
                    'longitude' => (float) $splice->longitude,
                    'closure_name' => $splice->closure_name,
                    'loss_db' => $splice->loss_db,
                    'notes' => $splice->notes,
                    'a_label' => $a,
                    'b_label' => $b,
                    'a_cable_id' => $splice->a_cable_id,
                    'b_cable_id' => $splice->b_cable_id,
                    // Nomor core dipakai kartu closure untuk menampilkan chip warna serat.
                    'a_core_no' => $splice->a_core_no,
                    'b_core_no' => $splice->b_core_no,
                    'record_id' => $splice->record_id,
                    'record_title' => $splice->record?->title,
                ];
            })
            ->values();
    }

    public function nodeLinks(Collection $nodes): array
    {
        // Tautan ke ODP ikut dikirim supaya garis ODC→ODP bisa digambar; koordinat ODP
        // diambil klien dari payload `odps` (bukan dari `$nodes`).
        return FtthLink::query()
            ->where('status', '!=', 'broken')
            ->get()
            ->map(fn (FtthLink $link) => [
                'id' => $link->id,
                'kind' => $link->kind,
                'from_node_id' => $link->from_node_id,
                'from_port_no' => $link->from_port_no,
                'to_node_id' => $link->to_node_id,
                'to_port_no' => $link->to_port_no,
            ])
            ->values()
            ->all();
    }

    /**
     * Catatan penjaluran FTTH bertitik koordinat untuk ditampilkan di peta.
     *
     * @param  Collection<int, SnmpOlt>  $olts
     * @param  bool  $apiPhotoUrls  true = URL foto API Sanctum, false = rute web session
     * @return Collection<int, array<string, mixed>>
     */
    public function ftthRecords(Collection $olts, bool $apiPhotoUrls = false): Collection
    {
        $meta = $this->oltMeta($olts);
        $oltIds = array_keys($meta);

        return FtthRecord::query()
            ->with(['olt:id,name', 'odp:id,name'])
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where(function ($q) use ($oltIds) {
                $q->whereNull('snmp_olt_id')
                    ->orWhereIn('snmp_olt_id', $oltIds);
            })
            ->latest('id')
            ->get()
            ->map(fn (FtthRecord $r) => [
                'id' => $r->id,
                'author_name' => $r->author_name,
                'title' => $r->title,
                'category' => $r->category,
                'category_label' => $r->category_label,
                'description' => $r->description,
                'latitude' => (float) $r->latitude,
                'longitude' => (float) $r->longitude,
                // Kunci posisi pin di peta (bawaan terkunci, sama seperti pin ONU/ODP).
                'locked' => (bool) $r->locked,
                'address' => $r->address,
                'photo_url' => $this->ftthPhotos->url($r, api: $apiPhotoUrls),
                'snmp_olt_id' => $r->snmp_olt_id,
                'olt_name' => $r->olt?->name,
                'odp_id' => $r->odp_id,
                'odp_name' => $r->odp?->name,
                'created_at' => $r->created_at?->toISOString(),
                'created_at_human' => $r->created_at?->diffForHumans(),
                'created_at_formatted' => $r->created_at?->translatedFormat('d M Y, H:i'),
            ])
            ->values();
    }

    /**
     * ONU lintas-OLT untuk dropdown/pencarian modal "Tambah Pin", dipangkas ke kolom yang
     * benar-benar dipakai (bentuk penuh `OnuInventoryService::collect()` ±22 kolom × 4.500
     * ONU ≈ 2 MB JSON).
     *
     * @param  Collection<int, SnmpOlt>  $olts
     * @return array<int, array<string, mixed>>
     */
    public function onuOptions(Collection $olts): array
    {
        return array_map(
            fn (array $onu) => [
                'olt_id' => $onu['olt_id'],
                'olt_name' => $onu['olt_name'],
                'slot' => $onu['slot'],
                'port' => $onu['port'],
                'onu_id' => $onu['onu_id'],
                'interface' => $onu['interface'],
                'serial_number' => $onu['serial_number'],
                'name' => $onu['name'],
                'customer_name' => $onu['customer_name'],
                'online' => $onu['online'],
                'rx_power_dbm' => $onu['rx_power_dbm'],
                'rx_power_label' => $onu['rx_power_label'],
            ],
            $this->inventory->collect($olts)['onus'],
        );
    }

    /**
     * Titik awal peta dari titik-titik (pin ONU dan/atau ODP) yang terlihat pengguna.
     *
     * Bukan rata-rata koordinat: bila titik tersebar di beberapa wilayah yang berjauhan,
     * rata-ratanya jatuh di tengah-tengah — area yang bukan area kerja siapa pun. Urutannya:
     *  1. satu titik saja → pusatkan ke titik itu (zoom dekat);
     *  2. "wilayah utama" diisi (`services.map`, env MAP_HOME_*) dan ada titik dalam radiusnya
     *     → buka di sana;
     *  3. selain itu → kelompok terpadat (sel grid 0,1° ≈ 11 km dengan titik terbanyak).
     * Tanpa titik sama sekali: wilayah utama bila diisi, kalau tidak tampilan seluruh Indonesia.
     *
     * @param  array<int, array<string, mixed>>  $pins  baris ber-`latitude`/`longitude`
     * @return array{lat: float, lng: float, zoom: int}
     */
    public function defaultCenter(array $pins): array
    {
        $homeLat = config('services.map.home_lat');
        $homeLng = config('services.map.home_lng');
        $home = is_numeric($homeLat) && is_numeric($homeLng)
            ? ['lat' => (float) $homeLat, 'lng' => (float) $homeLng, 'zoom' => (int) config('services.map.home_zoom', 12)]
            : null;
        $radiusKm = (float) config('services.map.home_radius_km', 20);

        $points = [];
        foreach ($pins as $p) {
            if (is_numeric($p['latitude'] ?? null) && is_numeric($p['longitude'] ?? null)) {
                $points[] = [(float) $p['latitude'], (float) $p['longitude']];
            }
        }

        if ($points === []) {
            return $home ?? ['lat' => -2.5, 'lng' => 118.0, 'zoom' => 5];
        }

        if (count($points) === 1) {
            return ['lat' => $points[0][0], 'lng' => $points[0][1], 'zoom' => 15];
        }

        if ($home !== null) {
            foreach ($points as [$lat, $lng]) {
                if ($this->distanceKm($lat, $lng, $home['lat'], $home['lng']) <= $radiusKm) {
                    return $home;
                }
            }
        }

        $cells = [];
        foreach ($points as [$lat, $lng]) {
            $cells[round($lat, 1).','.round($lng, 1)][] = [$lat, $lng];
        }
        uasort($cells, fn (array $a, array $b) => count($b) <=> count($a));
        $densest = reset($cells);

        return [
            'lat' => array_sum(array_column($densest, 0)) / count($densest),
            'lng' => array_sum(array_column($densest, 1)) / count($densest),
            'zoom' => 13,
        ];
    }

    /** Jarak dua koordinat (km) — pendekatan equirectangular, cukup untuk skala kabupaten. */
    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $x = deg2rad($lng2 - $lng1) * cos(deg2rad(($lat1 + $lat2) / 2));
        $y = deg2rad($lat2 - $lat1);

        return sqrt($x * $x + $y * $y) * 6371;
    }

    /**
     * @param  array<int, array<string, mixed>>  $oltMeta
     * @return array<string, mixed>
     */
    private function serializePin(OnuMapPin $pin, array $oltMeta): array
    {
        $meta = $oltMeta[$pin->snmp_olt_id] ?? null;
        $olt = $meta['olt'] ?? null;
        $live = $olt ? $this->inventory->findOne($olt, $pin->slot, $pin->port, $pin->onu_id) : null;

        $liveName = $live['customer_name'] ?? null;
        $interface = $live['interface'] ?? SmartOltSupport::onuInterfaceId(
            $pin->slot,
            $pin->port,
            $pin->onu_id,
            $olt ? SmartOltSupport::isC600($olt) : false,
        );

        return [
            'id' => $pin->id,
            'snmp_olt_id' => $pin->snmp_olt_id,
            'olt_name' => $olt?->name,
            'olt_cdata' => $meta['is_cdata'] ?? false,
            // Nama rute halaman ONU per port (per family) untuk link "buka di Port ONUs".
            'port_route' => $meta['port_route'] ?? 'smartolt.port-onus',
            // Pin ONU di port EPON ZTE: kapabilitas diturunkan per port (tanpa detail ONU dsb.).
            'capabilities' => $olt !== null && ZteEpon::isEponPort($olt, (int) $pin->slot, (int) $pin->port)
                ? ZteEpon::portCapabilities($meta['capabilities'] ?? [])
                : ($meta['capabilities'] ?? []),
            'slot' => $pin->slot,
            'port' => $pin->port,
            'onu_id' => $pin->onu_id,
            'if_index' => $live['if_index'] ?? null,
            'interface' => $interface,
            'serial_number' => $pin->serial_number ?? ($live['serial_number'] ?? null),
            'latitude' => (float) $pin->latitude,
            'longitude' => (float) $pin->longitude,
            'locked' => (bool) $pin->locked,
            // Nama tampil: override pin → nama ONU live.
            'customer_name' => $pin->customer_name ?: $liveName,
            'customer_name_override' => $pin->customer_name,
            'onu_name' => $liveName,
            'address' => $pin->address,
            'phone' => $pin->phone,
            'notes' => $pin->notes,
            'rx_power_dbm' => $live['rx_power_dbm'] ?? null,
            'rx_power_label' => $live['rx_power_label'] ?? null,
            'online' => (bool) ($live['online'] ?? false),
            // Sebab ONU turun apa adanya dari snapshot (LOS / DyingGasp / OffLine +
            // last-down-cause) — dipakai kartu detail pin untuk membedakan fiber
            // putus dari listrik pelanggan padam. Warna marker tetap hijau/merah.
            'phase_state' => $live['phase_state'] ?? null,
            'last_down_cause' => $live['last_down_cause'] ?? null,
            'admin_state' => $live['admin_state'] ?? null,
            'has_live' => $live !== null,
        ];
    }
}
