<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fase 2: kunci layar dan pindah perangkat (SCHEMA.md "Integritas"). Data audit, jangan dihapus. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_session_id')->constrained()->cascadeOnDelete();
            $table->enum('reason', ['tab_hidden', 'window_blur', 'fullscreen_exit', 'page_hide', 'second_device', 'manual']);
            $table->timestamp('locked_at');
            $table->string('student_note', 500)->nullable();
            $table->timestamp('student_note_at')->nullable();
            $table->json('client_meta')->nullable();
            $table->foreignId('unlocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unlocked_at')->nullable();
            $table->unsignedSmallInteger('extra_minutes_granted')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['exam_session_id', 'unlocked_at']);
        });

        Schema::create('device_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_session_id')->constrained()->cascadeOnDelete();
            $table->char('device_token_hash', 64);
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('lock_event_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();

            $table->index(['exam_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_requests');
        Schema::dropIfExists('lock_events');
    }
};
