<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deskripsi bebas per port (mis. "Feeder OLT 1/2/3", "ODC-C1 IN", "cadangan pelanggan").
 *
 * Dipisah dari `label` (nama pendek port) supaya tabel port bisa menampilkan keduanya:
 * Nama port + Deskripsi. `notes` tetap dipakai untuk catatan teknis yang lebih panjang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_ports', function (Blueprint $table) {
            $table->string('description', 255)->nullable()->after('label');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_ports', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
