<?php

use App\Console\Commands\ProductionCheck;
use App\Enums\UserRole;
use App\Models\Exam;
use App\Models\User;
use App\Services\ExamLifecycle;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Spatie\Activitylog\Models\Activity;

describe('ikhtibar:check', function () {
    it('gagal di lingkungan yang bukan produksi dan menyebut penyebabnya', function () {
        $this->artisan('ikhtibar:check')
            ->expectsOutputToContain('APP_ENV=production')
            ->assertFailed();
    });

    it('membaca tanda cron yang ditulis scheduler (cache database, seperti di produksi)', function () {
        config(['cache.default' => 'database']);
        $this->artisan('schedule:test', ['--name' => 'heartbeat'])->assertSuccessful();

        $this->artisan('ikhtibar:check')->expectsOutputToContain('Cron scheduler berjalan')->doesntExpectOutputToContain('belum pernah: pasang cron');
    });

    it('membaca tanda cron dari scheduler', function () {
        Cache::put(ProductionCheck::HEARTBEAT_KEY, now()->subSeconds(30)->getTimestamp(), 60);

        $this->artisan('ikhtibar:check')->doesntExpectOutputToContain('belum pernah: pasang cron');
    });

    it('memeriksa alamat kedua (simtad.or.id/ujian): dilayani SIMTAD, bukan Ikhtibar', function (int $altStatus, array $headers, bool $ok) {
        config(['app.url' => 'https://ujian.simtad.or.id', 'app.alt_urls' => ['https://simtad.or.id/ujian']]);
        Http::fake(function (Request $request) use ($altStatus, $headers) {
            return match (true) {
                $request->url() === 'https://simtad.or.id/ujian/masuk' => Http::response('', $altStatus, $headers),
                str_ends_with($request->url(), '/masuk') && str_starts_with($request->url(), 'https://') => Http::response('ok', 200, ['Strict-Transport-Security' => 'max-age=31536000', 'X-Frame-Options' => 'DENY']),
                str_ends_with($request->url(), '/masuk') => Http::response('', 301, ['Location' => 'https://ujian.simtad.or.id/masuk']),
                default => Http::response('', 404),
            };
        });

        // Satu tabel = satu tulisan ke output, dan tiap tulisan hanya bisa memenuhi satu expectsOutputToContain.
        $ok
            ? $this->artisan('ikhtibar:check --http')->expectsOutputToContain('https://simtad.or.id/ujian dilayani SIMTAD, bukan Ikhtibar')->doesntExpectOutputToContain('cek aturan simtad.or.id')
            : $this->artisan('ikhtibar:check --http')->expectsOutputToContain('cek aturan simtad.or.id');
    })->with([
        'SIMTAD (login dulu)' => [307, ['Location' => 'https://simtad.or.id/auth/logout'], true],
        'SIMTAD (404)' => [404, [], true],
        'masih dialihkan ke Ikhtibar' => [301, ['Location' => 'https://ujian.simtad.or.id/masuk'], false],
        'dijawab Laravel Ikhtibar' => [200, ['Set-Cookie' => 'XSRF-TOKEN=abc; path=/; secure'], false],
    ]);

    it('menandai BACKUP_PASSWORD yang lebih pendek dari 16 karakter sebagai gagal', function () {
        config(['backup.password' => 'pendek123']);
        $this->artisan('ikhtibar:check')->expectsOutputToContain('ikhtibar:backup menolak kata sandi')->assertFailed();
    });

    it('menolak deploy saat ujian dibuka', function () {
        Exam::factory()->open()->create(['exam_label' => 'UTS']);

        $this->artisan('ikhtibar:check --before-deploy')
            ->expectsOutputToContain('jangan deploy saat ujian')
            ->assertFailed();
    });

    it('menolak deploy kalau ada siswa menunggu di lobi (DECISIONS #39)', function () {
        [$exam, $student] = readyExamWithStudent();
        app(ExamLifecycle::class)->join($exam, $student);

        $this->artisan('ikhtibar:check --before-deploy')
            ->expectsOutputToContain('jangan deploy saat ujian')
            ->assertFailed();
    });

    it('lobi tanpa siswa tidak menghalangi deploy (DECISIONS #39)', function () {
        Exam::factory()->ready()->create(['exam_label' => 'UTS']);

        $this->artisan('ikhtibar:check --before-deploy')
            ->expectsOutputToContain('Lobi kosong (boleh deploy)')
            ->assertSuccessful();
    });
});

describe('ikhtibar:backup', function () {
    beforeEach(function () {
        config([
            'backup.password' => 'kata-sandi-uji-1234567890',
            'database.connections.backup_test' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
                'database' => 'ikhtibar', 'username' => 'ikhtibar', 'password' => 'rahasia-db"x'],
        ]);
        File::deleteDirectory(storage_path('app/backups'));
    });

    afterEach(fn () => File::deleteDirectory(storage_path('app/backups')));

    it('menolak tanpa kata sandi enkripsi', function () {
        config(['backup.password' => null]);
        Process::fake();

        $this->artisan('ikhtibar:backup --connection=backup_test')->expectsOutputToContain('BACKUP_PASSWORD')->assertFailed();
        Process::assertNothingRan();
    });

    it('membuat dump terenkripsi tanpa password database di baris perintah, dan menyimpan 8 terbaru', function () {
        $commands = [];
        Process::fake(function (PendingProcess $process) use (&$commands) {
            $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;
            $commands[] = $command;
            if (preg_match("/-out '([^']+)'/", $command, $m)) {
                file_put_contents($m[1], str_repeat('x', 200));
            }

            return Process::result(output: '--set-gtid-purged=name');
        });

        foreach (range(1, 9) as $i) {
            $this->travel(1)->minutes();
            $this->artisan('ikhtibar:backup', ['--label' => 'Sebelum UTS!', '--connection' => 'backup_test'])->assertSuccessful();
        }

        $dump = collect($commands)->first(fn ($c) => str_contains($c, 'gzip'));
        expect($dump)->toContain('--single-transaction')
            ->toContain('--set-gtid-purged=OFF')
            ->toContain('-pass env:BACKUP_PASSWORD')
            ->not->toContain('rahasia-db')
            ->not->toContain('kata-sandi-uji');

        $files = File::glob(storage_path('app/backups/*.enc'));
        expect($files)->toHaveCount(8)
            ->and(basename($files[0]))->toMatch('/^ikhtibar-\d{8}-\d{6}-sebelum-uts\.sql\.gz\.enc$/')
            ->and(fileperms($files[0]) & 0777)->toBe(0600);
        Process::assertRan(fn (PendingProcess $p) => ($p->environment['BACKUP_PASSWORD'] ?? null) === 'kata-sandi-uji-1234567890');
    });

    it('menghapus file setengah jadi kalau mysqldump gagal', function () {
        Process::fake(['*' => Process::result(errorOutput: 'Access denied', exitCode: 2)]);

        $this->artisan('ikhtibar:backup --connection=backup_test')->expectsOutputToContain('Access denied')->assertFailed();
        expect(File::glob(storage_path('app/backups/*.enc')))->toBe([]);
    });
});

describe('ikhtibar:make-admin', function () {
    it('membuat admin dengan password tersembunyi dan mencatatnya', function () {
        $this->artisan('ikhtibar:make-admin', ['email' => 'Akademik@Sekolahdai.test', 'name' => 'Bagian Akademik'])
            ->expectsQuestion('Password (minimal 10 karakter)', 'kata-sandi-panjang-1')
            ->expectsQuestion('Ulangi password', 'kata-sandi-panjang-1')
            ->assertSuccessful();

        $user = User::sole();
        expect($user->email)->toBe('akademik@sekolahdai.test')
            ->and($user->role)->toBe(UserRole::Admin)
            ->and(Hash::check('kata-sandi-panjang-1', $user->password))->toBeTrue()
            ->and(Activity::where('event', 'user.created')->count())->toBe(1);
    });

    it('menolak password pendek atau tidak sama', function () {
        $this->artisan('ikhtibar:make-admin', ['email' => 'a@b.test', 'name' => 'A'])
            ->expectsQuestion('Password (minimal 10 karakter)', 'pendek')
            ->expectsQuestion('Ulangi password', 'lain')
            ->assertFailed();

        expect(User::count())->toBe(0);
    });
});
