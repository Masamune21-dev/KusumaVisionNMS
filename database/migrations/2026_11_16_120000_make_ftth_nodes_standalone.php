<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OTB berdiri sendiri: tidak lagi terikat satu OLT/PON.
 *
 * Sumber fiber dicatat PER PORT lewat `ftth_links` (`from_kind=olt_pon`,
 * `to_node_id=OTB`, `to_port_no=n`), sehingga satu OTB 24 port boleh menerima beberapa
 * port PON dari OLT berbeda. Untuk kepemilikan/visibilitas node tanpa OLT:
 *  - `owner_user_id` = partner pemilik (NULL = Pusat),
 *  - `is_demo` = pemisahan data demo.
 *
 * Kolom `snmp_olt_id` dibuat nullable untuk OTB standalone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_nodes', function (Blueprint $table) {
            $table->foreignId('owner_user_id')->nullable()->after('snmp_olt_id')->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false)->after('owner_user_id');
            $table->index('owner_user_id');
            $table->index('is_demo');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ftth_nodes ALTER COLUMN snmp_olt_id DROP NOT NULL');

            return;
        }

        Schema::table('ftth_nodes', function (Blueprint $table) {
            $table->foreignId('snmp_olt_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rollback fitur: node tanpa OLT (OTB standalone) dibuang agar kolom bisa NOT NULL.
        DB::table('ftth_nodes')->whereNull('snmp_olt_id')->delete();

        Schema::table('ftth_nodes', function (Blueprint $table) {
            $table->dropIndex(['owner_user_id']);
            $table->dropIndex(['is_demo']);
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropColumn('is_demo');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ftth_nodes ALTER COLUMN snmp_olt_id SET NOT NULL');

            return;
        }

        Schema::table('ftth_nodes', function (Blueprint $table) {
            $table->foreignId('snmp_olt_id')->nullable(false)->change();
        });
    }
};
