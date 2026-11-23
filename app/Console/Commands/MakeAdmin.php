<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Akun admin pertama di server baru (docs/DEPLOY.md). Akun berikutnya dibuat admin lewat
 * menu "Akun guru". Password diketik tersembunyi, tidak pernah lewat argumen (riwayat shell).
 * MFA diatur saat login pertama (wajib, SECURITY §3).
 */
class MakeAdmin extends Command
{
    protected $signature = 'ikhtibar:make-admin {email} {name}';

    protected $description = 'Buat akun admin (bagian akademik)';

    public function handle(): int
    {
        $data = [
            'email' => strtolower(trim((string) $this->argument('email'))),
            'name' => trim((string) $this->argument('name')),
            'password' => (string) $this->secret('Password (minimal 10 karakter)'),
        ];
        $data['password_confirmation'] = (string) $this->secret('Ulangi password');

        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->role = UserRole::Admin;
        $user->is_active = true;
        $user->save();

        Audit::log('user.created', $user, ['role' => UserRole::Admin->value, 'via' => 'artisan']);
        $this->info("Admin {$user->email} dibuat. Atur MFA saat login pertama di /guru.");

        return self::SUCCESS;
    }
}
