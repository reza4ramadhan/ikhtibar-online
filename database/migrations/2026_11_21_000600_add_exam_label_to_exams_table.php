<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * G-04 mengikuti prototype: "Periode ujian" berupa teks bebas (UTS, Ujian Level 1),
 * judul ujian dibentuk otomatis "Mapel — Periode ujian". Lihat DECISIONS #14.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->string('exam_label', 100)->default('')->after('title');
        });

        // Isi dari judul lama: bagian setelah " — ", atau seluruh judul.
        foreach (DB::table('exams')->get(['id', 'title']) as $exam) {
            $label = str_contains($exam->title, ' — ') ? trim(explode(' — ', $exam->title, 2)[1]) : $exam->title;
            DB::table('exams')->where('id', $exam->id)->update(['exam_label' => mb_substr($label, 0, 100)]);
        }
    }

    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropColumn('exam_label');
        });
    }
};
