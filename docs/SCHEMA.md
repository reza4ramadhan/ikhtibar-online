# Skema Database — Ikhtibar Online Sekolah Dai

MySQL, `utf8mb4_unicode_ci`. Semua tabel memakai `id` (bigint unsigned), `created_at`, dan `updated_at`, kecuali disebut lain. Timestamp disimpan dalam UTC.

## Diagram relasi (ringkas)

```
cohorts 1─* users (mahasiswa)
subjects 1─* questions 1─* question_options
subjects 1─* exams *─1 periods
cohorts 1─* exams
exams *─* questions        (exam_questions)
exams *─* users            (exam_supervisors, pengajar)
exams 1─* exam_sessions *─1 users (mahasiswa)
exam_sessions 1─* answers *─1 questions
exam_sessions 1─* lock_events
import_batches 1─* questions (draft dari AI)
```

## Master data

### users
| Kolom | Tipe | Catatan |
|---|---|---|
| name | string | |
| username | string, unique | Nomor induk untuk mahasiswa |
| email | string, nullable, unique | |
| password | string | |
| role | enum `admin`,`pengajar`,`mahasiswa` | index |
| cohort_id | FK cohorts, nullable | Wajib diisi untuk mahasiswa |
| is_active | boolean, default true | |

### cohorts (angkatan / kelas)
| Kolom | Tipe | Catatan |
|---|---|---|
| name | string | contoh: "Kelas Pusat XXIII" |
| academic_year | string | contoh: "2025-2026" |

### subjects (mata kuliah)
| Kolom | Tipe | Catatan |
|---|---|---|
| code | string, unique, nullable | |
| name | string | |

### periods (periode akademik)
| Kolom | Tipe | Catatan |
|---|---|---|
| name | string | contoh: "KALDIK Periode 4" |
| academic_year | string | |
| is_active | boolean | |

## Bank soal

### questions
| Kolom | Tipe | Catatan |
|---|---|---|
| subject_id | FK subjects | index |
| type | enum `mcq`,`essay` | |
| body | longText | Bisa berisi teks Arab |
| explanation | text, nullable | Pembahasan (tidak dikirim ke mahasiswa saat ujian) |
| status | enum `draft`,`approved`,`archived` | Hanya `approved` yang bisa dimasukkan ke ujian |
| source | enum `manual`,`ai_import` | |
| import_batch_id | FK import_batches, nullable | |
| ai_confidence | decimal(3,2), nullable | |
| created_by | FK users | |
| approved_by | FK users, nullable | |
| approved_at | timestamp, nullable | |

Aturan: soal yang terhubung ke ujian berstatus `open`/`closed` tidak boleh diedit (ditegakkan di Policy dan model).

### question_options
| Kolom | Tipe | Catatan |
|---|---|---|
| question_id | FK questions, cascade | index |
| body | text | |
| is_correct | boolean | **Tidak pernah diserialisasi ke mahasiswa** (`$hidden`) |
| sort_order | tinyint | |

Validasi: soal `mcq` harus punya minimal 2 opsi dan tepat 1 opsi benar.

## Ujian

### exams
| Kolom | Tipe | Catatan |
|---|---|---|
| title | string | |
| subject_id | FK subjects | |
| period_id | FK periods | |
| cohort_id | FK cohorts | Peserta = mahasiswa aktif di angkatan ini |
| starts_at | timestamp | Awal jendela ujian |
| ends_at | timestamp | Batas akhir mutlak |
| duration_minutes | smallint | |
| access_token | string(6) | Diumumkan pengawas; bisa dibuat ulang |
| shuffle_questions | boolean, default true | |
| shuffle_options | boolean, default true | |
| show_score_to_student | boolean, default false | |
| lock_enabled | boolean, default true | |
| status | enum `draft`,`scheduled`,`open`,`closed` | |
| created_by | FK users | |

### exam_questions (pivot)
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams, cascade | |
| question_id | FK questions, restrict | |
| points | decimal(5,2), default 1 | |
| sort_order | smallint | |
| | unique(exam_id, question_id) | |

### exam_supervisors (pivot)
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams | |
| user_id | FK users (pengajar) | |
| | unique(exam_id, user_id) | |

## Sesi ujian

### exam_sessions
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_id | FK exams | |
| user_id | FK users (mahasiswa) | |
| status | enum `active`,`locked`,`submitted`,`expired` | index(exam_id, status) |
| started_at | timestamp | |
| deadline_at | timestamp | Dihitung ulang saat `extra_minutes` berubah |
| extra_minutes | smallint, default 0 | |
| submitted_at | timestamp, nullable | |
| submit_type | enum `manual`,`auto`, nullable | |
| locked_at | timestamp, nullable | |
| lock_count | smallint, default 0 | Denormalisasi untuk monitoring cepat |
| device_token | string(64) | Simpan hash-nya, bukan token mentah |
| last_seen_at | timestamp, nullable | |
| ip_address | string(45), nullable | |
| user_agent | string, nullable | |
| layout | json | `{ "questions": [id...], "options": { "qid": [optId...] } }` |
| score | decimal(5,2), nullable | 0–100 |
| grading_status | enum `pending`,`auto_graded`,`final` | |
| | unique(exam_id, user_id) | Satu sesi per mahasiswa per ujian |

### answers
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_session_id | FK exam_sessions, cascade | |
| question_id | FK questions | |
| question_option_id | FK question_options, nullable | Untuk `mcq` |
| essay_text | longText, nullable | Untuk `essay` |
| is_correct | boolean, nullable | Diisi saat penilaian |
| points_awarded | decimal(5,2), nullable | |
| graded_by | FK users, nullable | Untuk esai |
| client_saved_at | timestamp, nullable | Waktu di perangkat, untuk debugging sinkronisasi |
| | unique(exam_session_id, question_id) | Upsert idempoten |

### lock_events
| Kolom | Tipe | Catatan |
|---|---|---|
| exam_session_id | FK exam_sessions | index |
| reason | enum `tab_hidden`,`window_blur`,`fullscreen_exit`,`page_hide`,`second_device`,`manual` | |
| locked_at | timestamp | Waktu server |
| client_meta | json, nullable | User agent, waktu klien |
| unlocked_by | FK users, nullable | |
| unlocked_at | timestamp, nullable | |
| note | string, nullable | Catatan pengawas |

Tanpa `updated_at` yang berarti; data audit, jangan dihapus.

## Impor AI

### import_batches
| Kolom | Tipe | Catatan |
|---|---|---|
| subject_id | FK subjects | |
| uploaded_by | FK users | |
| file_path | string | Disimpan di disk `local` (bukan public) |
| original_name | string | |
| status | enum `queued`,`processing`,`needs_review`,`done`,`failed` | |
| provider | string | contoh: `anthropic` |
| model | string | |
| question_count | smallint, nullable | |
| raw_response | longText, nullable | |
| error | text, nullable | |

## Audit

### activity_log
Dibuat oleh paket `spatie/laravel-activitylog` (lihat `docs/SECURITY.md` §7). Mencatat perubahan nilai, pengaturan ujian, soal, peran user, buka kunci, dan ekspor. Tabel ini tidak bisa diubah atau dihapus dari aplikasi.

Kolom tambahan di `users` untuk keamanan:
| Kolom | Tipe | Catatan |
|---|---|---|
| must_change_password | boolean, default true | Untuk password awal mahasiswa |
| last_login_at | timestamp, nullable | |

Kolom MFA mengikuti kebutuhan fitur MFA Filament/paket 2FA yang dipilih.

## Tabel bawaan Laravel yang dipakai

`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`. Semuanya driver `database`, karena tidak ada Redis.

## Index penting untuk polling

- `exam_sessions (exam_id, status)`: halaman monitoring pengawas.
- `exam_sessions (id, status)`: cek status oleh mahasiswa yang terkunci (sudah tercakup PK).
- `lock_events (exam_session_id, unlocked_at)`: kunci aktif per sesi.
