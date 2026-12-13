<?php

namespace App\Services\Ftth;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthSplice;
use App\Models\OnuOdpLink;
use App\Models\SnmpOlt;
use App\Support\FiberColors;
use App\Support\SmartOltSupport;

/**
 * Telusur satu core dari ujung ke ujung: OLT PON → OTB → kabel feeder → closure → kabel
 * distribution → ODC → … → ODP → ONU.
 *
 * Jalur disusun dari dua sumber yang sudah ada, tanpa tabel baru:
 *  - **titik temu** (`ftth_splices`) memindahkan jalur dari satu core kabel ke core kabel lain,
 *  - **topologi** (`ftth_links`) memindahkan jalur antar perangkat dan ke PON OLT.
 *
 * Arah ditentukan dari data, bukan dari simetri: **hulu** mengikuti ujung `from_node` kabel lalu
 * tautan induk sampai PON OLT; **hilir** mengikuti titik temu (core → core) lalu tautan anak
 * sampai perangkat ujung. Bila ujung hulu kabel belum tercatat, titik temu yang ada dipakai
 * sebagai hulu supaya jalur tetap terbaca.
 *
 * Penelusuran dibatasi `MAX_HOPS` dan tidak pernah mengunjungi core/perangkat yang sama dua
 * kali, jadi data melingkar tidak membuat request menggantung. Percabangan dilaporkan sebagai
 * `branches`, tidak diikuti semuanya — tampilan rantai harus tetap terbaca.
 */
class FtthPathTraceService
{
    private const MAX_HOPS = 24;

    /**
     * @return array{
     *     core: array{core: int, color: string, color_key: string},
     *     upstream: list<array<string, mixed>>,
     *     downstream: list<array<string, mixed>>,
     *     onus: list<array<string, mixed>>,
     *     branches: int
     * }
     */
    public function trace(FtthCable $cable, int $core): array
    {
        $visited = ['cable:'.$cable->id.':'.$core => true];

        $upstream = $this->traceUpstream($cable, $visited);
        $downstream = $this->traceDownstream($cable, $core, $visited);

        $color = FiberColors::forCore($core);

        return [
            'core' => ['core' => $core, 'color' => $color['hex'], 'color_key' => $color['key']],
            'upstream' => $upstream['hops'],
            'downstream' => $downstream['hops'],
            'onus' => $this->onusOf($upstream['hops'], $downstream['hops']),
            'branches' => $upstream['branches'] + $downstream['branches'],
        ];
    }

    /**
     * Hulu: ujung `from_node` kabel → tautan induk → PON OLT.
     *
     * @param  array<string, bool>  $visited
     * @return array{hops: list<array<string, mixed>>, branches: int}
     */
    private function traceUpstream(FtthCable $cable, array &$visited): array
    {
        $cable->loadMissing(['fromNode:id,name,type,code']);

        $node = $cable->fromNode;
        if ($node !== null) {
            $visited['node:'.$node->id] = true;
            $hops = [$this->nodeHop($node)];
            $chain = $this->followTopology($node, 'up', $visited, 0);

            return ['hops' => [...$hops, ...$chain['hops']], 'branches' => $chain['branches']];
        }

        // Ujung hulu belum tercatat: pakai satu titik temu sebagai hulu bila ada.
        $neighbours = $this->spliceTargets($cable, 0, $visited);
        if ($neighbours === []) {
            return ['hops' => [], 'branches' => 0];
        }

        $target = $neighbours[0];
        $hops = [];
        if ($target['type'] === 'cable') {
            $visited['cable:'.$target['cable']->id.':'.$target['core']] = true;
            $hops[] = $this->cableHop($target['cable'], $target['core'], $target['splice']);

            $chain = $this->extendFromCable($target['cable'], 'up', $visited);

            return ['hops' => [...$hops, ...$chain['hops']], 'branches' => $chain['branches'] + count($neighbours) - 1];
        }

        $visited['node:'.$target['node']->id] = true;
        $hops[] = $this->nodeHop($target['node'], $target['splice']);
        $chain = $this->followTopology($target['node'], 'up', $visited, 0);

        return ['hops' => [...$hops, ...$chain['hops']], 'branches' => $chain['branches'] + count($neighbours) - 1];
    }

    /**
     * Hilir: ikuti titik temu core → core, lalu tautan anak sampai perangkat ujung.
     *
     * @param  array<string, bool>  $visited
     * @return array{hops: list<array<string, mixed>>, branches: int}
     */
    private function traceDownstream(FtthCable $cable, int $core, array &$visited): array
    {
        $hops = [];
        $branches = 0;
        $currentCable = $cable;
        $currentCore = $core;

        for ($step = 0; $step < self::MAX_HOPS; $step++) {
            $targets = $this->spliceTargets($currentCable, $currentCore, $visited);
            if ($targets === []) {
                break;
            }

            if (count($targets) > 1) {
                $branches += count($targets) - 1;
            }

            $target = $targets[0];

            if ($target['type'] === 'cable') {
                $visited['cable:'.$target['cable']->id.':'.$target['core']] = true;
                $hops[] = $this->cableHop($target['cable'], $target['core'], $target['splice']);

                $currentCable = $target['cable'];
                $currentCore = $target['core'];

                continue;
            }

            $visited['node:'.$target['node']->id] = true;
            $hops[] = $this->nodeHop($target['node'], $target['splice']);
            $chain = $this->followTopology($target['node'], 'down', $visited, $branches);

            return ['hops' => [...$hops, ...$chain['hops']], 'branches' => $chain['branches']];
        }

        // Rantai sambungan berakhir di kabel: lanjutkan lewat ujung hilir kabel itu.
        $chain = $this->extendFromCable($currentCable, 'down', $visited);

        return ['hops' => [...$hops, ...$chain['hops']], 'branches' => $branches + $chain['branches']];
    }

    /**
     * Lanjutkan dari ujung sebuah kabel (`from_node` untuk hulu, `to_node` untuk hilir).
     *
     * @param  array<string, bool>  $visited
     * @return array{hops: list<array<string, mixed>>, branches: int}
     */
    private function extendFromCable(FtthCable $cable, string $direction, array &$visited): array
    {
        $cable->loadMissing(['fromNode:id,name,type,code', 'toNode:id,name,type,code']);

        $node = $direction === 'up' ? $cable->fromNode : $cable->toNode;
        if ($node === null || isset($visited['node:'.$node->id])) {
            return ['hops' => [], 'branches' => 0];
        }

        $visited['node:'.$node->id] = true;
        $hops = [$this->nodeHop($node)];
        $chain = $this->followTopology($node, $direction, $visited, 0);

        return ['hops' => [...$hops, ...$chain['hops']], 'branches' => $chain['branches']];
    }

    /**
     * Ikuti tautan topologi dari sebuah perangkat: `up` = induk sampai PON OLT,
     * `down` = anak pertama sampai perangkat ujung.
     *
     * @param  array<string, bool>  $visited
     * @return array{hops: list<array<string, mixed>>, branches: int}
     */
    private function followTopology(FtthNode $node, string $direction, array &$visited, int $branches): array
    {
        $hops = [];
        $current = $node;

        for ($step = 0; $step < self::MAX_HOPS; $step++) {
            if ($direction === 'up') {
                // Sumber bisa berupa PON OLT (OTB/ODC yang portnya di-feed langsung) atau port
                // perangkat induk — keduanya sah, jadi tautan yang menuju OLT didahulukan.
                $link = FtthLink::query()
                    ->where('to_node_id', $current->id)
                    ->with(['fromNode:id,name,type,code', 'fromOlt:id,name'])
                    ->orderByRaw('CASE WHEN from_olt_id IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('id')
                    ->first();

                if ($link === null) {
                    break;
                }

                if ($link->from_olt_id !== null) {
                    $hops[] = $this->oltHop($link->fromOlt, (int) $link->from_slot, (int) $link->from_port);

                    break;
                }

                $parent = $link->fromNode;
                if ($parent === null || isset($visited['node:'.$parent->id])) {
                    break;
                }
                $visited['node:'.$parent->id] = true;
                $hops[] = $this->nodeHop($parent, null, null, $link->from_port_no);

                $current = $parent;

                continue;
            }

            $children = FtthLink::query()
                ->where('from_node_id', $current->id)
                ->with('toNode:id,name,type,code')
                ->orderBy('from_port_no')
                ->get();

            if ($children->isEmpty()) {
                break;
            }

            if ($children->count() > 1) {
                $branches += $children->count() - 1;
            }

            $child = $children->first()?->toNode;
            if ($child === null || isset($visited['node:'.$child->id])) {
                break;
            }
            $visited['node:'.$child->id] = true;
            $hops[] = $this->nodeHop($child, null, null, $children->first()->from_port_no);

            $current = $child;
        }

        return ['hops' => $hops, 'branches' => $branches];
    }

    /**
     * Ujung lain dari sambungan yang menyentuh sebuah core.
     *
     * @param  array<string, bool>  $visited
     * @return list<array{type: string, cable: FtthCable|null, core: int|null, node: FtthNode|null, splice: FtthSplice}>
     */
    private function spliceTargets(FtthCable $cable, int $core, array $visited): array
    {
        $splices = FtthSplice::query()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('a_cable_id', $cable->id)->where('a_core_no', $core))
                ->orWhere(fn ($q) => $q->where('b_cable_id', $cable->id)->where('b_core_no', $core)))
            ->with([
                'aCable:id,code,name,kind,core_count,status,from_node_id,to_node_id',
                'bCable:id,code,name,kind,core_count,status,from_node_id,to_node_id',
                'aNode:id,name,type,code',
                'bNode:id,name,type,code',
            ])
            ->orderBy('id')
            ->get();

        $targets = [];
        foreach ($splices as $splice) {
            $ownIsA = (int) $splice->a_cable_id === (int) $cable->id && (int) $splice->a_core_no === $core;
            $otherCable = $ownIsA ? $splice->bCable : $splice->aCable;
            $otherCore = $ownIsA ? $splice->b_core_no : $splice->a_core_no;
            $otherNode = $ownIsA ? $splice->bNode : $splice->aNode;

            if ($otherCable !== null && $otherCore !== null) {
                $key = 'cable:'.$otherCable->id.':'.$otherCore;
                if (isset($visited[$key])) {
                    continue;
                }
                $targets[] = ['type' => 'cable', 'cable' => $otherCable, 'core' => (int) $otherCore, 'node' => null, 'splice' => $splice];

                continue;
            }

            if ($otherNode !== null && ! isset($visited['node:'.$otherNode->id])) {
                $targets[] = ['type' => 'node', 'cable' => null, 'core' => null, 'node' => $otherNode, 'splice' => $splice];
            }
        }

        return $targets;
    }

    /**
     * @return array<string, mixed>
     */
    private function cableHop(FtthCable $cable, int $core, ?FtthSplice $splice = null): array
    {
        $color = FiberColors::forCore($core);

        return [
            'kind' => 'cable',
            'id' => $cable->id,
            'label' => $cable->code.' · core '.$core,
            'sub' => $cable->name,
            'core' => $core,
            'color' => $color['hex'],
            'color_key' => $color['key'],
            'cable_kind' => $cable->kind,
            'status' => $cable->status,
            'via' => $this->via($splice),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nodeHop(FtthNode $node, ?FtthSplice $splice = null, ?int $portNo = null, ?int $fromPortNo = null): array
    {
        return [
            'kind' => 'node',
            'id' => $node->id,
            'node_type' => $node->type,
            'label' => $node->name,
            'sub' => $node->code,
            'port' => $portNo ?? $fromPortNo,
            'via' => $this->via($splice),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function oltHop(?SnmpOlt $olt, int $slot, int $port): array
    {
        return [
            'kind' => 'olt',
            'id' => $olt?->id,
            'label' => ($olt?->name ?? 'OLT').' · PON '.$slot.'/'.$port,
            'sub' => null,
            'port' => $slot.'/'.$port,
            'via' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function via(?FtthSplice $splice): ?array
    {
        if ($splice === null) {
            return null;
        }

        return [
            'id' => $splice->id,
            'closure_name' => $splice->closure_name,
            'point_kind' => $splice->point_kind,
            'loss_db' => $splice->loss_db,
        ];
    }

    /**
     * ONU pelanggan di ODP yang ditemukan pada jalur (bila ada) — ujung hilir penelusuran.
     *
     * @param  list<array<string, mixed>>  $upstream
     * @param  list<array<string, mixed>>  $downstream
     * @return list<array<string, mixed>>
     */
    private function onusOf(array $upstream, array $downstream): array
    {
        $odpIds = [];
        foreach ([...$upstream, ...$downstream] as $hop) {
            if (($hop['kind'] ?? null) === 'node' && ($hop['node_type'] ?? null) === FtthNode::TYPE_ODP) {
                $odpIds[] = (int) $hop['id'];
            }
        }

        if ($odpIds === []) {
            return [];
        }

        return OnuOdpLink::query()
            ->whereIn('odp_id', array_values(array_unique($odpIds)))
            ->orderBy('onu_id')
            ->get()
            ->map(fn (OnuOdpLink $link) => [
                'odp_id' => $link->odp_id,
                'snmp_olt_id' => $link->snmp_olt_id,
                'slot' => $link->slot,
                'port' => $link->port,
                'onu_id' => $link->onu_id,
                'serial_number' => $link->serial_number,
                'interface' => SmartOltSupport::onuInterfaceId(
                    (int) $link->slot,
                    (int) $link->port,
                    (int) $link->onu_id,
                ),
            ])
            ->values()
            ->all();
    }
}
