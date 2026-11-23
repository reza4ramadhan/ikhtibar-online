<?php

use App\Support\QuestionHtml;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Isi soal kini HTML tersanitasi (G-05 rich text). Teks lama diubah menjadi paragraf. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('questions')->orderBy('id')->each(function ($q) {
            DB::table('questions')->where('id', $q->id)->update(['body' => QuestionHtml::sanitize($q->body)]);
        });
    }

    public function down(): void
    {
        DB::table('questions')->orderBy('id')->each(function ($q) {
            DB::table('questions')->where('id', $q->id)->update(['body' => QuestionHtml::toPlainText($q->body)]);
        });
    }
};
