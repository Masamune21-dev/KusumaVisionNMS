<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titik temu kabel FTTH (splice closure / patch / splitter).
 *
 * Satu baris = satu sambungan dua ujung fiber di satu titik fisik. Setiap sisi boleh berupa
 * **core kabel** (`a_cable_id` + `a_core_no`) atau **port perangkat** (`a_node_id` + `a_node_port_no`),
 * jadi satu tabel menangani tiga kasus lapangan:
 *  - kabel ↔ kabel  → splice di closure (feeder ↔ distribution, distribution ↔ drop),
 *  - kabel ↔ OTB/ODC/ODP → terminasi/patch di port perangkat,
 *  - titik temu yang sekaligus dicatat sebagai **catatan FTTH** (`record_id`) supaya riwayat
 *    penjaluran dan sambungan saling tertaut.
 *
 * Koordinat disimpan di sini (bukan diturunkan dari geometri kabel) karena closure punya posisi
 * sendiri di lapangan — sering di tiang/handhole yang tidak tepat di atas rute kabel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_splices', function (Blueprint $table) {
            $table->id();
            // Cakupan data mengikuti kabel/perangkat yang disambung (pola ftth_nodes/ftth_cables).
            $table->foreignId('snmp_olt_id')->nullable()->constrained('snmp_olts')->nullOnDelete();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);

            $table->string('kind', 14)->default('splice'); // splice|connector|splitter|patch
            $table->string('closure_name', 128)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('loss_db', 4, 2)->nullable();
            $table->text('notes')->nullable();

            // Catatan penjaluran FTTH yang menandai titik temu ini (opsional).
            $table->foreignId('record_id')->nullable()->constrained('ftth_records')->nullOnDelete();

            // Sisi A & B: tepat satu bentuk per sisi (core kabel ATAU port perangkat).
            $table->foreignId('a_cable_id')->nullable()->constrained('ftth_cables')->cascadeOnDelete();
            $table->unsignedSmallInteger('a_core_no')->nullable();
            $table->foreignId('a_node_id')->nullable()->constrained('ftth_nodes')->nullOnDelete();
            $table->unsignedSmallInteger('a_node_port_no')->nullable();

            $table->foreignId('b_cable_id')->nullable()->constrained('ftth_cables')->cascadeOnDelete();
            $table->unsignedSmallInteger('b_core_no')->nullable();
            $table->foreignId('b_node_id')->nullable()->constrained('ftth_nodes')->nullOnDelete();
            $table->unsignedSmallInteger('b_node_port_no')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['a_cable_id', 'a_core_no']);
            $table->index(['b_cable_id', 'b_core_no']);
            $table->index('record_id');
            $table->index(['owner_user_id', 'is_demo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_splices');
    }
};
