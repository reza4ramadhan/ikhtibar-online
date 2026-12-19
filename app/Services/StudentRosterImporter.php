<?php

namespace App\Services;

use App\Imports\StudentRosterSheet;
use App\Models\Cohort;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Perbarui daftar siswa satu kelas dari Excel/CSV (G-03).
 * Satu baris tidak valid = seluruh file ditolak (SECURITY §8).
 * Siswa yang tidak ada di file dinonaktifkan, bukan dihapus (riwayat ujian tetap utuh).
 *
 * @phpstan-type RosterRow array{row: int, roll_number: int|null, name: string, student_number: string|null, errors: list<string>}
 */
class StudentRosterImporter
{
    /**
     * @return array{rows: list<array{row: int, roll_number: int|null, name: string, student_number: string|null, errors: list<string>}>, valid: bool}
     */
    public function preview(Cohort $cohort, string $path): array
    {
        $sheet = new StudentRosterSheet;
        Excel::import($sheet, $path);

        return $this->validate($cohort, $sheet->rows ?? collect());
    }

    /**
     * @template TRow of Collection<array-key, mixed>|array<array-key, mixed>
     *
     * @param  Collection<int, TRow>  $raw
     * @return array{rows: array<int, RosterRow>, valid: bool}
     */
    public function validate(Cohort $cohort, Collection $raw): array
    {
        $rows = $raw->values()->map(function ($r, int $i) {
            $r = collect($r)->mapWithKeys(fn ($v, $k) => [strtolower(trim((string) $k)) => $v]);
            $no = $r->get('no', $r->get('nomor_absen'));
            $nomorInduk = trim((string) ($r->get('nomor_induk') ?? ''));

            return [
                'row' => $i + 2, // baris 1 = judul kolom
                'roll_number' => is_numeric($no) && (int) $no == $no ? (int) $no : null,
                'name' => trim((string) ($r->get('nama') ?? '')),
                'student_number' => $nomorInduk === '' ? null : $nomorInduk,
                'errors' => [],
            ];
        })->all();

        if ($rows === []) {
            return ['rows' => [], 'valid' => false];
        }

        $rollCounts = array_count_values(array_filter(array_column($rows, 'roll_number'), 'is_int'));
        $numberCounts = array_count_values(array_filter(array_column($rows, 'student_number')));
        $takenNumbers = Student::query()
            ->whereIn('student_number', array_keys($numberCounts))
            ->where('cohort_id', '!=', $cohort->id)
            ->pluck('student_number')->flip();

        foreach ($rows as &$row) {
            if ($row['roll_number'] === null || $row['roll_number'] < 1 || $row['roll_number'] > 65535) {
                $row['errors'][] = 'Nomor absen harus angka bulat 1–65535';
            } elseif ($rollCounts[$row['roll_number']] > 1) {
                $row['errors'][] = "No. {$row['roll_number']} ganda";
            }
            if ($row['name'] === '') {
                $row['errors'][] = 'Nama kosong';
            } elseif (mb_strlen($row['name']) > 255) {
                $row['errors'][] = 'Nama terlalu panjang';
            }
            if ($row['student_number'] !== null) {
                if (mb_strlen($row['student_number']) > 50) {
                    $row['errors'][] = 'Nomor induk terlalu panjang';
                } elseif ($numberCounts[$row['student_number']] > 1) {
                    $row['errors'][] = 'Nomor induk ganda';
                } elseif ($takenNumbers->has($row['student_number'])) {
                    $row['errors'][] = 'Nomor induk sudah dipakai di kelas lain';
                }
            }
        }
        unset($row);

        usort($rows, fn ($a, $b) => [$a['roll_number'] ?? PHP_INT_MAX, $a['row']] <=> [$b['roll_number'] ?? PHP_INT_MAX, $b['row']]);

        return [
            'rows' => $rows,
            'valid' => collect($rows)->every(fn ($r) => $r['errors'] === []),
        ];
    }

    /**
     * @param  list<array{roll_number: int, name: string, student_number: string|null}>  $rows  hasil validate() yang valid
     * @return array{created: int, updated: int, deactivated: int}
     */
    public function apply(Cohort $cohort, array $rows): array
    {
        return DB::transaction(function () use ($cohort, $rows) {
            $existing = $cohort->students()->get()->keyBy('roll_number');
            $stats = ['created' => 0, 'updated' => 0, 'deactivated' => 0];
            $seen = [];

            foreach ($rows as $row) {
                $seen[$row['roll_number']] = true;
                $student = $existing->get($row['roll_number']) ?? new Student(['roll_number' => $row['roll_number']]);
                $isNew = ! $student->exists;
                $student->fill([
                    'name' => $row['name'],
                    'student_number' => $row['student_number'],
                    'is_active' => true,
                ]);
                $student->cohort()->associate($cohort);
                if ($isNew || $student->isDirty()) {
                    $student->save();
                    $stats[$isNew ? 'created' : 'updated']++;
                }
            }

            foreach ($existing as $roll => $student) {
                if (! isset($seen[$roll]) && $student->is_active) {
                    $student->update(['is_active' => false]);
                    $stats['deactivated']++;
                }
            }

            return $stats;
        });
    }
}
