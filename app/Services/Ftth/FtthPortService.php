<?php

namespace App\Services\Ftth;

use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthPort;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kapasitas & okupansi port node FTTH (OTB/ODC/ODP).
 *
 * Port dibuat otomatis sebanyak `port_count`. Status `used` adalah cermin tautan
 * (`ftth_links`), sedangkan `reserved`/`broken` diisi manual operator dan tidak pernah
 * ditimpa otomatis.
 */
class FtthPortService
{
    /**
     * Selaraskan daftar port dengan `port_count` node.
     *
     * Menambah kapasitas hanya membuat port baru. Mengurangi kapasitas ditolak bila ada
     * port di atas batas baru yang terpakai/cadangan/rusak — supaya catatan lapangan tak
     * hilang diam-diam.
     */
    public function sync(FtthNode $node): void
    {
        $count = (int) ($node->port_count ?? 0);
        if ($count < 1) {
            return;
        }

        $existing = FtthPort::query()->where('node_id', $node->id)->get()->keyBy('port_no');

        $blocked = $existing->filter(fn (FtthPort $port) => $port->port_no > $count
            && ($port->status !== 'free' || $this->hasLink($node, $port->port_no)));

        if ($blocked->isNotEmpty()) {
            throw ValidationException::withMessages([
                'port_count' => __('ftth.port_shrink_blocked', [
                    'ports' => $blocked->keys()->implode(', '),
                ]),
            ]);
        }

        DB::transaction(function () use ($node, $count, $existing) {
            FtthPort::query()
                ->where('node_id', $node->id)
                ->where('port_no', '>', $count)
                ->delete();

            foreach (range(1, $count) as $portNo) {
                if (! $existing->has($portNo)) {
                    FtthPort::query()->create([
                        'node_id' => $node->id,
                        'port_no' => $portNo,
                        'status' => 'free',
                    ]);
                }
            }
        });
    }

    /**
     * Selaraskan status satu port dengan keadaan tautan.
     *
     * `$downgrade` = true hanya dipakai saat sebuah tautan DILEPAS (port memang kembali
     * kosong). Simpan atribut port oleh operator memakai `$downgrade = false` supaya
     * pilihan manual "Terpakai" tidak diturunkan kembali jadi "Kosong" (regresi 16 Nov 2026).
     */
    public function refresh(FtthNode $node, ?int $portNo, bool $downgrade = true): void
    {
        if ($portNo === null) {
            return;
        }

        $port = FtthPort::query()
            ->where('node_id', $node->id)
            ->where('port_no', $portNo)
            ->first();

        if ($port === null || in_array($port->status, ['reserved', 'broken'], true)) {
            return;
        }

        if ($this->hasLink($node, $portNo)) {
            $port->status = 'used';
            $port->save();

            return;
        }

        // Tanpa tautan: turunkan ke kosong hanya bila diminta (tautan baru dilepas).
        if ($downgrade && $port->status === 'used') {
            $port->status = 'free';
            $port->save();
        }
    }

    /**
     * Ubah atribut port yang boleh diisi manual.
     *
     * @param  array{status?:?string,label?:?string,notes?:?string,splitter_ratio?:?string}  $data
     */
    public function update(FtthNode $node, FtthPort $port, array $data): FtthPort
    {
        abort_unless($port->node_id === $node->id, 404);

        if (array_key_exists('status', $data)) {
            $status = (string) ($data['status'] ?? 'free');

            // Port yang masih ditempati tautan tak boleh ditandai kosong.
            if ($status === 'free' && $this->hasLink($node, $port->port_no)) {
                throw ValidationException::withMessages([
                    'status' => __('ftth.port_still_linked'),
                ]);
            }

            $port->status = $status;
        }

        if (array_key_exists('label', $data)) {
            $port->label = $data['label'] !== null ? trim((string) $data['label']) : null;
        }
        if (array_key_exists('description', $data)) {
            $port->description = $data['description'] !== null ? trim((string) $data['description']) : null;
        }
        if (array_key_exists('splitter_ratio', $data)) {
            $port->splitter_ratio = $data['splitter_ratio'] ?: null;
        }
        if (array_key_exists('service', $data)) {
            $port->service = $data['service'] ?: null;
        }
        if (array_key_exists('target_label', $data)) {
            $label = $data['target_label'] !== null ? trim((string) $data['target_label']) : '';
            $port->target_label = $label !== '' ? $label : null;
        }
        if (array_key_exists('notes', $data)) {
            $port->notes = $data['notes'] !== null ? trim((string) $data['notes']) : null;
        }

        $port->save();

        return $port;
    }

    /**
     * Port dianggap terpakai bila ada tautan masuk ATAU keluar pada nomor itu.
     */
    public function hasLink(FtthNode $node, int $portNo): bool
    {
        return FtthLink::query()
            ->where(function ($query) use ($node, $portNo) {
                $query->where(fn ($q) => $q->where('from_node_id', $node->id)->where('from_port_no', $portNo))
                    ->orWhere(fn ($q) => $q->where('to_node_id', $node->id)->where('to_port_no', $portNo));
            })
            ->exists();
    }
}
