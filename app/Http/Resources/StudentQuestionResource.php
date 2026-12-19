<?php

namespace App\Http\Resources;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Support\QuestionHtml;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu-satunya bentuk soal yang dikirim ke siswa (SECURITY §4):
 * id, tipe, isi, bobot, dan opsi (id, isi). Tanpa kunci jawaban dan tanpa pembahasan.
 * Bobot ditampilkan di S-04 ("bobot 2"), lihat DECISIONS #15.
 *
 * @mixin Question
 */
class StudentQuestionResource extends JsonResource
{
    /** @param  list<int>  $optionOrder  urutan opsi dari layout sesi */
    public function __construct(Question $question, private readonly array $optionOrder = [])
    {
        parent::__construct($question);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $options = $this->options->keyBy('id');
        $ordered = collect($this->optionOrder ?: $options->keys()->all())
            ->map(fn ($id) => $options->get($id))
            ->filter();

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            // Disanitasi lagi saat ditampilkan (SECURITY §8); dirender dengan x-html.
            'body' => QuestionHtml::sanitize($this->body),
            'points' => $this->type->isScored() ? (float) $this->points : 0,
            'options' => $ordered->map(fn (QuestionOption $o) => [
                'id' => $o->id,
                'body' => $o->body,
            ])->values()->all(),
        ];
    }
}
