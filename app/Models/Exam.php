<?php

namespace App\Models;

use App\Enums\ExamStatus;
use App\Enums\ResultVisibility;
use Database\Factories\ExamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * `status`, `access_token`, `started_at`, `closed_at`, dan `results_released_at`
 * hanya diubah lewat aksi (ExamLifecycle), bukan mass assignment.
 */
#[Fillable([
    'title', 'exam_label', 'subject_id', 'period_id', 'cohort_id', 'duration_minutes', 'ends_at',
    'shuffle_questions', 'shuffle_options', 'lock_answered_questions', 'lock_enabled',
    'result_visibility',
])]
class Exam extends Model
{
    /** @use HasFactory<ExamFactory> */
    use HasFactory;

    /** Tanpa 0/O/1/I/L supaya mudah dibacakan di ruangan. */
    public const TOKEN_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Sama dengan default kolom di migrasi, supaya model baru langsung konsisten. */
    protected $attributes = [
        'status' => 'draft',
        'entry_open' => true,
        'shuffle_questions' => true,
        'shuffle_options' => true,
        'lock_answered_questions' => false,
        'lock_enabled' => true,
        'result_visibility' => 'none',
    ];

    protected function casts(): array
    {
        return [
            'status' => ExamStatus::class,
            'result_visibility' => ResultVisibility::class,
            'duration_minutes' => 'integer',
            'entry_open' => 'boolean',
            'shuffle_questions' => 'boolean',
            'shuffle_options' => 'boolean',
            'lock_answered_questions' => 'boolean',
            'lock_enabled' => 'boolean',
            'started_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'results_released_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Exam $exam) {
            $exam->access_token ??= static::generateAccessToken();
            // Periode akademik otomatis = periode aktif (untuk rekap per periode, GUIDE §9).
            $exam->period_id ??= Period::query()->where('is_active', true)->orderByDesc('id')->value('id');
        });

        // Judul dibentuk otomatis "Mapel — Periode ujian" (G-04, DECISIONS #14).
        static::saving(function (Exam $exam) {
            if (filled($exam->exam_label) && $exam->subject_id && ($exam->isDirty(['exam_label', 'subject_id']) || blank($exam->title))) {
                $subject = Subject::find($exam->subject_id)?->name;
                $exam->title = $subject ? $subject.' — '.$exam->exam_label : $exam->exam_label;
            }
        });
    }

    public static function generateAccessToken(): string
    {
        do {
            $token = '';
            for ($i = 0; $i < 6; $i++) {
                $token .= self::TOKEN_ALPHABET[random_int(0, strlen(self::TOKEN_ALPHABET) - 1)];
            }
        } while (static::where('access_token', $token)->exists());

        return $token;
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<Period, $this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    /** @return BelongsTo<Cohort, $this> */
    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsToMany<User, $this> */
    public function supervisors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'exam_supervisors')->withTimestamps();
    }

    /** @return HasMany<Question, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(Question::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ImportBatch, $this> */
    public function importBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class);
    }

    /** @return HasMany<ExamSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(ExamSession::class);
    }

    public function isSupervisedBy(User $user): bool
    {
        return $this->created_by === $user->id
            || $this->supervisors()->whereKey($user->id)->exists();
    }

    public function acceptsEntry(): bool
    {
        return $this->status->acceptsEntry() && $this->entry_open;
    }

    /**
     * Soal boleh diedit hanya sebelum ujian pernah dimulai (GUIDE §5 aturan 9). Ujian yang dibuka
     * ulang kembali Siap tetapi `started_at` tetap terisi sampai mulai lagi, jadi soal tetap
     * terkunci karena sudah ada jawaban yang dinilai (DECISIONS #40).
     */
    public function questionsEditable(): bool
    {
        return $this->status->questionsEditable() && $this->started_at === null;
    }

    /** Ujian Siap hasil "Buka ulang ujian": lobi putaran berikutnya (DECISIONS #40). */
    public function isReopenedLobby(): bool
    {
        return $this->status === ExamStatus::Ready && $this->started_at !== null;
    }
}
