<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Dump database terenkripsi (SECURITY §14): mysqldump | gzip | openssl AES-256.
 * Password database lewat file opsi sementara (0600), bukan argumen, supaya tidak
 * terlihat di daftar proses. Kata sandi enkripsi lewat variabel lingkungan.
 *
 * Memulihkan (lihat docs/DEPLOY.md):
 *   openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in FILE -pass env:BACKUP_PASSWORD | gunzip | mysql ...
 */
class BackupDatabase extends Command
{
    /** Juga diperiksa `ikhtibar:check`, supaya kata sandi yang terlalu pendek ketahuan sebelum backup gagal. */
    public const MIN_PASSWORD_LENGTH = 16;

    protected $signature = 'ikhtibar:backup
        {--label= : Penanda di nama file, mis. sebelum-uts}
        {--connection= : Koneksi database (default: koneksi aplikasi)}';

    protected $description = 'Buat backup database terenkripsi di storage/app/backups';

    public function handle(): int
    {
        $password = (string) config('backup.password');
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $this->error('BACKUP_PASSWORD belum diisi (minimal '.self::MIN_PASSWORD_LENGTH.' karakter).');

            return self::FAILURE;
        }
        $db = config('database.connections.'.($this->option('connection') ?: config('database.default')));
        if (($db['driver'] ?? null) !== 'mysql') {
            $this->error('Backup hanya untuk MySQL.');

            return self::FAILURE;
        }

        $dir = storage_path('app/backups');
        File::ensureDirectoryExists($dir, 0700);
        $label = preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) $this->option('label')));
        $file = $dir.'/ikhtibar-'.now(config('app.display_timezone'))->format('Ymd-His').($label ? '-'.trim($label, '-') : '').'.sql.gz.enc';

        $cnf = tempnam(sys_get_temp_dir(), 'ikb');
        chmod($cnf, 0600);
        file_put_contents($cnf, "[client]\nuser=\"".addcslashes((string) $db['username'], '"\\')."\"\npassword=\"".addcslashes((string) $db['password'], '"\\')."\"\nhost=\"".addcslashes((string) $db['host'], '"\\')."\"\nport=".(int) $db['port']."\n");

        try {
            // --no-tablespaces: user database di shared hosting tidak punya hak PROCESS.
            // --set-gtid-purged=OFF: mysqldump MySQL 8+ meminta hak FLUSH_TABLES tanpa ini;
            // mysqldump MariaDB tidak mengenal opsi ini, jadi dicek dulu.
            $help = Process::run([(string) config('backup.mysqldump'), '--help'])->output();
            $command = sprintf(
                'set -o pipefail; %s --defaults-extra-file=%s --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 --routines%s %s | gzip -9 | %s enc -aes-256-cbc -salt -pbkdf2 -iter 200000 -pass env:BACKUP_PASSWORD -out %s',
                escapeshellarg((string) config('backup.mysqldump')),
                escapeshellarg($cnf),
                str_contains($help, 'set-gtid-purged') ? ' --set-gtid-purged=OFF' : '',
                escapeshellarg((string) $db['database']),
                escapeshellarg((string) config('backup.openssl')),
                escapeshellarg($file),
            );
            $result = Process::timeout(600)->env(['BACKUP_PASSWORD' => $password])->run(['bash', '-c', $command]);
        } finally {
            @unlink($cnf);
        }

        if ($result->failed() || ! is_file($file) || filesize($file) < 100) {
            @unlink($file);
            $this->error('Backup gagal: '.trim($result->errorOutput()));

            return self::FAILURE;
        }
        chmod($file, 0600);

        $this->prune($dir);
        $this->info('Backup dibuat: '.str_replace(base_path().'/', '', $file).' ('.round(filesize($file) / 1024).' KB)');

        return self::SUCCESS;
    }

    private function prune(string $dir): void
    {
        $files = collect(File::glob($dir.'/ikhtibar-*.sql.gz.enc'))->sortDesc()->values();
        $files->slice(max(1, (int) config('backup.keep')))->each(fn ($f) => File::delete($f));
    }
}
