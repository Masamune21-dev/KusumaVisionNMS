<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * ODC (Optical Distribution Cabinet) — node FTTH tipe `odc`.
 *
 * Fitur setara ODP (CRUD, peta, foto, warna, kunci pin) karena memakai tabel & service
 * yang sama; bedanya ODC punya port keluar/splitter dan tidak menautkan ONU langsung.
 */
class Odc extends FtthNode
{
    public const TYPE = self::TYPE_ODC;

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
