<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Port fisik sebuah node FTTH.
 *
 * OTB: port terminasi (satu adapter per core). ODC: port keluaran splitter. ODP tidak
 * memakai tabel ini pada fase A — port drop-nya tetap diwakili `onu_odp_links`.
 * `status` adalah cache tampilan; `FtthPortService` menyinkronkannya saat tautan
 * dipasang/dilepas, sementara `reserved`/`broken` diisi manual operator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_ports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('node_id')->constrained('ftth_nodes')->cascadeOnDelete();
            $table->unsignedSmallInteger('port_no');
            $table->string('label', 64)->nullable();
            $table->string('direction', 8)->default('bi'); // in|out|bi
            $table->string('status', 12)->default('free'); // free|used|reserved|broken
            $table->string('splitter_ratio', 16)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['node_id', 'port_no']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_ports');
    }
};
