<?php

namespace App\Filament\Resources\Exams;

use App\Enums\ExamStatus;
use App\Filament\Resources\Exams\Pages\CreateExam;
use App\Filament\Resources\Exams\Pages\EditExam;
use App\Filament\Resources\Exams\Pages\EditExamQuestions;
use App\Filament\Resources\Exams\Pages\EditExamSettings;
use App\Filament\Resources\Exams\Pages\ExamResults;
use App\Filament\Resources\Exams\Pages\ListExams;
use App\Filament\Resources\Exams\Pages\MonitorExam;
use App\Filament\Resources\Exams\Pages\StudentDetail;
use App\Filament\Resources\Exams\Schemas\ExamForm;
use App\Filament\Resources\Exams\Tables\ExamsTable;
use App\Models\Exam;
use App\Models\User;
use App\Services\ExamReadiness;
use BackedEnum;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** G-02 Daftar ujian, G-04–G-06 editor, G-08 lobi/monitoring. */
class ExamResource extends Resource
{
    protected static ?string $model = Exam::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $modelLabel = 'ujian';

    protected static ?string $pluralModelLabel = 'Ujian';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'title';

    /** Langkah editor "1. Info · 2. Soal · 3. Setelan & cek" tampil sebagai pil di atas (G-04–G-06). */
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getRecordSubNavigation(Page $page): array
    {
        $items = $page->generateNavigationItems([
            EditExam::class,
            EditExamQuestions::class,
            EditExamSettings::class,
        ]);

        // "3. Setelan & cek 4": jumlah masalah kelengkapan, seperti prototype G-05.
        $record = method_exists($page, 'getRecord') ? $page->getRecord() : null;
        $problems = $record instanceof Exam && $record->status === ExamStatus::Draft
            ? count(app(ExamReadiness::class)->problems($record)) : 0;
        if ($problems > 0) {
            foreach ($items as $item) {
                if ($item->getLabel() === EditExamSettings::getNavigationLabel()) {
                    $item->badge((string) $problems, 'danger');
                }
            }
        }

        return $items;
    }

    public static function form(Schema $schema): Schema
    {
        return ExamForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ExamsTable::configure($table);
    }

    /** Pengajar hanya melihat ujian yang ia buat atau awasi (SECURITY §4); Pengawas Umum lihat ExamPolicy. */
    public static function getEloquentQuery(): Builder
    {
        /** @var User $user */
        $user = auth()->user();
        $query = parent::getEloquentQuery();

        if ($user->isAdmin()) {
            return $query;
        }

        // Subquery biasa (tanpa closure Eloquent): Filament juga memakai query ini untuk ringkasan tabel.
        $ids = DB::table('exams')->select('id')->where('created_by', $user->id)
            ->union(DB::table('exam_supervisors')->select('exam_id')->where('user_id', $user->id));
        // Pengawas Umum: juga semua ujian yang lobinya sudah dibuka (ExamPolicy::view, DECISIONS #32).
        if ($user->isPengawas()) {
            $ids->union(DB::table('exams')->select('id')->where('status', '!=', ExamStatus::Draft->value));
        }

        return $query->whereIn('exams.id', $ids);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExams::route('/'),
            'create' => CreateExam::route('/create'),
            'edit' => EditExam::route('/{record}/edit'),
            'questions' => EditExamQuestions::route('/{record}/soal'),
            'settings' => EditExamSettings::route('/{record}/setelan'),
            'monitor' => MonitorExam::route('/{record}/monitor'),
            'results' => ExamResults::route('/{record}/hasil'),
            'student' => StudentDetail::route('/{record}/siswa/{session}'),
        ];
    }
}
