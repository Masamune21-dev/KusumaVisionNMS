<?php

namespace App\Models\Scopes;

use App\Models\FtthCable;
use App\Models\FtthNode;
use App\Models\FtthSplice;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Menegakkan visibilitas OLT sesuai kepemilikan & penugasan:
 *
 * - User ter-scope (lihat {@see User::isOltScoped()}) — partner (selalu) atau
 *   operator dengan assignment → HANYA OLT dalam daftar boleh-akses-nya
 *   ({@see User::allowedOltIds()}: penugasan pivot + OLT privat miliknya).
 * - User TAK ter-scope (admin, operator tanpa assignment, demo) → semua OLT
 *   GLOBAL (`owner_user_id` NULL), TAPI OLT privat milik partner (`owner_user_id`
 *   terisi) disembunyikan total — termasuk dari admin.
 * - Konteks console/queue tanpa auth (mis. scheduler polling) → tidak dibatasi.
 *
 * Dipasang pada {@see SnmpOlt} (kolom id) dan model ber-`snmp_olt_id`
 * (AlarmEvent, PollingEvent, SmartOltOnuRegistration, OnuMapPin). Digabung AND
 * dengan {@see DemoScope} bila ada.
 */
class PartnerOltScope implements Scope
{
    /**
     * Konteks tanpa auth yang tetap harus dibatasi ke OLT global (bot Telegram
     * global admin). Diaktifkan {@see restrictGuestToGlobalOlts()}.
     */
    private static bool $guestRestrictedToGlobal = false;

    public static function restrictGuestToGlobalOlts(bool $enabled = true): void
    {
        self::$guestRestrictedToGlobal = $enabled;
    }

    public function apply(Builder $builder, Model $model): void
    {
        $user = auth()->user();

        // Konteks console/queue (scheduler poll semua OLT termasuk privat).
        if (! $user && ! self::$guestRestrictedToGlobal) {
            return;
        }

        $table = $model->getTable();

        // Node FTTH boleh tidak punya OLT (OTB standalone). Kepemilikan node tanpa OLT
        // ditentukan `owner_user_id` + `is_demo`, bukan subquery OLT. Kabel FTTH dan titik
        // temu (splice) mengikuti aturan yang sama karena keduanya boleh berdiri sendiri.
        if ($model instanceof FtthNode || $model instanceof FtthCable || $model instanceof FtthSplice) {
            $this->applyFtthNode($builder, $user, $table);
            $this->applyFtthEndpoints($builder, $model);

            return;
        }

        if (! $user) {
            $this->applyGlobalOnly($builder, $model, $table);

            return;
        }

        if ($user->isOltScoped()) {
            $column = $model instanceof SnmpOlt ? 'id' : 'snmp_olt_id';

            // [0] = sentinel "tidak ada OLT" agar user tanpa akses tak melihat apa pun.
            $builder->whereIn($table.'.'.$column, $user->allowedOltIds() ?: [0]);

            return;
        }

        // Non-scoped: sembunyikan OLT privat milik partner (owner_user_id terisi).
        $this->applyGlobalOnly($builder, $model, $table);
    }

    /**
     * Visibilitas node FTTH: OLT-bound mengikuti aturan OLT biasa; node tanpa OLT
     * (OTB standalone) mengikuti pemilik partner & pemisahan demo.
     */
    private function applyFtthNode(Builder $builder, ?User $user, string $table): void
    {
        $oltIds = SnmpOlt::query()->select('id');

        if ($user !== null && $user->isOltScoped()) {
            // Staf Pusat (operator dgn penugasan OLT) juga melihat perangkat Pusat tanpa OLT
            // — mis. OTB di kantor/POP yang dipasang teknisi Pusat (regresi 16 Nov 2026:
            // OTB tanpa OLT hanya terlihat admin, operator tak menemukannya sama sekali).
            // Partner tetap dibatasi ke perangkat tanpa OLT miliknya sendiri.
            $pusatStaff = ! $user->isPartner();

            $builder->where(function (Builder $query) use ($table, $user, $pusatStaff, $oltIds) {
                $query->whereIn($table.'.snmp_olt_id', $oltIds)
                    ->orWhere(function (Builder $owned) use ($table, $user, $pusatStaff) {
                        $owned->whereNull($table.'.snmp_olt_id')->where($table.'.is_demo', false);

                        if ($pusatStaff) {
                            $owned->whereNull($table.'.owner_user_id');
                        } else {
                            $owned->where($table.'.owner_user_id', $user->id);
                        }
                    });
            });

            return;
        }

        // Admin/operator Pusat: OLT global + node Pusat tanpa OLT. Node tanpa OLT milik
        // partner disembunyikan, sama seperti OLT privat partner.
        $demo = (bool) ($user?->isDemo());

        $builder->where(function (Builder $query) use ($table, $oltIds, $demo) {
            $query->whereIn($table.'.snmp_olt_id', $oltIds)
                ->orWhere(function (Builder $owned) use ($table, $demo) {
                    $owned->whereNull($table.'.snmp_olt_id')
                        ->whereNull($table.'.owner_user_id')
                        ->where($table.'.is_demo', $demo);
                });
        });
    }

    private function applyGlobalOnly(Builder $builder, Model $model, string $table): void
    {
        if ($model instanceof SnmpOlt) {
            $builder->whereNull($table.'.owner_user_id');

            return;
        }

        $builder->whereNotIn(
            $table.'.snmp_olt_id',
            SnmpOlt::query()
                ->withoutGlobalScopes()
                ->whereNotNull('owner_user_id')
                ->select('id')
        );
    }

    private function applyFtthEndpoints(Builder $builder, Model $model): void
    {
        // Akses ke OLT kabel atau titik temu tidak memberi akses ke perangkat privat di ujungnya.
        $endpoints = match ($model::class) {
            FtthCable::class => ['from_node_id' => FtthNode::class, 'to_node_id' => FtthNode::class],
            FtthSplice::class => [
                'a_node_id' => FtthNode::class, 'b_node_id' => FtthNode::class,
                'a_cable_id' => FtthCable::class, 'b_cable_id' => FtthCable::class,
            ],
            default => [],
        };

        foreach ($endpoints as $column => $related) {
            $key = $model->qualifyColumn($column);
            $builder->where(fn (Builder $query) => $query
                ->whereNull($key)
                ->orWhereIn($key, $related::query()->select('id')));
        }
    }
}
