<?php

namespace App\Filament\Resources\Exams;

use App\Enums\ExamStatus;
use App\Models\Exam;
use App\Services\ExamLifecycle;
use App\Services\ExamReadiness;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/** Aksi status ujian yang dipakai di daftar, editor, dan halaman lobi/monitoring. */
class ExamActions
{
    public static function openLobby(): Action
    {
        return Action::make('openLobby')->label('Buka lobi')->icon(Heroicon::OutlinedArrowRightEndOnRectangle)
            ->visible(fn (Exam $record) => $record->status === ExamStatus::Draft && Gate::allows('update', $record))
            ->disabled(fn (Exam $record) => app(ExamReadiness::class)->problems($record) !== [])
            ->tooltip(fn (Exam $record) => app(ExamReadiness::class)->problems($record) !== []
                ? 'Perbaiki masalah di tab "3. Setelan & cek" dulu' : null)
            ->requiresConfirmation()
            ->modalDescription('Siswa bisa masuk dengan kode ujian dan menunggu di lobi. Soal masih bisa diedit sampai ujian dimulai.')
            ->action(fn (Exam $record) => static::run(fn () => app(ExamLifecycle::class)->openLobby($record), 'Lobi dibuka'))
            ->successRedirectUrl(fn (Exam $record) => ExamResource::getUrl('monitor', ['record' => $record]));
    }

    public static function backToDraft(): Action
    {
        return Action::make('backToDraft')->label('Kembalikan ke Draf')->color('gray')
            ->visible(fn (Exam $record) => $record->status === ExamStatus::Ready && ! $record->isReopenedLobby() && Gate::allows('update', $record))
            ->requiresConfirmation()
            ->modalDescription('Siswa baru tidak bisa masuk. Siswa yang sudah di lobi tetap menunggu.')
            ->action(fn (Exam $record) => static::run(fn () => app(ExamLifecycle::class)->backToDraft($record), 'Ujian kembali ke Draf'));
    }

    public static function monitor(): Action
    {
        return Action::make('monitor')
            ->label(fn (Exam $record) => $record->status === ExamStatus::Ready ? 'Lobi' : 'Monitor')
            ->color('primary')
            ->visible(fn (Exam $record) => in_array($record->status, [ExamStatus::Ready, ExamStatus::Open], true)
                && Gate::allows('supervise', $record))
            ->url(fn (Exam $record) => ExamResource::getUrl('monitor', ['record' => $record]));
    }

    /** G-02 "Hasil" untuk ujian yang sudah ditutup/diarsipkan (juga bisa dibuka saat ujian berjalan). */
    public static function results(): Action
    {
        return Action::make('results')->label('Hasil')->color('gray')
            ->visible(fn (Exam $record) => in_array($record->status, [ExamStatus::Open, ExamStatus::Closed, ExamStatus::Archived], true)
                && Gate::allows('view', $record))
            ->url(fn (Exam $record) => ExamResource::getUrl('results', ['record' => $record]));
    }

    public static function start(): Action
    {
        return Action::make('start')->label('Mulai ujian')->icon(Heroicon::OutlinedPlay)->color('warning')
            ->visible(fn (Exam $record) => $record->status === ExamStatus::Ready && Gate::allows('supervise', $record))
            ->requiresConfirmation()
            ->modalHeading('Mulai ujian sekarang?')
            ->modalDescription(fn (Exam $record) => "Waktu {$record->duration_minutes} menit berjalan serentak untuk semua siswa. Siswa yang terlambat mendapat sisa waktu. Soal tidak bisa diedit lagi.")
            ->action(fn (Exam $record) => static::run(fn () => app(ExamLifecycle::class)->start($record), 'Ujian dimulai'));
    }

    public static function toggleEntry(): Action
    {
        return Action::make('toggleEntry')->color('gray')
            ->label(fn (Exam $record) => $record->entry_open ? 'Tutup pintu masuk' : 'Buka pintu masuk')
            ->icon(fn (Exam $record) => $record->entry_open ? Heroicon::OutlinedLockClosed : Heroicon::OutlinedLockOpen)
            ->visible(fn (Exam $record) => $record->status->acceptsEntry() && Gate::allows('supervise', $record))
            ->requiresConfirmation()
            ->modalDescription(fn (Exam $record) => $record->entry_open
                ? 'Siswa yang belum masuk tidak bisa bergabung lagi. Siswa yang sudah masuk tidak terpengaruh.'
                : 'Siswa yang belum masuk bisa bergabung lagi dengan kode ujian.')
            ->action(fn (Exam $record) => static::run(
                fn () => app(ExamLifecycle::class)->setEntryOpen($record, ! $record->entry_open),
                $record->entry_open ? 'Pintu masuk ditutup' : 'Pintu masuk dibuka',
            ));
    }

    public static function regenerateToken(): Action
    {
        return Action::make('regenerateToken')->label('Buat kode baru')->icon(Heroicon::OutlinedArrowPath)->color('gray')
            ->visible(fn (Exam $record) => $record->status->acceptsEntry() && Gate::allows('supervise', $record))
            ->requiresConfirmation()
            ->modalDescription('Kode lama langsung tidak berlaku. Siswa yang sudah masuk tidak terpengaruh.')
            ->action(fn (Exam $record) => static::run(
                fn () => app(ExamLifecycle::class)->regenerateAccessToken($record), 'Kode ujian baru dibuat',
            ));
    }

    public static function close(): Action
    {
        return Action::make('close')->label('Akhiri ujian')->icon(Heroicon::OutlinedStop)->color('danger')
            ->visible(fn (Exam $record) => $record->status === ExamStatus::Open && Gate::allows('supervise', $record))
            ->requiresConfirmation()
            ->modalHeading('Akhiri ujian untuk semua siswa?')
            ->modalDescription('Semua siswa yang masih mengerjakan atau terkunci langsung dikumpulkan dan dinilai. Tindakan ini tidak bisa dibatalkan.')
            ->modalSubmitActionLabel('Akhiri ujian')
            ->action(fn (Exam $record) => static::run(fn () => app(ExamLifecycle::class)->close($record), 'Ujian diakhiri'));
    }

    public static function archive(): Action
    {
        return Action::make('archive')->label('Arsipkan')->icon(Heroicon::OutlinedArchiveBox)->color('gray')
            ->visible(fn (Exam $record) => $record->status === ExamStatus::Closed && Gate::allows('update', $record))
            ->requiresConfirmation()
            ->action(fn (Exam $record) => static::run(fn () => app(ExamLifecycle::class)->archive($record), 'Ujian diarsipkan'));
    }

    public static function duplicate(): Action
    {
        return Action::make('duplicate')->label('Duplikat')->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
            ->visible(fn (Exam $record) => Gate::allows('view', $record))
            ->requiresConfirmation()
            ->modalDescription('Membuat ujian baru berstatus Draf dengan setelan dan soal yang sama, dengan kode ujian baru.')
            ->action(function (Exam $record, Action $action) {
                $copy = app(ExamLifecycle::class)->duplicate($record, auth()->user());
                Notification::make()->success()->title('Ujian diduplikat')->send();
                $action->redirect(ExamResource::getUrl('edit', ['record' => $copy]));
            });
    }

    /** Jalankan aksi; pesan InvalidArgumentException ditampilkan ke guru. */
    private static function run(callable $callback, string $success): void
    {
        try {
            $callback();
            Notification::make()->success()->title($success)->send();
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Tidak bisa dilakukan')->body($e->getMessage())->send();
        }
    }
}
