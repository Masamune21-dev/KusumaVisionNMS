<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kabel FTTH bergeometri (fase A «penggambaran kabel»).
 *
 * `ftth_links` hanya menyimpan hubungan LOGIS (port X → node Y). Tabel ini menyimpan kabel
 * FISIK: rute yang benar-benar mengikuti jalan, panjang nyatanya, dan jumlah core-nya.
 * `geometry` = GeoJSON LineString `[[lng, lat], …]` (urutan mengikuti arah gambar operator),
 * jadi render peta cukup membaca satu kolom tanpa tabel simpul terpisah. Simpul beratribut
 * (closure/splice/handhole) menyusul di fase B lewat `ftth_cable_points`.
 *
 * `ftth_links.cable_id` yang sudah ada sejak awal kini bisa diisi; FK sengaja belum dipasang
 * supaya kabel boleh dihapus tanpa memutus tautan logis (kolomnya nullOnDelete saat FK dipasang).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_cables', function (Blueprint $table) {
            $table->id();
            // Sama seperti ftth_nodes: kabel boleh berdiri sendiri (tanpa OLT) dan
            // kepemilikannya ditentukan owner_user_id + is_demo.
            $table->foreignId('snmp_olt_id')->nullable()->constrained('snmp_olts')->nullOnDelete();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);

            $table->string('code', 64);
            $table->string('name', 128)->nullable();
            $table->string('kind', 16)->default('distribution'); // feeder|distribution|drop|patch|internal
            $table->unsignedSmallInteger('core_count')->nullable();
            $table->string('fiber_type', 16)->nullable(); // G.652D | G.657A1 | G.657A2

            // Ujung kabel. Nullable: kabel boleh mulai dari PON OLT (tanpa node hulu).
            $table->foreignId('from_node_id')->nullable()->constrained('ftth_nodes')->nullOnDelete();
            $table->foreignId('to_node_id')->nullable()->constrained('ftth_nodes')->nullOnDelete();

            // GeoJSON LineString: [[lng, lat], [lng, lat], …]
            $table->json('geometry')->nullable();
            $table->decimal('length_m', 10, 1)->nullable();
            $table->decimal('slack_percent', 4, 1)->default(5);
            $table->string('status', 14)->default('active'); // planned|active|broken|retired
            $table->string('color', 16)->nullable();
            $table->boolean('locked')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['snmp_olt_id', 'code']);
            $table->index('kind');
            $table->index('status');
            $table->index('from_node_id');
            $table->index('to_node_id');
            $table->index(['owner_user_id', 'is_demo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_cables');
    }
};
