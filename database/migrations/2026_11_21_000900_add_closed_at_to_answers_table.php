<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Tutup soal yang sudah dijawab" (G-06) ditegakkan di server: jawaban ditutup saat siswa
 * menyimpan jawaban soal lain, dan jawaban yang tertutup tidak bisa diubah lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('answers', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('client_saved_at');
        });
    }

    public function down(): void
    {
        Schema::table('answers', function (Blueprint $table) {
            $table->dropColumn('closed_at');
        });
    }
};
