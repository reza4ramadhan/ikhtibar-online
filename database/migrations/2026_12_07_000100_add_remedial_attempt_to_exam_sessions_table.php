<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remedial di ujian yang sama (DECISIONS #41): satu siswa bisa punya sesi ujian pertama
 * (attempt 1) dan satu sesi remedial (attempt 2). Izin remedial dicatat di sesi pertama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->unsignedTinyInteger('attempt')->default(1)->after('student_id');
            $table->timestamp('remedial_allowed_at')->nullable()->after('grading_status');
        });

        // Indeks baru dibuat dulu: MySQL memakai indeks unik lama untuk foreign key exam_id.
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->unique(['exam_id', 'student_id', 'attempt']);
        });
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->dropUnique(['exam_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->unique(['exam_id', 'student_id']);
        });
        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->dropUnique(['exam_id', 'student_id', 'attempt']);
            $table->dropColumn(['attempt', 'remedial_allowed_at']);
        });
    }
};
