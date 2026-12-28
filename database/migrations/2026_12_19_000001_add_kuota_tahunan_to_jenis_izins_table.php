<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jenis_izins', function (Blueprint $table) {
            $table->unsignedSmallInteger('kuota_tahunan')->nullable()->after('max_hari');
        });

        DB::table('jenis_izins')->where('kode', 'cuti')->update(['kuota_tahunan' => 12]);
    }

    public function down(): void
    {
        Schema::table('jenis_izins', function (Blueprint $table) {
            $table->dropColumn('kuota_tahunan');
        });
    }
};
