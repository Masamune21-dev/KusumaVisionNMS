<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penandaan core terpakai secara manual per kabel.
 *
 * Sumber utama pemakaian core adalah topologi (`ftth_links.cable_id` + `core_no`): core yang
 * benar-benar tersambung ke perangkat. Tetapi di lapangan sering core sudah dipakai/booking
 * sebelum tautannya dicatat. Kolom ini menyimpan penanda itu:
 *
 *   {"3": {"status": "used", "label": "Pelanggan Jl. Melati"}, "5": {"status": "reserved"}}
 *
 * JSON dipilih (bukan tabel anak) karena isinya hanya penanda ringan per nomor core, selalu
 * dibaca bersama kabelnya, dan tak pernah di-query sendiri. Pemakaian dari topologi tetap
 * menang bila keduanya ada — lihat FtthCableService::cores().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_cables', function (Blueprint $table) {
            $table->json('core_marks')->nullable()->after('core_count');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_cables', function (Blueprint $table) {
            $table->dropColumn('core_marks');
        });
    }
};
