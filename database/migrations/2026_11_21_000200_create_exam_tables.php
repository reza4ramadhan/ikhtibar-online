<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->foreignId('period_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('cohort_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('access_token', 6)->unique();
            $table->enum('status', ['draft', 'ready', 'open', 'closed', 'archived'])->default('draft')->index();
            $table->boolean('entry_open')->default(true);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->boolean('shuffle_questions')->default(true);
            $table->boolean('shuffle_options')->default(true);
            $table->boolean('lock_answered_questions')->default(false);
            $table->boolean('lock_enabled')->default(true);
            $table->enum('result_visibility', ['none', 'score'])->default('none');
            $table->timestamp('results_released_at')->nullable();
            $table->timestamps();
        });

        Schema::create('exam_supervisors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['exam_id', 'user_id']);
        });

        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['mcq', 'true_false', 'info']);
            $table->longText('body');
            $table->text('explanation')->nullable();
            $table->decimal('points', 5, 2)->default(1);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->enum('status', ['draft', 'approved'])->default('approved');
            $table->enum('source', ['manual', 'ai_import'])->default('manual');
            // FK ke import_batches ditambahkan di Fase 3.
            $table->unsignedBigInteger('import_batch_id')->nullable()->index();
            $table->decimal('ai_confidence', 3, 2)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['exam_id', 'sort_order']);
        });

        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->boolean('is_correct')->default(false);
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('questions');
        Schema::dropIfExists('exam_supervisors');
        Schema::dropIfExists('exams');
    }
};
