<?php

namespace App\Services\Ftth;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthSplice;
use App\Models\OnuMapPin;
use App\Models\OnuOdpLink;
use App\Models\SnmpOlt;
use App\Support\FiberColors;
use App\Support\SmartOltSupport;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Kabel FTTH bergeometri: normalisasi rute, hitung panjang, dan simpan.
 *
 * Geometri disimpan sebagai GeoJSON LineString `[[lng, lat], …]` — urutan kolom mengikuti
 * GeoJSON (bujur dulu), BUKAN urutan `latitude, longitude` milik node. Kesalahan urutan di sini
 * tidak memunculkan error: kabelnya hanya muncul di Samudra Hindia. Karena itu normalisasi
 * memeriksa rentang koordinat dan membuang titik kembar berurutan.
 *
 * Panjang dihitung haversine antar titik + toleransi slack (susut/tekukan) yang diisi operator.
 * Nilainya disimpan di `length_m` supaya peta dan ekspor tak perlu menghitung ulang, dan
 * dihitung ulang setiap rute berubah.
 */
class FtthCableService
{
    /** Batas titik per kabel — cukup untuk rute ratusan meter sampai puluhan kilometer. */
    public const MAX_POINTS = 2000;

    /**
     * Status penanda core manual. `free` = penanda dihapus; `used` = dipakai/aktif;
     * `reserved` = dibooking untuk pemasangan berikutnya.
     */
    public const CORE_STATUSES = ['used', 'reserved'];

    /** Radius bumi (m). */
    private const EARTH_RADIUS_M = 6371008.8;

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?int $userId = null): FtthCable
    {
        $attributes = $this->attributes($data);
        $attributes['created_by'] = $userId;

        if (array_key_exists('geometry', $data) && $data['geometry'] !== null) {
            $attributes['geometry'] = $this->normalizeGeometry($data['geometry']);
            $attributes['length_m'] = $this->lengthMeters($attributes['geometry'], $attributes['slack_percent'] ?? null);
        }

        return FtthCable::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(FtthCable $cable, array $data): FtthCable
    {
        $attributes = $this->attributes($data, $cable);

        $geometryChanged = array_key_exists('geometry', $data);
        if ($geometryChanged) {
            $attributes['geometry'] = $data['geometry'] === null
                ? null
                : $this->normalizeGeometry($data['geometry']);
        }

        // Panjang dihitung ulang bila rute ATAU slack berubah.
        if ($attributes['geometry'] ?? null) {
            if ($geometryChanged || array_key_exists('slack_percent', $data)) {
                $attributes['length_m'] = $this->lengthMeters(
                    $attributes['geometry'],
                    $attributes['slack_percent'] ?? $cable->slack_percent,
                );
            }
        } elseif ($geometryChanged) {
            $attributes['length_m'] = null;
        }

        $cable->fill($attributes)->save();

        return $cable;
    }

    /**
     * Hapus kabel. Tautan logis TIDAK ikut dihapus — kolom `ftth_links.cable_id` dikosongkan
     * supaya catatan topologi tetap ada walau kabel fisiknya dicabut dari peta.
     */
    public function delete(FtthCable $cable): void
    {
        DB::transaction(function () use ($cable) {
            FtthLink::query()->where('cable_id', $cable->id)->update(['cable_id' => null]);
            $cable->delete();
        });
    }

    /**
     * Normalisasi input rute menjadi `[[lng, lat], …]`.
     *
     * Menerima dua bentuk dari klien/ekspor KML:
     *  - `[{lat, lng}, …]` (bentuk Leaflet di peta),
     *  - `[[lng, lat], …]` (GeoJSON, termasuk hasil impor `LineString`).
     *
     * @return list<array{0: float, 1: float}>
     *
     * @throws InvalidArgumentException
     */
    public function normalizeGeometry(mixed $input): array
    {
        if (! is_array($input)) {
            throw new InvalidArgumentException('geometry_invalid');
        }

        $points = [];
        foreach ($input as $point) {
            if (is_array($point) && array_key_exists('lat', $point)) {
                $lat = $point['lat'] ?? null;
                $lng = $point['lng'] ?? $point['lon'] ?? null;
            } elseif (is_array($point) && array_key_exists('latitude', $point)) {
                $lat = $point['latitude'] ?? null;
                $lng = $point['longitude'] ?? null;
            } elseif (is_array($point) && count($point) >= 2) {
                // GeoJSON: [lng, lat]
                $lng = $point[0] ?? null;
                $lat = $point[1] ?? null;
            } else {
                throw new InvalidArgumentException('geometry_invalid');
            }

            if (! is_numeric($lat) || ! is_numeric($lng)) {
                throw new InvalidArgumentException('geometry_invalid');
            }

            $lat = (float) $lat;
            $lng = (float) $lng;

            if ($lat < -85 || $lat > 85 || $lng < -180 || $lng > 180) {
                throw new InvalidArgumentException('geometry_invalid');
            }

            // Titik kembar berurutan hanya menambah ukuran tanpa mengubah rute.
            $last = $points === [] ? null : $points[count($points) - 1];
            if ($last !== null && abs($last[0] - $lng) < 1e-9 && abs($last[1] - $lat) < 1e-9) {
                continue;
            }

            $points[] = [round($lng, 7), round($lat, 7)];

            if (count($points) > self::MAX_POINTS) {
                throw new InvalidArgumentException('geometry_too_long');
            }
        }

        if (count($points) < 2) {
            throw new InvalidArgumentException('geometry_too_short');
        }

        return $points;
    }

    /**
     * Panjang rute (meter) + toleransi slack dalam persen.
     *
     * @param  list<array{0: float, 1: float}>  $geometry  [[lng, lat], …]
     */
    public function lengthMeters(array $geometry, float|int|string|null $slackPercent = null): float
    {
        $total = 0.0;
        for ($i = 1; $i < count($geometry); $i++) {
            $total += $this->segmentMeters($geometry[$i - 1], $geometry[$i]);
        }

        $slack = is_numeric($slackPercent) ? (float) $slackPercent : 0.0;
        $slack = max(0.0, min(50.0, $slack));

        return round($total * (1 + $slack / 100), 1);
    }

    /**
     * @param  array{0: float, 1: float}  $a  [lng, lat]
     * @param  array{0: float, 1: float}  $b  [lng, lat]
     */
    private function segmentMeters(array $a, array $b): float
    {
        $lat1 = deg2rad($a[1]);
        $lat2 = deg2rad($b[1]);
        $dLat = $lat2 - $lat1;
        $dLng = deg2rad($b[0] - $a[0]);

        $h = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h)));
    }

    /**
     * Isi core kabel: core ke-berapa dipakai, oleh siapa, dan warnanya.
     *
     * Dua sumber digabung:
     *  - **topologi** — `ftth_links.cable_id` + `core_no` (core benar-benar tersambung), dan
     *  - **penanda manual** — `core_marks` (booking/dipakai di lapangan sebelum tautannya dicatat).
     *
     * Topologi menang bila keduanya ada, karena itu bukti sambungan nyata. Warna mengikuti kode
     * serat standar TIA-598 ({@see FiberColors}) supaya cocok dengan kabel fisik di lapangan.
     *
     * @return list<array{core: int, color: string, color_key: string, status: string, source: string|null, label: string|null, link_id: int|null, to_node: string|null, kind: string|null}>
     */
    public function cores(FtthCable $cable): array
    {
        $capacity = (int) ($cable->core_count ?: 0);
        if ($capacity <= 0) {
            return [];
        }

        $links = FtthLink::query()
            ->where('cable_id', $cable->id)
            ->whereNotNull('core_no')
            ->with('toNode:id,name,type')
            ->get()
            ->keyBy('core_no');

        $marks = is_array($cable->core_marks) ? $cable->core_marks : [];

        // Titik temu per core (splice closure / patch). Satu core bisa punya sampai dua
        // sambungan (dua ujung fiber), jadi dikelompokkan per nomor core.
        $splices = FtthSplice::query()
            ->where(fn ($query) => $query->where('a_cable_id', $cable->id)->orWhere('b_cable_id', $cable->id))
            ->with(['aCable:id,code', 'bCable:id,code', 'aNode:id,name,type', 'bNode:id,name,type'])
            ->get()
            ->groupBy(fn (FtthSplice $splice) => (int) ((int) $splice->a_cable_id === (int) $cable->id ? $splice->a_core_no : $splice->b_core_no));

        $rows = [];
        for ($core = 1; $core <= $capacity; $core++) {
            $link = $links->get($core);
            $mark = $marks[(string) $core] ?? $marks[$core] ?? null;
            $markStatus = is_array($mark) ? (string) ($mark['status'] ?? '') : '';
            if (! in_array($markStatus, self::CORE_STATUSES, true)) {
                $markStatus = '';
            }

            $status = $link !== null ? 'used' : ($markStatus !== '' ? $markStatus : 'free');
            $color = FiberColors::forCore($core);
            $coreSplices = $splices->get($core, collect());

            $rows[] = [
                'core' => $core,
                'color' => $color['hex'],
                'color_key' => $color['key'],
                'status' => $status,
                'source' => $link !== null ? 'link' : ($markStatus !== '' ? 'manual' : ($coreSplices->isNotEmpty() ? 'splice' : null)),
                'label' => $link !== null
                    ? $link->toNode?->name
                    : (is_array($mark) ? ($mark['label'] ?? null) : null),
                'link_id' => $link?->id,
                'to_node' => $link?->toNode?->name,
                'kind' => $link?->kind,
                // Pelanggan yang ditautkan langsung ke core ini (drop cable), bila ada.
                'onu' => $this->onuBrief(is_array($mark) ? ($mark['onu'] ?? null) : null),
                // Sambungan di core ini (biasanya 1; maksimal 2 = dua ujung fiber).
                'splices' => $coreSplices->map(fn (FtthSplice $splice) => $this->spliceBrief($splice, $cable))->values()->all(),
            ];
        }

        return $rows;
    }

    /**
     * Validasi & rapikan identitas ONU yang ditautkan ke sebuah core.
     *
     * OLT dicari lewat model (membawa `PartnerOltScope`) sehingga ONU dari OLT di luar cakupan
     * pengguna tidak bisa ditautkan — sama seperti rute tulis lain di app ini.
     *
     * @param  array<string, mixed>|null  $onu
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException
     */
    private function normalizeOnu(?array $onu): ?array
    {
        if ($onu === null || $onu === []) {
            return null;
        }

        $oltId = (int) ($onu['snmp_olt_id'] ?? 0);
        $slot = (int) ($onu['slot'] ?? 0);
        $port = (int) ($onu['port'] ?? 0);
        $onuId = (int) ($onu['onu_id'] ?? 0);

        if ($oltId <= 0 || $slot < 0 || $port < 0 || $onuId <= 0) {
            throw new InvalidArgumentException('core_onu_invalid');
        }

        // findOrFail kena PartnerOltScope → OLT milik partner lain ditolak.
        SnmpOlt::query()->findOrFail($oltId);

        return array_filter([
            'snmp_olt_id' => $oltId,
            'slot' => $slot,
            'port' => $port,
            'onu_id' => $onuId,
            'serial_number' => isset($onu['serial_number']) && trim((string) $onu['serial_number']) !== ''
                ? mb_substr(strtoupper(trim((string) $onu['serial_number'])), 0, 64)
                : null,
            'customer_name' => isset($onu['customer_name']) && trim((string) $onu['customer_name']) !== ''
                ? mb_substr(trim((string) $onu['customer_name']), 0, 120)
                : null,
            'interface' => isset($onu['interface']) && trim((string) $onu['interface']) !== ''
                ? mb_substr(trim((string) $onu['interface']), 0, 64)
                : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * Bentuk ringkas ONU untuk ditampilkan di kisi core.
     *
     * @param  mixed  $onu
     * @return array<string, mixed>|null
     */
    private function onuBrief($onu): ?array
    {
        if (! is_array($onu) || empty($onu['snmp_olt_id'])) {
            return null;
        }

        return [
            'snmp_olt_id' => (int) $onu['snmp_olt_id'],
            'slot' => (int) ($onu['slot'] ?? 0),
            'port' => (int) ($onu['port'] ?? 0),
            'onu_id' => (int) ($onu['onu_id'] ?? 0),
            'serial_number' => $onu['serial_number'] ?? null,
            'customer_name' => $onu['customer_name'] ?? null,
            'interface' => $onu['interface'] ?? null,
            'label' => $onu['customer_name'] ?? $onu['interface'] ?? ('ONU #'.($onu['onu_id'] ?? '?')),
        ];
    }

    /**
     * Kandidat pelanggan untuk ditautkan ke sebuah core.
     *
     * Dua sumber, keduanya murah (tabel berindeks — bukan snapshot OLT):
     *  1. ONU yang sudah dikaitkan ke ODP di ujung hilir kabel ini (`onu_odp_links`), dan
     *  2. pin peta yang cocok dengan kata kunci (nama/serial/interface), sebagai cadangan bila
     *     pelanggannya belum dikaitkan ke ODP.
     *
     * @return list<array<string, mixed>>
     */
    public function customerOptions(FtthCable $cable, string $query = '', int $limit = 20): array
    {
        $cable->loadMissing(['fromNode:id,name,type', 'toNode:id,name,type']);

        $odpIds = collect([$cable->fromNode, $cable->toNode])
            ->filter(fn ($node) => $node !== null && $node->type === FtthNode::TYPE_ODP)
            ->pluck('id')
            ->all();

        $odpNames = collect([$cable->fromNode, $cable->toNode])
            ->filter(fn ($node) => $node !== null && $node->type === FtthNode::TYPE_ODP)
            ->pluck('name', 'id')
            ->all();

        $term = mb_strtolower(trim($query));
        $rows = [];

        if ($odpIds !== []) {
            foreach (OnuOdpLink::query()->whereIn('odp_id', $odpIds)->orderBy('onu_id')->get() as $link) {
                $rows[$this->onuKey((int) $link->snmp_olt_id, (int) $link->slot, (int) $link->port, (int) $link->onu_id)] = [
                    'snmp_olt_id' => (int) $link->snmp_olt_id,
                    'slot' => (int) $link->slot,
                    'port' => (int) $link->port,
                    'onu_id' => (int) $link->onu_id,
                    'serial_number' => $link->serial_number,
                    'customer_name' => null,
                    'interface' => SmartOltSupport::onuInterfaceId((int) $link->slot, (int) $link->port, (int) $link->onu_id),
                    'source' => 'odp',
                    'odp_name' => $odpNames[$link->odp_id] ?? null,
                ];
            }
        }

        // Cadangan: pin peta (tabel kecil, sudah membawa nama pelanggan).
        $pins = OnuMapPin::query()
            ->when($term !== '', fn ($builder) => $builder->where(function ($inner) use ($term) {
                $inner->whereRaw('lower(customer_name) like ?', ['%'.$term.'%'])
                    ->orWhereRaw('lower(serial_number) like ?', ['%'.$term.'%'])
                    ->orWhereRaw('lower(address) like ?', ['%'.$term.'%']);
            }))
            ->orderBy('customer_name')
            ->limit(60)
            ->get();

        foreach ($pins as $pin) {
            $key = $this->onuKey((int) $pin->snmp_olt_id, (int) $pin->slot, (int) $pin->port, (int) $pin->onu_id);
            $existing = $rows[$key] ?? null;

            $rows[$key] = [
                'snmp_olt_id' => (int) $pin->snmp_olt_id,
                'slot' => (int) $pin->slot,
                'port' => (int) $pin->port,
                'onu_id' => (int) $pin->onu_id,
                'serial_number' => $pin->serial_number ?? ($existing['serial_number'] ?? null),
                'customer_name' => $pin->customer_name ?? ($existing['customer_name'] ?? null),
                'interface' => $existing['interface'] ?? SmartOltSupport::onuInterfaceId((int) $pin->slot, (int) $pin->port, (int) $pin->onu_id),
                'source' => $existing['source'] ?? 'pin',
                'odp_name' => $existing['odp_name'] ?? null,
            ];
        }

        // Saringan kata kunci juga berlaku untuk hasil ODP (agar daftar ODP 64 ONU tetap terbaca).
        $rows = array_values(array_filter($rows, function (array $row) use ($term) {
            if ($term === '') {
                return true;
            }

            return str_contains(mb_strtolower((string) ($row['customer_name'] ?? '')), $term)
                || str_contains(mb_strtolower((string) ($row['serial_number'] ?? '')), $term)
                || str_contains(mb_strtolower((string) ($row['interface'] ?? '')), $term)
                || str_contains(mb_strtolower((string) ($row['odp_name'] ?? '')), $term);
        }));

        usort($rows, fn (array $a, array $b) => strcmp(
            mb_strtolower((string) ($a['customer_name'] ?? $a['interface'] ?? '')),
            mb_strtolower((string) ($b['customer_name'] ?? $b['interface'] ?? '')),
        ));

        return array_map(function (array $row) {
            $row['label'] = $row['customer_name'] ?: ($row['interface'] ?: ('ONU #'.$row['onu_id']));

            return $row;
        }, array_slice($rows, 0, $limit));
    }

    private function onuKey(int $oltId, int $slot, int $port, int $onuId): string
    {
        return $oltId.'/'.$slot.'/'.$port.'/'.$onuId;
    }

    /**
     * Ringkasan satu sambungan dari sudut pandang `$cable` (ujung lainnya).
     *
     * @return array<string, mixed>
     */
    private function spliceBrief(FtthSplice $splice, FtthCable $cable): array
    {
        $ownIsA = (int) $splice->a_cable_id === (int) $cable->id;
        $otherCable = $ownIsA ? $splice->bCable : $splice->aCable;
        $otherCore = $ownIsA ? $splice->b_core_no : $splice->a_core_no;
        $otherNode = $ownIsA ? $splice->bNode : $splice->aNode;

        return [
            'id' => $splice->id,
            'kind' => $splice->kind,
            'closure_name' => $splice->closure_name,
            'loss_db' => $splice->loss_db,
            'record_id' => $splice->record_id,
            'target' => $otherCable !== null
                ? [
                    'type' => 'cable',
                    'id' => $otherCable->id,
                    'code' => $otherCable->code,
                    'core' => $otherCore,
                    'color' => $otherCore !== null ? FiberColors::hexForCore((int) $otherCore) : null,
                    'color_key' => $otherCore !== null ? FiberColors::forCore((int) $otherCore)['key'] : null,
                ]
                : [
                    'type' => 'node',
                    'id' => $otherNode?->id,
                    'name' => $otherNode?->name,
                    'node_type' => $otherNode?->type,
                    'port' => $ownIsA ? $splice->b_node_port_no : $splice->a_node_port_no,
                ],
        ];
    }

    /**
     * Tandai satu core secara manual (dipakai / dibooking / kosongkan).
     *
     * `status = null|''` menghapus penanda. Penanda pada core yang sudah tersambung lewat
     * topologi ditolak — sambungan nyata hanya boleh dilepas dari sisi topologi, bukan dari
     * penanda manual (kalau tidak, peta dan daftar core bisa saling bertentangan).
     *
     * @return list<array<string, mixed>> isi core terbaru
     *
     * @throws InvalidArgumentException
     */
    /**
     * @param  array{snmp_olt_id: int, slot: int, port: int, onu_id: int, serial_number?: string|null, customer_name?: string|null, interface?: string|null}|null  $onu
     * @param  bool  $touchOnu  true = nilai `$onu` ditulis (null menghapus tautan pelanggan)
     */
    public function markCore(
        FtthCable $cable,
        int $core,
        ?string $status,
        ?string $label = null,
        ?array $onu = null,
        bool $touchOnu = false,
    ): array {
        $capacity = (int) ($cable->core_count ?: 0);
        if ($core < 1 || ($capacity > 0 && $core > $capacity)) {
            throw new InvalidArgumentException('core_out_of_range');
        }

        $connected = FtthLink::query()
            ->where('cable_id', $cable->id)
            ->where('core_no', $core)
            ->exists();
        if ($connected) {
            throw new InvalidArgumentException('core_connected');
        }

        $marks = is_array($cable->core_marks) ? $cable->core_marks : [];
        $status = $status === null ? '' : strtolower(trim($status));

        if ($status === '' || $status === 'free') {
            // Mengosongkan core = melepas penanda sekaligus tautan pelanggannya.
            unset($marks[(string) $core], $marks[$core]);
        } else {
            if (! in_array($status, self::CORE_STATUSES, true)) {
                throw new InvalidArgumentException('core_status_invalid');
            }

            $existing = $marks[(string) $core] ?? $marks[$core] ?? null;
            $existingOnu = is_array($existing) ? ($existing['onu'] ?? null) : null;
            $resolvedOnu = $touchOnu ? $this->normalizeOnu($onu) : $existingOnu;

            // Menautkan pelanggan berarti core-nya terpakai — jangan biarkan status "booking"
            // dengan pelanggan sudah terpasang (membingungkan saat audit core).
            if ($resolvedOnu !== null && $status === 'reserved') {
                $status = 'used';
            }

            $marks[(string) $core] = array_filter([
                'status' => $status,
                'label' => $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : null,
                'onu' => $resolvedOnu,
            ], fn ($value) => $value !== null);
        }

        $cable->forceFill(['core_marks' => $marks === [] ? null : $marks])->save();

        return $this->cores($cable);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?FtthCable $cable = null): array
    {
        $keys = [
            'snmp_olt_id', 'owner_user_id', 'is_demo', 'code', 'name', 'kind', 'core_count',
            'fiber_type', 'from_node_id', 'to_node_id', 'slack_percent', 'status', 'color',
            'locked', 'notes',
        ];

        $attributes = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key];
                $attributes[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        // String kosong disimpan NULL supaya unik kode & filter konsisten.
        foreach (['name', 'fiber_type', 'color', 'notes'] as $nullable) {
            if (array_key_exists($nullable, $attributes) && $attributes[$nullable] === '') {
                $attributes[$nullable] = null;
            }
        }

        if (array_key_exists('kind', $attributes) && ! array_key_exists($attributes['kind'], FtthCable::KINDS)) {
            $attributes['kind'] = 'distribution';
        }

        // Kabel yang baru dibuat selalu berwarna sesuai jenisnya bila operator tak memilih.
        if ($cable === null && ! isset($attributes['color'])) {
            $attributes['color'] = FtthCable::DEFAULT_COLORS[$attributes['kind'] ?? 'distribution'] ?? null;
        }

        return $attributes;
    }

    /**
     * Pastikan node ujung kabel terlihat pengguna (findOrFail kena PartnerOltScope).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolveNodes(array $data): array
    {
        foreach (['from_node_id', 'to_node_id'] as $key) {
            if (! empty($data[$key])) {
                $data[$key] = FtthNode::query()->findOrFail((int) $data[$key])->id;
            } else {
                $data[$key] = null;
            }
        }

        return $data;
    }
}
