<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Services\ExamResultsQuery;
use App\Support\Audit;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * "PDF jawaban per siswa" (G-10): halaman siap cetak, satu siswa per halaman.
 * Guru memakai "Cetak → Simpan sebagai PDF" di browser, jadi tidak perlu pustaka PDF di server.
 */
class AnswerSheetsController extends Controller
{
    public function __invoke(Exam $exam, ExamResultsQuery $query): View
    {
        abort_unless(Gate::allows('view', $exam), 403);
        Audit::log('exam.results_exported', $exam, ['format' => 'print']);

        return view('guru.answer-sheets', [
            'exam' => $exam->load('subject:id,name', 'cohort:id,name'),
            'rows' => $query->recap($exam)->where('present', true)->values(),
            'questions' => $query->scoredQuestions($exam),
            'query' => $query,
        ]);
    }
}
