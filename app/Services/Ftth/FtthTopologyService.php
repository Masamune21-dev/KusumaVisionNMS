<?php

namespace App\Services\Ftth;

use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\OnuOdpLink;
use Illuminate\Support\Collection;

/**
 * Perhitungan topologi FTTH: induk/anak, keturunan, agregat ONU, dan penelusuran jalur.
 *
 * Semua data dimuat sekali per request (memo) lalu dihitung di PHP — jumlah node
 * (ratusan) & tautan (ribuan) masih jauh lebih murah daripada recursive query berulang.
 * Jangan menambahkan query di dalam loop pemanggil: pakai metode massal di sini.
 */
class FtthTopologyService
{
    /** @var Collection<int, FtthLink>|null */
    private ?Collection $links = null;

    /** @var Collection<int, FtthNode>|null */
    private ?Collection $nodes = null;

    /** @var array{device: array<int, FtthLink>, node: array<int, FtthLink>, any: array<int, FtthLink>}|null */
    private ?array $inboundIndex = null;

    /**
     * Buang memo setelah ada perubahan tautan/node pada request yang sama.
     */
    public function refreshMemo(): void
    {
        $this->links = null;
        $this->nodes = null;
        $this->inboundIndex = null;
    }

    /**
     * @return Collection<int, FtthLink>
     */
    public function links(): Collection
    {
        return $this->links ??= FtthLink::query()
            ->where('status', '!=', 'broken')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, FtthNode>
     */
    public function nodes(): Collection
    {
        return $this->nodes ??= FtthNode::query()
            ->get(['id', 'type', 'name', 'code', 'snmp_olt_id', 'slot', 'port', 'port_count', 'splitter_ratio']);
    }

    /**
     * Induk tiap node (tautan masuk tingkat perangkat pertama).
     *
     * @param  Collection<int, FtthNode>|null  $nodes
     * @return array<int, array{node: FtthNode, port_no: ?int, kind: string, from_olt: ?array{id:int,slot:?int,port:?int}}>
     */
    public function parentMap(?Collection $nodes = null): array
    {
        $ids = array_flip(($nodes ?? $this->nodes())->pluck('id')->map(fn ($id) => (int) $id)->all());
        $map = [];

        foreach ($ids as $id => $_) {
            // Induk = tautan TINGKAT PERANGKAT (to_port_no null). Sumber per port (PON
            // OLT / port perangkat lain) bukan induk — ditampilkan di kolom sumber port.
            $link = $this->deviceInbound($id);
            if ($link === null) {
                continue;
            }

            $parent = $this->node((int) $link->from_node_id);
            if ($parent === null) {
                continue;
            }

            $map[(int) $link->to_node_id] = [
                'node' => $parent,
                'port_no' => $link->from_port_no,
                'kind' => $link->kind,
                'from_olt' => $link->from_kind === 'olt_pon'
                    ? ['id' => (int) $link->from_olt_id, 'slot' => $link->from_slot, 'port' => $link->from_port]
                    : null,
            ];
        }

        return $map;
    }

    /**
     * Jumlah anak langsung per node.
     *
     * @return array<int, int>
     */
    public function childCounts(): array
    {
        // Anak UNIK: satu perangkat yang diumpan dari dua port tetap dihitung satu.
        $children = [];
        foreach ($this->links() as $link) {
            if ($link->from_node_id === null) {
                continue;
            }
            $children[(int) $link->from_node_id][(int) $link->to_node_id] = true;
        }

        return array_map('count', $children);
    }

    /**
     * ID keturunan (anak, cucu, …) tiap node.
     *
     * @return array<int, list<int>>
     */
    public function descendantMap(): array
    {
        $children = [];
        foreach ($this->links() as $link) {
            if ($link->from_node_id === null) {
                continue;
            }
            $children[(int) $link->from_node_id][] = (int) $link->to_node_id;
        }

        $result = [];
        foreach ($children as $id => $_) {
            $result[$id] = $this->walk($id, $children);
        }

        return $result;
    }

    /**
     * Jumlah ONU di bawah sebuah node (termasuk bila node itu sendiri ODP).
     *
     * @param  Collection<int, FtthNode>  $nodes
     * @return array<int, int>
     */
    public function onuCounts(Collection $nodes): array
    {
        $perOdp = OnuOdpLink::query()
            ->selectRaw('odp_id, count(*) as aggregate')
            ->groupBy('odp_id')
            ->pluck('aggregate', 'odp_id')
            ->map(fn ($value) => (int) $value)
            ->all();

        $descendants = $this->descendantMap();
        $types = $this->nodes()->pluck('type', 'id')->all();
        $result = [];

        foreach ($nodes as $node) {
            $ids = array_merge([(int) $node->id], $descendants[(int) $node->id] ?? []);
            $total = 0;
            foreach ($ids as $id) {
                if (($types[$id] ?? null) === FtthNode::TYPE_ODP) {
                    $total += $perOdp[$id] ?? 0;
                }
            }
            $result[(int) $node->id] = $total;
        }

        return $result;
    }

    /**
     * Rantai jalur dari sumber terjauh sampai node ini (untuk breadcrumb & telusur).
     *
     * @return list<array{node: FtthNode, port_no: ?int, parent_port_no: ?int, kind: ?string}>
     */
    public function trace(FtthNode $node): array
    {
        $chain = [];
        $current = $node;
        $seen = [];

        for ($depth = 0; $depth < 10; $depth++) {
            if (isset($seen[$current->id])) {
                break;
            }
            $seen[$current->id] = true;

            array_unshift($chain, [
                'node' => $current,
                'port_no' => $this->inboundPort($current->id),
                // Nomor port DI PERANGKAT INDUK tempat node ini digantung (mis. ODP di port 5 ODC).
                'parent_port_no' => $this->upstreamLink($current->id)?->from_port_no,
                'kind' => $this->inboundKind($current->id),
            ]);

            $parentId = $this->inboundNodeId($current->id);
            if ($parentId === null) {
                break;
            }

            $parent = $this->node($parentId);
            if ($parent === null) {
                break;
            }
            $current = $parent;
        }

        return $chain;
    }

    public function inboundNodeId(int $nodeId): ?int
    {
        $link = $this->upstreamLink($nodeId);

        return $link?->from_node_id !== null ? (int) $link->from_node_id : null;
    }

    private function inboundPort(int $nodeId): ?int
    {
        return $this->upstreamLink($nodeId)?->to_port_no;
    }

    private function inboundKind(int $nodeId): ?string
    {
        return $this->upstreamLink($nodeId)?->kind;
    }

    /** Tautan induk tingkat perangkat (to_port_no null, dari perangkat lain). */
    private function deviceInbound(int $nodeId): ?FtthLink
    {
        return $this->inboundIndex()['device'][$nodeId] ?? null;
    }

    /**
     * Indeks tautan masuk pertama per node (sekali per memo, supaya parentMap/trace tak
     * memindai seluruh tautan untuk tiap node).
     *
     * @return array{device: array<int, FtthLink>, node: array<int, FtthLink>, any: array<int, FtthLink>}
     */
    private function inboundIndex(): array
    {
        if ($this->inboundIndex !== null) {
            return $this->inboundIndex;
        }

        $index = ['device' => [], 'node' => [], 'any' => []];
        foreach ($this->links() as $link) {
            $to = (int) $link->to_node_id;
            $index['any'][$to] ??= $link;
            if ($link->from_node_id !== null) {
                $index['node'][$to] ??= $link;
                if ($link->to_port_no === null) {
                    $index['device'][$to] ??= $link;
                }
            }
        }

        return $this->inboundIndex = $index;
    }

    /**
     * Tautan hulu untuk penelusuran jalur: induk perangkat dulu, lalu sumber port dari
     * perangkat lain. Sumber PON OLT tidak punya node hulu (ujung rantai).
     */
    private function upstreamLink(int $nodeId): ?FtthLink
    {
        $index = $this->inboundIndex();

        return $index['device'][$nodeId] ?? $index['node'][$nodeId] ?? $index['any'][$nodeId] ?? null;
    }

    private function node(int $id): ?FtthNode
    {
        return $this->nodes()->firstWhere('id', $id);
    }

    /**
     * @param  array<int, list<int>>  $children
     * @return list<int>
     */
    private function walk(int $id, array $children, int $depth = 0, array $seen = []): array
    {
        if ($depth > 12 || isset($seen[$id])) {
            return [];
        }

        $seen[$id] = true;
        $result = [];

        foreach ($children[$id] ?? [] as $child) {
            $result[] = $child;
            foreach ($this->walk($child, $children, $depth + 1, $seen) as $nested) {
                $result[] = $nested;
            }
        }

        return array_values(array_unique($result));
    }
}
