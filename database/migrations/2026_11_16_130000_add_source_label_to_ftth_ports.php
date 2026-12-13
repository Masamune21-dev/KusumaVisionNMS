<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sumber port OTB/ODC tidak selalu PON OLT.
 *
 * Sumber terstruktur (PON OLT atau port perangkat lain) tetap disimpan sebagai
 * `ftth_links` supaya jalurnya bisa ditelusuri. Untuk sumber yang tidak terstruktur
 * (SFP switch/router, interkoneksi, atau catatan bebas) dipakai kolom `source_label`.
 * Keduanya OPSIONAL: port boleh belum punya sumber sama sekali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_ports', function (Blueprint $table) {
            $table->string('source_label', 128)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_ports', function (Blueprint $table) {
            $table->dropColumn('source_label');
        });
    }
};
