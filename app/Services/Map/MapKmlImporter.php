<?php

namespace App\Services\Map;

use App\Models\FtthCable;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\OnuMapPin;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\Ftth\FtthCableService;
use App\Services\Ftth\FtthNodeService;
use App\Services\OnuInventoryService;
use App\Support\OdpColors;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;

/**
 * Impor KML ke Peta ONU: cocokkan Placemark ke pin ONU / ODP / OTB / ODC / catatan FTTH,
 * lalu (bila tidak dry-run) tulis koordinatnya.
 *
 * Dua jalur pencocokan, sesuai asal berkasnya:
 *  1. **Berkas ekspor NMS** — `ExtendedData` `kv_*` (`kv_pin_id`, `kv_node_id`, `kv_olt_id` +
 *     slot/port/onu, `kv_serial`, `kv_code`) dicocokkan langsung. Ini jalur presisi untuk
 *     round-trip "ekspor → geser pin di Google Earth → impor".
 *  2. **KML buatan sendiri (Google My Maps/Earth)** — hanya nama & koordinat, jadi dicocokkan
 *     ke nama pelanggan pin, nama ONU, serial, atau nama/kode perangkat. Bila satu nama cocok
 *     ke lebih dari satu data, baris ditandai `ambiguous` dan TIDAK ditulis.
 *
 * Semua penulisan lewat satu transaksi; pin hasil impor selalu `locked = true` supaya posisi
 * yang baru masuk tak tergeser tak sengaja. Nama/alamat/telepon pelanggan TIDAK pernah ditimpa —
 * impor hanya memindahkan posisi (dan membuat pin/perangkat baru bila diizinkan).
 */
class MapKmlImporter
{
    private const NS = 'http://www.opengis.net/kml/2.2';

    /** Batas Placemark per berkas — menjaga impor tetap responsif di request HTTP. */
    private const MAX_PLACEMARKS = 5000;

    public function __construct(
        private readonly OnuInventoryService $inventory,
        private readonly FtthNodeService $nodes,
        private readonly FtthCableService $cables,
    ) {}

    /**
     * @param  array{create_pins?: bool, create_nodes?: bool, create_cables?: bool, default_olt_id?: int|null}  $options
     * @return array{summary: array{total: int, update: int, create: int, skip: int}, rows: list<array<string, mixed>>}
     *
     * @throws KmlImportException
     */
    public function run(string $contents, array $options, ?User $user, bool $dryRun): array
    {
        $options = [
            'create_pins' => (bool) ($options['create_pins'] ?? true),
            'create_nodes' => (bool) ($options['create_nodes'] ?? true),
            'create_cables' => (bool) ($options['create_cables'] ?? true),
            'default_olt_id' => isset($options['default_olt_id']) && (int) $options['default_olt_id'] > 0
                ? (int) $options['default_olt_id']
                : null,
            // Pemetaan manual/AI: indeks Placemark → ['type' => …, 'id' => …]. Server tetap
            // memvalidasi bahwa id itu milik OLT/data yang terlihat pengguna (lewat context).
        ];

        $placemarks = $this->parse($contents);
        $context = $this->context();

        [$rows, $work] = $this->plan($placemarks, $options, $context);

        if (! $dryRun) {
            $this->apply($work, $user);
        }

        $summary = ['total' => count($rows), 'update' => 0, 'create' => 0, 'skip' => 0];
        foreach ($rows as $row) {
            $summary[$row['action']]++;
        }

        return ['summary' => $summary, 'rows' => $rows];
    }

    // ------------------------------------------------------------------ parsing

    /**
     * @return list<array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float, points: list<array{0: float, 1: float}>}>
     *
     * @throws KmlImportException
     */
    private function parse(string $contents): array
    {
        $contents = trim($contents);
        if ($contents === '') {
            throw new KmlImportException('empty_file');
        }
        // KML sah tak pernah butuh DOCTYPE; menolaknya menutup jalur XXE / entity expansion.
        if (stripos($contents, '<!DOCTYPE') !== false) {
            throw new KmlImportException('doctype');
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $loaded = $dom->loadXML($contents, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new KmlImportException('invalid_xml');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('kml', self::NS);

        // Sebagian alat menulis KML tanpa namespace default — coba dua-duanya.
        $useNamespace = true;
        $placemarkNodes = $xpath->query('//kml:Placemark');
        if ($placemarkNodes === false || $placemarkNodes->length === 0) {
            $useNamespace = false;
            $placemarkNodes = $xpath->query('//Placemark');
        }

        if ($placemarkNodes === false || $placemarkNodes->length === 0) {
            throw new KmlImportException('no_placemarks');
        }
        if ($placemarkNodes->length > self::MAX_PLACEMARKS) {
            throw new KmlImportException('too_many');
        }

        $prefix = $useNamespace ? 'kml:' : '';
        $placemarks = [];

        foreach ($placemarkNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $points = $this->coordinates($xpath, $node, $prefix);
            $center = $this->centroid($points);

            $placemarks[] = [
                'name' => trim($this->firstText($xpath, $node, $prefix.'name')),
                'data' => $this->extendedData($xpath, $node, $prefix),
                'latitude' => $center[0] ?? null,
                'longitude' => $center[1] ?? null,
                // Rute utuh (untuk LineString kabel); Placemark titik hanya punya 1.
                'points' => $points,
                // Hanya LineString yang dianggap rute kabel — Polygon tetap pin/area.
                'is_line' => $this->hasLineString($xpath, $node, $prefix),
            ];
        }

        return $placemarks;
    }

    /**
     * Placemark memuat `<LineString>` (rute), bukan `<Point>`/`<Polygon>`.
     */
    private function hasLineString(DOMXPath $xpath, DOMElement $placemark, string $prefix): bool
    {
        $nodes = $xpath->query('.//'.$prefix.'LineString', $placemark);

        return $nodes !== false && $nodes->length > 0;
    }

    /**
     * @return list<array{0: float, 1: float}>
     */
    private function coordinates(DOMXPath $xpath, DOMElement $placemark, string $prefix): array
    {
        $points = [];
        $nodes = $xpath->query('.//'.$prefix.'coordinates', $placemark);
        if ($nodes === false) {
            return $points;
        }

        foreach ($nodes as $node) {
            foreach (preg_split('/\s+/', trim($node->textContent)) ?: [] as $triplet) {
                $parts = explode(',', $triplet);
                if (count($parts) < 2 || ! is_numeric($parts[0]) || ! is_numeric($parts[1])) {
                    continue;
                }
                // KML = lon,lat[,alt].
                $points[] = [(float) $parts[1], (float) $parts[0]];
            }
        }

        return $points;
    }

    /**
     * Titik wakil sebuah Placemark: Point apa adanya, Polygon/LineString memakai rata-rata
     * verteksnya (cukup untuk memindahkan pin ke "tengah" area).
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return array{0: float, 1: float}|null
     */
    private function centroid(array $points): ?array
    {
        if ($points === []) {
            return null;
        }

        $lat = array_sum(array_column($points, 0)) / count($points);
        $lng = array_sum(array_column($points, 1)) / count($points);

        return [$lat, $lng];
    }

    /**
     * @return array<string, string>
     */
    private function extendedData(DOMXPath $xpath, DOMElement $placemark, string $prefix): array
    {
        $data = [];
        $nodes = $xpath->query('.//'.$prefix.'ExtendedData/'.$prefix.'Data', $placemark);
        if ($nodes === false) {
            return $data;
        }

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $key = trim($node->getAttribute('name'));
            if ($key === '') {
                continue;
            }
            $data[$key] = trim($this->firstText($xpath, $node, $prefix.'value'));
        }

        return $data;
    }

    private function firstText(DOMXPath $xpath, DOMElement $parent, string $path): string
    {
        $nodes = $xpath->query($path, $parent);
        if ($nodes === false || $nodes->length === 0) {
            return '';
        }

        return (string) $nodes->item(0)?->textContent;
    }

    // ---------------------------------------------------------------- pencocokan

    /**
     * Indeks pencarian dimuat SEKALI per impor (bukan per Placemark): ONU dari snapshot semua
     * OLT yang terlihat pengguna, pin, perangkat FTTH, dan catatan penjaluran.
     *
     * @return array<string, mixed>
     */
    private function context(): array
    {
        $olts = SnmpOlt::query()->orderBy('name')->get();

        $onusByKey = [];
        $onusBySerial = [];
        $onusByName = [];
        foreach ($this->inventory->collect($olts)['onus'] as $onu) {
            $key = $this->onuKey(
                (int) ($onu['olt_id'] ?? 0),
                (int) ($onu['slot'] ?? 0),
                (int) ($onu['port'] ?? 0),
                (int) ($onu['onu_id'] ?? 0),
            );
            $onusByKey[$key] = $onu;

            $serial = $this->serialKey($onu['serial_number'] ?? null);
            if ($serial !== '') {
                $onusBySerial[$serial][$key] = $onu;
            }
            foreach ([$onu['customer_name'] ?? null, $onu['name'] ?? null] as $label) {
                $name = $this->nameKey($label);
                if ($name !== '') {
                    $onusByName[$name][$key] = $onu;
                }
            }
        }

        $pinById = [];
        $pinByKey = [];
        $pinsBySerial = [];
        $pinsByName = [];
        foreach (OnuMapPin::query()->get() as $pin) {
            $pinById[$pin->id] = $pin;
            $pinByKey[$this->onuKey((int) $pin->snmp_olt_id, (int) $pin->slot, (int) $pin->port, (int) $pin->onu_id)] = $pin;

            $serial = $this->serialKey($pin->serial_number);
            if ($serial !== '') {
                $pinsBySerial[$serial][$pin->id] = $pin;
            }
            $name = $this->nameKey($pin->customer_name);
            if ($name !== '') {
                $pinsByName[$name][$pin->id] = $pin;
            }
        }

        $nodeById = [];
        $nodeByCode = [];
        $nodeByCodeGlobal = [];
        $nodeByName = [];
        $nodeByNameGlobal = [];
        foreach (FtthNode::query()->get() as $node) {
            $nodeById[$node->id] = $node;

            $code = $this->nameKey($node->code);
            if ($code !== '') {
                $nodeByCode[$node->type.'|'.(int) $node->snmp_olt_id.'|'.$code][$node->id] = $node;
                $nodeByCodeGlobal[$node->type.'|'.$code][$node->id] = $node;
            }
            $name = $this->nameKey($node->name);
            if ($name !== '') {
                $nodeByName[$node->type.'|'.(int) $node->snmp_olt_id.'|'.$name][$node->id] = $node;
                $nodeByNameGlobal[$node->type.'|'.$name][$node->id] = $node;
            }
        }

        $cables = FtthCable::query()->get();
        $cableByCode = [];
        $cableByCodeGlobal = [];
        foreach ($cables as $cable) {
            $code = $this->nameKey($cable->code);
            if ($code === '') {
                continue;
            }
            $cableByCode[(int) $cable->snmp_olt_id.'|'.$code][$cable->id] = $cable;
            $cableByCodeGlobal[$code][$cable->id] = $cable;
        }

        return [
            'oltById' => $olts->keyBy('id')->all(),
            'onusByKey' => $onusByKey,
            'onusBySerial' => $onusBySerial,
            'onusByName' => $onusByName,
            'pinById' => $pinById,
            'pinByKey' => $pinByKey,
            'pinsBySerial' => $pinsBySerial,
            'pinsByName' => $pinsByName,
            'nodeById' => $nodeById,
            'nodeByCode' => $nodeByCode,
            'nodeByCodeGlobal' => $nodeByCodeGlobal,
            'nodeByName' => $nodeByName,
            'nodeByNameGlobal' => $nodeByNameGlobal,
            'recordById' => FtthRecord::query()->get()->keyBy('id')->all(),
            'cableById' => $cables->keyBy('id')->all(),
            'cableByCode' => $cableByCode,
            'cableByCodeGlobal' => $cableByCodeGlobal,
        ];
    }

    /**
     * @param  list<array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float}>  $placemarks
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $context
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function plan(array $placemarks, array $options, array $context): array
    {
        $rows = [];
        $work = [];
        $seen = [];

        foreach ($placemarks as $index => $placemark) {
            $result = $this->planOne($placemark, $options, $context, $seen, $index);

            $rows[] = $result['row'];
            if ($result['work'] !== null) {
                $work[] = $result['work'];
            }
        }

        return [$rows, $work];
    }

    /**
     * @param  array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float}  $placemark
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $context
     * @param  array<string, bool>  $seen
     * @return array{row: array<string, mixed>, work: array<string, mixed>|null}
     */
    private function planOne(array $placemark, array $options, array $context, array &$seen, int $index = 0): array
    {
        $type = $this->detectType($placemark);
        $name = $placemark['name'];
        $label = $name !== '' ? $name : ($placemark['data']['kv_name'] ?? '');

        $row = [
            'index' => $index,
            'name' => $label !== '' ? $label : '(tanpa nama)',
            'type' => $type,
            'action' => 'skip',
            'reason' => null,
            'detail' => null,
            'moved' => false,
            'latitude' => $placemark['latitude'],
            'longitude' => $placemark['longitude'],
        ];

        $latitude = $placemark['latitude'];
        $longitude = $placemark['longitude'];

        // Kabel adalah LineString: titik wakilnya (centroid) boleh ada, tapi rutenya yang
        // menentukan. Diperiksa sebelum validasi koordinat titik supaya kabel yang sah tak
        // ditolak hanya karena centroid-nya kebetulan janggal.
        if ($type === 'cable') {
            $result = $this->planCable($placemark, $options, $context);
            $row = [...$row, ...$result['row']];

            $identity = $result['identity'] ?? null;
            if ($identity !== null) {
                if (isset($seen[$identity])) {
                    return $this->row($row, 'duplicate');
                }
                $seen[$identity] = true;
            }

            return ['row' => $row, 'work' => $result['work'] ?? null];
        }

        if ($latitude === null || $longitude === null) {
            return $this->row($row, 'invalid_coordinates');
        }
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return $this->row($row, 'invalid_coordinates');
        }

        $result = match ($type) {
            'onu' => $this->planOnu($placemark, $latitude, $longitude, $options, $context),
            'ftth' => $this->planRecord($placemark, $latitude, $longitude, $context),
            default => $this->planNode($placemark, $type, $latitude, $longitude, $options, $context),
        };

        $row = [...$row, ...$result['row']];

        // Placemark kembar di satu berkas: yang pertama menang, sisanya ditandai duplikat.
        $identity = $result['identity'] ?? null;
        if ($identity !== null) {
            if (isset($seen[$identity])) {
                return $this->row($row, 'duplicate');
            }
            $seen[$identity] = true;
        }

        return ['row' => $row, 'work' => $result['work'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{row: array<string, mixed>, work: null}
     */
    private function row(array $row, string $reason): array
    {
        return ['row' => [...$row, 'action' => 'skip', 'reason' => $reason, 'moved' => false], 'work' => null];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points  pasangan [lat, lng] hasil `coordinates()`
     * @return list<array{0: float, 1: float}>|null GeoJSON [lng, lat]
     */
    private function cableGeometry(array $points): ?array
    {
        $geometry = [];
        foreach ($points as $point) {
            $lat = (float) $point[0];
            $lng = (float) $point[1];
            if ($lat < -85 || $lat > 85 || $lng < -180 || $lng > 180) {
                return null;
            }
            $geometry[] = [round($lng, 7), round($lat, 7)];
        }

        return count($geometry) >= 2 ? $geometry : null;
    }

    /**
     * @param  array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float}  $placemark
     * @return array{row: array<string, mixed>, work: array<string, mixed>|null, identity: ?string}
     */
    private function planOnu(array $placemark, float $latitude, float $longitude, array $options, array $context): array
    {
        $data = $placemark['data'];
        $pin = null;
        $onu = null;
        $identity = null;

        // 1. Pin id langsung (hasil ekspor NMS).
        if (ctype_digit((string) ($data['kv_pin_id'] ?? ''))) {
            $pin = $context['pinById'][(int) $data['kv_pin_id']] ?? null;
        }

        // 2. Kunci ONU komposit (OLT + slot + port + onu_id).
        $oltId = (int) ($data['kv_olt_id'] ?? 0);
        if (! $pin && $oltId > 0 && isset($context['oltById'][$oltId])) {
            $key = $this->onuKey($oltId, (int) ($data['kv_slot'] ?? 0), (int) ($data['kv_port'] ?? 0), (int) ($data['kv_onu_id'] ?? 0));
            $pin = $context['pinByKey'][$key] ?? null;
            $onu = $context['onusByKey'][$key] ?? null;
        }

        // 3. Serial number (identitas paling kuat setelah kunci posisi).
        $serial = $this->serialKey($data['kv_serial'] ?? null);
        if (! $pin && ! $onu && $serial !== '') {
            $onuHits = $context['onusBySerial'][$serial] ?? [];
            if (count($onuHits) > 1) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            $onu = reset($onuHits) ?: null;

            $pinHits = $context['pinsBySerial'][$serial] ?? [];
            if (count($pinHits) > 1) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            $pin = reset($pinHits) ?: null;
        }

        // 4. Nama (KML buatan sendiri: nama pelanggan / nama ONU / serial).
        $lookup = $this->nameKey($placemark['name']);
        if (! $pin && ! $onu && $lookup !== '') {
            $pinHits = $context['pinsByName'][$lookup] ?? [];
            if (count($pinHits) > 1) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            $pin = reset($pinHits) ?: null;

            $onuHits = $context['onusByName'][$lookup] ?? [];
            if (count($onuHits) > 1 && $pin === null) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            if ($onu === null) {
                $onu = reset($onuHits) ?: null;
            }
        }

        // Nama placemark yang justru berisi serial juga diterima.
        if (! $pin && ! $onu && $lookup !== '') {
            $serialHits = $context['onusBySerial'][strtoupper($lookup)] ?? [];
            if (count($serialHits) === 1) {
                $onu = reset($serialHits) ?: null;
            }
        }

        if ($pin !== null) {
            $identity = 'pin|'.$pin->id;
            $moved = abs((float) $pin->latitude - $latitude) > 1e-7 || abs((float) $pin->longitude - $longitude) > 1e-7;

            return [
                'row' => [
                    'action' => 'update',
                    'detail' => $this->onuDetail((int) $pin->snmp_olt_id, (int) $pin->slot, (int) $pin->port, (int) $pin->onu_id),
                    'moved' => $moved,
                ],
                'work' => $moved
                    ? ['op' => 'pin_update', 'pin_id' => $pin->id, 'latitude' => $latitude, 'longitude' => $longitude]
                    : null,
                'identity' => $identity,
            ];
        }

        if ($onu !== null) {
            if (! $options['create_pins']) {
                return ['row' => ['action' => 'skip', 'reason' => 'create_disabled'], 'work' => null, 'identity' => null];
            }

            $oltId = (int) ($onu['olt_id'] ?? 0);
            $slot = (int) ($onu['slot'] ?? 0);
            $port = (int) ($onu['port'] ?? 0);
            $onuId = (int) ($onu['onu_id'] ?? 0);
            $identity = 'pin|'.$this->onuKey($oltId, $slot, $port, $onuId);

            return [
                'row' => [
                    'action' => 'create',
                    'detail' => $this->onuDetail($oltId, $slot, $port, $onuId),
                    'moved' => true,
                ],
                'work' => [
                    'op' => 'pin_create',
                    'keys' => ['snmp_olt_id' => $oltId, 'slot' => $slot, 'port' => $port, 'onu_id' => $onuId],
                    'values' => [
                        'serial_number' => $onu['serial_number'] ?? null,
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'locked' => true,
                    ],
                ],
                'identity' => $identity,
            ];
        }

        return ['row' => ['action' => 'skip', 'reason' => 'not_found'], 'work' => null, 'identity' => null];
    }

    /**
     * @param  array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float}  $placemark
     * @return array{row: array<string, mixed>, work: array<string, mixed>|null, identity: ?string}
     */
    private function planNode(array $placemark, string $type, float $latitude, float $longitude, array $options, array $context): array
    {
        $data = $placemark['data'];
        $node = null;

        if (ctype_digit((string) ($data['kv_node_id'] ?? ''))) {
            $node = $context['nodeById'][(int) $data['kv_node_id']] ?? null;
            // Id node dari berkas lain bisa saja sudah terpakai tipe berbeda — jangan dipaksa.
            if ($node !== null && $node->type !== $type) {
                $node = null;
            }
        }

        $oltId = (int) ($data['kv_olt_id'] ?? 0) ?: null;
        $code = trim((string) ($data['kv_code'] ?? ''));
        $name = trim($placemark['name'] !== '' ? $placemark['name'] : (string) ($data['kv_name'] ?? ''));

        if ($node === null && $code !== '') {
            $hits = $oltId !== null
                ? ($context['nodeByCode'][$type.'|'.$oltId.'|'.$this->nameKey($code)] ?? [])
                : ($context['nodeByCodeGlobal'][$type.'|'.$this->nameKey($code)] ?? []);
            if (count($hits) > 1) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            $node = reset($hits) ?: null;
        }

        if ($node === null && $name !== '') {
            $hits = $oltId !== null
                ? ($context['nodeByName'][$type.'|'.$oltId.'|'.$this->nameKey($name)] ?? [])
                : ($context['nodeByNameGlobal'][$type.'|'.$this->nameKey($name)] ?? []);
            if (count($hits) > 1) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            $node = reset($hits) ?: null;
        }

        if ($node !== null) {
            $identity = 'node|'.$node->id;
            $moved = abs((float) $node->latitude - $latitude) > 1e-7 || abs((float) $node->longitude - $longitude) > 1e-7;

            return [
                'row' => [
                    'action' => 'update',
                    'detail' => $node->name,
                    'moved' => $moved,
                ],
                'work' => $moved
                    ? ['op' => 'node_update', 'node_id' => $node->id, 'latitude' => $latitude, 'longitude' => $longitude]
                    : null,
                'identity' => $identity,
            ];
        }

        if (! $options['create_nodes']) {
            return ['row' => ['action' => 'skip', 'reason' => 'create_disabled'], 'work' => null, 'identity' => null];
        }
        if ($name === '') {
            return ['row' => ['action' => 'skip', 'reason' => 'no_name'], 'work' => null, 'identity' => null];
        }

        // OLT tujuan: dari ExtendedData, lalu OLT bawaan yang dipilih di modal impor.
        $olt = $oltId !== null ? ($context['oltById'][$oltId] ?? null) : null;
        if ($oltId !== null && $olt === null) {
            return ['row' => ['action' => 'skip', 'reason' => 'no_olt'], 'work' => null, 'identity' => null];
        }
        if ($olt === null && $options['default_olt_id'] !== null) {
            $olt = $context['oltById'][$options['default_olt_id']] ?? null;
        }
        if ($type !== FtthNode::TYPE_OTB && $olt === null) {
            return ['row' => ['action' => 'skip', 'reason' => 'no_olt'], 'work' => null, 'identity' => null];
        }

        $slot = (int) ($data['kv_slot'] ?? 0);
        $port = (int) ($data['kv_port'] ?? 0);

        $nodeData = [
            'snmp_olt_id' => $olt?->id,
            'name' => $name,
            'code' => $code !== '' ? $code : null,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'status' => 'active',
            'upstream_kind' => 'none',
            'notes' => ($data['kv_notes'] ?? '') !== '' ? $data['kv_notes'] : null,
        ];

        if ($type !== FtthNode::TYPE_OTB && $slot > 0 && $port > 0) {
            $nodeData['slot'] = $slot;
            $nodeData['port'] = $port;
            $nodeData['upstream_kind'] = 'olt_pon';
        }
        if ($type !== FtthNode::TYPE_ODP) {
            // OTB/ODC wajib punya kapasitas port (FtthNodeController::validated menolak 0).
            $nodeData['port_count'] = max(1, (int) ($data['kv_ports'] ?? 0) ?: 8);
        }
        $color = OdpColors::normalize($data['kv_color'] ?? null);
        if ($color !== null) {
            $nodeData['color'] = $color;
        }

        return [
            'row' => [
                'action' => 'create',
                'detail' => strtoupper($type).($olt !== null ? ' · '.$olt->name : ''),
                'moved' => true,
            ],
            'work' => ['op' => 'node_create', 'type' => $type, 'data' => $nodeData],
            'identity' => 'node|'.$type.'|'.($olt?->id ?? 'null').'|'.$this->nameKey($name),
        ];
    }

    /**
     * Kabel fisik (LineString). Dicocokkan lewat `kv_cable_id` (hasil ekspor NMS) lalu
     * `kv_code`/nama; yang cocok diperbarui RUTENYA (bukan digeser seperti pin), sedangkan
     * kabel baru dibuat hanya bila `create_cables` aktif dan kodenya ada.
     *
     * @param  array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float, points: list<array{0: float, 1: float}>}  $placemark
     * @return array{row: array<string, mixed>, work: array<string, mixed>|null, identity: ?string}
     */
    private function planCable(array $placemark, array $options, array $context): array
    {
        $data = $placemark['data'];

        // `coordinates()` sudah menormalkan KML (lon,lat) menjadi pasangan [lat, lng];
        // simpanan kabel memakai GeoJSON [lng, lat].
        $geometry = $this->cableGeometry($placemark['points'] ?? []);
        if ($geometry === null) {
            return ['row' => ['action' => 'skip', 'reason' => 'invalid_coordinates'], 'work' => null, 'identity' => null];
        }

        $code = trim((string) ($data['kv_code'] ?? ''));
        if ($code === '') {
            $code = trim($placemark['name']);
        }
        // Nama Placemark hasil ekspor berbentuk «KODE · nama kabel» — ambil kodenya saja.
        $code = trim(explode('·', $code)[0]);

        $oltId = (int) ($data['kv_olt_id'] ?? 0) ?: null;
        $cable = null;

        if (ctype_digit((string) ($data['kv_cable_id'] ?? ''))) {
            $cable = $context['cableById'][(int) $data['kv_cable_id']] ?? null;
        }

        if ($cable === null && $code !== '') {
            $key = $this->nameKey($code);
            $hits = $oltId !== null
                ? ($context['cableByCode'][$oltId.'|'.$key] ?? [])
                : ($context['cableByCodeGlobal'][$key] ?? []);
            if (count($hits) > 1) {
                return ['row' => ['action' => 'skip', 'reason' => 'ambiguous'], 'work' => null, 'identity' => null];
            }
            $cable = reset($hits) ?: null;
        }

        if ($cable !== null) {
            $length = $this->cables->lengthMeters($geometry, $cable->slack_percent);
            $moved = $this->geometryChanged((array) ($cable->geometry ?? []), $geometry);

            return [
                'row' => [
                    'action' => 'update',
                    'detail' => $cable->code.' · '.$this->formatMeters($length),
                    'moved' => $moved,
                    'length_m' => $length,
                ],
                'work' => $moved
                    ? ['op' => 'cable_update', 'cable_id' => $cable->id, 'geometry' => $geometry, 'length_m' => $length]
                    : null,
                'identity' => 'cable|'.$cable->id,
            ];
        }

        if (! $options['create_cables']) {
            return ['row' => ['action' => 'skip', 'reason' => 'create_disabled'], 'work' => null, 'identity' => null];
        }
        if ($code === '') {
            return ['row' => ['action' => 'skip', 'reason' => 'no_name'], 'work' => null, 'identity' => null];
        }

        // OLT: dari ExtendedData, lalu OLT bawaan modal. Kabel boleh tanpa OLT (antar-POP).
        $olt = $oltId !== null ? ($context['oltById'][$oltId] ?? null) : null;
        if ($oltId !== null && $olt === null) {
            return ['row' => ['action' => 'skip', 'reason' => 'no_olt'], 'work' => null, 'identity' => null];
        }
        if ($olt === null && $options['default_olt_id'] !== null) {
            $olt = $context['oltById'][$options['default_olt_id']] ?? null;
        }

        $kind = strtolower(trim((string) ($data['kv_kind'] ?? 'distribution')));
        if (! array_key_exists($kind, FtthCable::KINDS)) {
            $kind = 'distribution';
        }

        $length = $this->cables->lengthMeters($geometry, 5);

        return [
            'row' => [
                'action' => 'create',
                'detail' => $kind.' · '.$this->formatMeters($length),
                'moved' => true,
                'length_m' => $length,
            ],
            'work' => [
                'op' => 'cable_create',
                'data' => [
                    'snmp_olt_id' => $olt?->id,
                    'code' => $code,
                    'kind' => $kind,
                    'core_count' => ctype_digit((string) ($data['kv_core_count'] ?? '')) ? (int) $data['kv_core_count'] : null,
                    'status' => array_key_exists((string) ($data['kv_status'] ?? ''), FtthCable::STATUSES)
                        ? (string) $data['kv_status']
                        : 'active',
                    'notes' => ($data['kv_notes'] ?? '') !== '' ? $data['kv_notes'] : null,
                    'geometry' => $geometry,
                ],
            ],
            'identity' => 'cable|'.($olt?->id ?? 'null').'|'.$this->nameKey($code),
        ];
    }

    /**
     * Rute dianggap berubah bila jumlah simpul beda atau ada simpul bergeser > ±1 cm.
     *
     * @param  list<array{0: float, 1: float}>  $old
     * @param  list<array{0: float, 1: float}>  $new
     */
    private function geometryChanged(array $old, array $new): bool
    {
        if (count($old) !== count($new)) {
            return true;
        }

        foreach ($old as $index => $point) {
            if (abs((float) ($point[0] ?? 0) - $new[$index][0]) > 1e-7
                || abs((float) ($point[1] ?? 0) - $new[$index][1]) > 1e-7) {
                return true;
            }
        }

        return false;
    }

    private function formatMeters(float $meters): string
    {
        return number_format($meters, 0, ',', '.').' m';
    }

    /**
     * Catatan penjaluran FTTH: hanya memindahkan posisi catatan yang SUDAH ada (dikenali dari
     * `kv_record_id`). Catatan baru tidak dibuat dari KML — isinya perlu penulis/kategori/foto
     * yang tak bisa ditebak dari Placemark.
     *
     * @param  array{name: string, data: array<string, string>, latitude: ?float, longitude: ?float}  $placemark
     * @return array{row: array<string, mixed>, work: array<string, mixed>|null, identity: ?string}
     */
    private function planRecord(array $placemark, float $latitude, float $longitude, array $context): array
    {
        $id = (int) ($placemark['data']['kv_record_id'] ?? 0);
        $record = $id > 0 ? ($context['recordById'][$id] ?? null) : null;

        if ($record === null) {
            return ['row' => ['action' => 'skip', 'reason' => 'not_found'], 'work' => null, 'identity' => null];
        }

        $moved = abs((float) $record->latitude - $latitude) > 1e-7 || abs((float) $record->longitude - $longitude) > 1e-7;

        return [
            'row' => [
                'action' => 'update',
                'detail' => (string) $record->title,
                'moved' => $moved,
            ],
            'work' => $moved
                ? ['op' => 'record_update', 'record_id' => $record->id, 'latitude' => $latitude, 'longitude' => $longitude]
                : null,
            'identity' => 'record|'.$record->id,
        ];
    }

    private function detectType(array $placemark): string
    {
        $declared = strtolower(trim((string) ($placemark['data']['kv_type'] ?? '')));
        if (in_array($declared, ['onu', 'odp', 'otb', 'odc', 'ftth', 'cable'], true)) {
            return $declared;
        }

        // KML buatan sendiri: LineString hampir pasti rute kabel, bukan pin.
        if (($placemark['is_line'] ?? false) && count($placemark['points'] ?? []) > 2) {
            return 'cable';
        }

        $name = mb_strtoupper(trim($placemark['name']));
        foreach (['ODP' => 'odp', 'ODC' => 'odc', 'OTB' => 'otb'] as $prefix => $type) {
            if (str_starts_with($name, $prefix)) {
                return $type;
            }
        }

        return 'onu';
    }

    // ----------------------------------------------------------------- penulisan

    /**
     * @param  list<array<string, mixed>>  $work
     */
    private function apply(array $work, ?User $user): void
    {
        if ($work === []) {
            return;
        }

        DB::transaction(function () use ($work, $user) {
            foreach ($work as $item) {
                match ($item['op']) {
                    'pin_update' => OnuMapPin::query()->whereKey($item['pin_id'])->update([
                        'latitude' => $item['latitude'],
                        'longitude' => $item['longitude'],
                    ]),
                    'pin_create' => OnuMapPin::query()->updateOrCreate($item['keys'], [
                        ...$item['values'],
                        'created_by' => $user?->id,
                    ]),
                    'node_update' => FtthNode::query()->whereKey($item['node_id'])->update([
                        'latitude' => $item['latitude'],
                        'longitude' => $item['longitude'],
                    ]),
                    'node_create' => $this->nodes->create($item['type'], $item['data'], $user?->id),
                    'record_update' => FtthRecord::query()->whereKey($item['record_id'])->update([
                        'latitude' => $item['latitude'],
                        'longitude' => $item['longitude'],
                    ]),
                    'cable_update' => FtthCable::query()->whereKey($item['cable_id'])->first()?->update([
                        'geometry' => $item['geometry'],
                        'length_m' => $item['length_m'],
                    ]),
                    'cable_create' => $this->cables->create($item['data'], $user?->id),
                    default => null,
                };
            }
        });
    }

    // ------------------------------------------------------------------- utilitas

    private function onuKey(int $oltId, int $slot, int $port, int $onuId): string
    {
        return $oltId.'/'.$slot.'/'.$port.'/'.$onuId;
    }

    private function serialKey(?string $serial): string
    {
        return strtoupper(trim((string) $serial));
    }

    private function nameKey(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    private function onuDetail(int $oltId, int $slot, int $port, int $onuId): string
    {
        return 'OLT #'.$oltId.' · '.$slot.'/'.$port.':'.$onuId;
    }
}
