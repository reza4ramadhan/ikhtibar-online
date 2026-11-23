<?php

namespace App\Http\Controllers\Guru;

use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Http\Resources\StudentQuestionResource;
use App\Models\Exam;
use App\Models\Question;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * G-07 Pratinjau: tampilan persis seperti siswa, tanpa kunci layar dan tanpa menyimpan jawaban.
 * Memakai StudentQuestionResource yang sama, jadi kunci jawaban tetap tidak dikirim ke browser.
 */
class ExamPreviewController extends Controller
{
    public function __invoke(Exam $exam): View
    {
        abort_unless(Gate::allows('view', $exam), 403);

        $items = $exam->questions()->with('options:id,question_id,body,sort_order')->get()
            ->map(fn (Question $q) => (new StudentQuestionResource($q))->resolve())
            ->values();

        return view('student.preview', [
            'exam' => $exam->load('subject:id,name', 'cohort:id,name'),
            'items' => $items,
            'scoredCount' => $exam->questions()->where('type', '!=', QuestionType::Info)->count(),
        ]);
    }
}
