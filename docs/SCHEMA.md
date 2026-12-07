# Skema Database — Ikhtibar Online Sekolah Dai

MySQL, `utf8mb4_unicode_ci`. Semua tabel memakai `id` (bigint unsigned), `created_at`, dan `updated_at`, kecuali disebut lain. Timestamp disimpan dalam UTC.

Kolom **Fase** menunjukkan kapan tabel dimigrasikan. Tabel fase berikutnya sudah dirancang di sini, tapi baru dibuat saat fasenya dikerjakan.

## Diagram relasi (ringkas)

```
cohorts 1─* students
cohorts 1─* exams *─1 subjects
periods 1─* exams
exams 1─* questions 1─* question_options
exams *─* users            (exam_supervisors, pengajar)
exams 1─* exam_sessions *─1 students
exam_sessions 1─* answers *─1 questions
exam_sessions 1─* lock_events        (Fase 2)
exam_sessions 1─* device_requests    (Fase 2)
import_batches 1─* questions         (Fase 3, draft dari AI)
```

Lihat `docs/DECISIONS.md` #10–#12 untuk alasan model ini (siswa tanpa akun, lobi dengan mulai serentak, soal milik ujian).

## Pengguna dan master data (Fase 1)

### users (hanya admin dan pengajar)
| Kolom | Tipe | Catatan |
|---|---|---|
| name | string | |
| email | string, unique | Dipakai untuk login (G-01) |
| password | string | |
| role | enum `admin`,`pengajar`,`pengawas` | index (`pengawas` = Pengawas Umum, DECISIONS #32) |
| is_active | boolean, default true | |
| mfa_required | boolean, default true | Tidak fillable. `false` = MFA tidak wajib (hanya pengajar, diatur admin; DECISIONS #24). Admin selalu wajib MFA |
| last_login_at | timestamp, nullable | |

Kolom MFA (MFA bawaan Filament, SECURITY §3): `app_authentication_secret` (text, nullable, terenkripsi) dan `app_authentication_recovery_codes` (text, nullable, terenkripsi).

### cohorts (kelas / angkatan)
| Kolom | Tipe | Catatan |
|---|---|---|
| name | string | contoh: "Kelas 12-A" |
| academic_year | string, nullable | contoh: "2025-2026" |
| created_by | FK users, nullable | |

Dikelola oleh pengajar dan admin (G-03).

### students (siswa / mahasiswa; tanpa akun dan password)
| Kolom | Tipe | Catatan |
|---|---|---|
| cohort_id | FK cohorts, restrict | |
| roll_number | smallint unsigned | Nomor absen |
| name | string | |
| student_number | string, nullable, unique | Nomor induk, untuk ekspor SIATA |
| is_active | boolean, default true | Hanya siswa aktif yang muncul di daftar "Pilih nama" |
| | unique(cohort_id, roll_number) | |

Impor dari Excel (G-03) menolak seluruh file kalau ada baris tidak valid, termasuk nomor absen ganda.

### subjects (mata pelajaran / mata kuliah)
| Kolom | Tipe | Catatan |
|---|---|---|
| code | string, unique, nullable | |
| name | string | |

### periods (periode akademik)
| Kolom | Tipe | Catatan |
|---|---|---|
| name | string | contoh: "KALDIK Periode 4" |
| academic_year | string | |
| is_active | boolean, default false | |

## Ujian dan soal (Fase 1)

### exams
| Kolom | Tipe | Catatan |
|---|---|---|
| title | string | Dibentuk otomatis "Mapel — Periode ujian", contoh: "Aqidah I — UTS" (DECISIONS #14) |
| exam_label | string(100) | "Periode ujian" di G-04, teks bebas: "UTS", "Ujian Level 1" |
| subject_id | FK subjects | |
| period_id | FK periods, nullable | Periode akademik untuk rekap; diisi otomatis dengan periode aktif |
| cohort_id | FK cohorts | Peserta = siswa aktif di kelas ini |
| created_by | FK users | Pengampu (pemilik ujian); hanya admin yang bisa mengganti |
| duration_minutes | smallint unsigned | |
| access_token | string(6), unique | Kode ujian yang diumumkan pengawas; bisa dibuat ulang |
| status | enum `draft`,`ready`,`open`,`closed`,`archived` | index. `ready` = lobi terbuka (G-08 Lobi) |
| entry_open | boolean, default true | "Pintu masuk"; kalau false, siswa baru tidak bisa bergabung |
| started_at | timestamp, nullable | Saat pengawas menekan "Mulai ujian"; waktu berjalan serentak dari sini |
| ends_at | timestamp, nullable | Batas akhir mutlak opsional (tidak tampil di UI saat ini) |
| closed_at | timestamp, nullable | |
| shuffle_questions | boolean, default true | |
| shuffle_options | boolean, default true | Tidak berlaku untuk `true_false` |
| lock_answered_questions | boolean, default false | "Tutup soal yang sudah dijawab" saat siswa pindah soal |
| lock_enabled | boolean, default true | Pemicu kunci layar (Fase 2) |
| result_visibility | enum `none`,`score`, default `none` | Apa yang dilihat siswa setelah hasil dirilis |
| results_released_at | timestamp, nullable | "Rilis hasil ke siswa" (G-10) |

Alur status: `draft → ready → open → closed → archived`. `ready → draft` boleh ("Kembalikan ke Draf"). `closed → open` ("Buka ulang ujian") hanya admin/pengampu dan tercatat di audit log.

### exam_supervisors (pivot)
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams, cascade | |
| user_id | FK users (pengajar) | |
| | unique(exam_id, user_id) | |

### questions (milik satu ujian)
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams, cascade | index(exam_id, sort_order) |
| type | enum `mcq`,`true_false`,`info` | `info` = blok petunjuk, tidak dinilai |
| body | longText | HTML tersanitasi (DECISIONS #16, #18): `p[dir]`, `br`, `b/strong`, `i/em`, `u`, `img` dari `/media/soal/…`; "Teks Arab" G-05 = paragraf `dir="rtl"` di awal |
| explanation | text, nullable | Pembahasan (tidak pernah dikirim ke siswa selama ujian) |
| points | decimal(5,2), default 1 | Bobot. `info` selalu 0 |
| sort_order | smallint unsigned | |
| status | enum `draft`,`approved`, default `approved` | Soal AI masuk sebagai `draft`; ujian tidak bisa `ready` selama ada draft |
| source | enum `manual`,`ai_import`, default `manual` | |
| import_batch_id | FK import_batches, nullable, null on delete | Asal soal hasil impor AI |
| ai_confidence | decimal(3,2), nullable | Keyakinan AI 0–1 (ditampilkan ke pengajar saat meninjau) |
| ai_notes | text, nullable | Catatan AI untuk pengajar. Tidak pernah dikirim ke siswa (`$hidden`) |
| created_by | FK users | |
| approved_by | FK users, nullable | |
| approved_at | timestamp, nullable | |

Aturan: soal ujian berstatus `open`/`closed`/`archived` tidak boleh diedit (ditegakkan di Policy dan model). Selama `draft`/`ready` soal masih bisa diedit. Koreksi kunci setelah ujian ditutup ("Perbaiki kunci", G-10) adalah aksi terpisah yang menghitung ulang skor dan tercatat di audit log.

### question_options
| Kolom | Tipe | Catatan |
|---|---|---|
| question_id | FK questions, cascade | index |
| body | text | |
| is_correct | boolean | **Tidak pernah diserialisasi ke siswa** (`$hidden`) |
| sort_order | tinyint unsigned | |

Validasi kelengkapan (G-06 "Cek kelengkapan"): soal `mcq` punya teks, minimal 2 opsi, tepat 1 opsi benar, poin > 0. Soal `true_false` punya tepat 2 opsi ("Benar", "Salah") dan tepat 1 benar. Soal `info` tanpa opsi.

## Sesi ujian (Fase 1)

### exam_sessions
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams | |
| student_id | FK students | |
| attempt | tinyint unsigned, default 1 | 1 = ujian pertama (termasuk susulan), 2 = remedial (DECISIONS #41). Tidak fillable |
| status | enum `waiting`,`active`,`locked`,`submitted`,`expired` | index(exam_id, status). `waiting` = di lobi |
| joined_at | timestamp | Saat siswa memilih nama |
| started_at | timestamp, nullable | Saat sesi menjadi `active` |
| deadline_at | timestamp, nullable | Dihitung server, lihat rumus di bawah |
| extra_minutes | smallint unsigned, default 0 | |
| submitted_at | timestamp, nullable | |
| submit_type | enum `manual`,`auto`,`forced`, nullable | `forced` = "Paksa kumpul" / "Akhiri ujian" |
| locked_at | timestamp, nullable | |
| lock_count | smallint unsigned, default 0 | Denormalisasi untuk monitoring cepat |
| device_token_hash | char(64) | SHA-256 dari token perangkat; token mentah tidak disimpan |
| last_seen_at | timestamp, nullable | |
| ip_address | string(45), nullable | |
| user_agent | string, nullable | |
| layout | json, nullable | Dibuat saat sesi `active`: `{ "questions": [id...], "options": { "qid": [optId...] } }` |
| score | decimal(5,2), nullable | 0–100 |
| grading_status | enum `pending`,`auto_graded`,`final`, default `pending` | |
| remedial_allowed_at | timestamp, nullable | Diisi di sesi `attempt = 1` saat pengajar mengizinkan remedial lewat "Buka ulang ujian" (DECISIONS #41). Tidak fillable |
| | unique(exam_id, student_id, attempt) | Paling banyak satu sesi ujian pertama dan satu sesi remedial per siswa per ujian |

Rumus waktu: `deadline_at = min(exams.ends_at, exams.started_at + duration_minutes + extra_minutes)`. Siswa yang bergabung terlambat mendapat sisa waktu yang sama dengan teman-temannya. "Buka ulang ujian" mengembalikan ujian ke lobi, dan `exams.started_at` diganti saat pengawas menekan "Mulai ujian" lagi, sehingga putaran susulan/remedial mendapat durasi penuh (DECISIONS #40).

Nilai akhir siswa = nilai sesi `attempt = 1`, kecuali nilai remedial yang dibatasi 60 lebih tinggi: `max(pertama, min(remedial, 60))` (`ScoringService::finalScore`, DECISIONS #41).

### answers
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_session_id | FK exam_sessions, cascade | |
| question_id | FK questions | |
| question_option_id | FK question_options, nullable | |
| essay_text | longText, nullable | Fase 4 |
| is_flagged | boolean, default false | "Tandai ragu-ragu" |
| is_correct | boolean, nullable | Diisi saat penilaian |
| points_awarded | decimal(5,2), nullable | |
| graded_by | FK users, nullable | Terisi = poin dinilai manual (perbaikan nilai G-10 / esai); dipertahankan saat menilai ulang |
| client_saved_at | datetime, nullable | Waktu di perangkat, untuk debugging sinkronisasi. `datetime`, bukan `timestamp`: jam perangkat siswa bisa ngawur (1970 atau lewat 2038) dan `timestamp` MySQL menolaknya. Nilai di luar 2000–2100 diabaikan (null). |
| closed_at | timestamp, nullable | "Tutup soal yang sudah dijawab": terisi saat siswa pindah soal; jawaban tidak bisa diubah lagi |
| | unique(exam_session_id, question_id) | Upsert idempoten |

## Integritas (Fase 2)

### lock_events
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_session_id | FK exam_sessions | index(exam_session_id, unlocked_at) |
| reason | enum `tab_hidden`,`window_blur`,`fullscreen_exit`,`page_hide`,`second_device`,`manual` | |
| locked_at | timestamp | Waktu server |
| student_note | string(500), nullable | Alasan yang ditulis siswa di layar terkunci (S-05) |
| student_note_at | timestamp, nullable | Saat siswa menekan "Minta dibuka" |
| client_meta | json, nullable | User agent, waktu klien |
| unlocked_by | FK users, nullable | |
| unlocked_at | timestamp, nullable | |
| extra_minutes_granted | smallint unsigned, nullable | "+5 menit" saat membuka |
| note | string, nullable | Catatan pengawas |

Data audit, jangan dihapus.

### device_requests
Permintaan pindah perangkat: siswa memilih nama yang sudah dipakai di perangkat lain (S-02), lalu pengawas memilih "Izinkan" atau "Tolak" (G-08).

| Kolom | Tipe | Catatan |
|---|---|---|
| exam_session_id | FK exam_sessions | |
| device_token_hash | char(64) | Token perangkat baru (hash) |
| status | enum `pending`,`approved`,`rejected` | index(exam_session_id, status) |
| lock_event_id | FK lock_events, nullable | Kunci `second_device` yang dibuat oleh permintaan ini |
| decided_by | FK users, nullable | |
| decided_at | timestamp, nullable | |
| ip_address | string(45), nullable | |
| user_agent | string, nullable | |

## Impor AI (Fase 3)

### import_batches
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams, cascade | Soal hasil impor masuk ke ujian ini sebagai `draft`. index(exam_id, status) |
| uploaded_by | FK users | |
| file_path | string, nullable | Disk `local` (bukan public), nama acak di `imports/` |
| original_name | string | |
| status | enum `queued`,`processing`,`needs_review`,`done`,`failed` | `needs_review` = draf sudah dibuat; `done` = semua draf disetujui/dihapus |
| provider | string(40) | `deepseek` (DECISIONS #19) |
| model | string(80) | contoh: `deepseek-flash` |
| question_count | smallint, nullable | |
| raw_response | longText, nullable | |
| error | text, nullable | Pesan untuk pengajar (Bahasa Indonesia) |
| file_deleted_at | timestamp, nullable | PDF sumber sudah dihapus (setelah ditinjau/gagal, atau 30 hari) |
| dismissed_at | timestamp, nullable | Kartu "Impor gagal" ditutup pengajar |

## Audit

### activity_log
Dibuat oleh paket `spatie/laravel-activitylog` v5 (lihat `docs/SECURITY.md` §7), dimigrasikan di Fase 1. Ditulis lewat `App\Support\Audit::log()` dengan `log_name = audit`; `properties` berisi nilai lama/baru, alasan, dan IP. Mencatat perubahan nilai, pengaturan ujian, soal, peran user, buka kunci, dan ekspor. Tabel ini tidak bisa diubah atau dihapus dari aplikasi.

## Tabel bawaan Laravel yang dipakai

`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`. Semuanya driver `database`, karena tidak ada Redis.

## Index penting untuk polling

- `exam_sessions (exam_id, status)`: halaman monitoring pengawas.
- `exam_sessions (id, status)`: cek status oleh siswa di lobi/terkunci (sudah tercakup PK).
- `exam_sessions (status, deadline_at)`: scheduler kumpul otomatis tiap menit.
- `exams (access_token)`: masuk dengan kode (unique).
- `lock_events (exam_session_id, unlocked_at)`: kunci aktif per sesi.
