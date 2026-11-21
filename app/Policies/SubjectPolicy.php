<?php

namespace App\Policies;

use App\Models\Subject;
use App\Models\User;

/** Master data: semua boleh melihat (untuk memilih di form ujian), hanya admin yang mengubah. */
class SubjectPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Subject $model): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Subject $model): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Subject $model): bool
    {
        return $user->isAdmin() && ! $model->exams()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
