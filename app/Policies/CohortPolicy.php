<?php

namespace App\Policies;

use App\Models\Cohort;
use App\Models\User;

/** Pengajar dan admin mengelola kelas dan daftar siswa (G-03, DECISIONS #12); Pengawas Umum tidak (#32). */
class CohortPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isPengawas();
    }

    public function view(User $user, Cohort $cohort): bool
    {
        return ! $user->isPengawas();
    }

    public function create(User $user): bool
    {
        return ! $user->isPengawas();
    }

    public function update(User $user, Cohort $cohort): bool
    {
        return ! $user->isPengawas();
    }

    /** Kelas yang sudah dipakai ujian tidak dihapus (riwayat nilai). */
    public function delete(User $user, Cohort $cohort): bool
    {
        return ! $user->isPengawas() && ! $cohort->exams()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
