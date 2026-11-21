<?php

namespace App\Policies;

use App\Models\Student;
use App\Models\User;

class StudentPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Student $student): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Student $student): bool
    {
        return true;
    }

    /** Siswa yang punya sesi ujian dinonaktifkan, bukan dihapus. */
    public function delete(User $user, Student $student): bool
    {
        return ! $student->examSessions()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
