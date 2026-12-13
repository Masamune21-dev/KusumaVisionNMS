<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dokumentasi titik temu: foto closure + jenis titik fisiknya.
 *
 * `point_kind` menjawab «sambungan ini ada di mana» — closure gantung (aerial), closure dalam
 * handhole/manhole, rak di POP, atau splitter box. Ini yang dicari teknisi saat gangguan, bukan
 * hanya koordinat. `photo_path` menyimpan satu foto dokumentasi (disk privat, disajikan lewat
 * rute ber-auth) seperti foto ODP/OTB/ODC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_splices', function (Blueprint $table) {
            $table->string('point_kind', 16)->default('closure')->after('closure_name');
            $table->string('photo_path')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_splices', function (Blueprint $table) {
            $table->dropColumn(['point_kind', 'photo_path']);
        });
    }
};
