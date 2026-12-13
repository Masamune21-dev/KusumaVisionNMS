<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tautan topologi FTTH (edge). Satu baris = satu serat/segmen dari sumber ke port tujuan.
 *
 * Induk sebuah node dihitung dari tautan ini, bukan kolom `parent_id`. Model ini tidak
 * punya `snmp_olt_id`, jadi visibilitas partner ditegakkan lewat subquery `FtthNode`
 * (yang membawa `PartnerOltScope`) pada `to_node_id`.
 */
class FtthLink extends Model
{
    public const KINDS = FtthNode::LINK_KINDS;

    protected $fillable = [
        'kind',
        'from_kind',
        'from_olt_id',
        'from_slot',
        'from_port',
        'from_node_id',
        'from_port_no',
        'to_node_id',
        'to_port_no',
        'cable_id',
        'core_no',
        'length_m',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'from_slot' => 'integer',
            'from_port' => 'integer',
            'from_port_no' => 'integer',
            'to_port_no' => 'integer',
            'core_no' => 'integer',
            'length_m' => 'float',
        ];
    }

    protected static function booted(): void
    {
        // Tautan tak boleh terlihat di luar cakupan OLT node tujuan. Konteks console/queue
        // tanpa auth dibiarkan (pola sama dengan PartnerOltScope).
        static::addGlobalScope('ftth_node_scope', function (Builder $builder) {
            if (auth()->guest()) {
                return;
            }

            $builder->whereIn('ftth_links.to_node_id', FtthNode::query()->select('ftth_nodes.id'));
        });
    }

    public function fromNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'from_node_id');
    }

    public function toNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'to_node_id');
    }

    public function fromOlt(): BelongsTo
    {
        return $this->belongsTo(SnmpOlt::class, 'from_olt_id');
    }
}
