<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Port fisik satu node FTTH (terminasi OTB / keluaran splitter ODC).
 *
 * `status` adalah cache untuk tampilan grid: `FtthPortService` menyetel `used` saat
 * tautan dipasang/dilepas, sedangkan `reserved`/`broken` diisi manual operator.
 */
class FtthPort extends Model
{
    public const STATUSES = [
        'free' => 'Kosong',
        'used' => 'Terpakai',
        'reserved' => 'Cadangan',
        'broken' => 'Rusak',
    ];

    /**
     * Jenis jalur sebuah port (kolom `service`, nullable). Port yang diteruskan ke ODC/ODP
     * dianggap `ftth` di tampilan bila belum diisi. Label diterjemahkan frontend
     * (`ftthnode.service_{key}`) — kunci di sini adalah kontrak, jangan diganti.
     */
    public const SERVICES = ['ftth', 'ptp', 'tv', 'partner', 'backbone', 'other'];

    protected $fillable = [
        'node_id',
        'port_no',
        'label',
        'description',
        'source_label',
        'service',
        'target_label',
        'direction',
        'status',
        'splitter_ratio',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'port_no' => 'integer',
        ];
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'node_id');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? (string) $this->status;
    }
}
