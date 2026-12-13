<?php

namespace App\Services\Ftth;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\FtthSplice;
use App\Models\User;
use App\Support\FiberColors;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Titik temu fiber (splice closure / patch / splitter) antar kabel dan perangkat FTTH.
 *
 * Model lapangan yang diikuti (ODN feeder → distribution → drop): satu core hanya bisa
 * disambung di **dua ujung** fisiknya, dan setiap sambungan menghubungkan dua ujung berbeda.
 * Karena itu aturannya:
 *  - satu core kabel maksimal muncul di 2 sambungan,
 *  - pasangan ujung yang sama tidak boleh dicatat dua kali,
 *  - satu sisi boleh berupa port perangkat (terminasi di OTB/ODC/ODP) alih-alih core kabel.
 *
 * Sambungan opsional dibuatkan **catatan FTTH** (kategori «Sambungan / Joint Closure») di titik
 * yang sama, sehingga riwayat penjaluran lapangan dan data sambungan saling tertaut lewat
 * `record_id`.
 */
class FtthSpliceService
{
    /** Batas sambungan per core kabel = dua ujung fisik. */
    private const MAX_SPLICES_PER_CORE = 2;

    public function __construct(
        private readonly FtthSplicePhotoService $photos,
    ) {}

    public function create(array $data, ?User $user = null): FtthSplice
    {
        return DB::transaction(function () use ($data, $user) {
            [$a, $b] = $this->resolveEnds($data);
            $this->assertDistinct($a, $b);
            $this->assertNoDuplicate($a, $b);

            $point = $this->point($data, $a, $b);

            $record = null;
            if (! empty($data['create_record'])) {
                $record = $this->createRecord($data, $point, $a, $b, $user);
            }

            $scope = $this->scope($a, $b);

            $splice = FtthSplice::query()->create([
                'snmp_olt_id' => $scope['snmp_olt_id'],
                'owner_user_id' => $scope['owner_user_id'],
                'is_demo' => $scope['is_demo'],
                'kind' => $this->kind($data['kind'] ?? null),
                'closure_name' => $this->closureName($data['closure_name'] ?? null),
                'point_kind' => $this->pointKind($data['point_kind'] ?? null),
                'latitude' => $point['lat'],
                'longitude' => $point['lng'],
                'loss_db' => isset($data['loss_db']) && $data['loss_db'] !== '' ? (float) $data['loss_db'] : null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                    ? mb_substr(trim((string) $data['notes']), 0, 2000)
                    : null,
                'record_id' => $record?->id,
                ...$this->endColumns('a', $a),
                ...$this->endColumns('b', $b),
                'created_by' => $user?->id,
            ]);

            return $splice->fresh(['aCable', 'bCable', 'aNode', 'bNode', 'record']);
        });
    }

    public function update(FtthSplice $splice, array $data): FtthSplice
    {
        return DB::transaction(function () use ($splice, $data) {
            $fields = [];

            if (array_key_exists('kind', $data)) {
                $fields['kind'] = $this->kind($data['kind']);
            }
            if (array_key_exists('closure_name', $data)) {
                $fields['closure_name'] = $this->closureName($data['closure_name']);
            }
            if (array_key_exists('point_kind', $data)) {
                $fields['point_kind'] = $this->pointKind($data['point_kind']);
            }
            if (array_key_exists('loss_db', $data)) {
                $fields['loss_db'] = $data['loss_db'] === null || $data['loss_db'] === '' ? null : (float) $data['loss_db'];
            }
            if (array_key_exists('notes', $data)) {
                $fields['notes'] = trim((string) $data['notes']) === '' ? null : mb_substr(trim((string) $data['notes']), 0, 2000);
            }
            if (array_key_exists('latitude', $data) && $data['latitude'] !== null) {
                $fields['latitude'] = (float) $data['latitude'];
            }
            if (array_key_exists('longitude', $data) && $data['longitude'] !== null) {
                $fields['longitude'] = (float) $data['longitude'];
            }

            // Ujung sambungan hanya diubah bila dikirim — memindahkan sambungan tanpa mengubah
            // ujungnya (mis. geser titik di peta) tidak perlu melewati validasi ulang.
            if (array_key_exists('a', $data) || array_key_exists('b', $data)) {
                $a = array_key_exists('a', $data)
                    ? $this->resolveEnd('a', (array) $data['a'])
                    : $this->endFromModel($splice, 'a');
                $b = array_key_exists('b', $data)
                    ? $this->resolveEnd('b', (array) $data['b'])
                    : $this->endFromModel($splice, 'b');

                $this->assertDistinct($a, $b);
                $this->assertNoDuplicate($a, $b, $splice->id);

                $fields = [...$fields, ...$this->endColumns('a', $a), ...$this->endColumns('b', $b)];

                $scope = $this->scope($a, $b);
                $fields['snmp_olt_id'] = $scope['snmp_olt_id'];
                $fields['owner_user_id'] = $scope['owner_user_id'];
                $fields['is_demo'] = $scope['is_demo'];
            }

            $splice->fill($fields)->save();

            return $splice->fresh(['aCable', 'bCable', 'aNode', 'bNode', 'record']);
        });
    }

    /**
     * Hapus sambungan. Catatan FTTH yang dibuat bersamanya TIDAK ikut dihapus — catatan itu
     * bukti pekerjaan lapangan; hanya tautan `record_id` yang dilepas.
     */
    public function delete(FtthSplice $splice): void
    {
        $splice->delete();
    }

    /**
     * Peta konektivitas satu kabel: ujung perangkat, core yang dipakai tautan topologi, dan
     * semua titik temu (dengan core + warna serat di kedua sisi).
     *
     * @return array<string, mixed>
     */
    public function connectivity(FtthCable $cable): array
    {
        $cable->loadMissing(['fromNode:id,name,type,code', 'toNode:id,name,type,code', 'olt:id,name']);

        $links = FtthLink::query()
            ->where('cable_id', $cable->id)
            ->with('toNode:id,name,type,code')
            ->orderBy('core_no')
            ->get()
            ->map(fn (FtthLink $link) => [
                'core' => $link->core_no,
                'color' => $link->core_no !== null ? FiberColors::hexForCore((int) $link->core_no) : null,
                'color_key' => $link->core_no !== null ? FiberColors::forCore((int) $link->core_no)['key'] : null,
                'kind' => $link->kind,
                'to_node' => $link->toNode?->name,
                'to_node_type' => $link->toNode?->type,
            ])
            ->values()
            ->all();

        $splices = FtthSplice::query()
            ->where(fn ($query) => $query->where('a_cable_id', $cable->id)->orWhere('b_cable_id', $cable->id))
            ->with(['aCable:id,code,name,kind,core_count', 'bCable:id,code,name,kind,core_count', 'aNode:id,name,type', 'bNode:id,name,type', 'record:id,title,category'])
            ->orderBy('id')
            ->get()
            ->map(function (FtthSplice $splice) use ($cable) {
                $isA = (int) $splice->a_cable_id === (int) $cable->id;
                $ownCore = $isA ? $splice->a_core_no : $splice->b_core_no;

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
                    'core' => $ownCore,
                    'color' => $ownCore !== null ? FiberColors::hexForCore((int) $ownCore) : null,
                    'color_key' => $ownCore !== null ? FiberColors::forCore((int) $ownCore)['key'] : null,
                    'record' => $splice->record === null ? null : [
                        'id' => $splice->record->id,
                        'title' => $splice->record->title,
                    ],
                    // Ujung lain sambungan: kabel lain (dengan core & warnanya) atau port perangkat.
                    'target' => $this->target($splice, $isA),
                ];
            })
            ->values()
            ->all();

        $nodes = FtthNode::query()
            ->whereIn('id', array_filter([$cable->from_node_id, $cable->to_node_id]))
            ->get(['id', 'name', 'type', 'code'])
            ->keyBy('id');

        return [
            'cable' => [
                'id' => $cable->id,
                'code' => $cable->code,
                'name' => $cable->name,
                'kind' => $cable->kind,
                'kind_label' => FtthCable::KINDS[$cable->kind] ?? $cable->kind,
                'core_count' => $cable->core_count,
                'length_m' => $cable->length_m,
                'status' => $cable->status,
                'color' => $cable->colorOrDefault(),
                'olt_name' => $cable->olt?->name,
            ],
            'endpoints' => [
                'from' => $this->nodeBrief($nodes->get($cable->from_node_id)),
                'to' => $this->nodeBrief($nodes->get($cable->to_node_id)),
            ],
            'links' => $links,
            'splices' => $splices,
        ];
    }

    // ------------------------------------------------------------------ validasi

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function resolveEnds(array $data): array
    {
        return [
            $this->resolveEnd('a', (array) ($data['a'] ?? [])),
            $this->resolveEnd('b', (array) ($data['b'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $end
     * @return array{type: string, cable: FtthCable|null, core: int|null, node: FtthNode|null, port: int|null}
     */
    private function resolveEnd(string $side, array $end): array
    {
        $cableId = (int) ($end['cable_id'] ?? 0);
        $nodeId = (int) ($end['node_id'] ?? 0);

        if ($cableId > 0 && $nodeId > 0) {
            throw new InvalidArgumentException('splice_end_ambiguous');
        }
        if ($cableId <= 0 && $nodeId <= 0) {
            throw new InvalidArgumentException('splice_end_missing');
        }

        if ($cableId > 0) {
            $cable = FtthCable::query()->find($cableId);
            if ($cable === null) {
                throw new InvalidArgumentException('splice_cable_not_found');
            }

            $core = (int) ($end['core_no'] ?? 0);
            if ($core < 1) {
                throw new InvalidArgumentException('splice_core_required');
            }
            if ($cable->core_count !== null && $core > (int) $cable->core_count) {
                throw new InvalidArgumentException('splice_core_out_of_range');
            }

            return ['type' => 'cable', 'cable' => $cable, 'core' => $core, 'node' => null, 'port' => null];
        }

        $node = FtthNode::query()->find($nodeId);
        if ($node === null) {
            throw new InvalidArgumentException('splice_node_not_found');
        }

        $port = isset($end['node_port_no']) && (int) $end['node_port_no'] > 0 ? (int) $end['node_port_no'] : null;
        if ($port !== null && $node->port_count !== null && $port > (int) $node->port_count) {
            throw new InvalidArgumentException('splice_port_out_of_range');
        }

        return ['type' => 'node', 'cable' => null, 'core' => null, 'node' => $node, 'port' => $port];
    }

    /**
     * @return array{type: string, cable: FtthCable|null, core: int|null, node: FtthNode|null, port: int|null}
     */
    private function endFromModel(FtthSplice $splice, string $side): array
    {
        $cableId = $side === 'a' ? $splice->a_cable_id : $splice->b_cable_id;
        if ($cableId !== null) {
            return $this->resolveEnd($side, ['cable_id' => $cableId, 'core_no' => $side === 'a' ? $splice->a_core_no : $splice->b_core_no]);
        }

        return $this->resolveEnd($side, [
            'node_id' => $side === 'a' ? $splice->a_node_id : $splice->b_node_id,
            'node_port_no' => $side === 'a' ? $splice->a_node_port_no : $splice->b_node_port_no,
        ]);
    }

    private function assertDistinct(array $a, array $b): void
    {
        // Minimal satu sisi kabel: sambungan antar dua perangkat sudah diwakili `ftth_links`.
        if ($a['type'] !== 'cable' && $b['type'] !== 'cable') {
            throw new InvalidArgumentException('splice_needs_cable');
        }

        $keyA = $this->endKey($a);
        $keyB = $this->endKey($b);
        if ($keyA === $keyB) {
            throw new InvalidArgumentException('splice_same_end');
        }
    }

    private function assertNoDuplicate(array $a, array $b, ?int $ignoreId = null): void
    {
        $pair = [$this->endKey($a), $this->endKey($b)];
        sort($pair);

        $exists = FtthSplice::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->get(['id', 'a_cable_id', 'a_core_no', 'a_node_id', 'a_node_port_no', 'b_cable_id', 'b_core_no', 'b_node_id', 'b_node_port_no'])
            ->contains(function (FtthSplice $splice) use ($pair) {
                $other = [
                    $this->rowKey($splice, 'a'),
                    $this->rowKey($splice, 'b'),
                ];
                sort($other);

                return $other === $pair;
            });

        if ($exists) {
            throw new InvalidArgumentException('splice_duplicate');
        }

        // Satu core hanya punya dua ujung fisik.
        foreach ([$a, $b] as $end) {
            if ($end['type'] !== 'cable') {
                continue;
            }

            $count = FtthSplice::query()
                ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
                ->where(function ($query) use ($end) {
                    $query->where(fn ($q) => $q->where('a_cable_id', $end['cable']->id)->where('a_core_no', $end['core']))
                        ->orWhere(fn ($q) => $q->where('b_cable_id', $end['cable']->id)->where('b_core_no', $end['core']));
                })
                ->count();

            if ($count >= self::MAX_SPLICES_PER_CORE) {
                throw new InvalidArgumentException('splice_core_full');
            }
        }
    }

    // -------------------------------------------------------------------- utilitas

    private function endKey(array $end): string
    {
        return $end['type'] === 'cable'
            ? 'cable:'.$end['cable']->id.':'.$end['core']
            : 'node:'.$end['node']->id.':'.($end['port'] ?? 0);
    }

    private function rowKey(FtthSplice $splice, string $side): string
    {
        $cableId = $side === 'a' ? $splice->a_cable_id : $splice->b_cable_id;
        if ($cableId !== null) {
            return 'cable:'.$cableId.':'.($side === 'a' ? $splice->a_core_no : $splice->b_core_no);
        }

        return 'node:'.($side === 'a' ? $splice->a_node_id : $splice->b_node_id).':'.(($side === 'a' ? $splice->a_node_port_no : $splice->b_node_port_no) ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function endColumns(string $side, array $end): array
    {
        return [
            $side.'_cable_id' => $end['type'] === 'cable' ? $end['cable']->id : null,
            $side.'_core_no' => $end['type'] === 'cable' ? $end['core'] : null,
            $side.'_node_id' => $end['type'] === 'node' ? $end['node']->id : null,
            $side.'_node_port_no' => $end['type'] === 'node' ? $end['port'] : null,
        ];
    }

    /**
     * Koordinat titik temu: dari permintaan, atau diturunkan (port perangkat → koordinat
     * perangkat; kabel ↔ kabel → titik tengah pasangan simpul terdekat kedua rute).
     *
     * @return array{lat: float|null, lng: float|null}
     */
    private function point(array $data, array $a, array $b): array
    {
        if (isset($data['latitude'], $data['longitude']) && $data['latitude'] !== null && $data['longitude'] !== null) {
            return ['lat' => (float) $data['latitude'], 'lng' => (float) $data['longitude']];
        }

        foreach ([$a, $b] as $end) {
            if ($end['type'] === 'node' && $end['node']->latitude !== null && $end['node']->longitude !== null) {
                return ['lat' => (float) $end['node']->latitude, 'lng' => (float) $end['node']->longitude];
            }
        }

        if ($a['type'] === 'cable' && $b['type'] === 'cable') {
            $closest = $this->closestPair((array) $a['cable']->geometry, (array) $b['cable']->geometry);
            if ($closest !== null) {
                return ['lat' => ($closest[0][1] + $closest[1][1]) / 2, 'lng' => ($closest[0][0] + $closest[1][0]) / 2];
            }
        }

        return ['lat' => null, 'lng' => null];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $first
     * @param  list<array{0: float, 1: float}>  $second
     * @return array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}|null
     */
    private function closestPair(array $first, array $second): ?array
    {
        if (count($first) < 1 || count($second) < 1) {
            return null;
        }

        $best = null;
        $bestDistance = INF;

        foreach ($first as $pointA) {
            foreach ($second as $pointB) {
                $dx = ($pointA[0] ?? 0) - ($pointB[0] ?? 0);
                $dy = ($pointA[1] ?? 0) - ($pointB[1] ?? 0);
                $distance = $dx * $dx + $dy * $dy;
                if ($distance < $bestDistance) {
                    $bestDistance = $distance;
                    $best = [$pointA, $pointB];
                }
            }
        }

        return $best;
    }

    /**
     * Cakupan data mengikuti kabel (atau perangkat) yang disambung.
     *
     * @return array{snmp_olt_id: int|null, owner_user_id: int|null, is_demo: bool}
     */
    private function scope(array $a, array $b): array
    {
        foreach ([$a, $b] as $end) {
            $model = $end['type'] === 'cable' ? $end['cable'] : $end['node'];
            if ($model !== null) {
                return [
                    'snmp_olt_id' => $model->snmp_olt_id !== null ? (int) $model->snmp_olt_id : null,
                    'owner_user_id' => $model->owner_user_id !== null ? (int) $model->owner_user_id : null,
                    'is_demo' => (bool) $model->is_demo,
                ];
            }
        }

        return ['snmp_olt_id' => null, 'owner_user_id' => null, 'is_demo' => false];
    }

    private function kind(?string $kind): string
    {
        $kind = strtolower(trim((string) $kind));

        return array_key_exists($kind, FtthSplice::KINDS) ? $kind : 'splice';
    }

    private function pointKind(?string $kind): string
    {
        $kind = strtolower(trim((string) $kind));

        return array_key_exists($kind, FtthSplice::POINT_KINDS) ? $kind : 'closure';
    }

    private function closureName(?string $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' ? null : mb_substr($name, 0, 128);
    }

    /**
     * Catatan FTTH di titik temu — kategori «Sambungan / Joint Closure».
     */
    private function createRecord(array $data, array $point, array $a, array $b, ?User $user): FtthRecord
    {
        $title = trim((string) ($data['record_title'] ?? ''));
        if ($title === '') {
            $title = 'Sambungan '.$this->endLabel($a).' ↔ '.$this->endLabel($b);
        }

        $node = $a['type'] === 'node' ? $a['node'] : ($b['type'] === 'node' ? $b['node'] : null);
        $cable = $a['type'] === 'cable' ? $a['cable'] : ($b['type'] === 'cable' ? $b['cable'] : null);

        return FtthRecord::query()->create([
            'user_id' => $user?->id,
            'author_name' => $user?->name ?? 'Teknisi',
            'title' => mb_substr($title, 0, 200),
            'category' => FtthRecord::CATEGORY_SAMBUNGAN,
            'description' => isset($data['record_description']) && trim((string) $data['record_description']) !== ''
                ? mb_substr(trim((string) $data['record_description']), 0, 5000)
                : null,
            'latitude' => $point['lat'],
            'longitude' => $point['lng'],
            'snmp_olt_id' => $cable?->snmp_olt_id ?? $node?->snmp_olt_id,
            'ftth_node_id' => $node?->id,
            'locked' => true,
        ]);
    }

    private function endLabel(array $end): string
    {
        if ($end['type'] === 'cable') {
            return $end['cable']->code.' #'.$end['core'];
        }

        return $end['node']->name.($end['port'] !== null ? ' port '.$end['port'] : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function target(FtthSplice $splice, bool $ownIsA): array
    {
        $cable = $ownIsA ? $splice->bCable : $splice->aCable;
        $core = $ownIsA ? $splice->b_core_no : $splice->a_core_no;
        if ($cable !== null) {
            return [
                'type' => 'cable',
                'id' => $cable->id,
                'code' => $cable->code,
                'name' => $cable->name,
                'core' => $core,
                'color' => $core !== null ? FiberColors::hexForCore((int) $core) : null,
                'color_key' => $core !== null ? FiberColors::forCore((int) $core)['key'] : null,
            ];
        }

        $node = $ownIsA ? $splice->bNode : $splice->aNode;

        return [
            'type' => 'node',
            'id' => $node?->id,
            'name' => $node?->name,
            'node_type' => $node?->type,
            'port' => $ownIsA ? $splice->b_node_port_no : $splice->a_node_port_no,
        ];
    }

    /**
     * @return array{id: int, name: string, type: string, code: string|null}|null
     */
    private function nodeBrief(?FtthNode $node): ?array
    {
        return $node === null ? null : [
            'id' => $node->id,
            'name' => $node->name,
            'type' => $node->type,
            'code' => $node->code,
        ];
    }
}
