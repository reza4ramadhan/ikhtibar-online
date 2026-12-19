# Panduan Keamanan — Ikhtibar Online Sekolah Dai

Panduan keamanan yang **wajib diikuti** saat membangun dan menjalankan aplikasi ini.
Dokumen ini melengkapi `docs/GUIDE.md` bagian 5 (aturan keamanan ujian), bukan menggantikannya.
Kalau ada konflik, pilih aturan yang **lebih ketat**.

---

## 1. Aset yang dilindungi

| Aset | Kenapa penting | Tingkat |
|---|---|---|
| Soal ujian sebelum ujian dimulai | Bocor = ujian harus diulang | Tinggi |
| Kunci jawaban (`question_options.is_correct`) | Bocor = nilai tidak sah | Tinggi |
| Nilai dan jawaban mahasiswa | Dasar keputusan akademik | Tinggi |
| Akun admin dan pengajar | Bisa mengubah soal, nilai, membuka kunci | Tinggi |
| Data pribadi mahasiswa (nama, nomor induk) | Kewajiban UU PDP (UU No. 27/2022) | Sedang |
| API key LLM | Bisa disalahgunakan, menimbulkan tagihan | Sedang |
| Catatan kunci/buka kunci (`lock_events`) | Bukti jika ada sengketa kecurangan | Sedang |

## 2. Model ancaman

Urut dari yang paling mungkin terjadi:

| # | Pelaku | Contoh serangan | Kontrol utama |
|---|---|---|---|
| 1 | Mahasiswa curang (biasa) | Pindah aplikasi, buka catatan, tanya teman | Pemicu kunci + pengawas di ruangan |
| 2 | Mahasiswa paham teknis | Buka DevTools, ubah request, kirim jawaban saat terkunci, ubah timer, cari kunci jawaban di respons | Server sebagai sumber kebenaran (§5) |
| 3 | Mahasiswa mengakses data orang lain | Ganti ID sesi di URL (IDOR), memilih nama teman di S-02 | Token perangkat per sesi (§5), nama terpakai dikunci, pengawas melihat lobi |
| 4 | Orang luar | Tebak password, scanning, akses `.env` | Rate limit, hardening (§9, §10) |
| 5 | Akun pengajar bocor | Unduh soal, ubah nilai | MFA, audit log (§3, §7) |
| 6 | Orang dalam | Pengajar/admin mengubah nilai diam-diam | Audit log, perubahan nilai wajib beralasan (§7) |
| 7 | Isi PDF yang diimpor | Teks jahat atau prompt injection dalam PDF | Keluaran AI = data tak tepercaya (§8) |

Di luar cakupan (sudah diterima): HP kedua, screenshot, kamera, split-screen Android. Ini ditangani oleh pengawasan di ruangan.

## 3. Autentikasi

- Password di-hash dengan hasher bawaan Laravel (bcrypt/argon2). Jangan pernah menyimpan atau me-log password mentah.
- **Admin dan pengajar wajib MFA** (TOTP). Terpasang: MFA bawaan Filament 5 (`AppAuthentication`, dengan kode pemulihan), diwajibkan di panel `/guru` (`isRequired: true`). Admin bisa mereset MFA akun lain dari menu Akun guru.
  - **Pengecualian (DECISIONS #24, #32):** akun **Pengawas Umum** dibuat tanpa kewajiban MFA (bawaan peran, tercatat `user.mfa_disabled`); admin bisa mewajibkannya lewat "Wajibkan MFA". Mengganti peran mengembalikan kewajiban MFA ke bawaan peran baru (tercatat `user.role_changed`).
  - **Pengecualian (DECISIONS #24):** admin bisa menonaktifkan MFA untuk akun **pengajar** tertentu dari menu Akun guru (alasan wajib, tercatat di audit log `user.mfa_disabled`; autentikator akun itu ikut dihapus). Akun **admin selalu wajib MFA**. Ditegakkan oleh `App\Http\Middleware\EnsureMfaWhenRequired`; kolom `users.mfa_required` tidak fillable. `ikhtibar:check` menampilkan peringatan selama ada akun tanpa kewajiban MFA.
- **Siswa tidak punya akun dan password** (DECISIONS #10). Siswa masuk dengan kode ujian lalu memilih nama; identitasnya adalah `device_token` sesi (§5). Semua aturan password di bawah hanya untuk admin dan pengajar.
- Panjang password minimal 10 karakter, dicek dengan `Password::defaults()` termasuk `uncompromised()`.
- Regenerasi session saat login (`$request->session()->regenerate()`) dan invalidasi saat logout.
- Cookie session: `SESSION_SECURE_COOKIE=true`, `http_only=true`, `same_site=lax`.
- Masa berlaku session: admin/pengajar 120 menit idle. Untuk siswa, yang menentukan adalah cookie `device_token` (§5), yang berlaku sampai sesi ujiannya selesai.
- Akses panel Filament: `User::canAccessPanel()` hanya mengizinkan `admin`, `pengajar`, dan `pengawas` dengan `is_active = true`.
- Akun nonaktif (`is_active = false`) tidak bisa login, dan session yang sedang berjalan ikut dihentikan.
- Pesan error login selalu generik ("Email atau password salah"). Jangan bedakan "user tidak ada" dan "password salah".

## 4. Otorisasi

- **Semua** akses data lewat Policy/Gate. Tidak ada `if ($user->role === ...)` di controller atau view.
- Hak per peran:
  - Siswa (tanpa akun): hanya sesi yang `device_token`-nya cocok, hanya nama di kelas peserta ujian itu, hanya saat ujian `ready`/`open`.
  - `pengajar`: hanya ujian yang ia buat atau ia awasi (`exam_supervisors`). Hanya pengawas ujian tersebut yang bisa memulai ujian, membuka kunci, menambah waktu, dan mengizinkan pindah perangkat. Pengajar boleh mengelola kelas dan siswa.
  - `pengawas` (Pengawas Umum, DECISIONS #32): melihat dan mengawasi semua ujian yang **bukan draf** (soal ujian orang lain hanya dibaca), mengedit hanya ujian buatannya sendiri; draf milik orang lain tidak terlihat sama sekali (`ExamPolicy::view`, `ExamResource::getEloquentQuery`). Tidak boleh mengelola kelas dan siswa.
  - `admin`: semua data, tetapi setiap perubahan nilai tercatat (§7).
- Route model binding memakai scoping: sesi harus milik ujian di URL, dan `device_token` di request harus cocok dengan sesi itu.
- Model memakai `$fillable` yang eksplisit. **Dilarang** `$guarded = []`. Kolom `role`, `score`, `status`, `is_correct`, `points_awarded`, dan `device_token_hash` tidak boleh di-mass-assign dari input user.
- Respons ke mahasiswa memakai API Resource khusus (`StudentQuestionResource`) yang hanya memuat field yang diizinkan: `id`, `type`, `body`, `points`, dan opsi (`id`, `body`). Jangan pernah `return $model->toArray()` ke mahasiswa.
- Gambar soal (`/media/soal/...`) disimpan di disk privat dan hanya diberikan kepada guru yang boleh melihat ujian itu dan sudah mengatur MFA (kecuali akun yang MFA-nya tidak diwajibkan, DECISIONS #24, #32) atau perangkat siswa dengan sesi **aktif** ujian itu; selain itu 404.

## 5. Integritas ujian (tambahan dari docs/GUIDE.md §5)

- **Soal tidak dikirim sebelum sesi dimulai.** Endpoint soal hanya melayani sesi `active` dan dalam jendela `starts_at`–`deadline_at`.
- Simpan jawaban memvalidasi bahwa:
  1. `question_id` ada di `exam_sessions.layout` milik sesi itu,
  2. `question_option_id` adalah opsi dari soal tersebut,
  3. sesi `active`, belum lewat `deadline_at`, dan `device_token` cocok.
  Kalau salah satu gagal, tolak dan catat.
- Waktu yang dipakai **selalu waktu server**. `client_saved_at` hanya untuk debugging dan tidak memengaruhi keabsahan.
- Tidak ada masa tenggang setelah `deadline_at`. Yang dinilai adalah jawaban yang sudah tersimpan di server.
- `device_token`: 32 byte acak (`random_bytes`), dibuat saat siswa memilih nama. Dikirim ke browser sebagai cookie `HttpOnly`, `Secure`, `SameSite=Strict`, sehingga tidak bisa dibaca JavaScript. Yang disimpan di DB hanya hash SHA-256-nya, dan perbandingan memakai `hash_equals`.
- Nama yang sudah punya sesi tidak membuat sesi kedua. Satu-satunya pengecualian adalah sesi remedial (DECISIONS #41): hanya untuk siswa yang ujian pertamanya sudah dikumpulkan dan diizinkan pengajar saat "Buka ulang ujian", sekali per siswa, saat ujian di lobi atau berjalan. Perangkat baru hanya bisa mengambil alih sesi lewat persetujuan pengawas (`device_requests`, DECISIONS #17); selama menunggu, sesi yang berjalan dikunci `second_device`.
- Laporan pemicu kunci dari browser hanya menerima alasan `tab_hidden`, `window_blur`, `fullscreen_exit`, `page_hide`; `second_device` dan `manual` hanya dibuat server. Buka kunci hanya oleh pengawas ujian itu (`ExamPolicy::supervise`), dan sesi yang sudah lewat `deadline_at` tidak bisa dihidupkan lagi.
- Daftar nama di S-02 hanya berisi nomor absen dan nama, tanpa nomor induk atau data lain.
- Kode ujian (`access_token`) adalah satu-satunya gerbang masuk: hanya berlaku saat ujian `ready`/`open` dan `entry_open = true`, dan bisa dibuat ulang oleh pengawas. Pengecualian (DECISIONS #37): perangkat yang memegang `device_token` sesi di ujian itu dikembalikan ke sesinya walau pintu ditutup atau ujian selesai (untuk melihat skor); tidak membuat sesi baru. Rate limit di §9.
- Endpoint status (polling di lobi dan saat terkunci) hanya mengembalikan `{status, deadline_at, now}`, tanpa data lain. `now` (waktu server) dipakai browser untuk mengoreksi selisih jam perangkat.
- Skor tidak dikirim ke browser kecuali `result_visibility = score`, hasil sudah dirilis (`results_released_at`), **dan** sesi sudah `submitted`/`expired`.
- Pembahasan (`questions.explanation`) tidak pernah dikirim selama ujian.

## 6. Kerahasiaan soal di sisi pengajar

- Bank soal hanya terlihat oleh pengajar mata kuliah terkait dan admin.
- Ekspor soal (kalau nanti dibuat) hanya untuk admin, dan tercatat di audit log.
- PDF sumber impor disimpan di disk `local` (privat) dengan nama acak, **bukan** di `storage/app/public`.
- Hapus PDF sumber setelah batch selesai di-review, atau maksimal 30 hari.

## 7. Integritas nilai dan audit log

- Pasang `spatie/laravel-activitylog`, atau tabel `audit_logs` sendiri, untuk mencatat:
  - perubahan `exam_sessions.score`, `answers.points_awarded`, `answers.is_correct`,
  - perubahan pengaturan ujian setelah status `scheduled`,
  - approve/edit/arsip soal,
  - buka kunci dan tambah waktu (selain di `lock_events`),
  - perubahan peran user, reset password, dan aktivasi/nonaktivasi akun,
  - setiap ekspor nilai.
- Isi log: siapa, kapan, nilai lama → nilai baru, alasan, dan IP.
- Setelah `grading_status = final`, nilai **hanya bisa diubah lewat aksi "Koreksi Nilai"** dengan alasan wajib diisi. Di aplikasi aksi ini bernama "Perbaiki nilai" dan "Perbaiki kunci" (G-10, `ResultsService`); keduanya selalu mewajibkan catatan dan mencatat nilai lama → baru. `grading_status` menjadi `final` saat "Rilis hasil ke siswa".
- Audit log **tidak bisa diedit atau dihapus** dari aplikasi, termasuk oleh admin.

## 8. Validasi input dan output

- **XSS**: Blade selalu memakai `{{ }}`. `{!! !!}` hanya boleh untuk HTML yang sudah disanitasi di server.
  - Isi soal memakai rich text (DECISIONS #16, #18; tag format `b/strong`, `i/em`, `u`): disanitasi saat **disimpan** (model `Question`) dengan allowlist `App\Support\QuestionHtml` (`symfony/html-sanitizer`), lalu disanitasi lagi saat ditampilkan.
- **SQL injection**: hanya Eloquent atau Query Builder dengan binding. Dilarang menyisipkan variabel ke `DB::raw()` atau `whereRaw()` tanpa binding.
- **CSRF**: proteksi bawaan Laravel tetap aktif. Request `fetch` dari halaman ujian menyertakan header `X-CSRF-TOKEN`.
- **Upload PDF**: validasi `mimetypes:application/pdf` (berdasarkan isi file, bukan ekstensi), maksimal 20 MB, simpan dengan nama acak di disk privat, dan jangan pernah dieksekusi atau disajikan langsung.
- **Impor user dari Excel**: validasi setiap baris, tolak seluruh file kalau ada baris tidak valid, lalu tampilkan daftar barisnya.
- **Ekspor Excel (CSV/formula injection)**: sel teks yang diawali `=`, `+`, `-`, `@`, tab, atau CR diberi awalan `'`, atau ditulis eksplisit sebagai tipe string.
- **Keluaran AI = data tak tepercaya**:
  - Validasi dengan JSON schema yang ketat dan tolak field yang tidak dikenal.
  - Sanitasi teks seperti input user biasa.
  - Instruksi di dalam PDF tidak boleh mengubah perilaku aplikasi. Keluaran AI hanya menjadi **draft soal**, tidak pernah memicu aksi lain.
  - Kunci jawaban dari AI hanyalah usulan; status soal tetap `draft` sampai di-approve pengajar.

## 9. Rate limiting

| Endpoint | Batas | Kunci |
|---|---|---|
| Login | 5/menit | bawaan halaman login Filament |
| Input kode ujian | 10/menit per session browser, 120/menit per IP | session, IP (satu kelas berbagi IP WiFi yang sama) |
| Pilih nama | 10/menit | session browser |
| Simpan jawaban | 120/menit | sesi |
| Status (polling di lobi / saat terkunci) | 40/menit | sesi |
| Lapor pemicu kunci | 20/menit | sesi |
| Alasan "Minta dibuka" (S-05) | 10/menit | sesi |
| Polling "Menunggu izin pengawas" | 40/menit | session browser |
| Heartbeat | (digabung dengan simpan jawaban: request simpan kosong tiap 25 detik) | sesi |
| Monitoring pengawas (G-08, G-09) | G-08: 60/menit (polling + klik nama untuk panel detail, DECISIONS #26); G-09: 30/menit | user + halaman (`App\Filament\Concerns\ThrottlesMonitoring`, dipasang di komponen karena polling Livewire memakai `/livewire/update` bersama) |
| Upload PDF impor AI | 10/jam | user |
| Reset password | 3/jam | user |

Gunakan `RateLimiter::for()` di `AppServiceProvider` dengan nama limiter yang jelas.

## 10. Konfigurasi produksi dan hardening

### Wajib sebelum go-live
Sebagian besar butir di bawah diperiksa otomatis oleh `php artisan ikhtibar:check --http` (langkah di `docs/DEPLOY.md`).
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` terisi.
- **Document root mengarah ke `public/`.** Uji: `https://<domain>/.env` dan `https://<domain>/composer.json` harus 404/403.
- Paksa HTTPS (`URL::forceScheme('https')` di production) dan aktifkan HSTS.
- `.env` tidak pernah masuk Git. Sediakan `.env.example` tanpa nilai rahasia.
- `php artisan config:cache`, `route:cache`, dan `view:cache` saat deploy.
- Hapus atau nonaktifkan route debug, Telescope, dan Debugbar di production.

### Header keamanan (middleware)
- `X-Frame-Options: DENY`, untuk mencegah halaman ujian dimuat dalam iframe.
- `X-Content-Type-Options: nosniff`
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- **Content-Security-Policy ketat untuk halaman ujian mahasiswa.** Gunakan **build CSP Alpine.js** (`@alpinejs/csp`) supaya tidak perlu `unsafe-eval`. Panel Filament boleh memakai CSP yang lebih longgar; uji dulu sebelum diperketat.

### Database
- **User database khusus** untuk aplikasi ini, dengan hak hanya ke database aplikasi ini. Jangan memakai user yang sama dengan SIMTAD.
- Password database unik dan panjang.

### Shared hosting
- Akun hosting dipakai bersama SIMTAD. Celah di satu situs bisa berdampak ke situs lain, jadi kebersihan semua situs di akun ini ikut menentukan.
- Permission: folder 755, file 644. Hanya `storage/` dan `bootstrap/cache/` yang bisa ditulis.
- Jangan meninggalkan file instalasi, dump SQL, atau arsip `.zip` di folder publik.

## 11. Dependency

- `composer audit` dan `npm audit` dijalankan di CI. Gagalkan build untuk kerentanan **high/critical**.
  - Terpasang: `.github/workflows/ci.yml` (job "Audit dependency"), di setiap push/PR dan mingguan.
  - Composer: paket produksi (`--no-dev`) menggagalkan build; seluruh paket dilaporkan saja.
  - npm diaudit **seluruhnya**, bukan `--omit=dev`: semua paket npm tercatat sebagai devDependencies, padahal Alpine (CSP) ikut dibundel ke halaman ujian siswa.
- Aktifkan Dependabot (atau sejenisnya) di repo GitHub. Terpasang: `.github/dependabot.yml` (composer, npm, GitHub Actions; bulanan, dikelompokkan), plus Dependabot alerts dan security updates di pengaturan repo.
- CI juga menjalankan seluruh test di SQLite dan MySQL 8.4 dengan PHP 8.4, `pint --test`, dan analisis statis Larastan level 5 (`phpstan.neon`, tanpa baseline).
- Laravel, Filament, dan paket keamanan diperbarui minimal sebulan sekali di luar periode ujian.
- Jangan memasang paket yang tidak terawat (lebih dari 12 bulan tanpa rilis) untuk fungsi keamanan.

## 12. Data pribadi (UU PDP)

- Kumpulkan seminimal mungkin: nama dan nomor induk. **Jangan** menyimpan NIK, alamat, atau nomor HP kalau tidak dibutuhkan untuk ujian.
- File ekspor nilai dibuat sesuai permintaan dan langsung di-stream ke pengunduh, tidak disimpan di server.
- `ip_address` dan `user_agent` hanya untuk keperluan audit ujian.
- Masa simpan data (jawaban, lock events, log IP) perlu **keputusan lembaga**. Usulan awal: jawaban dan log disimpan sampai akhir tahun ajaran berikutnya, lalu dianonimkan atau dihapus.

## 13. Logging dan pemantauan

- Catat: login gagal, rate limit tercapai, penolakan 403/423 di endpoint ujian, kunci/buka kunci, dan error 500.
- **Jangan** me-log password, token (ujian, device, session, API key), isi jawaban, atau kunci jawaban.
- Log channel `daily`, simpan 30 hari.
- Saat ujian berlangsung: pantau Resource Usage di hPanel dan log error.

## 14. Backup dan pemulihan

- Backup harian dari Hostinger **tidak cukup sendirian**. Tambahkan dump database terenkripsi ke penyimpanan terpisah:
  - otomatis mingguan (via scheduler),
  - **manual sebelum dan sesudah setiap periode ujian**.
- Uji pemulihan backup minimal sekali sebelum go-live.
- Terpasang: `php artisan ikhtibar:backup` (mysqldump → gzip → openssl AES-256, kata sandi `BACKUP_PASSWORD`, 8 file terbaru di `storage/app/backups`), terjadwal tiap Minggu 02.00 WITA. `ikhtibar:check` menggagalkan pemeriksaan kalau `BACKUP_PASSWORD` kurang dari 16 karakter (backup mingguan di server gagal karena ini sejak 2026-11-28 tanpa ketahuan). Salinan di luar server diunduh manual setelah setiap ujian. Prosedur pulih ada di `docs/DEPLOY.md` §C, sudah diuji di MySQL lokal; uji lagi di hosting sebelum go-live.

## 15. Checklist hari ujian

- [ ] `APP_DEBUG=false`, HTTPS aktif, `.env` tidak bisa diakses.
- [ ] Backup database diambil sebelum ujian dimulai.
- [ ] Token ujian sudah dibuat dan hanya diketahui pengawas.
- [ ] Akun pengawas sudah login dan MFA berfungsi.
- [ ] Uji coba dengan 1–2 akun dummy di perangkat nyata.
- [ ] **Rencana cadangan**: soal versi kertas siap kalau server tidak bisa diakses.
- [ ] Setelah ujian: semua sesi `submitted`/`expired`, backup kedua diambil, ekspor nilai diunduh.

## 16. Penanganan insiden

| Insiden | Tindakan segera |
|---|---|
| Soal bocor sebelum/saat ujian | Tutup ujian (`closed`), ganti soal, jadwalkan ulang, telusuri audit log ekspor/akses |
| Akun pengajar/admin dicurigai bocor | Nonaktifkan akun, reset password dan MFA, cek audit log 30 hari terakhir |
| Nilai diubah tanpa alasan | Bandingkan dengan audit log dan backup, pulihkan, laporkan ke pimpinan akademik |
| Server tidak bisa diakses saat ujian | Jalankan rencana cadangan kertas; jawaban yang sudah tersimpan tetap aman |
| API key LLM bocor | Cabut key di dashboard penyedia, buat key baru, cek tagihan |

## 17. Test keamanan wajib

Selain test di `docs/GUIDE.md` §12:

- [x] Tanpa login pengajar/admin, panel Filament tidak bisa dibuka. (`GuruPanelTest`)
- [x] Token perangkat sesi A tidak bisa membaca atau menyimpan ke sesi B (IDOR). (`StudentExamHttpTest`)
- [x] Nama yang sudah punya sesi tidak membuat sesi kedua; perangkat lain harus menunggu izin pengawas dan sesi terkunci `second_device`. (`IntegrityTest`, `StudentEntryHttpTest`)
- [x] Kode ujian ditolak saat ujian `draft`/`closed` atau pintu masuk ditutup. (`ExamEntryTest`)
- [x] Pengajar yang bukan pengawas tidak bisa membuka kunci sesi. (`IntegrityTest`)
- [x] Respons soal ke mahasiswa tidak mengandung `is_correct` maupun `explanation`. (`StudentExamHttpTest`)
- [x] Soal tidak bisa diambil sebelum sesi `active`. (`StudentExamHttpTest`)
- [x] Jawaban untuk `question_id` di luar layout sesi ditolak. (`StudentExamHttpTest`)
- [x] Jawaban dengan `question_option_id` dari soal lain ditolak. (`StudentExamHttpTest`)
- [x] Rate limit login dan kode ujian berfungsi. (`GuruPanelTest`, `StudentEntryHttpTest`)
- [x] Field `score`/`role`/`is_correct` tidak bisa diubah lewat mass assignment. (`QuestionIntegrityTest`)
- [x] Ekspor Excel menulis teks sebagai string eksplisit, jadi sel yang diawali `=`, `+`, `-`, `@` tidak menjadi formula. (`ResultsTest`)
- [x] HTML berbahaya (`<script>`, `onerror=`) di isi soal tersanitasi. (`PrototypeAlignmentTest`)
- [x] Perubahan nilai setelah `final` tanpa alasan ditolak, dan perubahan yang sah tercatat di audit log. (`ResultsTest`)
- [x] Pengawas Umum: tanpa MFA, melihat/mengawasi/mengakhiri semua ujian non-draf, tidak melihat draf orang lain, tidak mengedit soal/nilai orang lain, tidak mengelola kelas; pembuatan akun dan pergantian peran tercatat. (`PengawasUmumTest`)
- [x] MFA opsional hanya untuk pengajar, hanya oleh admin, wajib beralasan dan tercatat; admin tetap wajib MFA; `mfa_required` tidak bisa di-mass-assign. (`OptionalMfaTest`)
- [x] Keluaran AI dengan field tak dikenal, kunci ganda, atau bentuk salah ditolak seluruhnya; HTML dari AI di-escape; soal AI selalu `draft` dan hanya disetujui per soal oleh pengajar (tercatat di audit log). (`QuestionImportTest`)
- [x] Upload impor hanya PDF, maksimal 20 MB, nama acak di disk privat, 10 per jam per user; PDF sumber dihapus setelah ditinjau atau 30 hari. (`QuestionImportTest`)
- [x] Arch test: tanpa fungsi tidak aman (preset `security` Pest: `eval`, `md5`, `rand`, `shuffle`, …) dan tanpa helper debug di `app/`; tidak ada model dengan `$guarded = []`. Urutan soal dan opsi diacak dengan `Random\Randomizer` (CSPRNG). (`tests/Unit/ArchTest.php`)

## 18. Melaporkan celah keamanan

Kalau Anda menemukan celah keamanan, **jangan** membuka issue publik. Laporkan langsung ke:

- Penanggung jawab: **[isi nama]**, Bagian Akademik Sekolah Dai
- Kontak: **[isi email/WA]**

Sertakan langkah reproduksi dan dampaknya. Laporan akan ditanggapi dalam 3 hari kerja.
