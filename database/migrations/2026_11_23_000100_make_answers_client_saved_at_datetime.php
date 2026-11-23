<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * client_saved_at berasal dari jam perangkat siswa, yang bisa salah (mis. reset ke 1970 atau
 * lewat 2038). MySQL TIMESTAMP hanya menerima 1970-01-01 00:00:01 s/d 2038-01-19, sehingga
 * simpan jawaban gagal (500). DATETIME menerima tahun 1000–9999. Ditemukan saat uji di MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('answers', function (Blueprint $table) {
            $table->dateTime('client_saved_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('answers', function (Blueprint $table) {
            $table->timestamp('client_saved_at')->nullable()->change();
        });
    }
};
