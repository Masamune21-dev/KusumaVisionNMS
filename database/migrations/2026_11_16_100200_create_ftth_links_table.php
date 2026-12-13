<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tautan topologi FTTH: satu baris = satu serat/segmen dari sumber ke port tujuan.
 *
 * Contoh:
 *  - OLT PON 1/2/3 → OTB-A port 5   (`kind=feeder`, `from_kind=olt_pon`)
 *  - OTB-A port 5  → ODC-C1 port 1  (`kind=distribution`, `from_kind=node_port`)
 *  - ODC-C1 port 7 → ODP-023        (`kind=distribution`)
 *  - OTP port …    → OTB lain       (`kind=patch`)
 *
 * Induk sebuah node dihitung dari tautan masuk (`to_node_id`), bukan kolom `parent_id`,
 * supaya satu node bisa punya lebih dari satu sumber (mis. OTB dengan dua kabel feeder).
 * `to_port_no` unik per node: satu port tujuan hanya boleh ditempati satu tautan aktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_links', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16)->default('distribution'); // feeder|distribution|drop|patch|internal
            $table->string('from_kind', 12)->default('node_port'); // olt_pon|node_port
            $table->foreignId('from_olt_id')->nullable()->constrained('snmp_olts')->nullOnDelete();
            $table->unsignedSmallInteger('from_slot')->nullable();
            $table->unsignedSmallInteger('from_port')->nullable();
            $table->foreignId('from_node_id')->nullable()->constrained('ftth_nodes')->nullOnDelete();
            $table->unsignedSmallInteger('from_port_no')->nullable();
            $table->foreignId('to_node_id')->constrained('ftth_nodes')->cascadeOnDelete();
            $table->unsignedSmallInteger('to_port_no')->nullable();
            $table->unsignedBigInteger('cable_id')->nullable(); // FK menyusul di fase B
            $table->unsignedSmallInteger('core_no')->nullable();
            $table->decimal('length_m', 8, 1)->nullable();
            $table->string('status', 14)->default('active'); // planned|active|broken
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Satu serat per port tujuan. NULL boleh berulang (ODP tanpa port).
            $table->unique(['to_node_id', 'to_port_no']);
            $table->index('from_node_id');
            $table->index('from_olt_id');
            $table->index('kind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_links');
    }
};
