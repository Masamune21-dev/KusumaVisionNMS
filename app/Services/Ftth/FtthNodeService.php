<?php

namespace App\Services\Ftth;

use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthPort;
use App\Models\Odc;
use App\Models\Odp;
use App\Models\Otb;
use App\Models\SnmpOlt;
use App\Services\Odp\OdpPhotoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Operasi tulis inventaris FTTH (OTB/ODC/ODP): buat, ubah, hapus, port, dan induk.
 *
 * Aturan hierarki sengaja fleksibel (urutan boleh dilewati) tetapi tetap menjaga
 * integritas: induk tidak boleh ODP, tidak boleh lintas OLT, tidak boleh membentuk
 * siklus, dan satu port induk hanya boleh ditempati satu anak.
 */
class FtthNodeService
{
    public function __construct(
        private readonly FtthPortService $ports,
        private readonly FtthTopologyService $topology,
        private readonly OdpPhotoService $photos,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(string $type, array $data, ?int $userId = null): FtthNode
    {
        $model = $this->modelFor($type);

        return DB::transaction(function () use ($model, $type, $data, $userId) {
            $node = $model::query()->create([
                ...$this->attributes($data),
                'type' => $type,
                'upstream_kind' => $data['upstream_kind'] ?? (isset($data['slot'], $data['port']) ? 'olt_pon' : null),
                'created_by' => $userId,
            ]);

            $this->ports->sync($node);

            if (($data['parent_id'] ?? null) !== null) {
                $this->attachParent(
                    $node,
                    (int) $data['parent_id'],
                    isset($data['parent_port_no']) ? (int) $data['parent_port_no'] : null,
                    $data['parent_kind'] ?? null,
                    $userId,
                );
            }

            return $node->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(FtthNode $node, array $data, ?int $userId = null): FtthNode
    {
        return DB::transaction(function () use ($node, $data) {
            // `array_key_exists`, bukan `isset`: mengosongkan OLT (null) juga perubahan OLT.
            $newOltId = array_key_exists('snmp_olt_id', $data)
                ? ($data['snmp_olt_id'] !== null && $data['snmp_olt_id'] !== '' ? (int) $data['snmp_olt_id'] : null)
                : ($node->snmp_olt_id !== null ? (int) $node->snmp_olt_id : null);
            $oldOltId = $node->snmp_olt_id !== null ? (int) $node->snmp_olt_id : null;

            // OTB berdiri sendiri (anaknya boleh lintas OLT), jadi hanya ODC/ODP yang
            // terkunci OLT-nya selama masih punya tautan.
            if ($newOltId !== $oldOltId && $node->type !== FtthNode::TYPE_OTB && $this->hasLinks($node)) {
                throw ValidationException::withMessages([
                    'snmp_olt_id' => __('ftth.olt_change_blocked'),
                ]);
            }

            $node->fill($this->attributes($data));

            if (array_key_exists('upstream_kind', $data)) {
                $node->upstream_kind = $data['upstream_kind'] ?: null;
            }

            // Sumber OLT wajib punya PON port; sumber lain menyimpan label bebas.
            if ($node->upstream_kind === 'olt_pon' && ($node->slot === null || $node->port === null)) {
                throw ValidationException::withMessages([
                    'port' => __('ftth.olt_port_required'),
                ]);
            }

            $node->save();
            $this->ports->sync($node);

            return $node->refresh();
        });
    }

    public function delete(FtthNode $node): void
    {
        DB::transaction(function () use ($node) {
            // Port di perangkat TETANGGA yang ditempati tautan ke/dari node ini harus
            // kembali "kosong" setelah tautannya hilang (dulu tetap "terpakai").
            $affected = [];
            foreach ($node->inboundLinks()->whereNotNull('from_node_id')->get() as $link) {
                $affected[] = [(int) $link->from_node_id, $link->from_port_no];
            }
            foreach ($node->outboundLinks()->get() as $link) {
                $affected[] = [(int) $link->to_node_id, $link->to_port_no];
            }

            // Anak tidak dihapus: tautannya dilepas sehingga anak menjadi tanpa induk.
            $node->outboundLinks()->delete();
            $node->inboundLinks()->delete();
            $node->delete();
            $this->topology->refreshMemo();

            foreach ($affected as [$otherId, $portNo]) {
                if ($portNo === null || $otherId === (int) $node->id) {
                    continue;
                }
                $other = FtthNode::query()->find($otherId);
                if ($other !== null) {
                    $this->ports->refresh($other, (int) $portNo);
                }
            }
        });

        // Foto dibuang SETELAH transaksi sukses — kalau DB gagal, foto tetap ada.
        $this->photos->delete($node);
    }

    /**
     * Pasang / ganti induk sebuah node. `null` = lepaskan induk.
     */
    public function attachParent(
        FtthNode $child,
        ?int $parentId,
        ?int $parentPortNo,
        ?string $kind = null,
        ?int $userId = null,
        ?array $expectedSource = null,
    ): void {
        // Tautan SUMBER PORT (to_port_no terisi) bukan induk perangkat — jangan dihapus.
        $oldLink = FtthLink::query()->where('to_node_id', $child->id)->whereNull('to_port_no')->first();
        $oldParent = $oldLink?->from_node_id !== null
            ? FtthNode::query()->find((int) $oldLink->from_node_id)
            : null;
        $oldPort = $oldLink?->from_port_no;

        // Validasi SEBELUM melepas tautan lama: kalau induk baru ditolak, jalur lama
        // harus tetap utuh (dulu tautan lama sudah terhapus sebelum validasi).
        $parent = null;
        if ($parentId !== null) {
            $parent = FtthNode::query()->findOrFail($parentId);

            // Sumber port induk (PON OLT) harus cocok dengan perangkat anak: ODC/ODP
            // yang digantung di satu port OTB harus berada di OLT/PON yang sama.
            $source = $expectedSource ?? ($parent->type === FtthNode::TYPE_OTB
                ? $this->sourceOf($parent, $parentPortNo)
                : $this->sourceOf($parent));

            $this->assertValidParent($child, $parent, $parentPortNo);
            $this->assertChildFitsSource($child, $source);
        }

        $child->inboundLinks()->whereNull('to_port_no')->delete();

        if ($oldParent !== null) {
            $this->ports->refresh($oldParent, $oldPort);
        }

        if ($parent === null) {
            $this->topology->refreshMemo();

            return;
        }

        FtthLink::query()->create([
            'kind' => $kind ?: $this->defaultKind($parent, $child),
            'from_kind' => 'node_port',
            'from_node_id' => $parent->id,
            'from_port_no' => $parentPortNo,
            'to_node_id' => $child->id,
            'to_port_no' => null,
            'status' => 'active',
            'created_by' => $userId,
        ]);

        $this->topology->refreshMemo();
        $this->ports->refresh($parent, $parentPortNo);
    }

    public function detachLink(FtthLink $link): void
    {
        DB::transaction(function () use ($link) {
            $from = $link->fromNode;
            $to = $link->toNode;
            $fromPortNo = $link->from_port_no;
            $toPortNo = $link->to_port_no;

            $link->delete();
            $this->topology->refreshMemo();

            if ($from !== null) {
                $this->ports->refresh($from, $fromPortNo);
            }
            if ($to !== null) {
                $this->ports->refresh($to, $toPortNo);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function attributes(array $data): array
    {
        $keys = [
            'snmp_olt_id', 'owner_user_id', 'is_demo', 'name', 'code', 'slot', 'port', 'upstream_label', 'port_count',
            'splitter_ratio', 'connector_type', 'status', 'latitude', 'longitude', 'address',
            'installed_at', 'notes', 'color', 'locked',
        ];

        $attributes = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key];
                $attributes[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        // String kosong disimpan sebagai NULL supaya filter & unik kode konsisten.
        foreach (['code', 'upstream_label', 'splitter_ratio', 'connector_type', 'address', 'installed_at', 'notes', 'color'] as $nullable) {
            if (array_key_exists($nullable, $attributes) && $attributes[$nullable] === '') {
                $attributes[$nullable] = null;
            }
        }

        return $attributes;
    }

    /**
     * Sumber fiber sebuah port/node. Boleh kosong (opsional), PON OLT, port perangkat
     * lain, atau teks bebas (switch/SFP/interkoneksi).
     *
     * @return array{kind:string,olt_id:?int,slot:?int,port:?int,node_id:?int,node_name:?string,node_port_no:?int,label:?string,olt_name:?string}|null
     */
    public function sourceOf(FtthNode $node, ?int $portNo = null): ?array
    {
        // Sumber PER PORT (OTB/ODC): tautan masuk pada nomor port itu, atau teks bebas.
        if ($portNo !== null) {
            $link = FtthLink::query()
                ->where('to_node_id', $node->id)
                ->where('to_port_no', $portNo)
                ->where('status', '!=', 'broken')
                ->first();

            if ($link !== null) {
                return $this->linkSource($link);
            }

            $label = FtthPort::query()
                ->where('node_id', $node->id)
                ->where('port_no', $portNo)
                ->value('source_label');

            if (is_string($label) && trim($label) !== '') {
                return [
                    'kind' => 'label', 'olt_id' => null, 'slot' => null, 'port' => null,
                    'node_id' => null, 'node_name' => null, 'node_port_no' => null,
                    'label' => $label, 'olt_name' => null,
                ];
            }

            return null;
        }

        // Sumber tingkat perangkat (ODC/ODP): OLT/PON acuan. OTB tidak punya satu sumber.
        if ($node->type === FtthNode::TYPE_OTB) {
            return null;
        }

        if ($node->snmp_olt_id === null && $node->slot === null && $node->port === null) {
            return null;
        }

        return [
            'kind' => 'olt_pon',
            'olt_id' => $node->snmp_olt_id !== null ? (int) $node->snmp_olt_id : null,
            'slot' => $node->slot,
            'port' => $node->port,
            'node_id' => null,
            'node_name' => null,
            'node_port_no' => null,
            'label' => null,
            'olt_name' => null,
        ];
    }

    /**
     * @return array{kind:string,olt_id:?int,slot:?int,port:?int,node_id:?int,node_name:?string,node_port_no:?int,label:?string,olt_name:?string}
     */
    private function linkSource(FtthLink $link): array
    {
        if ($link->from_kind === 'olt_pon') {
            return [
                'kind' => 'olt_pon',
                'olt_id' => $link->from_olt_id !== null ? (int) $link->from_olt_id : null,
                'slot' => $link->from_slot,
                'port' => $link->from_port,
                'node_id' => null,
                'node_name' => null,
                'node_port_no' => null,
                'label' => null,
                'olt_name' => $link->fromOlt?->name,
            ];
        }

        $from = $link->fromNode;

        return [
            'kind' => 'node_port',
            'olt_id' => null,
            'slot' => null,
            'port' => null,
            'node_id' => $link->from_node_id !== null ? (int) $link->from_node_id : null,
            'node_name' => $from?->name,
            'node_port_no' => $link->from_port_no,
            'label' => null,
            'olt_name' => null,
        ];
    }

    /**
     * Titik akhir PON yang bisa dipakai memfilter anak. Untuk sumber teks bebas/none
     * hasilnya null (anak tidak dibatasi).
     *
     * @param  array{kind:string,olt_id:?int,slot:?int,port:?int,node_id:?int,node_port_no:?int}|null  $source
     * @return array{olt_id:?int,slot:?int,port:?int}|null
     */
    public function oltEndpointOf(?array $source, int $depth = 0): ?array
    {
        if ($source === null || $depth > 3) {
            return null;
        }

        if (($source['olt_id'] ?? null) !== null) {
            return ['olt_id' => (int) $source['olt_id'], 'slot' => $source['slot'] ?? null, 'port' => $source['port'] ?? null];
        }

        if (($source['node_id'] ?? null) === null) {
            return null;
        }

        $from = FtthNode::query()->find((int) $source['node_id']);
        if ($from === null) {
            return null;
        }

        // Sumber dari perangkat lain: telusuri inlet perangkat itu (satu tingkat).
        $upstream = $this->sourceOf($from, $source['node_port_no'] ?? null);

        return $this->oltEndpointOf($upstream, $depth + 1);
    }

    /**
     * ODC/ODP hanya boleh digantung pada port yang sumber PON-nya sama. Perangkat tanpa
     * OLT / tanpa PON / sumber teks bebas dilewatkan — sumbernya bisa diisi belakangan.
     *
     * @param  array<string, mixed>|null  $source
     */
    public function assertChildFitsSource(FtthNode $child, ?array $source): void
    {
        $endpoint = $this->oltEndpointOf($source);
        if ($endpoint === null || $endpoint['olt_id'] === null) {
            return;
        }

        if ($child->snmp_olt_id !== null && (int) $child->snmp_olt_id !== $endpoint['olt_id']) {
            throw ValidationException::withMessages([
                'child_id' => __('ftth.child_other_olt'),
            ]);
        }

        if ($child->slot === null || $child->port === null || $endpoint['slot'] === null || $endpoint['port'] === null) {
            return;
        }

        if ((int) $child->slot !== (int) $endpoint['slot'] || (int) $child->port !== (int) $endpoint['port']) {
            throw ValidationException::withMessages([
                'child_id' => __('ftth.child_other_pon', [
                    'child' => "{$child->slot}/{$child->port}",
                    'parent' => "{$endpoint['slot']}/{$endpoint['port']}",
                ]),
            ]);
        }
    }

    /**
     * Sumber tiap port sebuah node (untuk penyaringan kandidat anak di UI).
     *
     * @return array<int, array<string, mixed>>
     */
    public function portSources(FtthNode $node): array
    {
        // Dua query untuk semua port (dulu 2+ query PER port — OTB 48 port ≈ 100 query).
        $links = FtthLink::query()
            ->where('to_node_id', $node->id)
            ->whereNotNull('to_port_no')
            ->where('status', '!=', 'broken')
            ->with(['fromNode', 'fromOlt'])
            ->orderBy('id')
            ->get()
            ->unique('to_port_no')
            ->keyBy(fn (FtthLink $link) => (int) $link->to_port_no);

        $result = [];
        foreach ($node->ports()->get(['port_no', 'source_label']) as $port) {
            $portNo = (int) $port->port_no;
            if ($links->has($portNo)) {
                $result[$portNo] = $this->linkSource($links->get($portNo));
            } elseif (is_string($port->source_label) && trim($port->source_label) !== '') {
                $result[$portNo] = [
                    'kind' => 'label', 'olt_id' => null, 'slot' => null, 'port' => null,
                    'node_id' => null, 'node_name' => null, 'node_port_no' => null,
                    'label' => $port->source_label, 'olt_name' => null,
                ];
            }
        }

        return $result;
    }

    private function assertValidParent(FtthNode $child, FtthNode $parent, ?int $parentPortNo): void
    {
        if ($child->id === $parent->id) {
            throw ValidationException::withMessages(['parent_id' => __('ftth.parent_self')]);
        }

        // OTB berdiri sendiri & boleh membawahi perangkat dari OLT berbeda; aturan
        // "satu OLT" hanya berlaku untuk induk ODC/OTB-yang-terikat.
        $sameOltRequired = $parent->type !== FtthNode::TYPE_OTB
            && $parent->snmp_olt_id !== null
            && $child->snmp_olt_id !== null;

        if ($sameOltRequired && (int) $child->snmp_olt_id !== (int) $parent->snmp_olt_id) {
            throw ValidationException::withMessages(['parent_id' => __('ftth.parent_other_olt')]);
        }

        if ($parent->type === FtthNode::TYPE_ODP) {
            throw ValidationException::withMessages(['parent_id' => __('ftth.parent_cannot_be_odp')]);
        }

        if ($this->rank($parent->type) > $this->rank($child->type)) {
            throw ValidationException::withMessages(['parent_id' => __('ftth.parent_wrong_order')]);
        }

        // Tolak siklus: induk calon tidak boleh berada di bawah anak. Pakai peta
        // keturunan (semua tautan, termasuk sumber per port) — menelusuri tautan masuk
        // pertama saja bisa terlewat bila tautan itu sumber PON OLT.
        $descendants = $this->topology->descendantMap()[$child->id] ?? [];
        if (in_array((int) $parent->id, $descendants, true)) {
            throw ValidationException::withMessages(['parent_id' => __('ftth.parent_cycle')]);
        }

        if ($parentPortNo === null) {
            return;
        }

        if ($parent->port_count !== null && $parentPortNo > (int) $parent->port_count) {
            throw ValidationException::withMessages([
                'parent_port_no' => __('ftth.parent_port_out_of_range', ['max' => $parent->port_count]),
            ]);
        }

        // Satu port OTB/ODC boleh membawa BANYAK perangkat (core diteruskan ke beberapa ODC,
        // atau keluaran splitter ODC dipecah lagi ke beberapa ODP bila redamannya cukup —
        // permintaan pemilik 17 Nov 2026). Yang tetap eksklusif hanya port yang dipakai
        // sebagai sumber (feeder) port perangkat lain.
        $occupied = FtthLink::query()
            ->where('from_node_id', $parent->id)
            ->where('from_port_no', $parentPortNo)
            ->whereNotNull('to_port_no')
            ->exists();

        if ($occupied) {
            throw ValidationException::withMessages([
                'parent_port_no' => __('ftth.parent_port_occupied', ['port' => $parentPortNo]),
            ]);
        }

        // Port cadangan/rusak tidak boleh ditempati tanpa dibebaskan dulu.
        $port = FtthPort::query()
            ->where('node_id', $parent->id)
            ->where('port_no', $parentPortNo)
            ->first();

        if ($port !== null && in_array($port->status, ['reserved', 'broken'], true)) {
            throw ValidationException::withMessages([
                'parent_port_no' => __('ftth.parent_port_unavailable', ['port' => $parentPortNo]),
            ]);
        }
    }

    private function defaultKind(FtthNode $parent, FtthNode $child): string
    {
        if ($parent->type === FtthNode::TYPE_OTB && $child->type === FtthNode::TYPE_OTB) {
            return 'patch';
        }

        return 'distribution';
    }

    private function rank(string $type): int
    {
        return match ($type) {
            FtthNode::TYPE_OTB => 0,
            FtthNode::TYPE_ODC => 1,
            FtthNode::TYPE_ODP => 2,
            default => 3,
        };
    }

    private function hasLinks(FtthNode $node): bool
    {
        return $node->inboundLinks()->exists() || $node->outboundLinks()->exists();
    }

    /**
     * Kelas model untuk tipe node (dipakai juga oleh controller/route).
     *
     * @return class-string<FtthNode>
     */
    public function modelFor(string $type): string
    {
        return match ($type) {
            FtthNode::TYPE_OTB => Otb::class,
            FtthNode::TYPE_ODC => Odc::class,
            FtthNode::TYPE_ODP => Odp::class,
            default => throw ValidationException::withMessages(['type' => __('ftth.invalid_type')]),
        };
    }

    /**
     * Atur sumber SATU port (OTB/ODC). Sumber OPSIONAL dan boleh berupa:
     *  - `none`      : tanpa sumber,
     *  - `olt_pon`   : PON OLT (OLT + slot + port),
     *  - `node_port` : port perangkat lain (OTB/ODC/ODP),
     *  - `label`     : teks bebas (SFP switch/router, interkoneksi, dll).
     *
     * Satu port hanya punya satu inlet; tautan/teks lama diganti.
     *
     * @param  array<string, mixed>  $data
     */
    public function setPortSource(FtthNode $node, int $portNo, array $data, ?int $userId = null): void
    {
        $kind = (string) ($data['kind'] ?? '');
        if ($kind === '') {
            $kind = ! empty($data['olt_id']) ? 'olt_pon' : (! empty($data['node_id']) ? 'node_port' : (! empty($data['label']) ? 'label' : 'none'));
        }

        if ($kind === 'olt_pon' && (empty($data['olt_id']) || $data['slot'] === null || $data['port'] === null)) {
            throw ValidationException::withMessages(['source_port' => __('ftth.source_incomplete')]);
        }
        if ($kind === 'node_port' && empty($data['node_id'])) {
            throw ValidationException::withMessages(['source_node_id' => __('ftth.source_node_required')]);
        }
        if ($kind === 'label' && trim((string) ($data['label'] ?? '')) === '') {
            throw ValidationException::withMessages(['source_label' => __('ftth.source_label_required')]);
        }

        DB::transaction(function () use ($node, $portNo, $kind, $data, $userId) {
            $existing = FtthLink::query()
                ->where('to_node_id', $node->id)
                ->where('to_port_no', $portNo)
                ->first();

            $oldParent = $existing?->from_node_id !== null
                ? FtthNode::query()->find((int) $existing->from_node_id)
                : null;
            $oldParentPort = $existing?->from_port_no;

            // Status port hanya diturunkan bila memang ada tautan yang dilepas; kalau
            // portnya memang belum punya sumber, biarkan pilihan manual operator.
            $hadLink = $existing !== null;

            if ($existing !== null) {
                $existing->delete();
            }
            if ($oldParent !== null) {
                $this->ports->refresh($oldParent, $oldParentPort);
            }

            $port = FtthPort::query()->where('node_id', $node->id)->where('port_no', $portNo)->first();
            if ($port !== null && $port->source_label !== null) {
                $port->forceFill(['source_label' => null])->save();
            }

            if ($kind === 'none') {
                $this->topology->refreshMemo();
                $this->ports->refresh($node, $portNo, downgrade: $hadLink);

                return;
            }

            if ($kind === 'label') {
                $port?->forceFill(['source_label' => mb_substr(trim((string) $data['label']), 0, 128)])->save();
                $this->topology->refreshMemo();
                $this->ports->refresh($node, $portNo, downgrade: $hadLink);

                return;
            }

            if ($kind === 'node_port') {
                $fromNode = FtthNode::query()->findOrFail((int) $data['node_id']);
                if ($fromNode->id === $node->id) {
                    throw ValidationException::withMessages(['source_node_id' => __('ftth.source_node_self')]);
                }

                $descendants = $this->topology->descendantMap()[$node->id] ?? [];
                if (in_array($fromNode->id, $descendants, true)) {
                    throw ValidationException::withMessages(['source_node_id' => __('ftth.source_node_cycle')]);
                }

                $fromPortNo = isset($data['node_port_no']) ? (int) $data['node_port_no'] : null;
                if ($fromPortNo !== null) {
                    if ($fromNode->port_count !== null && $fromPortNo > (int) $fromNode->port_count) {
                        throw ValidationException::withMessages([
                            'source_node_port_no' => __('ftth.parent_port_out_of_range', ['max' => $fromNode->port_count]),
                        ]);
                    }

                    // Port asal sudah dipakai tautan keluar lain (anak / sumber port lain).
                    if (FtthLink::query()->where('from_node_id', $fromNode->id)->where('from_port_no', $fromPortNo)->exists()) {
                        throw ValidationException::withMessages([
                            'source_node_port_no' => __('ftth.parent_port_occupied', ['port' => $fromPortNo]),
                        ]);
                    }
                }

                FtthLink::query()->create([
                    'kind' => 'feeder',
                    'from_kind' => 'node_port',
                    'from_node_id' => $fromNode->id,
                    'from_port_no' => $fromPortNo,
                    'to_node_id' => $node->id,
                    'to_port_no' => $portNo,
                    'status' => 'active',
                    'created_by' => $userId,
                ]);

                $this->topology->refreshMemo();
                $this->ports->refresh($node, $portNo, downgrade: $hadLink);
                // Port asal di perangkat sumber juga ditandai terpakai.
                $this->ports->refresh($fromNode, $fromPortNo, downgrade: false);

                return;
            }

            // olt_pon
            if (! SnmpOlt::query()->whereKey((int) $data['olt_id'])->exists()) {
                throw ValidationException::withMessages(['source_olt_id' => __('ftth.invalid_olt')]);
            }

            FtthLink::query()->create([
                'kind' => 'feeder',
                'from_kind' => 'olt_pon',
                'from_olt_id' => (int) $data['olt_id'],
                'from_slot' => (int) $data['slot'],
                'from_port' => (int) $data['port'],
                'to_node_id' => $node->id,
                'to_port_no' => $portNo,
                'status' => 'active',
                'created_by' => $userId,
            ]);

            $this->topology->refreshMemo();
            $this->ports->refresh($node, $portNo, downgrade: $hadLink);
        });
    }

    public function refreshPorts(FtthNode $node, ?int $portNo = null): void
    {
        $this->ports->refresh($node, $portNo);
    }

    /**
     * @return list<FtthPort>
     */
    public function portsOf(FtthNode $node): array
    {
        return $node->ports()->get()->all();
    }

    public function oltOrFail(int $oltId): SnmpOlt
    {
        // findOrFail kena PartnerOltScope → partner tak bisa menitipkan node ke OLT lain.
        return SnmpOlt::query()->findOrFail($oltId);
    }
}
