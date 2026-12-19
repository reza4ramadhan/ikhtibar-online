<?php

namespace App\Models;

use App\Enums\DeviceRequestStatus;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Permintaan pindah perangkat (S-02 → G-08 "Izinkan / Tolak"). Hanya hash token yang disimpan. */
#[Hidden(['device_token_hash'])]
class DeviceRequest extends Model
{
    protected function casts(): array
    {
        return [
            'status' => DeviceRequestStatus::class,
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ExamSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class, 'exam_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function hasDeviceToken(?string $raw): bool
    {
        return $raw !== null && $raw !== '' && hash_equals($this->device_token_hash, hash('sha256', $raw));
    }
}
