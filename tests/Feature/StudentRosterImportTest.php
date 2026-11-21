<?php

use App\Models\Cohort;
use App\Models\Student;
use App\Services\StudentRosterImporter;

beforeEach(function () {
    $this->cohort = Cohort::factory()->create();
    $this->importer = app(StudentRosterImporter::class);
});

it('menolak seluruh file kalau ada nomor absen ganda atau nama kosong', function () {
    $result = $this->importer->validate($this->cohort, collect([
        ['no' => 1, 'nama' => 'Abdullah'],
        ['no' => 19, 'nama' => 'Hasan'],
        ['no' => 19, 'nama' => 'Husain'],
        ['no' => 'x', 'nama' => ''],
    ]));

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['rows'])->where('errors', '!=', [])->pluck('row')->all())->toBe([3, 4, 5])
        ->and(collect($result['rows'])->firstWhere('row', 5)['errors'])->toBe(['Nomor absen harus angka bulat 1–65535', 'Nama kosong']);
});

it('menolak nomor induk yang sudah dipakai di kelas lain', function () {
    Student::factory()->create(['student_number' => 'SD-1']);

    $result = $this->importer->validate($this->cohort, collect([['no' => 1, 'nama' => 'A', 'nomor_induk' => 'SD-1']]));

    expect($result['valid'])->toBeFalse()
        ->and($result['rows'][0]['errors'])->toBe(['Nomor induk sudah dipakai di kelas lain']);
});

it('memperbarui nama, menambah siswa baru, dan menonaktifkan yang hilang', function () {
    $keep = Student::factory()->create(['cohort_id' => $this->cohort->id, 'roll_number' => 1, 'name' => 'Lama']);
    $gone = Student::factory()->create(['cohort_id' => $this->cohort->id, 'roll_number' => 2]);

    $result = $this->importer->validate($this->cohort, collect([
        ['No' => 1, 'Nama' => 'Abdullah Baru', 'nomor_induk' => ''],
        ['no' => 3, 'nama' => 'Bilal'],
    ]));
    $stats = $this->importer->apply($this->cohort, $result['rows']);

    expect($result['valid'])->toBeTrue()
        ->and($stats)->toBe(['created' => 1, 'updated' => 1, 'deactivated' => 1])
        ->and($keep->fresh()->name)->toBe('Abdullah Baru')
        ->and($keep->fresh()->student_number)->toBeNull()
        ->and($gone->fresh()->is_active)->toBeFalse()
        ->and($this->cohort->students()->where('roll_number', 3)->value('name'))->toBe('Bilal');
});

it('membaca file CSV dari template', function () {
    $path = tempnam(sys_get_temp_dir(), 'roster').'.csv';
    file_put_contents($path, "no,nama,nomor_induk\n1,Abdullah,SD-9\n2,Ahmad,\n");

    $result = $this->importer->preview($this->cohort, $path);

    expect($result['valid'])->toBeTrue()
        ->and(array_column($result['rows'], 'name'))->toBe(['Abdullah', 'Ahmad'])
        ->and($result['rows'][0]['student_number'])->toBe('SD-9');
    unlink($path);
});
