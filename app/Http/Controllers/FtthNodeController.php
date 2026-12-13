<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthPort;
use App\Models\FtthRecord;
use App\Models\OltPortLabel;
use App\Models\OnuOdpLink;
use App\Models\SnmpOlt;
use App\Services\Ftth\FtthNodeService;
use App\Services\Ftth\FtthPortService;
use App\Services\Ftth\FtthTopologyService;
use App\Services\Odp\OdpPhotoService;
use App\Support\AuditLogger;
use App\Support\OdpColors;
use App\Support\SmartOltSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Halaman & aksi inventaris FTTH untuk OTB/ODC, plus halaman detail bersama
 * OTB/ODC/ODP (`ftth.show`).
 *
 * Model data: satu tabel `ftth_nodes` bertipe. ODP tetap punya controller sendiri
 * (`OdpController`) untuk alur lama (assign ONU, warna per PON port, modal peta),
 * sedangkan controller ini menangani perangkat baru dan hal-hal generik (port, induk,
 * foto, telusur jalur).
 */
class FtthNodeController extends Controller
{
    public function __construct(
        private readonly FtthNodeService $service,
        private readonly FtthTopologyService $topology,
        private readonly FtthPortService $ports,
        private readonly OdpPhotoService $photos,
    ) {}

    public function index(Request $request, string $type): Response|JsonResponse
    {
        $model = $this->service->modelFor($type);
        $nodes = $model::query()
            ->with('olt:id,name')
            ->withCount([
                'ports',
                'ports as used_ports_count' => fn ($query) => $query->where('status', 'used'),
                // Sumber port bisa PON OLT, port perangkat lain, atau teks bebas:
                // hitung tautan masuk + port yang punya `source_label`.
                'inboundLinks as source_count' => fn ($query) => $query->whereNotNull('to_port_no'),
                'ports as labeled_source_count' => fn ($query) => $query->whereNotNull('source_label'),
            ])
            ->orderBy('name')
            ->get();

        $parents = $this->topology->parentMap($nodes);
        $children = $this->topology->childCounts();
        $onuTotals = $this->topology->onuCounts($nodes);

        $api = $request->routeIs('api.ftth.nodes.*');
        $rows = $nodes->map(fn (FtthNode $node) => $this->serializeSummary(
            $node,
            $parents[$node->id] ?? null,
            $children[$node->id] ?? 0,
            $onuTotals[$node->id] ?? 0,
            $api,
        ))->values();

        if ($api) {
            return response()->json(['ok' => true, 'data' => $rows]);
        }

        // OTB punya halaman sendiri (tampilan lama dipertahankan); ODC mengikuti halaman ODP.
        return Inertia::render($type === FtthNode::TYPE_OTB ? 'Ftth/OtbIndex' : 'Ftth/NodeIndex', [
            'type' => $type,
            'type_label' => FtthNode::TYPES[$type],
            'nodes' => $rows,
            'olts' => $this->oltOptions(),
            'parent_candidates' => $this->parentCandidates(),
            'port_presets' => FtthNode::PORT_PRESETS,
            'splitter_ratios' => FtthNode::SPLITTER_RATIOS,
            'connector_types' => FtthNode::CONNECTOR_TYPES,
            'upstream_kinds' => collect(FtthNode::UPSTREAM_KINDS)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'link_kinds' => collect(FtthNode::LINK_KINDS)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'color_palette' => OdpColors::PALETTE,
            'color_default' => OdpColors::DEFAULT,
        ]);
    }

    public function show(Request $request, FtthNode $node): Response|JsonResponse
    {
        $api = $request->routeIs('api.ftth.nodes.*');
        $node->load(['olt:id,name', 'creator:id,name', 'ports', 'inboundLinks.fromNode', 'inboundLinks.fromOlt', 'outboundLinks.toNode']);

        // Sumber per port (OTB/ODC): PON OLT, port perangkat lain, atau teks bebas.
        $portSources = $node->type === FtthNode::TYPE_OTB ? $this->service->portSources($node) : [];

        $parents = $this->topology->parentMap(collect([$node]));
        $onuTotals = $this->topology->onuCounts(collect([$node]));

        $records = FtthRecord::query()
            ->where(function ($query) use ($node) {
                $query->where('ftth_node_id', $node->id);
                if ($node->isOdp()) {
                    $query->orWhere('odp_id', $node->id);
                }
            })
            ->with('user:id,name')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (FtthRecord $record) => [
                'id' => $record->id,
                'title' => $record->title,
                'category' => $record->category,
                'category_label' => $record->category_label,
                'description' => $record->description,
                'author_name' => $record->author_name,
                'photo_url' => route($api ? 'api.ftth-records.photo' : 'ftth-records.photo', $record->id),
                'created_at_human' => $record->created_at?->diffForHumans(),
                'created_at_formatted' => $record->created_at?->translatedFormat('d M Y, H:i'),
            ])
            ->values();

        $onuCount = $node->isOdp()
            // Rute generik memuat model dasar FtthNode (bukan Odp) — `links()` hanya ada di
            // Odp, jadi dulu detail ODP selalu error 500. Hitung langsung dari tabel relasi.
            ? OnuOdpLink::query()->where('odp_id', $node->id)->count()
            : ($onuTotals[$node->id] ?? 0);

        // ONU per anak (untuk baris topologi per port: OLT → port OTB → ODC/ODP).
        $childNodes = $node->outboundLinks->pluck('toNode')->filter();
        $childOnuTotals = $this->topology->onuCounts($childNodes);
        $childChildCounts = $this->topology->childCounts();

        // Tujuan tiap port (anak yang digantung di port itu) untuk rantai jalur yang bisa
        // diklik: port OTB → ODC (n ODP · m ONU) → ODP → ONU.
        // Satu port OTB bisa membawa beberapa ODC/ODP → daftar per port.
        $childrenByPort = [];
        foreach ($node->outboundLinks as $link) {
            if ($link->from_port_no === null || $link->toNode === null) {
                continue;
            }
            $child = $link->toNode;
            $childrenByPort[(int) $link->from_port_no][] = [
                'id' => $child->id,
                'name' => $child->name,
                'type' => $child->type,
                'type_label' => $child->type_label,
                'link_id' => $link->id,
                // Tautan feeder ke port perangkat lain (OTB→OTB) mencatat port tujuannya.
                'port_no' => $link->to_port_no,
                'onu_count' => $childOnuTotals[(int) $child->id] ?? 0,
                'children_count' => $childChildCounts[(int) $child->id] ?? 0,
            ];
        }

        $parent = $parents[$node->id] ?? null;

        $detail = [
            'node' => [
                ...$this->serializeDetail($node, count($portSources), $api),
                // Bentuk sama dengan daftar (`node.parent`) supaya form edit terisi induknya.
                'parent' => $parent === null ? null : [
                    'id' => $parent['node']?->id,
                    'name' => $parent['node']?->name,
                    'type_label' => $parent['node']?->type_label,
                    'port_no' => $parent['port_no'],
                ],
                'onu_total' => $onuCount,
                // Pilihan "port perangkat lain" di editor sumber port OTB (dulu tak dikirim
                // → dropdown selalu kosong).
                'source_candidates' => ! $api && $node->type === FtthNode::TYPE_OTB ? $this->sourceCandidates($node) : [],
                // ODP: jumlah ODP se-PON port untuk label saklar warna "se-port" (sama
                // dengan modal warna di peta & halaman ODP).
                'port_odp_count' => $node->isOdp() && $node->slot !== null && $node->port !== null
                    ? FtthNode::query()->where('type', FtthNode::TYPE_ODP)->where('snmp_olt_id', $node->snmp_olt_id)
                        ->where('slot', $node->slot)->where('port', $node->port)->count()
                    : 1,
            ],
            'ports' => $node->ports->map(fn (FtthPort $port) => [
                ...$this->serializePort($port, $portSources[$port->port_no] ?? null, $port->source_label),
                'children' => $childrenByPort[(int) $port->port_no] ?? [],
            ])->values(),
            'inbound' => $node->inboundLinks->map(fn (FtthLink $link) => $this->serializeLink($link, inbound: true))->values(),
            'outbound' => $node->outboundLinks->map(fn (FtthLink $link) => $this->serializeLink(
                $link,
                inbound: false,
                otherOnuCount: $childOnuTotals[(int) $link->to_node_id] ?? 0,
            ))->values(),
            'parent' => $parent,
            'onu_total' => $onuCount,
            'trace' => collect($this->topology->trace($node))
                ->map(fn (array $step) => [
                    'id' => $step['node']->id,
                    'name' => $step['node']->name,
                    'type' => $step['node']->type,
                    'type_label' => $step['node']->type_label,
                    'port_no' => $step['port_no'],
                    'parent_port_no' => $step['parent_port_no'] ?? null,
                    'kind' => $step['kind'],
                ])->values(),
            'records' => $records,
        ];

        if ($api) {
            // Induk ringkas sudah ada di node. Objek Eloquent penuh hanya dipakai halaman web.
            unset($detail['parent']);

            return response()->json(['ok' => true, 'data' => $detail]);
        }

        return Inertia::render('Ftth/NodeShow', [
            ...$detail,
            'parent_options' => $this->parentOptions($node),
            'parent_candidates' => $this->parentCandidates(),
            'olts' => $this->oltOptions(),
            'port_presets' => FtthNode::PORT_PRESETS,
            'splitter_ratios' => FtthNode::SPLITTER_RATIOS,
            'connector_types' => FtthNode::CONNECTOR_TYPES,
            'upstream_kinds' => collect(FtthNode::UPSTREAM_KINDS)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'link_kinds' => collect(FtthNode::LINK_KINDS)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'statuses' => collect(FtthNode::STATUSES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'port_statuses' => collect(FtthPort::STATUSES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            'color_palette' => OdpColors::PALETTE,
            'color_default' => OdpColors::DEFAULT,
        ]);
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        $data = $this->validated($request, $type, creating: true);

        // OLT acuan opsional untuk OTB (standalone); bila diisi harus dalam cakupan pengguna.
        if (! empty($data['snmp_olt_id'])) {
            $this->service->oltOrFail((int) $data['snmp_olt_id']);
        } else {
            // Perangkat tanpa OLT masuk workspace pembuatnya: partner (atau partner induk
            // sub-operator); staf Pusat = milik Pusat. Dulu sub-operator jatuh ke Pusat.
            $data['owner_user_id'] = $request->user()?->workspaceOwnerId();
        }

        $node = $this->service->create($type, $data, $request->user()?->id);

        AuditLogger::log(
            AuditLog::EVENT_CREATED,
            $node,
            ['type' => $node->type, 'name' => $node->name, 'olt_id' => $node->snmp_olt_id],
            'Menambah '.$node->type_label.' '.$node->name,
        );

        // Dibuat dari Peta ONU (mode Tambah Pin) → kembali ke peta supaya pin barunya langsung
        // terlihat, bukan berpindah ke halaman detail perangkat.
        if ($request->boolean('from_map')) {
            return back()->with('success', __('ftth.flash_saved', ['type' => FtthNode::TYPES[$type]]));
        }

        return redirect()->route('ftth.show', $node->id)
            ->with('success', __('ftth.flash_saved', ['type' => FtthNode::TYPES[$type]]));
    }

    public function update(Request $request, FtthNode $node): RedirectResponse
    {
        $data = $this->validated($request, $node->type, creating: false, node: $node);

        if (! empty($data['snmp_olt_id'])) {
            $this->service->oltOrFail((int) $data['snmp_olt_id']);
            $data['owner_user_id'] = null;
        } elseif (array_key_exists('snmp_olt_id', $data)) {
            // OLT dikosongkan → perangkat tetap di workspace pengubahnya, bukan jatuh ke Pusat.
            $data['owner_user_id'] = $request->user()?->workspaceOwnerId();
        }

        $this->service->update($node, $data, $request->user()?->id);

        AuditLogger::log(
            AuditLog::EVENT_UPDATED,
            $node,
            ['name' => $node->name, 'type' => $node->type],
            'Memperbarui '.$node->type_label.' '.$node->name,
        );

        // OTB tidak memakai induk perangkat (sumbernya per port), jadi jangan sentuh
        // tautan port-nya. `attachParent` juga sudah dibatasi ke tautan tingkat perangkat.
        // Lepas induk eksplisit (tombol "Lepas induk"). Sengaja lewat penanda tersendiri:
        // `parent_id` kosong dari form edit biasa tidak boleh memutus induk diam-diam.
        if ($request->boolean('detach_parent') && $node->type !== FtthNode::TYPE_OTB) {
            $this->service->attachParent($node->refresh(), null, null, null, $request->user()?->id);
            AuditLogger::log(AuditLog::EVENT_UPDATED, $node, ['parent_id' => null], 'Melepas induk '.$node->type_label.' '.$node->name);

            return back()->with('success', __('ftth.flash_child_removed'));
        }

        if ($request->filled('parent_id') && $node->type !== FtthNode::TYPE_OTB) {
            AuditLogger::log(
                AuditLog::EVENT_UPDATED,
                $node,
                ['parent_id' => $data['parent_id'] ?? null, 'parent_port_no' => $data['parent_port_no'] ?? null],
                'Mengubah induk '.$node->type_label.' '.$node->name,
            );
            $this->service->attachParent(
                $node->refresh(),
                (int) $data['parent_id'],
                isset($data['parent_port_no']) ? (int) $data['parent_port_no'] : null,
                $data['parent_kind'] ?? null,
                $request->user()?->id,
            );
        }

        // Hanya mengubah kunci posisi (dari peta) → pesan khusus, bukan "diperbarui".
        if ($request->has('locked') && ! $request->hasAny(['name', 'latitude', 'longitude', 'code', 'notes', 'port_count'])) {
            return back()->with('success', $node->locked ? __('flash.node_locked') : __('flash.node_unlocked'));
        }

        // Perubahan hanya koordinat (geser pin) sengaja tanpa flash.
        if (! $request->hasAny(['name', 'code', 'port_count', 'status', 'splitter_ratio', 'connector_type', 'address', 'installed_at', 'notes', 'locked'])) {
            return back();
        }

        return back()->with('success', __('ftth.flash_updated', ['type' => $node->type_label]));
    }

    public function destroy(Request $request, FtthNode $node): RedirectResponse
    {
        $type = $node->type;
        AuditLogger::log(
            AuditLog::EVENT_DELETED,
            $node,
            ['type' => $node->type, 'name' => $node->name],
            'Menghapus '.$node->type_label.' '.$node->name,
        );
        $this->service->delete($node);

        return redirect()->route($type === FtthNode::TYPE_ODP ? 'odp.index' : $type.'.index')
            ->with('success', __('ftth.flash_deleted', ['type' => FtthNode::TYPES[$type] ?? 'Node']));
    }

    /**
     * JSON anak langsung + kandidat untuk modal "Kelola ODP/anak".
     *
     * OTB boleh membawahi ODC atau ODP (urutan fleksibel); ODC hanya ODP. Kandidat
     * menyertakan induk saat ini supaya operator tahu bila ODP akan dipindah.
     */
    public function children(FtthNode $node): JsonResponse
    {
        $links = $node->outboundLinks()->with('toNode')->get();
        $childNodes = $links->pluck('toNode')->filter();

        $allowed = match ($node->type) {
            FtthNode::TYPE_OTB => [FtthNode::TYPE_ODC, FtthNode::TYPE_ODP],
            FtthNode::TYPE_ODC => [FtthNode::TYPE_ODP],
            default => [],
        };

        $descendants = $this->topology->descendantMap()[$node->id] ?? [];
        $excluded = array_merge($childNodes->pluck('id')->all(), [$node->id], $descendants);

        // Sumber tiap port (PON OLT) — kandidat anak DISARING per port supaya ODP/ODC yang
        // digantung benar-benar berada di OLT/PON yang sama dengan sumber port itu.
        $sources = $this->service->portSources($node);
        // Port OTB/ODC boleh membawa banyak anak: yang "penuh" hanya port feeder (sumber
        // port perangkat lain).
        $childCountByPort = $links->whereNull('to_port_no')->whereNotNull('from_port_no')
            ->countBy(fn (FtthLink $link) => (int) $link->from_port_no)->all();
        $ownedPorts = $links->whereNotNull('to_port_no')->pluck('from_port_no')->filter()->map(fn ($no) => (int) $no)->all();

        $candidates = $allowed === []
            ? collect()
            : FtthNode::query()
                ->whereIn('type', $allowed)
                ->whereNotIn('id', $excluded)
                ->orderBy('name')
                ->get();

        // Untuk node tunggal-sumber (ODC), kandidat disaring memakai sumber perangkat itu
        // sendiri; OTB disaring per port (di bawah).
        $endpointCache = [];
        $nodeEndpoint = $node->type === FtthNode::TYPE_OTB ? null : $this->endpointFor($this->service->sourceOf($node), $endpointCache);

        $all = $childNodes->concat($candidates);
        $onuCounts = $this->topology->onuCounts($all);
        $parents = $this->topology->parentMap($all);
        // Nama OLT anak DAN OLT sumber port (agar chip sumber bisa menampilkan namanya).
        $oltIds = $all->pluck('snmp_olt_id')->filter()->unique()
            ->merge(collect($candidates->pluck('snmp_olt_id'))->filter())
            ->values()->all();
        $oltNames = SnmpOlt::query()->whereIn('id', $oltIds)->pluck('name', 'id');

        $row = function (FtthNode $child, ?int $portNo = null) use ($onuCounts, $parents, $oltNames): array {
            $parent = $parents[$child->id] ?? null;

            return [
                'id' => $child->id,
                'name' => $child->name,
                'code' => $child->code,
                'type' => $child->type,
                'type_label' => $child->type_label,
                'snmp_olt_id' => $child->snmp_olt_id,
                'olt_name' => $child->snmp_olt_id !== null ? ($oltNames[$child->snmp_olt_id] ?? null) : null,
                'slot' => $child->slot,
                'port' => $child->port,
                'port_no' => $portNo,
                'port_count' => $child->port_count,
                'onu_count' => $onuCounts[$child->id] ?? 0,
                'current_parent' => $parent === null ? null : [
                    'id' => $parent['node']?->id,
                    'name' => $parent['node']?->name,
                    'type_label' => $parent['node']?->type_label,
                    'port_no' => $parent['port_no'],
                ],
            ];
        };

        // Kandidat per port: cocok bila OLT & PON sumbernya sama (perangkat tanpa PON/OLT
        // atau sumber teks bebas tetap ditawarkan — akan diperiksa service saat disimpan).
        $matches = function (FtthNode $child, ?array $source) use (&$endpointCache): bool {
            return $this->matchesEndpoint($child, $this->endpointFor($source, $endpointCache));
        };

        $matchesNode = function (FtthNode $child) use ($nodeEndpoint, &$endpointCache): bool {
            return $this->matchesEndpoint($child, $nodeEndpoint);
        };

        $scopedCandidates = $nodeEndpoint === null
            ? $candidates
            : $candidates->filter($matchesNode)->values();

        $candidatesByPort = [];
        foreach ($sources as $portNo => $source) {
            $list = $candidates->filter(fn (FtthNode $child) => $matches($child, $source))->values();

            if ($list->isNotEmpty()) {
                $candidatesByPort[(string) $portNo] = $list->map(fn (FtthNode $child) => $row($child))->all();
            }
        }

        return response()->json([
            'children' => $links
                ->filter(fn (FtthLink $link) => $link->toNode !== null)
                ->map(fn (FtthLink $link) => [
                    'link_id' => $link->id,
                    ...$row($link->toNode, $link->from_port_no),
                ])
                ->values(),
            'candidates' => $scopedCandidates->map(fn (FtthNode $child) => $row($child))->values(),
            'candidates_by_port' => $candidatesByPort,
            'ports' => $node->ports()->get()->map(fn (FtthPort $port) => [
                'port_no' => $port->port_no,
                'label' => $port->label,
                'description' => $port->description,
                'status' => $port->status,
                'occupied' => in_array((int) $port->port_no, $ownedPorts, true),
                'child_count' => $childCountByPort[(int) $port->port_no] ?? 0,
                'source' => $sources[$port->port_no] ?? ($port->source_label !== null
                    ? ['kind' => 'label', 'label' => $port->source_label, 'olt_name' => null, 'slot' => null, 'port' => null, 'node_name' => null, 'node_port_no' => null]
                    : null),
            ])->values(),
            'node' => [
                'id' => $node->id,
                'name' => $node->name,
                'type' => $node->type,
                'type_label' => $node->type_label,
                'snmp_olt_id' => $node->snmp_olt_id,
                'slot' => $node->slot,
                'port' => $node->port,
                'source' => $this->service->sourceOf($node),
                'source_candidates' => $this->sourceCandidates($node),
            ],
        ]);
    }

    /**
     * Perangkat yang boleh dipakai sebagai SUMBER port (OTB/ODC/ODP lain di instance ini).
     *
     * @return Collection<int, array{id:int,name:string,type:string,type_label:string,port_count:?int}>
     */
    private function sourceCandidates(FtthNode $node): Collection
    {
        return FtthNode::query()
            ->whereKeyNot($node->id)
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'port_count'])
            ->map(fn (FtthNode $row) => [
                'id' => $row->id,
                'name' => $row->name,
                'type' => $row->type,
                'type_label' => $row->type_label,
                'port_count' => $row->port_count,
            ])
            ->values();
    }

    /**
     * Cocokkan anak dengan titik akhir PON: OLT harus sama, dan PON harus sama bila
     * keduanya punya nomor PON. Perangkat tanpa OLT/PON tetap ditawarkan.
     *
     * @param  array{olt_id:?int,slot:?int,port:?int}|null  $endpoint
     */
    private function matchesEndpoint(FtthNode $child, ?array $endpoint): bool
    {
        if ($endpoint === null || ($endpoint['olt_id'] ?? null) === null) {
            return true;
        }

        if ($child->snmp_olt_id !== null && (int) $child->snmp_olt_id !== (int) $endpoint['olt_id']) {
            return false;
        }

        if (($endpoint['slot'] ?? null) === null || ($endpoint['port'] ?? null) === null || $child->slot === null || $child->port === null) {
            return true;
        }

        return (int) $child->slot === (int) $endpoint['slot'] && (int) $child->port === (int) $endpoint['port'];
    }

    /**
     * Titik akhir PON terkait sebuah sumber (dipakai menyaring kandidat anak), dengan memo.
     *
     * @param  array<string, mixed>|null  $source
     * @param  array<string, array{olt_id:?int,slot:?int,port:?int}|null>  $cache
     * @return array{olt_id:?int,slot:?int,port:?int}|null
     */
    private function endpointFor(?array $source, array &$cache): ?array
    {
        // Kunci = perangkat + PORT sumber: dua port perangkat yang sama bisa berasal
        // dari PON berbeda (dulu kunci hanya node_id → kandidat port 2 memakai PON port 1).
        $key = (int) ($source['node_id'] ?? 0) > 0
            ? $source['node_id'].':'.($source['node_port_no'] ?? '')
            : null;

        if ($key !== null) {
            if (! array_key_exists($key, $cache)) {
                $cache[$key] = $this->service->oltEndpointOf($source);
            }

            return $cache[$key];
        }

        return $this->service->oltEndpointOf($source);
    }

    public function storeChild(Request $request, FtthNode $node): RedirectResponse
    {
        // OTB punya banyak port: anak WAJIB digantung di salah satu port (untuk ODC
        // opsional, karena ODC hanya satu jalur hulu).
        $portRule = $node->type === FtthNode::TYPE_OTB ? 'required' : 'nullable';

        $data = $request->validate([
            'child_id' => ['required', 'integer', 'exists:ftth_nodes,id'],
            'port_no' => [$portRule, 'integer', 'min:1', 'max:1024'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', array_keys(FtthNode::LINK_KINDS))],
        ]);

        $child = FtthNode::query()->findOrFail((int) $data['child_id']);
        $portNo = isset($data['port_no']) ? (int) $data['port_no'] : null;

        $this->service->attachParent(
            $child,
            $node->id,
            $portNo,
            $data['kind'] ?? null,
            $request->user()?->id,
        );

        AuditLogger::log(
            AuditLog::EVENT_UPDATED,
            $child,
            ['parent_id' => $node->id, 'parent_port_no' => $portNo],
            'Menambahkan '.$child->type_label.' '.$child->name.' di port '.($portNo ?? '-').' '.$node->name,
        );

        return back()->with('success', __('ftth.flash_child_added', ['name' => $child->name, 'parent' => $node->name]));
    }

    public function destroyChild(Request $request, FtthLink $link): RedirectResponse
    {
        $parent = $link->fromNode;
        $child = $link->toNode;

        $this->service->detachLink($link);

        if ($parent !== null && $child !== null) {
            AuditLogger::log(
                AuditLog::EVENT_UPDATED,
                $child,
                ['parent_id' => null],
                'Melepas '.$child->name.' dari '.$parent->name,
            );
        }

        return back()->with('success', __('ftth.flash_child_removed'));
    }

    public function updatePort(Request $request, FtthNode $node, FtthPort $port): RedirectResponse
    {
        // Cek kepemilikan port PALING AWAL — dulu sumber port sudah tertulis ke port
        // bernomor sama di node ini sebelum `FtthPortService::update` menolak 404.
        abort_unless((int) $port->node_id === (int) $node->id, 404);

        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', array_keys(FtthPort::STATUSES))],
            'label' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:255'],
            'splitter_ratio' => ['nullable', 'string', 'in:'.implode(',', FtthNode::SPLITTER_RATIOS)],
            'notes' => ['nullable', 'string', 'max:500'],
            // Jenis jalur (FTTH/PTP/TV/mitra/distribusi/lainnya) + tujuan bebas.
            'service' => ['nullable', 'string', 'in:'.implode(',', FtthPort::SERVICES)],
            'target_label' => ['nullable', 'string', 'max:128'],
            // Sumber port OPSIONAL dan multi-jenis (lihat FtthNodeService::setPortSource).
            'source_kind' => ['nullable', 'string', 'in:none,olt_pon,node_port,label'],
            'source_olt_id' => ['nullable', 'integer', 'exists:snmp_olts,id'],
            'source_slot' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'source_port' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'source_node_id' => ['nullable', 'integer', 'exists:ftth_nodes,id'],
            'source_node_port_no' => ['nullable', 'integer', 'min:1', 'max:1024'],
            'source_label' => ['nullable', 'string', 'max:128'],
        ]);

        // URUTAN PENTING: sumber diproses LEBIH DULU (ia bisa menurunkan status port
        // menjadi kosong saat tautan dilepas), baru atribut port disimpan — sehingga
        // pilihan status dari operator selalu menjadi penentu terakhir.
        if ($request->hasAny(['source_kind', 'source_olt_id', 'source_node_id', 'source_label', 'source_slot', 'source_port'])) {
            $this->service->setPortSource($node, $port->port_no, [
                'kind' => $data['source_kind'] ?? null,
                'olt_id' => $data['source_olt_id'] ?? null,
                'slot' => $data['source_slot'] ?? null,
                'port' => $data['source_port'] ?? null,
                'node_id' => $data['source_node_id'] ?? null,
                'node_port_no' => $data['source_node_port_no'] ?? null,
                'label' => $data['source_label'] ?? null,
            ], $request->user()?->id);
        }

        // Tanpa `status` di request → status mengikuti keadaan tautan (naik ke `used`
        // bila ada tautan), tanpa menurunkan pilihan manual.
        if (! array_key_exists('status', $data)) {
            $this->ports->refresh($node, $port->refresh()->port_no, downgrade: false);
        }

        $this->ports->update($node, $port, $data);

        AuditLogger::log(
            AuditLog::EVENT_UPDATED,
            $node,
            ['port_no' => $port->port_no, 'status' => $port->status],
            'Memperbarui port '.$port->port_no.' '.$node->name,
        );

        return back()->with('success', __('ftth.flash_port_updated', ['port' => $port->port_no]));
    }

    public function storePhoto(Request $request, FtthNode $node): RedirectResponse
    {
        $request->validate(OdpPhotoService::rules());
        $this->photos->store($node, $request->file('photo'));

        AuditLogger::log(AuditLog::EVENT_UPDATED, $node, ['photo' => 'diunggah'], 'Mengunggah foto '.$node->name);

        return back()->with('success', __('ftth.flash_photo_saved'));
    }

    public function destroyPhoto(FtthNode $node): RedirectResponse
    {
        $this->photos->delete($node);
        AuditLogger::log(AuditLog::EVENT_UPDATED, $node, ['photo' => 'dihapus'], 'Menghapus foto '.$node->name);

        return back()->with('success', __('ftth.flash_photo_deleted'));
    }

    /**
     * Ganti warna pin perangkat (OTB/ODC/ODP) di peta — satu perangkat, tanpa semantik
     * "se-PON-port" milik ODP (warna ODP mengelompokkan port; warna OTB/ODC murni penanda).
     */
    public function color(Request $request, FtthNode $node): RedirectResponse
    {
        $data = $request->validate(OdpColors::RULES);

        $color = ($data['random'] ?? false)
            ? OdpColors::PALETTE[array_rand(OdpColors::PALETTE)]
            : OdpColors::normalize($data['color'] ?? null);

        $node->color = $color;
        $node->save();

        AuditLogger::log(AuditLog::EVENT_UPDATED, $node, ['color' => $color], 'Mengubah warna pin '.$node->name);

        return back()->with('success', __('ftth.flash_color_updated'));
    }

    public function photo(FtthNode $node): BinaryFileResponse
    {
        $path = $this->photos->absolutePath($node);
        abort_if($path === null, 404);

        return response()->file($path, ['Cache-Control' => 'private, max-age=604800']);
    }

    /**
     * JSON jalur untuk panel "Telusuri Jalur" di peta.
     */
    public function trace(FtthNode $node): JsonResponse
    {
        return response()->json([
            'data' => collect($this->topology->trace($node))
                ->map(fn (array $step) => [
                    'id' => $step['node']->id,
                    'name' => $step['node']->name,
                    'type' => $step['node']->type,
                    'type_label' => $step['node']->type_label,
                    'port_no' => $step['port_no'],
                    'parent_port_no' => $step['parent_port_no'] ?? null,
                    'kind' => $step['kind'],
                ])->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, string $type, bool $creating, ?FtthNode $node = null): array
    {
        // PENTING: pada UPDATE, field opsional yang dikirim kosong menjadi `null`, jadi
        // aturannya WAJIB ber-`nullable` — `sometimes` saja + `string` menolak null dan
        // membuat seluruh form gagal simpan (regresi 16 Nov 2026: edit OTB tak pernah bisa).
        $required = $creating ? 'required' : 'sometimes';
        $optional = $creating ? ['nullable'] : ['sometimes', 'nullable'];

        // OTB berdiri sendiri: OLT acuan tidak wajib (sumber fiber diatur per port).
        $oltRule = $type === FtthNode::TYPE_OTB
            ? [...$optional]
            : [$required, 'nullable', 'integer', 'exists:snmp_olts,id'];

        $data = $request->validate([
            'name' => [$required, 'string', 'max:128'],
            'code' => [...$optional, 'string', 'max:64', $this->uniqueCodeRule($request, $type, $node)],
            'snmp_olt_id' => $oltRule,
            'slot' => [...$optional, 'integer', 'min:0', 'max:65535'],
            'port' => [...$optional, 'integer', 'min:0', 'max:65535'],
            'upstream_kind' => [...$optional, 'string', 'in:'.implode(',', array_keys(FtthNode::UPSTREAM_KINDS))],
            'upstream_label' => [...$optional, 'string', 'max:128'],
            'port_count' => [...$optional, 'integer', 'min:1', 'max:1024'],
            'splitter_ratio' => [...$optional, 'string', 'in:'.implode(',', FtthNode::SPLITTER_RATIOS)],
            'connector_type' => [...$optional, 'string', 'in:'.implode(',', FtthNode::CONNECTOR_TYPES)],
            'status' => [...$optional, 'string', 'in:'.implode(',', array_keys(FtthNode::STATUSES))],
            'latitude' => [...$optional, 'numeric', 'between:-90,90'],
            'longitude' => [...$optional, 'numeric', 'between:-180,180'],
            'address' => [...$optional, 'string', 'max:255'],
            'installed_at' => [...$optional, 'date'],
            'notes' => [...$optional, 'string', 'max:2000'],
            'color' => [...$optional, 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'locked' => [...$optional, 'boolean'],
            'parent_id' => [...$optional, 'integer', 'exists:ftth_nodes,id'],
            'parent_port_no' => [...$optional, 'integer', 'min:1', 'max:1024'],
            'parent_kind' => [...$optional, 'string', 'in:'.implode(',', array_keys(FtthNode::LINK_KINDS))],
        ]);

        // Sumber bawaan = PON OLT (kecuali OTB yang berdiri sendiri).
        $upstream = $data['upstream_kind'] ?? null;
        if ($upstream === null && $creating && $type !== FtthNode::TYPE_OTB) {
            $upstream = 'olt_pon';
        }
        if ($upstream === 'olt_pon') {
            $hasSlot = array_key_exists('slot', $data) && $data['slot'] !== null;
            $hasPort = array_key_exists('port', $data) && $data['port'] !== null;
            if ($creating && (! $hasSlot || ! $hasPort)) {
                throw ValidationException::withMessages([
                    'port' => __('ftth.olt_port_required'),
                ]);
            }
        }

        if ($creating && $type !== FtthNode::TYPE_ODP && empty($data['port_count'])) {
            throw ValidationException::withMessages([
                'port_count' => __('ftth.port_count_required'),
            ]);
        }

        if ($creating || array_key_exists('upstream_kind', $data)) {
            $data['upstream_kind'] = $upstream ?: null;
        }

        if (array_key_exists('color', $data)) {
            $data['color'] = OdpColors::normalize($data['color']);
        }

        return $data;
    }

    /**
     * Kode aset unik per (OLT, tipe) — sama dengan indeks unik DB, supaya kode kembar
     * jadi pesan validasi, bukan error 500. Perangkat tanpa OLT dicek di antara
     * perangkat tanpa OLT (indeks DB tak menjaga NULL).
     */
    private function uniqueCodeRule(Request $request, string $type, ?FtthNode $node): Unique
    {
        $oltId = $request->exists('snmp_olt_id') ? $request->input('snmp_olt_id') : $node?->snmp_olt_id;

        $rule = Rule::unique('ftth_nodes', 'code')->where('type', $type);
        if ($oltId === null || $oltId === '') {
            // Tanpa OLT: unik di dalam workspace yang sama saja (jangan bocorkan kode
            // perangkat milik workspace lain lewat pesan "sudah dipakai").
            $owner = $node !== null && $node->snmp_olt_id === null
                ? $node->owner_user_id
                : $request->user()?->workspaceOwnerId();
            $rule = $rule->whereNull('snmp_olt_id');
            $rule = $owner === null ? $rule->whereNull('owner_user_id') : $rule->where('owner_user_id', (int) $owner);
        } else {
            $rule = $rule->where('snmp_olt_id', (int) $oltId);
        }

        return $node !== null ? $rule->ignore($node->id) : $rule;
    }

    /**
     * Pilihan OLT + PON port (bentuk sama dengan halaman ODP) untuk dropdown form.
     *
     * @return Collection<int, array{id:int,name:string,ports:list<array{slot:int,port:int,label:?string}>}>
     */
    private function oltOptions(): Collection
    {
        $olts = SnmpOlt::query()->orderBy('name')->get([
            'id', 'name', 'vendor', 'last_test_result->ports as ports',
            'last_test_result->system->sys_descr as sys_descr',
            'last_test_result->system->sys_object_id as sys_object_id',
        ]);
        $labels = OltPortLabel::query()
            ->whereIn('snmp_olt_id', $olts->pluck('id'))
            ->get(['snmp_olt_id', 'slot', 'port', 'label'])
            ->groupBy('snmp_olt_id');

        return $olts->map(fn (SnmpOlt $olt) => [
            'id' => $olt->id,
            'name' => $olt->name,
            'ports' => $this->portChoices($olt->getAttribute('ports'), $labels->get($olt->id)),
            // Prefix rute halaman OLT per merek (ZTE/C-Data/HiOSO/HSGQ) — dulu tautan
            // topologi selalu ke `smartolt.detail` (halaman ZTE) untuk semua OLT.
            'route_prefix' => SmartOltSupport::inventoryRoutePrefix(SmartOltSupport::driverKey(
                $olt,
                $this->jsonScalar($olt->getAttribute('sys_descr')),
                $this->jsonScalar($olt->getAttribute('sys_object_id')),
            )),
        ])->values();
    }

    /** Nilai skalar dari kolom hasil `json->path` (pgsql bisa mengembalikan string ber-kutip JSON). */
    private function jsonScalar(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_string($decoded) ? $decoded : $value;
    }

    /**
     * @param  Collection<int, OltPortLabel>|null  $labels
     * @return list<array{slot:int,port:int,label:?string}>
     */
    private function portChoices(mixed $raw, ?Collection $labels): array
    {
        $ports = is_string($raw) ? json_decode($raw, true) : $raw;
        $nmsLabels = ($labels ?? collect())->mapWithKeys(fn (OltPortLabel $label) => ["{$label->slot}/{$label->port}" => $label->label]);

        return collect(is_array($ports) ? $ports : [])
            ->filter(fn ($port) => is_array($port) && is_numeric($port['slot'] ?? null) && is_numeric($port['port'] ?? null))
            ->map(function (array $port) use ($nmsLabels) {
                $key = (int) $port['slot'].'/'.(int) $port['port'];
                $descr = trim((string) ($port['if_descr'] ?? ''));
                if (in_array(strtolower($descr), [strtolower((string) ($port['name'] ?? '')), strtolower((string) ($port['if_name'] ?? ''))], true)) {
                    $descr = '';
                }

                return [
                    'slot' => (int) $port['slot'],
                    'port' => (int) $port['port'],
                    'label' => ($descr ?: ($nmsLabels[$key] ?? null)) ?: null,
                ];
            })
            ->unique(fn ($port) => "{$port['slot']}/{$port['port']}")
            ->sortBy([['slot', 'asc'], ['port', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Semua node (ringkas) untuk dropdown induk di form. Penyaringan per OLT/tipe
     * dilakukan di klien supaya satu prop cukup untuk halaman daftar & detail.
     *
     * @return Collection<int, array{id:int,name:string,type:string,type_label:string,snmp_olt_id:int,port_count:?int}>
     */
    private function parentCandidates(): Collection
    {
        return FtthNode::query()
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'snmp_olt_id', 'port_count'])
            ->map(fn (FtthNode $node) => [
                'id' => $node->id,
                'name' => $node->name,
                'type' => $node->type,
                'type_label' => $node->type_label,
                'snmp_olt_id' => $node->snmp_olt_id,
                'port_count' => $node->port_count,
            ])
            ->values();
    }

    /**
     * Induk yang boleh dipilih: tipe lebih hulu (bukan ODP), OLT sama, bukan dirinya/
     * keturunannya.
     *
     * @return Collection<int, array{id:int,name:string,type:string,type_label:string,port_count:?int}>
     */
    private function parentOptions(FtthNode $node): Collection
    {
        $rank = [FtthNode::TYPE_OTB => 0, FtthNode::TYPE_ODC => 1, FtthNode::TYPE_ODP => 2];
        $types = array_keys(array_filter($rank, fn ($value) => $value <= ($rank[$node->type] ?? 0)));
        $excluded = array_merge([$node->id], $this->topology->descendantMap()[$node->id] ?? []);

        // Sama dengan aturan service: OTB boleh lintas OLT (dan OTB tanpa OLT juga
        // ditawarkan); ODC harus satu OLT, atau tanpa OLT. Keturunan tak boleh jadi induk.
        return FtthNode::query()
            ->whereIn('type', array_values(array_diff($types, [FtthNode::TYPE_ODP])))
            ->whereNotIn('id', $excluded)
            ->where(function ($query) use ($node) {
                $query->where('type', FtthNode::TYPE_OTB)->orWhereNull('snmp_olt_id');
                if ($node->snmp_olt_id !== null) {
                    $query->orWhere('snmp_olt_id', $node->snmp_olt_id);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'port_count'])
            ->map(fn (FtthNode $parent) => [
                'id' => $parent->id,
                'name' => $parent->name,
                'type' => $parent->type,
                'type_label' => $parent->type_label,
                'port_count' => $parent->port_count,
            ])
            ->values();
    }

    /**
     * @param  array{node:?FtthNode,port_no:?int,kind:string,from_olt:?array}|null  $parent
     * @return array<string, mixed>
     */
    private function serializeSummary(FtthNode $node, ?array $parent, int $children, int $onuTotal, bool $api = false): array
    {
        return [
            'id' => $node->id,
            'type' => $node->type,
            'type_label' => $node->type_label,
            'name' => $node->name,
            'code' => $node->code,
            'snmp_olt_id' => $node->snmp_olt_id,
            'olt_name' => $node->olt?->name,
            'slot' => $node->slot,
            'port' => $node->port,
            // Untuk ODC/OTB slot/port = port OLT acuan; sumber switch dijelaskan label.
            'port_label' => $node->slot !== null && $node->port !== null
                ? "{$node->slot}/{$node->port}"
                : ($node->upstream_label ?: null),
            'upstream_kind' => $node->upstream_kind,
            'upstream_label' => $node->upstream_label,
            'source_count' => (int) ($node->source_count ?? 0),
            'labeled_source_count' => (int) ($node->labeled_source_count ?? 0),
            'port_count' => $node->port_count,
            'ports_count' => (int) ($node->ports_count ?? 0),
            'used_ports_count' => (int) ($node->used_ports_count ?? 0),
            'splitter_ratio' => $node->splitter_ratio,
            'connector_type' => $node->connector_type,
            'status' => $node->status,
            'status_label' => $node->status_label,
            'latitude' => $node->latitude,
            'longitude' => $node->longitude,
            'address' => $node->address,
            'color' => $node->color,
            'photo_url' => $this->photos->url($node, api: $api),
            'locked' => (bool) $node->locked,
            'notes' => $node->notes,
            'parent' => $parent === null ? null : [
                'id' => $parent['node']?->id,
                'name' => $parent['node']?->name,
                'type_label' => $parent['node']?->type_label,
                'port_no' => $parent['port_no'],
            ],
            'children_count' => $children,
            'onu_total' => $onuTotal,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDetail(FtthNode $node, int $sourceCount = 0, bool $api = false): array
    {
        return [
            'id' => $node->id,
            'type' => $node->type,
            'type_label' => $node->type_label,
            'name' => $node->name,
            'code' => $node->code,
            'snmp_olt_id' => $node->snmp_olt_id,
            'olt_name' => $node->olt?->name,
            'slot' => $node->slot,
            'port' => $node->port,
            'upstream_kind' => $node->upstream_kind,
            'upstream_label' => $node->upstream_label,
            'port_count' => $node->port_count,
            'splitter_ratio' => $node->splitter_ratio,
            'connector_type' => $node->connector_type,
            'status' => $node->status,
            'status_label' => $node->status_label,
            'latitude' => $node->latitude,
            'longitude' => $node->longitude,
            'address' => $node->address,
            'installed_at' => $node->installed_at?->toDateString(),
            'color' => $node->color,
            'photo_url' => $this->photos->url($node, api: $api),
            'locked' => (bool) $node->locked,
            'notes' => $node->notes,
            'created_by_name' => $node->creator?->name,
            'source_count' => $sourceCount,
            'created_at' => $node->created_at?->toISOString(),
            'created_at_formatted' => $node->created_at?->translatedFormat('d M Y, H:i'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePort(FtthPort $port, ?array $source = null, ?string $sourceLabel = null): array
    {
        $source ??= $sourceLabel !== null && trim($sourceLabel) !== ''
            ? ['kind' => 'label', 'label' => $sourceLabel, 'olt_name' => null, 'slot' => null, 'port' => null, 'node_name' => null, 'node_port_no' => null]
            : null;

        return [
            'id' => $port->id,
            'port_no' => $port->port_no,
            'label' => $port->label,
            'description' => $port->description,
            'source' => $source,
            'direction' => $port->direction,
            'status' => $port->status,
            'status_label' => $port->status_label,
            'splitter_ratio' => $port->splitter_ratio,
            'notes' => $port->notes,
            'service' => $port->service,
            'target_label' => $port->target_label,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLink(FtthLink $link, bool $inbound, ?int $otherOnuCount = null): array
    {
        $other = $inbound ? $link->fromNode : $link->toNode;

        return [
            'id' => $link->id,
            'kind' => $link->kind,
            'kind_label' => FtthNode::LINK_KINDS[$link->kind] ?? $link->kind,
            'port_no' => $inbound ? $link->to_port_no : $link->from_port_no,
            'other_port_no' => $inbound ? $link->from_port_no : $link->to_port_no,
            'status' => $link->status,
            'from_olt' => $link->from_kind === 'olt_pon'
                ? ['id' => $link->from_olt_id, 'name' => $link->fromOlt?->name, 'slot' => $link->from_slot, 'port' => $link->from_port]
                : null,
            'other' => $other === null ? null : [
                'id' => $other->id,
                'name' => $other->name,
                'type' => $other->type,
                'type_label' => $other->type_label,
                'onu_count' => $otherOnuCount ?? 0,
            ],
        ];
    }
}
