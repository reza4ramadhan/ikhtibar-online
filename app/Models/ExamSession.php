<?php

namespace App\Models;

use App\Enums\GradingStatus;
use App\Enums\SessionStatus;
use App\Enums\SubmitType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Status, waktu, skor, token perangkat, percobaan, dan izin remedial hanya diubah oleh service
 * (ExamLifecycle, ScoringService, ResultsService), tidak pernah lewat mass assignment.
 *
 * @property-read int|null $answered_count jumlah soal yang dijawab; hanya terisi lewat withCount di G-08
 */
#[Fillable(['ip_address', 'user_agent'])]
#[Hidden(['device_token_hash', 'layout'])]
class ExamSession extends Model
{
    use HasFactory;

    /** Ujian pertama (termasuk susulan) dan remedial (DECISIONS #41). */
    public const ATTEMPT_MAIN = 1;

    public const ATTEMPT_REMEDIAL = 2;

    protected $attributes = [
        'attempt' => self::ATTEMPT_MAIN,
        'status' => 'waiting',
        'extra_minutes' => 0,
        'lock_count' => 0,
        'grading_status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'status' => SessionStatus::class,
            'submit_type' => SubmitType::class,
            'grading_status' => GradingStatus::class,
            'joined_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'locked_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'remedial_allowed_at' => 'immutable_datetime',
            'attempt' => 'integer',
            'extra_minutes' => 'integer',
            'lock_count' => 'integer',
            'layout' => 'array',
            'score' => 'decimal:2',
        ];
    }

    public function isRemedial(): bool
    {
        return $this->attempt === self::ATTEMPT_REMEDIAL;
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return HasMany<Answer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }

    /** @return HasMany<LockEvent, $this> */
    public function lockEvents(): HasMany
    {
        return $this->hasMany(LockEvent::class)->orderBy('locked_at');
    }

    /** Kunci yang sedang aktif (belum dibuka). */
    public function openLock(): ?LockEvent
    {
        return $this->lockEvents()->whereNull('unlocked_at')->latest('locked_at')->first();
    }

    /** @return HasMany<DeviceRequest, $this> */
    public function deviceRequests(): HasMany
    {
        return $this->hasMany(DeviceRequest::class);
    }

    /** Membandingkan token mentah dari cookie dengan hash tersimpan (SECURITY §5). */
    public function hasDeviceToken(?string $rawToken): bool
    {
        return $rawToken !== null
            && $rawToken !== ''
            && hash_equals($this->device_token_hash, hash('sha256', $rawToken));
    }

    /** @return list<int> */
    public function layoutQuestionIds(): array
    {
        return array_map('intval', $this->layout['questions'] ?? []);
    }
}
