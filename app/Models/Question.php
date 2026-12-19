<?php

namespace App\Models;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Exceptions\QuestionLockedException;
use App\Support\QuestionHtml;
use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Soal milik satu ujian (DECISIONS #12). */
#[Fillable(['type', 'body', 'explanation', 'points', 'sort_order'])]
#[Hidden(['explanation', 'ai_notes', 'ai_confidence'])]
class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    private static bool $editGuardDisabled = false;

    protected $attributes = [
        'points' => 1,
        'sort_order' => 0,
        'status' => 'approved',
        'source' => 'manual',
    ];

    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'status' => QuestionStatus::class,
            'source' => QuestionSource::class,
            'points' => 'decimal:2',
            'sort_order' => 'integer',
            'ai_confidence' => 'decimal:2',
            'approved_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Question $q) {
            if ($q->type === QuestionType::Info) {
                $q->points = 0;
            }
        });

        // SECURITY §8: isi soal selalu disanitasi saat disimpan, dari jalur mana pun.
        static::saving(function (Question $q) {
            if ($q->isDirty('body')) {
                $q->body = QuestionHtml::sanitize($q->body);
            }
        });

        static::creating(fn (Question $q) => $q->assertEditable());
        static::updating(fn (Question $q) => $q->assertEditable());
        static::deleting(fn (Question $q) => $q->assertEditable());
    }

    /**
     * Untuk aksi resmi "Perbaiki kunci" (G-10) yang wajib tercatat di audit log.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutEditGuard(callable $callback): mixed
    {
        $previous = self::$editGuardDisabled;
        self::$editGuardDisabled = true;

        try {
            return $callback();
        } finally {
            self::$editGuardDisabled = $previous;
        }
    }

    public function isEditable(): bool
    {
        return self::$editGuardDisabled || $this->exam->questionsEditable();
    }

    public function assertEditable(): void
    {
        if (! $this->isEditable()) {
            throw new QuestionLockedException;
        }
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    /** @return HasMany<QuestionOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('sort_order')->orderBy('id');
    }

    public function correctOption(): ?QuestionOption
    {
        return $this->options->firstWhere('is_correct', true);
    }
}
