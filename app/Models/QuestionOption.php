<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `is_correct` tidak fillable dan selalu tersembunyi saat serialisasi:
 * kunci jawaban tidak pernah dikirim ke siswa (GUIDE §5 aturan 6).
 */
#[Fillable(['body', 'sort_order'])]
#[Hidden(['is_correct'])]
class QuestionOption extends Model
{
    use HasFactory;

    protected $attributes = ['is_correct' => false, 'sort_order' => 0];

    protected function casts(): array
    {
        return [
            'is_correct' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Mengubah opsi = mengubah kunci, jadi ikut aturan kunci soal.
        static::creating(fn (QuestionOption $o) => $o->question->assertEditable());
        static::updating(fn (QuestionOption $o) => $o->question->assertEditable());
        static::deleting(fn (QuestionOption $o) => $o->question->assertEditable());
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
