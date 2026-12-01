<?php

namespace App\Policies;

use App\Models\Student;
use App\Models\User;

/** Seperti CohortPolicy: Pengawas Umum tidak mengelola siswa (DECISIONS #32). */
class StudentPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isPengawas();
    }

    public function view(User $user, Student $student): bool
    {
        return ! $user->isPengawas();
    }

    public function create(User $user): bool
    {
        return ! $user->isPengawas();
    }

    public function update(User $user, Student $student): bool
    {
        return ! $user->isPengawas();
    }

    /** Siswa yang punya sesi ujian dinonaktifkan, bukan dihapus. */
    public function delete(User $user, Student $student): bool
    {
        return ! $user->isPengawas() && ! $student->examSessions()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
