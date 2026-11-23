<?php

namespace App\Policies;

use App\Enums\ExamStatus;
use App\Models\Exam;
use App\Models\User;

/**
 * Pengajar hanya melihat ujian yang ia buat atau awasi; admin semua (SECURITY §4).
 * Aksi pengawasan (mulai, tambah waktu, akhiri) memakai `supervise`.
 */
class ExamPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Exam $exam): bool
    {
        return $user->isAdmin() || $exam->isSupervisedBy($user);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Exam $exam): bool
    {
        return $user->isAdmin() || $exam->created_by === $user->id;
    }

    public function supervise(User $user, Exam $exam): bool
    {
        return $this->view($user, $exam);
    }

    /** Hanya draf tanpa sesi yang boleh dihapus; selebihnya diarsipkan. */
    public function delete(User $user, Exam $exam): bool
    {
        return $this->update($user, $exam)
            && $exam->status === ExamStatus::Draft
            && ! $exam->sessions()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
