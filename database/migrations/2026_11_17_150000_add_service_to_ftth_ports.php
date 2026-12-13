<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jenis jalur per port OTB/ODC (permintaan pemilik 17 Nov 2026): port OTB tidak hanya
 * meneruskan jalur ONU (FTTH) ke ODC/ODP, tetapi juga PTP switch, TV, mitra, dan
 * distribusi/backbone sendiri.
 *
 *  - `service`      : ftth|ptp|tv|partner|backbone|other (null = belum diisi; port yang
 *                     diteruskan ke ODC/ODP dianggap ftth di tampilan).
 *  - `target_label` : tujuan bebas untuk jalur non-perangkat (mis. "SW-POP-2 Gi0/3").
 *
 * Keduanya nullable → aman untuk baris lama, dan `down()` membuangnya kembali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_ports', function (Blueprint $table) {
            $table->string('service', 16)->nullable()->after('source_label');
            $table->string('target_label', 128)->nullable()->after('service');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_ports', function (Blueprint $table) {
            $table->dropColumn(['service', 'target_label']);
        });
    }
};
