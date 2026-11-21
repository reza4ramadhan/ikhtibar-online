<?php

namespace App\Models;

use App\Enums\LockReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Catatan kunci/buka kunci (GUIDE §5 aturan 8). Data audit: tidak ada mass assignment, tidak dihapus. */
class LockEvent extends Model
{
    protected function casts(): array
    {
        return [
            'reason' => LockReason::class,
            'locked_at' => 'immutable_datetime',
            'student_note_at' => 'immutable_datetime',
            'unlocked_at' => 'immutable_datetime',
            'client_meta' => 'array',
            'extra_minutes_granted' => 'integer',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class, 'exam_session_id');
    }

    public function unlocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unlocked_by');
    }
}
