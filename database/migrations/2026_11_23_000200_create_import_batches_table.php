<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fase 3: impor soal dari PDF dengan AI (GUIDE §10). Hasilnya hanya draf yang wajib ditinjau pengajar. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->constrained('users');
            $table->string('file_path')->nullable();
            $table->string('original_name');
            $table->enum('status', ['queued', 'processing', 'needs_review', 'done', 'failed'])->default('queued');
            $table->string('provider', 40);
            $table->string('model', 80);
            $table->unsignedSmallInteger('question_count')->nullable();
            $table->longText('raw_response')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('file_deleted_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->index(['exam_id', 'status']);
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->foreign('import_batch_id')->references('id')->on('import_batches')->nullOnDelete();
            $table->text('ai_notes')->nullable()->after('ai_confidence');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropForeign(['import_batch_id']);
            $table->dropColumn('ai_notes');
        });
        Schema::dropIfExists('import_batches');
    }
};
