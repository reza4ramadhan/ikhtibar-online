<?php

namespace App\Http\Resources;

use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu-satunya bentuk soal yang dikirim ke siswa (SECURITY §4):
 * id, tipe, isi, dan opsi (id, isi). Tanpa kunci, tanpa pembahasan, tanpa poin.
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

    public function toArray(Request $request): array
    {
        $options = $this->options->keyBy('id');
        $ordered = collect($this->optionOrder ?: $options->keys()->all())
            ->map(fn ($id) => $options->get($id))
            ->filter();

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'body' => $this->body,
            'options' => $ordered->map(fn (QuestionOption $o) => [
                'id' => $o->id,
                'body' => $o->body,
            ])->values()->all(),
        ];
    }
}
