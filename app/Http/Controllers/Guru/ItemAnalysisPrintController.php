<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Services\ItemAnalysis;
use App\Support\Audit;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * "Cetak analisis" (G-10, tab Analisis butir): halaman siap cetak, sama seperti lembar jawaban
 * (DECISIONS #13, #42). Isinya dari ItemAnalysis, jadi angkanya sama dengan tab dan Excel.
 */
class ItemAnalysisPrintController extends Controller
{
    public function __invoke(Exam $exam, ItemAnalysis $itemAnalysis): View
    {
        Gate::authorize('view', $exam);
        Audit::log('exam.results_exported', $exam, ['format' => 'print_analysis']);

        return view('guru.item-analysis', [
            'exam' => $exam->load('subject:id,name', 'cohort:id,name'),
            'analysis' => $itemAnalysis->analyze($exam),
        ]);
    }
}
