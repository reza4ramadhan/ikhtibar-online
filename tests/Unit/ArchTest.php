<?php

/*
| Arch test (Pest): aturan yang berlaku di seluruh kode, dicek di CI.
| Preset `laravel` sengaja tidak dipakai: isinya aturan penamaan (akhiran Command,
| ServiceProvider, method controller resource) yang tidak sepadan dengan biaya mengganti nama.
*/

// Tanpa die/var_dump/fungsi PHP usang.
arch('php')->preset()->php();

// Tanpa eval, md5/sha1, rand/shuffle, dan sejenisnya. Pengecualian:
// - tempnam: BackupDatabase membuat berkas kredensial mysqldump sementara; tempnam membuatnya
//   dengan izin 0600 di folder temp sistem, dan berkas itu dihapus di blok finally.
arch('security')->preset()->security()->ignoring('tempnam');

// Debug yang tertinggal tidak boleh ikut ke produksi.
arch('tanpa helper debug')
    ->expect(['dd', 'ddd', 'dump', 'ray'])
    ->not->toBeUsed();

// SECURITY §4: tidak ada model yang membuka semua kolom untuk mass assignment ($guarded = []).
it('setiap model menjaga kolom dari mass assignment', function () {
    $models = collect(glob(dirname(__DIR__, 2).'/app/Models/*.php'))
        ->map(fn (string $path) => 'App\\Models\\'.basename($path, '.php'));

    expect($models)->not->toBeEmpty();
    $models->each(fn (string $class) => expect((new $class)->getGuarded())
        ->not->toBe([], "{$class} memakai \$guarded = []"));
});
