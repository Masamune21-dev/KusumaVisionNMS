<?php

namespace App\Models;

use App\Models\Scopes\PartnerOltScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Node inventaris FTTH bertipe: ODP, ODC, OTB (kelak ODF/closure).
 *
 * Satu tabel dipilih supaya fitur yang sudah matang di ODP (peta, foto, warna, kunci
 * pin, alarm, API) langsung dipakai ODC/OTB. Subclass {@see Odp}, {@see Odc}, {@see Otb}
 * menambahkan scope `type` sehingga kode lama yang memakai `Odp` tidak perlu diubah.
 *
 * Induk/node hulu TIDAK disimpan sebagai `parent_id`: hubungan dihitung dari
 * {@see FtthLink} (`to_node_id`). Dengan begitu satu node bisa punya lebih dari satu
 * sumber (mis. OTB dengan dua kabel feeder) dan urutan boleh dilewati.
 *
 * `snmp_olt_id` tetap wajib untuk semua tipe: dipakai `PartnerOltScope`, filter, dan
 * pemisahan data demo — termasuk OTB/ODC yang sumber fiber-nya switch/router.
 */
class FtthNode extends Model
{
    public const TYPE_ODP = 'odp';

    public const TYPE_ODC = 'odc';

    public const TYPE_OTB = 'otb';

    public const TYPES = [
        self::TYPE_OTB => 'OTB',
        self::TYPE_ODC => 'ODC',
        self::TYPE_ODP => 'ODP',
    ];

    public const UPSTREAM_KINDS = [
        'olt_pon' => 'PON OLT',
        'node_port' => 'Port perangkat lain',
        'active_port' => 'Switch / Router (SFP)',
        'interconnect' => 'Interkoneksi',
        'none' => 'Belum diketahui',
    ];

    public const STATUSES = [
        'planned' => 'Rencana',
        'active' => 'Aktif',
        'maintenance' => 'Perawatan',
        'retired' => 'Nonaktif',
    ];

    public const CONNECTOR_TYPES = ['SC/UPC', 'SC/APC', 'LC/UPC', 'LC/APC'];

    public const SPLITTER_RATIOS = ['1:2', '1:4', '1:8', '1:16', '1:32', '1:64'];

    public const PORT_PRESETS = [4, 8, 12, 16, 24, 32, 48];

    public const LINK_KINDS = [
        'feeder' => 'Feeder',
        'distribution' => 'Distribution',
        'drop' => 'Drop',
        'patch' => 'Patch',
        'internal' => 'Internal',
    ];

    protected $table = 'ftth_nodes';

    protected static function booted(): void
    {
        static::addGlobalScope(new PartnerOltScope);
    }

    protected $fillable = [
        'type',
        'snmp_olt_id',
        'owner_user_id',
        'is_demo',
        'name',
        'code',
        'slot',
        'port',
        'upstream_kind',
        'upstream_label',
        'port_count',
        'splitter_ratio',
        'connector_type',
        'status',
        'latitude',
        'longitude',
        'address',
        'installed_at',
        'color',
        'photo_path',
        'locked',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'slot' => 'integer',
            'port' => 'integer',
            'port_count' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'locked' => 'boolean',
            'is_demo' => 'boolean',
            'installed_at' => 'date',
        ];
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where($this->getTable().'.type', $type);
    }

    public function olt(): BelongsTo
    {
        return $this->belongsTo(SnmpOlt::class, 'snmp_olt_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function ports(): HasMany
    {
        return $this->hasMany(FtthPort::class, 'node_id')->orderBy('port_no');
    }

    /** Tautan yang masuk ke node ini (sumber/induk). */
    public function inboundLinks(): HasMany
    {
        return $this->hasMany(FtthLink::class, 'to_node_id');
    }

    /** Tautan yang keluar dari node ini (anak). */
    public function outboundLinks(): HasMany
    {
        return $this->hasMany(FtthLink::class, 'from_node_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(FtthRecord::class, 'ftth_node_id');
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? strtoupper((string) $this->type);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? (string) $this->status;
    }

    public function isOdp(): bool
    {
        return $this->type === self::TYPE_ODP;
    }
}
