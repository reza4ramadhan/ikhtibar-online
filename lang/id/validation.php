<?php

/*
| Pesan validasi Bahasa Indonesia (APP_LOCALE=id). Teks UI dalam Bahasa Indonesia (GUIDE §14).
| Hanya aturan yang dipakai aplikasi ini; aturan lain jatuh ke bahasa Inggris (fallback).
*/

return [
    'accepted' => ':Attribute harus disetujui.',
    'array' => ':Attribute harus berupa daftar.',
    'boolean' => ':Attribute harus ya atau tidak.',
    'confirmed' => 'Konfirmasi :attribute tidak cocok.',
    'current_password' => 'Kata sandi salah.',
    'date' => ':Attribute bukan tanggal yang valid.',
    'email' => ':Attribute harus berupa alamat email yang valid.',
    'enum' => ':Attribute yang dipilih tidak valid.',
    'exists' => ':Attribute yang dipilih tidak valid.',
    'file' => ':Attribute harus berupa file.',
    'image' => ':Attribute harus berupa gambar.',
    'in' => ':Attribute yang dipilih tidak valid.',
    'integer' => ':Attribute harus berupa bilangan bulat.',
    'max' => [
        'array' => ':Attribute maksimal :max item.',
        'file' => ':Attribute maksimal :max kilobyte.',
        'numeric' => ':Attribute maksimal :max.',
        'string' => ':Attribute maksimal :max karakter.',
    ],
    'mimes' => ':Attribute harus berupa file bertipe: :values.',
    'mimetypes' => ':Attribute harus berupa file bertipe: :values.',
    'min' => [
        'array' => ':Attribute minimal :min item.',
        'file' => ':Attribute minimal :min kilobyte.',
        'numeric' => ':Attribute minimal :min.',
        'string' => ':Attribute minimal :min karakter.',
    ],
    'numeric' => ':Attribute harus berupa angka.',
    'password' => [
        'letters' => ':Attribute harus berisi minimal satu huruf.',
        'mixed' => ':Attribute harus berisi huruf besar dan huruf kecil.',
        'numbers' => ':Attribute harus berisi minimal satu angka.',
        'symbols' => ':Attribute harus berisi minimal satu simbol.',
        'uncompromised' => ':Attribute ini pernah bocor di internet. Pilih :attribute lain.',
    ],
    'present' => ':Attribute wajib ada.',
    'required' => ':Attribute wajib diisi.',
    'string' => ':Attribute harus berupa teks.',
    'unique' => ':Attribute sudah dipakai.',
    'uploaded' => ':Attribute gagal diunggah.',

    'attributes' => [
        'body' => 'teks',
        'code' => 'kode',
        'corrNote' => 'catatan',
        'corrPoints' => 'poin baru',
        'duration_minutes' => 'durasi',
        'email' => 'email',
        'exam_label' => 'periode ujian',
        'imageUpload' => 'gambar',
        'keyNote' => 'catatan',
        'keyOptionId' => 'kunci baru',
        'name' => 'nama',
        'note' => 'alasan',
        'password' => 'kata sandi',
        'points' => 'poin',
        'reason' => 'alasan',
        'roll_number' => 'nomor absen',
        'student_id' => 'nama siswa',
        'student_number' => 'nomor induk',
        'upload' => 'file',
    ],
];
