<?php

namespace App\Console\Commands;

use App\Enums\ExamStatus;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Pemeriksaan sebelum go-live dan sebelum setiap deploy (SECURITY §10, §15; docs/DEPLOY.md).
 * Gagal = exit code 1, supaya skrip deploy berhenti.
 */
class ProductionCheck extends Command
{
    protected $signature = 'ikhtibar:check
        {--http : Juga cek dari luar lewat APP_URL (.env dan composer.json harus 404/403, HSTS aktif)}
        {--before-deploy : Hanya cek ujian yang sedang berjalan (lobi/ujian terbuka); dipakai skrip deploy}';

    protected $description = 'Periksa konfigurasi produksi Ikhtibar (SECURITY §10)';

    public const HEARTBEAT_KEY = 'ikhtibar:schedule-heartbeat';

    private const REQUIRED_EXTENSIONS = [
        'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'iconv', 'intl', 'json', 'mbstring', 'openssl',
        'pdo_mysql', 'session', 'simplexml', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib',
    ];

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    private int $failures = 0;

    public function handle(): int
    {
        // Sebelum deploy yang menentukan hanya "ada ujian berjalan atau tidak". Kegagalan lain
        // (mis. cek HTTP) justru sering diperbaiki oleh deploy itu sendiri.
        if ($this->option('before-deploy')) {
            $this->checkExams();
            $this->table(['', 'Pemeriksaan', 'Keterangan'], $this->rows);

            return $this->failures > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->checkApp();
        $this->checkPhp();
        $this->checkDatabase();
        $this->checkDrivers();
        $this->checkScheduler();
        $this->checkAccounts();
        $this->checkExams();
        if ($this->option('http')) {
            $this->checkHttp();
        }

        $this->table(['', 'Pemeriksaan', 'Keterangan'], $this->rows);

        if ($this->failures > 0) {
            $this->error("{$this->failures} pemeriksaan gagal.");

            return self::FAILURE;
        }
        $this->info('Semua pemeriksaan wajib lolos.');

        return self::SUCCESS;
    }

    private function checkApp(): void
    {
        $this->expect(app()->isProduction(), 'APP_ENV=production', 'sekarang: '.app()->environment());
        $this->expect(! config('app.debug'), 'APP_DEBUG=false', 'debug menampilkan isi .env saat error');
        $this->expect(filled(config('app.key')), 'APP_KEY terisi', 'jalankan php artisan key:generate sekali saja');
        $this->expect(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL memakai https://', (string) config('app.url'));
        $this->expect(config('app.timezone') === 'UTC', 'Waktu DB dalam UTC', 'config app.timezone = '.config('app.timezone'));
        $this->expect(config('app.display_timezone') === 'Asia/Makassar', 'Tampilan dalam WITA', (string) config('app.display_timezone'));
        $this->expect(config('logging.default') === 'stack' && in_array('daily', (array) config('logging.channels.stack.channels'), true)
            || config('logging.default') === 'daily', 'Log harian', 'LOG_CHANNEL=daily (atau LOG_STACK=daily)');
        $this->expect((int) config('logging.channels.daily.max_files') >= 30, 'Log disimpan 30 hari', 'LOG_DAILY_DAYS='.config('logging.channels.daily.max_files'));
        $this->warnUnless(filled(config('services.deepseek.key')), 'DEEPSEEK_API_KEY terisi', 'tanpa ini tombol "Impor dari PDF" nonaktif');
        // Wajib (SECURITY §14): dengan kata sandi pendek, backup mingguan gagal diam-diam di log.
        $this->expect(
            strlen((string) config('backup.password')) >= BackupDatabase::MIN_PASSWORD_LENGTH,
            'BACKUP_PASSWORD minimal '.BackupDatabase::MIN_PASSWORD_LENGTH.' karakter',
            'ikhtibar:backup menolak kata sandi kosong atau pendek; isi .env lalu php artisan config:cache',
        );
        foreach (['Laravel\\Telescope\\TelescopeServiceProvider', 'Barryvdh\\Debugbar\\ServiceProvider'] as $debugTool) {
            $this->expect(! $this->laravel->providerIsLoaded($debugTool), 'Tanpa '.explode('\\', $debugTool)[1], 'aktif: hapus dari composer.json');
        }
    }

    private function checkPhp(): void
    {
        $this->expect(version_compare(PHP_VERSION, '8.4.1', '>='), 'PHP 8.4.1 ke atas', 'sekarang: '.PHP_VERSION.' (pilih di hPanel → PHP Configuration)');
        $missing = array_values(array_filter(self::REQUIRED_EXTENSIONS, fn ($ext) => ! extension_loaded($ext)));
        $this->expect($missing === [], 'Ekstensi PHP lengkap', $missing === [] ? '' : 'belum aktif: '.implode(', ', $missing));
        foreach ([storage_path(), storage_path('framework'), storage_path('logs'), base_path('bootstrap/cache')] as $dir) {
            $this->expect(is_writable($dir), 'Bisa ditulis: '.str_replace(base_path().'/', '', $dir), 'chmod 755 dan pemilik akun hosting');
        }
    }

    private function checkDatabase(): void
    {
        try {
            $connection = DB::connection();
            $connection->getPdo();
        } catch (Throwable $e) {
            $this->expect(false, 'Koneksi database', 'gagal: '.$e->getMessage());

            return;
        }

        $this->expect($connection->getDriverName() === 'mysql', 'Database MySQL', 'driver: '.$connection->getDriverName());
        $this->expect(config('database.connections.mysql.charset') === 'utf8mb4', 'Charset utf8mb4', 'teks Arab butuh utf8mb4');
        $this->expect(config('database.connections.mysql.username') !== 'root', 'User database khusus', 'jangan pakai root / user SIMTAD');

        $pending = collect(app('migrator')->getMigrationFiles(database_path('migrations')))->keys()
            ->diff(DB::table('migrations')->pluck('migration'));
        $this->expect($pending->isEmpty(), 'Migrasi sudah dijalankan', $pending->count().' belum: php artisan migrate --force');
    }

    private function checkDrivers(): void
    {
        $this->expect(config('session.driver') === 'database', 'SESSION_DRIVER=database', (string) config('session.driver'));
        $this->expect(config('cache.default') === 'database', 'CACHE_STORE=database', (string) config('cache.default'));
        $this->expect(config('queue.default') === 'database', 'QUEUE_CONNECTION=database', (string) config('queue.default'));
        $this->expect((bool) config('session.secure') === true, 'SESSION_SECURE_COOKIE=true', 'cookie hanya lewat HTTPS');
        $this->expect((bool) config('session.http_only'), 'Cookie session HttpOnly', '');
        $this->expect((int) config('queue.connections.database.retry_after') > 600, 'Queue retry_after > 600 detik', 'DB_QUEUE_RETRY_AFTER=900 (impor AI)');
    }

    private function checkScheduler(): void
    {
        $beat = Cache::get(self::HEARTBEAT_KEY);
        $age = is_int($beat) ? now()->getTimestamp() - $beat : null;
        $this->expect($age !== null && $age < 180, 'Cron scheduler berjalan',
            $age === null ? 'belum pernah: pasang cron "* * * * * php artisan schedule:run" di hPanel' : 'terakhir '.(int) $age.' detik lalu');

        $stuck = DB::table('jobs')->where('created_at', '<', now()->subMinutes(10)->getTimestamp())->count();
        $this->warnUnless($stuck === 0, 'Antrean tidak macet', "{$stuck} job menunggu lebih dari 10 menit");
        $failed = DB::table('failed_jobs')->count();
        $this->warnUnless($failed === 0, 'Tidak ada job gagal', "{$failed} job gagal: php artisan queue:failed");
    }

    private function checkAccounts(): void
    {
        $active = User::query()->where('is_active', true);
        $this->expect((clone $active)->exists(), 'Ada akun guru/admin aktif', 'php artisan ikhtibar:make-admin <email> "<nama>"');
        $accounts = (clone $active)->get();
        $pending = $accounts->filter(fn (User $u) => $u->requiresMfa() && blank($u->app_authentication_secret))->count();
        $this->warnUnless($pending === 0, 'Akun wajib MFA sudah mengatur MFA', "{$pending} akun belum mengatur MFA (akan diminta saat login)");
        $optional = $accounts->reject(fn (User $u) => $u->requiresMfa())->count();
        $this->warnUnless($optional === 0, 'MFA wajib untuk semua akun', "{$optional} akun tanpa kewajiban MFA (pengajar yang dinonaktifkan admin atau Pengawas Umum, DECISIONS #24, #32)");
    }

    private function checkExams(): void
    {
        $running = Exam::query()->whereIn('status', [ExamStatus::Ready, ExamStatus::Open])->withCount('sessions')->get();
        $detail = $running->isEmpty() ? '' : 'sedang berjalan: '.$running->pluck('title')->implode(', ');
        if (! $this->option('before-deploy')) {
            $this->warnUnless($running->isEmpty(), 'Tidak ada ujian berjalan', $detail);

            return;
        }

        // Lobi tanpa siswa tidak menghalangi deploy (DECISIONS #39): ujian Dibuka selalu menghalangi,
        // ujian Siap hanya kalau sudah ada siswa yang masuk dan menunggu.
        $blocking = $running->filter(fn (Exam $e) => $e->status === ExamStatus::Open || $e->sessions_count > 0);
        $this->expect(
            $blocking->isEmpty(),
            'Tidak ada ujian berjalan',
            'sedang berjalan atau ada siswa di lobi: '.$blocking->pluck('title')->implode(', ').' (jangan deploy saat ujian)',
        );
        $idle = $running->diff($blocking);
        if ($idle->isNotEmpty()) {
            $this->rows[] = ['·', 'Lobi kosong (boleh deploy)', $idle->pluck('title')->implode(', ')];
        }
    }

    private function checkHttp(): void
    {
        $base = rtrim((string) config('app.url'), '/');
        try {
            foreach (['/.env', '/composer.json', '/storage/logs/laravel.log', '/artisan'] as $path) {
                $status = Http::timeout(10)->withoutRedirecting()->get($base.$path)->status();
                $this->expect(in_array($status, [403, 404], true), "Tidak bisa diakses: {$path}", "HTTP {$status}; document root harus folder public/");
            }
            $home = Http::timeout(10)->get($base.'/masuk');
            $this->expect($home->successful(), 'Halaman /masuk terbuka', 'HTTP '.$home->status().($home->serverError() ? ' (PHP web mungkin belum 8.4: cek blok LiteSpeed di public/.htaccess, lalu log)' : ''));
            $this->expect(str_contains((string) $home->header('Strict-Transport-Security'), 'max-age='), 'HSTS aktif', '');
            $this->expect($home->header('X-Frame-Options') === 'DENY', 'X-Frame-Options: DENY', '');
            $plain = Http::timeout(10)->withoutRedirecting()->get(preg_replace('#^https://#', 'http://', $base).'/masuk');
            $this->expect(in_array($plain->status(), [301, 302, 307, 308], true), 'HTTP dialihkan ke HTTPS', 'HTTP '.$plain->status().' (aktifkan "Force HTTPS" di hPanel)');

            foreach ((array) config('app.alt_urls') as $alt) {
                $alt = rtrim((string) $alt, '/');
                $env = Http::timeout(10)->withoutRedirecting()->get($alt.'/.env')->status();
                $this->expect($env < 200 || $env >= 300, "Tidak bisa diakses: {$alt}/.env", "HTTP {$env}");
                // Alamat ini milik situs lain (SIMTAD, DECISIONS #35): Ikhtibar tidak boleh menjawabnya,
                // baik dengan pengalihan ke APP_URL maupun dengan halaman Laravel (cookie XSRF-TOKEN).
                $page = Http::timeout(10)->withoutRedirecting()->get($alt.'/masuk');
                $servedByUs = str_starts_with((string) $page->header('Location'), $base.'/')
                    || str_contains(implode(';', $page->toPsrResponse()->getHeader('Set-Cookie')), 'XSRF-TOKEN=');
                $this->expect(! $servedByUs, "{$alt} dilayani SIMTAD, bukan Ikhtibar",
                    'HTTP '.$page->status().' '.$page->header('Location').' (cek aturan simtad.or.id di public/.htaccess)');
            }
        } catch (Throwable $e) {
            $this->expect(false, 'Cek HTTP dari luar', 'gagal: '.$e->getMessage());
        }
    }

    private function expect(bool $ok, string $label, string $detail): void
    {
        if (! $ok) {
            $this->failures++;
        }
        $this->rows[] = [$ok ? '✓' : '✗', $label, $ok ? '' : $detail];
    }

    private function warnUnless(bool $ok, string $label, string $detail): void
    {
        $this->rows[] = [$ok ? '✓' : '!', $label, $ok ? '' : $detail];
    }
}
