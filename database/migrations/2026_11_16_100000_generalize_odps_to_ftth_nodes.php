<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generalisasi `odps` menjadi `ftth_nodes` bertipe (odp/odc/otb).
 *
 * Rename tabel dipilih supaya seluruh fitur ODP yang sudah matang (peta, foto, warna,
 * kunci pin, alarm, API) otomatis dipakai ODC/OTB tanpa menduplikasi kode. Nama kolom
 * lama TIDAK diubah (mis. `onu_odp_links.odp_id`) agar kode & data lama tetap jalan;
 * maknanya kini "id node FTTH".
 *
 * Catatan produksi: PostgreSQL otomatis memindahkan foreign key anak saat rename.
 * Di sqlite (test) rename juga memperbarui referensi selama `legacy_alter_table` mati
 * (bawaan SQLite modern).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('odps', 'ftth_nodes');

        Schema::table('ftth_nodes', function (Blueprint $table) {
            $table->string('type', 16)->default('odp')->after('id');
            $table->string('code', 64)->nullable()->after('name');
            // Jenis sumber fiber: dari PON OLT, port node lain, switch/router (SFP),
            // atau interkoneksi operator lain. PON hanya wajib bila sumbernya OLT.
            $table->string('upstream_kind', 16)->nullable()->after('port');
            $table->string('upstream_label', 128)->nullable()->after('upstream_kind');
            // Kapasitas port (OTB 8/12/16/24/48; ODC jumlah port keluar) & rasio splitter.
            $table->unsignedSmallInteger('port_count')->nullable()->after('upstream_label');
            $table->string('splitter_ratio', 16)->nullable()->after('port_count');
            $table->string('connector_type', 16)->nullable()->after('splitter_ratio');
            $table->string('status', 16)->default('active')->after('connector_type');
            $table->string('address', 255)->nullable()->after('longitude');
            $table->date('installed_at')->nullable()->after('address');

            $table->index('type');
            $table->index('status');
            // Kode aset unik per OLT & tipe. Kode kosong (NULL) boleh berulang.
            $table->unique(['snmp_olt_id', 'type', 'code']);
        });

        // OTB dalam rak/pop boleh belum punya koordinat; ODP tetap divalidasi wajib di
        // controller supaya perilaku lamanya tetap terjaga.
        $this->setCoordinatesNullable(true);

        // Baris lama semuanya ODP. Sumber dianggap PON OLT bila slot/port sudah terisi.
        DB::table('ftth_nodes')->update(['type' => 'odp']);
        DB::table('ftth_nodes')
            ->whereNotNull('slot')
            ->whereNotNull('port')
            ->update(['upstream_kind' => 'olt_pon']);
    }

    /**
     * SQLite memakai schema builder untuk mengubah nullability koordinat.
     */
    private function setCoordinatesNullable(bool $nullable): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $action = $nullable ? 'DROP NOT NULL' : 'SET NOT NULL';
            DB::statement("ALTER TABLE ftth_nodes ALTER COLUMN latitude {$action}");
            DB::statement("ALTER TABLE ftth_nodes ALTER COLUMN longitude {$action}");

            return;
        }

        Schema::table('ftth_nodes', function (Blueprint $table) use ($nullable) {
            $table->decimal('latitude', 10, 7)->nullable($nullable)->change();
            $table->decimal('longitude', 10, 7)->nullable($nullable)->change();
        });
    }

    public function down(): void
    {
        // Hapus node non-ODP sebelum membuang kolom tipe saat rollback.
        DB::table('ftth_nodes')->where('type', '!=', 'odp')->delete();

        Schema::table('ftth_nodes', function (Blueprint $table) {
            $table->dropUnique(['snmp_olt_id', 'type', 'code']);
            $table->dropIndex(['type']);
            $table->dropIndex(['status']);
            $table->dropColumn([
                'type', 'code', 'upstream_kind', 'upstream_label', 'port_count',
                'splitter_ratio', 'connector_type', 'status', 'address', 'installed_at',
            ]);
        });

        $this->setCoordinatesNullable(false);

        Schema::rename('ftth_nodes', 'odps');
    }
};
