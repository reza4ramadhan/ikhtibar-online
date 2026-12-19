<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** `is_correct` dan `points_awarded` hanya diisi ScoringService. */
#[Fillable(['question_option_id', 'essay_text', 'is_flagged', 'client_saved_at'])]
#[Hidden(['is_correct', 'points_awarded'])]
class Answer extends Model
{
    use HasFactory;

    protected $attributes = ['is_flagged' => false];

    protected function casts(): array
    {
        return [
            'is_flagged' => 'boolean',
            'is_correct' => 'boolean',
            'points_awarded' => 'decimal:2',
            'client_saved_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ExamSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class, 'exam_session_id');
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /** @return BelongsTo<QuestionOption, $this> */
    public function option(): BelongsTo
    {
        return $this->belongsTo(QuestionOption::class, 'question_option_id');
    }
}
