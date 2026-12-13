<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * OTB (Optical Termination Box/ODF) — node FTTH tipe `otb`.
 *
 * Sumber fiber-nya tidak selalu PON OLT: bisa port OTB lain, SFP switch/router, atau
 * interkoneksi. Karena itu `slot`/`port` hanya wajib bila `upstream_kind = olt_pon`;
 * sumber lain dicatat di `upstream_label`. `snmp_olt_id` tetap wajib sebagai OLT acuan
 * (kepemilikan/partner/filter).
 */
class Otb extends FtthNode
{
    public const TYPE = self::TYPE_OTB;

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
}
