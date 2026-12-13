<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kunci posisi pin catatan penjaluran FTTH di peta — sama seperti pin ONU & ODP.
 *
 * Bawaan `true` (terkunci): pin tidak bisa digeser sampai tombol "Buka Kunci" ditekan,
 * supaya koordinat hasil pencatatan lapangan tidak bergeser tak sengaja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_records', function (Blueprint $table) {
            $table->boolean('locked')->default(true)->after('longitude');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_records', function (Blueprint $table) {
            $table->dropColumn('locked');
        });
    }
};
