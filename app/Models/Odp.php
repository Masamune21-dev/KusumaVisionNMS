<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ODP (Optical Distribution Point) — subclass bertipe dari {@see FtthNode}.
 *
 * Tetap memakai nama kelas `Odp` supaya ±30 berkas pemakai lama (peta, alarm, API,
 * registrasi ONU) tidak perlu diubah. Scope `type = odp` menjaga agar query ODP tidak
 * pernah mengambil ODC/OTB dari tabel yang sama.
 */
class Odp extends FtthNode
{
    public const TYPE = self::TYPE_ODP;

    protected static function booted(): void
    {
        parent::booted();

        static::addGlobalScope('ftth_type', function (Builder $builder) {
            $builder->where('ftth_nodes.type', self::TYPE);
        });

        static::creating(function (FtthNode $node) {
            $node->type = self::TYPE;
        });
    }

    /**
     * Relasi ONU↔ODP (ONU tidak punya tabel; identitas komposit di `onu_odp_links`).
     */
    public function links(): HasMany
    {
        return $this->hasMany(OnuOdpLink::class, 'odp_id');
    }
}
