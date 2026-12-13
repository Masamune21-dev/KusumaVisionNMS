<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FtthRecord extends Model
{
    use HasFactory;

    /** Semua pintu (daftar, peta, foto, ekspor dan route binding) memakai cakupan sama. */
    protected static function booted(): void
    {
        static::addGlobalScope('workspace', function (Builder $query): void {
            $user = auth()->user();
            if ($user === null) {
                return;
            }

            // Setiap relasi yang terisi harus terlihat; relasi kosong tidak dapat
            // dipakai untuk melewati scope OLT/perangkat.
            $query->where(function (Builder $q) {
                $q->whereNull('ftth_records.snmp_olt_id')
                    ->orWhereIn('ftth_records.snmp_olt_id', SnmpOlt::query()->select('id'));
            })->where(function (Builder $q) {
                $q->whereNull('ftth_records.ftth_node_id')
                    ->orWhereIn('ftth_records.ftth_node_id', FtthNode::query()->select('id'));
            })->where(function (Builder $q) {
                $q->whereNull('ftth_records.odp_id')
                    ->orWhereIn('ftth_records.odp_id', FtthNode::query()->select('id'));
            });

            // Tanpa OLT dan node, workspace ditentukan pembuat. Pembuat yang
            // tidak diketahui ditutup: kepemilikannya tidak bisa dibuktikan.
            $query->where(function (Builder $q) use ($user) {
                $q->whereNotNull('ftth_records.snmp_olt_id')
                    ->orWhereNotNull('ftth_records.ftth_node_id')
                    ->orWhereNotNull('ftth_records.odp_id')
                    ->orWhereIn('ftth_records.user_id', User::query()->select('id')->where(function (Builder $authors) use ($user) {
                        $owner = $user->workspaceOwnerId();
                        if ($owner !== null) {
                            $authors->where('id', $owner);
                        } elseif ($user->isDemo()) {
                            $authors->where('role', 'demo');
                        } else {
                            $authors->whereIn('role', ['admin', 'operator']);
                        }
                    }));
            });
        });
    }

    public const CATEGORY_TARIK_KABEL = 'tarik_kabel';

    public const CATEGORY_SAMBUNGAN = 'sambungan';

    public const CATEGORY_TIANG_ODP = 'tiang_odp';

    public const CATEGORY_PERBAIKAN = 'perbaikan';

    public const CATEGORY_LAINNYA = 'lainnya';

    public const CATEGORIES = [
        self::CATEGORY_TARIK_KABEL => 'Penarikan Kabel',
        self::CATEGORY_SAMBUNGAN => 'Sambungan / Joint Closure',
        self::CATEGORY_TIANG_ODP => 'Tiang & ODP',
        self::CATEGORY_PERBAIKAN => 'Perbaikan Jalur',
        self::CATEGORY_LAINNYA => 'Catatan Lainnya',
    ];

    protected $fillable = [
        'user_id',
        'author_name',
        'title',
        'category',
        'description',
        'latitude',
        'longitude',
        'locked',
        'address',
        'photo_path',
        'snmp_olt_id',
        'odp_id',
        'ftth_node_id',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'locked' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function olt(): BelongsTo
    {
        return $this->belongsTo(SnmpOlt::class, 'snmp_olt_id');
    }

    public function odp(): BelongsTo
    {
        return $this->belongsTo(Odp::class, 'odp_id');
    }

    public function ftthNode(): BelongsTo
    {
        return $this->belongsTo(FtthNode::class, 'ftth_node_id');
    }

    public function getCategoryLabelAttribute(): string
    {
        return self::CATEGORIES[$this->category] ?? self::CATEGORIES[self::CATEGORY_LAINNYA];
    }
}
