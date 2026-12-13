<?php

namespace App\Models;

use App\Models\Scopes\PartnerOltScope;
use App\Services\Ftth\FtthSpliceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Titik temu fiber: splice closure, patch, atau splitter — dua ujung disambung di satu titik.
 *
 * Setiap sisi berisi **core kabel** (`*_cable_id` + `*_core_no`) atau **port perangkat**
 * (`*_node_id` + `*_node_port_no`), tidak keduanya. Model ini hanya menyimpan fakta sambungan;
 * aturan (kapasitas core, duplikat, pembuatan catatan FTTH) ada di
 * {@see FtthSpliceService}.
 */
class FtthSplice extends Model
{
    public const KINDS = [
        'splice' => 'Sambungan (fusion)',
        'connector' => 'Konektor mekanik',
        'splitter' => 'Splitter',
        'patch' => 'Patch / terminasi',
    ];

    /**
     * Jenis titik fisik tempat sambungan berada — dipakai teknisi saat mencari titik gangguan.
     */
    public const POINT_KINDS = [
        'closure' => 'Closure gantung',
        'handhole' => 'Handhole / manhole',
        'rack' => 'Rak / ODF di POP',
        'splitter_box' => 'Kotak splitter',
        'pole' => 'Tiang',
        'other' => 'Lainnya',
    ];

    protected $table = 'ftth_splices';

    protected static function booted(): void
    {
        static::addGlobalScope(new PartnerOltScope);
    }

    protected $fillable = [
        'snmp_olt_id',
        'owner_user_id',
        'is_demo',
        'kind',
        'closure_name',
        'point_kind',
        'photo_path',
        'latitude',
        'longitude',
        'loss_db',
        'notes',
        'record_id',
        'a_cable_id',
        'a_core_no',
        'a_node_id',
        'a_node_port_no',
        'b_cable_id',
        'b_core_no',
        'b_node_id',
        'b_node_port_no',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'loss_db' => 'float',
            'a_core_no' => 'integer',
            'b_core_no' => 'integer',
            'a_node_port_no' => 'integer',
            'b_node_port_no' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    public function aCable(): BelongsTo
    {
        return $this->belongsTo(FtthCable::class, 'a_cable_id');
    }

    public function bCable(): BelongsTo
    {
        return $this->belongsTo(FtthCable::class, 'b_cable_id');
    }

    public function aNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'a_node_id');
    }

    public function bNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'b_node_id');
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(FtthRecord::class, 'record_id');
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? self::KINDS['splice'];
    }

    public function pointKindLabel(): string
    {
        return self::POINT_KINDS[$this->point_kind] ?? self::POINT_KINDS['closure'];
    }

    /** Kabel yang terlibat di sambungan ini (0–2 id). */
    public function cableIds(): array
    {
        return array_values(array_filter([$this->a_cable_id, $this->b_cable_id]));
    }
}
