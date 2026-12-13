<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan penjaluran lapangan kini bisa menempel ke perangkat FTTH mana pun
 * (OTB/ODC/ODP), bukan hanya ODP. `odp_id` lama dipertahankan agar kode/API yang
 * sudah memakainya tidak berubah; data lamanya di-backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_records', function (Blueprint $table) {
            $table->foreignId('ftth_node_id')
                ->nullable()
                ->after('odp_id')
                ->constrained('ftth_nodes')
                ->nullOnDelete();
            $table->index('ftth_node_id');
        });

        DB::table('ftth_records')
            ->whereNotNull('odp_id')
            ->update(['ftth_node_id' => DB::raw('odp_id')]);
    }

    public function down(): void
    {
        Schema::table('ftth_records', function (Blueprint $table) {
            $table->dropForeign(['ftth_node_id']);
            $table->dropIndex(['ftth_node_id']);
            $table->dropColumn('ftth_node_id');
        });
    }
};
