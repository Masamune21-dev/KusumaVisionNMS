<?php

namespace App\Models;

use App\Models\Scopes\PartnerOltScope;
use App\Services\Ftth\FtthCableService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Kabel FTTH fisik: rute (GeoJSON LineString), panjang nyata, dan jumlah core.
 *
 * Berbeda dari {@see FtthLink} yang hanya menyimpan hubungan logis port → node, satu baris di
 * sini adalah kabel yang benar-benar ditanam/digantung. Banyak tautan logis boleh memakai satu
 * kabel (satu tautan per core, lewat `ftth_links.cable_id` + `core_no`).
 *
 * `geometry` disimpan `[[lng, lat], …]` mengikuti GeoJSON — JANGAN tertukar dengan
 * `latitude, longitude` milik node. Panjang (`length_m`) dihitung ulang
 * {@see FtthCableService} saat rute berubah, termasuk toleransi slack.
 */
class FtthCable extends Model
{
    public const KINDS = [
        'feeder' => 'Feeder',
        'distribution' => 'Distribution',
        'drop' => 'Drop',
        'patch' => 'Patch',
        'internal' => 'Internal',
    ];

    public const STATUSES = [
        'planned' => 'Rencana',
        'active' => 'Aktif',
        'broken' => 'Putus',
        'retired' => 'Nonaktif',
    ];

    public const CORE_COUNTS = [2, 4, 6, 8, 12, 24, 48, 96];

    public const FIBER_TYPES = ['G.652D', 'G.657A1', 'G.657A2'];

    /** Warna bawaan per jenis kabel — sama dengan legenda peta. */
    public const DEFAULT_COLORS = [
        'feeder' => '#f59e0b',
        'distribution' => '#22d3ee',
        'drop' => '#10b981',
        'patch' => '#a78bfa',
        'internal' => '#94a3b8',
    ];

    protected $table = 'ftth_cables';

    protected static function booted(): void
    {
        static::addGlobalScope(new PartnerOltScope);
    }

    protected $fillable = [
        'snmp_olt_id',
        'owner_user_id',
        'is_demo',
        'code',
        'name',
        'kind',
        'core_count',
        'core_marks',
        'fiber_type',
        'from_node_id',
        'to_node_id',
        'geometry',
        'length_m',
        'slack_percent',
        'status',
        'color',
        'locked',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'geometry' => 'array',
            'length_m' => 'float',
            'slack_percent' => 'float',
            'core_count' => 'integer',
            'core_marks' => 'array',
            'locked' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function olt(): BelongsTo
    {
        return $this->belongsTo(SnmpOlt::class, 'snmp_olt_id');
    }

    public function fromNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'from_node_id');
    }

    public function toNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'to_node_id');
    }

    /** Tautan logis yang memakai kabel ini (satu tautan = satu core). */
    public function links(): HasMany
    {
        return $this->hasMany(FtthLink::class, 'cable_id');
    }

    public function colorOrDefault(): string
    {
        return $this->color ?: (self::DEFAULT_COLORS[$this->kind] ?? '#22d3ee');
    }
}
