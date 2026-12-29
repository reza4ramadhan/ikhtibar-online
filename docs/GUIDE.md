# Panduan Pengembangan — Ikhtibar Online Sekolah Dai

Aplikasi ujian (ikhtibar) online untuk Sekolah Dai, terinspirasi exam.net.
**Tujuan utama: nilai ujian keluar di hari yang sama dan siap diinput ke SIATA.**
Fitur anti-curang (kunci layar) itu penting, tapi tujuan utamanya tetap nilai cepat.

Baca juga: `docs/SCHEMA.md` (skema database), `docs/SECURITY.md` (panduan keamanan, **wajib** dipatuhi), dan `docs/DECISIONS.md` (catatan keputusan).

Desain layar dan design system (acuan tampilan; kode layar G-xx/S-xx di dokumen ini merujuk ke sana):
- Canvas layar guru dan siswa: https://claude.ai/artifact/BKSuFgxWoro9LkBo5NJAiv
- Design system "Ikhtibar" (warna, tipografi, komponen neumorphism): https://claude.ai/artifact/1AFtpbPdvEskRRkbzu4hvq

---

## 1. Konteks pengguna

- Skala kecil: ±40 mahasiswa per angkatan, ±15 mata kuliah per periode.
- Ujian **selalu tatap muka** di ruangan, diawasi pengawas. Mahasiswa memakai perangkat masing-masing (HP/laptop).
- Peran:
  - `admin`: bagian akademik. Mengelola user pengajar, mata pelajaran, periode, semua ujian, dan ekspor nilai.
  - `pengajar`: mengelola kelas dan daftar siswa (G-03), membuat ujian beserta soalnya (G-04–G-06), membuka lobi, mengawasi, membuka kunci, mengoreksi esai, merilis hasil.
  - `pengawas` (Pengawas Umum, DECISIONS #32): melihat soal (lewat Pratinjau) dan mengawasi **semua** ujian yang lobinya sudah dibuka (mulai, buka kunci, tambah waktu, akhiri), membuat dan mengedit ujian buatannya sendiri seperti pengajar. Tidak melihat draf milik orang lain, tidak mengelola kelas/siswa. Bawaannya tanpa MFA; admin bisa mewajibkannya.
  - Siswa (mahasiswa): **tidak punya akun**. Masuk dengan kode ujian lalu memilih nama (S-01, S-02), lihat DECISIONS #10.
- Pengawas membuka kunci **dari perangkatnya sendiri**, bukan lewat PIN di perangkat mahasiswa.
- Deteksi keluar layar yang keliru (false positive) masih bisa diterima, karena pengawas akan mendatangi meja mahasiswa.

## 2. Stack

| Lapisan | Pilihan |
|---|---|
| Backend | Laravel 13, **PHP 8.4.1+** (Symfony 8 dan spatie/activitylog; `composer.json` `^8.4`) |
| Panel admin & pengajar | Filament (versi stabil terbaru yang kompatibel dengan Laravel 13) |
| Halaman ujian mahasiswa | Blade + Alpine.js, **bukan** Livewire/Filament |
| Database | MySQL, charset `utf8mb4` / `utf8mb4_unicode_ci` |
| Ekspor | maatwebsite/excel |
| Test | Pest |
| Zona waktu | `Asia/Makassar` (WITA) |

Kenapa halaman ujian tidak memakai Livewire: Livewire butuh koneksi ke server di setiap interaksi. Halaman ujian harus tetap berfungsi kalau WiFi putus-putus.

## 3. Batasan hosting (WAJIB dipatuhi)

Target deploy: **Hostinger shared hosting paket Business** (akun yang sama dengan SIMTAD), subdomain **`ujian.simtad.or.id`** (lihat `docs/DECISIONS.md` #22).

- **Tidak ada WebSocket masuk.** Jangan pakai Laravel Reverb, Soketi, atau server WebSocket apa pun.
- **Tidak ada proses yang terus berjalan.** Tidak ada `queue:work` permanen, Supervisor, Horizon, atau Octane.
- Request dihentikan setelah ±120 detik. Pekerjaan lama (misalnya panggilan AI) harus lewat queue.
- Queue: `QUEUE_CONNECTION=database`, diproses lewat scheduler:
  - cron: `* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1`
  - di `routes/console.php`: `Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();`
- Tidak ada Redis. Pakai driver `database` untuk cache, session, dan queue.
- Aset front-end (Vite) di-build di lokal/CI, lalu `public/build` ikut di-deploy. Jangan berasumsi ada `npm` di server.
- Cara pasang dan memperbarui: `docs/DEPLOY.md` (`scripts/deploy.sh`, `php artisan ikhtibar:check`).
- Document root diarahkan ke folder `public/`. Folder subdomain (`public_html/ujian`; request `simtad.or.id/ujian/...` dikembalikan ke SIMTAD, DECISIONS #35) berisi salinan `public/` yang diisi skrip deploy; kode aplikasi di `~/ikhtibar`, di luar `public_html` (DECISIONS #21, #22).

## 4. Desain real-time: polling, bukan push

- **Di lobi** (`waiting`): siswa `GET /exam/{session}/status` setiap 5 detik sampai pengawas memulai ujian.
- **Saat terkunci**: kunci langsung aktif di browser. Browser lalu `POST /exam/{session}/lock` dengan alasannya.
- **Selama terkunci**: hanya mahasiswa yang terkunci yang melakukan `GET /exam/{session}/status` setiap 3 detik, sampai status kembali `active`.
- **Heartbeat**: siswa yang tidak terkunci memanggil endpoint simpan jawaban (`POST /ujian/{session}/jawaban`) setiap 25 detik, walau tanpa jawaban baru, sekaligus memperbarui `last_seen_at`; plus setiap kali jawaban berubah (debounce 800 ms).
- **Halaman monitoring pengawas**: polling setiap 5 detik. Isinya daftar sesi dengan status, sisa waktu, jumlah soal terjawab, dan kunci yang aktif. Di antara polling, "Sisa waktu" dihitung mundur per detik di browser (Alpine `ikCountdown`) mulai dari sisa detik yang dihitung server, jadi angkanya tidak melompat 5 detik dan tidak bergantung pada jam perangkat pengawas. Klik nama siswa menampilkan detailnya (status, progres, aksi, log kejadian G-09) di panel kanan di bawah kartu kode ujian, tanpa pindah halaman (DECISIONS #26).
- Endpoint polling harus ringan: tanpa eager-load yang tidak perlu, respons JSON kecil.

## 5. Aturan keamanan ujian (jangan dilonggarkan)

1. **Server adalah sumber kebenaran.** Status kunci, timer, dan skor ditentukan di server, bukan di browser.
2. Endpoint simpan jawaban **menolak dengan HTTP 423** kalau sesi berstatus `locked`, dan **409/410** kalau sesi `submitted`/`expired` atau melewati `deadline_at`.
3. **Timer dihitung di server**, serentak sejak pengawas menekan "Mulai ujian": `deadline_at = min(exam.ends_at, exam.started_at + duration + extra_minutes)`. Siswa yang terlambat mendapat sisa waktu (DECISIONS #11). Browser hanya menampilkan hitung mundur berdasarkan `deadline_at` dari server.
4. **Waktu tetap berjalan selama terkunci** (default). Pengawas bisa menambah `extra_minutes` per sesi.
5. **Satu perangkat per sesi.** Saat siswa memilih nama, server membuat `device_token` dan menyimpannya di browser; token ini satu-satunya bukti identitas sesi. Nama yang sudah dipakai tidak bisa dipilih lagi tanpa izin pengawas (`device_requests`, Fase 2). Request dengan token berbeda ke sesi yang sedang berjalan dicatat sebagai kunci `second_device`, dan sesi dikunci.
6. **Kunci jawaban tidak pernah dikirim ke browser mahasiswa.** Respons soal hanya berisi `id`, `type`, `body` (HTML tersanitasi), `points` (bobot, ditampilkan seperti prototype S-04; DECISIONS #15), dan opsi (`id`, `body`).
7. Masuk ujian butuh **kode ujian** (6 karakter) yang diumumkan pengawas di ruangan. Kode hanya berlaku selama ujian `ready`/`open` dan pintu masuk (`entry_open`) terbuka.
8. Setiap kunci dan buka kunci dicatat di `lock_events`: siapa yang membuka, kapan, dan catatannya. Data ini untuk audit, jangan dihapus.
9. Soal milik ujian berstatus `open`/`closed`/`archived` **tidak boleh diedit**. Ini mencegah nilai berubah setelah ujian. Satu-satunya pengecualian adalah aksi "Perbaiki kunci" (G-10) yang menghitung ulang skor dan tercatat di audit log.
10. Sesi yang melewati `deadline_at` di-submit otomatis oleh scheduler (setiap menit), juga secara lazy saat ada request ke sesi tersebut.

## 6. Pemicu kunci di browser

- `document.visibilitychange` → `hidden`
- `window.blur` (dengan debounce ±500 ms untuk mengurangi false positive)
- Keluar layar penuh (`fullscreenchange`), termasuk tombol Back di Android. Berlaku di **semua perangkat yang mendukung layar penuh** (laptop, Android, iPad; iPhone tidak mendukung). Layar penuh diminta saat siswa menekan "Mulai ujian", dan soal hanya tampil selama layar penuh aktif (DECISIONS #23).
- `pagehide`
- Saat terkunci: tampilkan layar penuh "Ujian terkunci, tunggu pengawas", sembunyikan soal, hentikan input.
- Catat alasan dan metadata ringan (user agent, waktu klien) di payload.
- Klik kanan, tahan lama, seleksi teks, salin/tempel, dan seret gambar dimatikan di halaman ujian, kecuali di kolom isian (DECISIONS #29).

Keterbatasan yang sudah diterima (tidak perlu dikejar): HP kedua, screenshot, split-screen di sebagian Android.

Terpasang (Fase 2): pemicu di `resources/js/exam.js` (`armLockTriggers`), endpoint `POST /ujian/{session}/kunci` (juga lewat `navigator.sendBeacon` saat `pagehide`) dan `POST /ujian/{session}/alasan`, logika di `App\Services\IntegrityService`. Setelah dibuka pengawas, atau kalau browser menolak layar penuh, siswa menekan "Masuk layar penuh" (browser mewajibkan klik); soal tersembunyi sampai layar penuh aktif. G-08 (Buka kunci, Buka semua, Izinkan/Tolak) dan G-09 (log kejadian dari `App\Services\SessionTimeline`).

## 7. Halaman ujian mahasiswa: ketahanan jaringan

- Setiap jawaban langsung disimpan ke `localStorage` (key per sesi), lalu dikirim ke server.
- Pengiriman gagal → antre di localStorage, kirim ulang otomatis (backoff), dan tampilkan indikator "Belum tersimpan".
- Simpan jawaban harus **idempoten**: upsert per (`exam_session_id`, `question_id`).
- Urutan soal dan opsi diacak per siswa (kalau diaktifkan di ujian), dibuat sekali saat sesi menjadi `active` dan disimpan di `exam_sessions.layout`. Opsi soal `true_false` tidak diacak; blok `info` tetap di posisinya.
- Teks Arab: arah teks ditentukan per baris dari huruf pertama (setara `dir="auto"`, tapi ditulis eksplisit) dan baris RTL memakai Amiri. Jangan memakai selector CSS `:dir()`: minifier Vite mengubahnya menjadi `:lang()` sehingga tidak cocok di halaman `lang="id"`.
- "Tutup soal yang sudah dijawab" (`lock_answered_questions`) ditegakkan di server: saat siswa menyimpan jawaban soal lain, semua jawaban lain ditutup (`answers.closed_at`); mengubah jawaban yang tertutup ditolak 409 (menandai ragu-ragu tetap boleh). Dalam satu kiriman antrean offline, soal yang terakhir diubah tetap terbuka.
- Memuat ulang halaman saat mengerjakan memicu `pagehide`, jadi ujian terkunci dan pengawas perlu membuka kuncinya (sesuai §6). Setelah dibuka, soal dan jawaban dimuat lagi dari server.
- Tampilan mobile-first. HP siswa bisa memakai browser lama, jadi build aset menarget Chrome 87/Safari 14 (DECISIONS #27); jangan menaikkan `build.target`/`cssTarget` di `vite.config.js`.

## 8. Penilaian

- Pilihan ganda dinilai otomatis saat submit: `skor = (jumlah poin benar / total poin) × 100`, dua desimal, skala 0–100 (sama dengan rekap nilai yang dipakai sekarang).
- Bobot per soal: `questions.points` (default 1). Blok `info` tidak dihitung. Soal `true_false` dinilai seperti pilihan ganda.
- Remedial (DECISIONS #41): di ujian yang sama dengan soal yang sama, lewat "Buka ulang ujian" (G-10) dengan siswa yang dipilih; sekali per siswa. Nilai akhir = `max(nilai pertama, min(nilai remedial, 60))` (`ScoringService::finalScore`), dipakai di rekap G-10, ekspor, rekap per periode, dan S-06. Analisis butir hanya memakai ujian pertama.
- Perbaikan manual (G-10 "Perbaiki nilai"): `answers.points_awarded` diisi pengajar dan `answers.graded_by` terisi; `ScoringService` mempertahankan poin manual saat menilai ulang (mis. setelah "Perbaiki kunci"). Logika ada di `ResultsService`.
- Esai (Fase 4, **ditunda**, DECISIONS #20): `points_awarded` diisi pengajar. Skor akhir baru final setelah semua esai dikoreksi (`exam_sessions.grading_status`).
- Logika penilaian ada di **satu service class** (`App\Services\ScoringService`) dan wajib punya test.

## 9. Ekspor nilai

- Per ujian: Excel berisi No, Nomor Induk, Nama, Nilai, Status (hadir/tidak hadir), jumlah kunci.
- Rekap per angkatan per periode: matriks mahasiswa × mata kuliah, ditambah Total dan Rata-rata.
- **Format impor SIATA belum dikonfirmasi.** Jangan menebak. Buat kelas export terpisah (`SiataExport`) yang mudah diubah setelah formatnya diketahui.
- Terpasang (Fase 1): `ExamResultsExport` (lembar Rekap + Jawaban, tombol di G-10), `CohortPeriodRecapExport` (tombol "Unduh rekap nilai" di Kelas & Siswa), dan `SiataExport` (sementara = lembar Rekap, belum ada di UI). Semua teks ditulis sebagai string eksplisit (`SafeStringBinder`) untuk mencegah formula injection, dan setiap ekspor tercatat di audit log.
- "PDF jawaban per siswa" (G-10) adalah halaman siap cetak (`/guru/exams/{exam}/lembar-jawaban`); guru memakai "Simpan sebagai PDF" di browser (DECISIONS #13).
- "Cetak analisis" (G-10, tab Analisis butir) memakai cara yang sama (`/guru/exams/{exam}/analisis-butir`, DECISIONS #42).

## 10. Impor soal dari PDF dengan AI (Fase 3)

Alur: upload PDF → `import_batches` (status `queued`) → job memanggil API LLM dengan **PDF dikirim langsung** (jangan ekstrak teks dengan library PHP, karena teks Arab sering rusak) → JSON terstruktur → draft soal (`status = draft`, `source = ai_import`) → **pengajar wajib review dan approve** setiap soal → baru bisa dipakai di ujian (soal milik ujian, DECISIONS #12).

- Penyedia: **DeepSeek** (`deepseek-flash`, DECISIONS #19). PDF diunggah utuh ke Files API DeepSeek (`purpose = text_recognition`; DeepSeek yang membaca PDF-nya), dirujuk dengan `file_id`, lalu dihapus dari DeepSeek setelah selesai.
- Format keluaran yang diminta dari model: `{"questions": [{ "type", "arabic", "body", "options": [{ "body", "is_correct" }], "confidence", "notes" }]}` (`type` = `mcq`/`true_false`; `arabic` masuk ke kolom "Teks Arab"). Divalidasi ketat oleh `App\Services\QuestionImport\ImportSchema` (field tak dikenal ditolak); kalau gagal, batch berstatus `failed` dengan pesan error.
- Alur di aplikasi: tombol "Impor dari PDF" di editor G-05 → `ProcessImportBatch` (queue, dicoba ulang saat 429/5xx) → soal "Draf AI" di daftar soal, dengan keyakinan dan catatan AI → pengajar memeriksa lalu menekan **Setujui soal** per soal (hanya kalau soal lengkap; tercatat di audit log). Tidak ada "setujui semua". Lobi tidak bisa dibuka selama ada draf.
- PDF sumber disimpan di disk `local` dengan nama acak, dihapus saat semua drafnya selesai ditinjau atau gagal, dan paling lama 30 hari (`imports:prune`, harian).
- Simpan respons mentah di `import_batches.raw_response` untuk debugging.
- API key hanya di `.env` server, tidak pernah dikirim ke browser.
- Panggilan API dibungkus interface (`App\Contracts\QuestionExtractor`) supaya penyedia model bisa diganti.
- Jangan pernah otomatis mempublikasikan soal dari AI.

## 11. Urutan pengerjaan

1. **Fase 1 (MVP, nilai cepat)**: login pengajar/admin dan peran, master data (mata pelajaran, periode, user pengajar), kelas & siswa + impor dari Excel (G-03), editor ujian dengan soal pilihan ganda, benar/salah, dan blok info (G-04–G-07), lobi dan mulai serentak (G-08 Lobi, S-01–S-03), halaman ujian dengan autosave dan timer server (S-04, S-06), penilaian otomatis, hasil dan ekspor Excel (G-10).
2. **Fase 2 (integritas)**: pemicu kunci, endpoint lock/status, halaman monitoring pengawas, buka kunci, tambah waktu, satu perangkat per sesi.
3. **Fase 3**: impor soal dari PDF dengan AI.
4. **Fase 4**: analisis butir soal (tingkat kesulitan, daya beda, sebaran jawaban, reliabilitas KR-20) di tab "Analisis butir" G-10 dan lembar Excel "Analisis butir" (`App\Services\ItemAnalysis`, DECISIONS #20). Soal esai dan koreksi manual **ditunda** sampai dibutuhkan.

Selesaikan dan uji satu fase sebelum masuk fase berikutnya.

## 12. Test yang wajib ada

- `ScoringService`: semua benar, semua salah, sebagian, bobot berbeda, soal tidak dijawab.
- Simpan jawaban ditolak (423) saat sesi `locked`.
- Simpan jawaban ditolak setelah `deadline_at`; auto-submit oleh scheduler.
- `deadline_at` dihitung benar dari `exam.started_at`, termasuk `extra_minutes`, siswa yang terlambat, dan batas `exam.ends_at`.
- `device_token` berbeda → sesi terkunci dengan alasan `second_device`.
- Respons soal ke siswa tidak mengandung `is_correct`.
- Token perangkat sesi A tidak bisa mengakses sesi B.
- Nama yang sudah dipakai tidak bisa dipilih lagi.
- Soal milik ujian `open`/`closed` tidak bisa diedit.

Sebelum dipakai ujian sungguhan:
- **Uji beban** dengan ±40 akun simulasi di hosting, lalu pantau Resource Usage di hPanel.
- **Uji impor PDF dengan DeepSeek sungguhan** (Fase 3 baru diuji dengan API tiruan): isi saldo dan `DEEPSEEK_API_KEY`, impor satu PDF ujian asli, dan periksa ketepatan teks Arab berharakat serta kunci jawabannya.

## 13. Panel guru (Filament)

- Panel di `/guru` (`App\Providers\Filament\GuruPanelProvider`), untuk admin dan pengajar. **Tampilan harus sama dengan prototype (canvas) dan design system**, bukan tampilan bawaan Filament:
  - Gaya neumorphism ada di `resources/css/filament/guru/theme.css` (aturan di luar `@layer` supaya menimpa Filament). Kelas `ik-*` untuk halaman kustom.
  - Kerangka: tanpa topbar, sidebar 240px dengan logo, nama guru + "Keluar" di bawah sidebar, subjudul tampil sebagai eyebrow di atas judul.
  - Layar yang tata letaknya berbeda dari Filament dibuat sebagai halaman kustom: editor soal dua panel (`EditExamQuestions`, G-05), setelan & cek (`EditExamSettings`, G-06), kelas & siswa (`App\Filament\Pages\KelasSiswa`, G-03), lobi/monitoring (`MonitorExam`, G-08), pratinjau layar penuh (`ExamPreviewController`, G-07).
  - Setelah mengubah tampilan, bandingkan tangkapan layar dengan frame di canvas.
- Tabel di layar < 768px tampil sebagai kartu kalau selnya diberi `->extraCellAttributes(['data-label' => '…'])` (judul kartu: `data-card-title`), contohnya tabel Ujian. Kolom aksi diberi label lewat `->recordActionsColumnLabel('Aksi')`. Select memakai panah dari tema (jangan menulis shorthand `background` pada `.fi-select-input`, karena itu menghapus panahnya).
- Warna Filament dari token design system (shade 600 = warna token); jangan memakai `Color::hex()` karena saturasinya dinaikkan.
- Argumen aksi Filament jangan memakai nama yang sama dengan nama aksinya (mis. aksi `student` dengan argumen `student`): helper test Filament menganggapnya argumen per-aksi.
- Aksi status ujian ada di satu tempat: `App\Filament\Resources\Exams\ExamActions`, yang memanggil `ExamLifecycle`.
- Soal disimpan lewat `ExamQuestionWriter` (dari state halaman `EditExamQuestions`), karena `is_correct` sengaja tidak fillable.
- Rute di luar tata letak panel (mis. pratinjau) didaftarkan lewat `authenticatedRoutes()` **dan** diberi middleware MFA panel secara eksplisit; tanpa itu, pengguna yang belum mengatur MFA bisa masuk.
- **Jebakan Filament**: parameter closure disuntik berdasarkan **nama** (`$query`, `$record`, `$data`, `$state`, `$get`, ...). Nama lain (mis. `$q`) membuat Filament membuat objek baru dari container, misalnya `Builder` tanpa model.
- Kelas Tailwind di view kustom (`resources/views/filament/**`) dikompilasi lewat tema `resources/css/filament/guru/theme.css`; jalankan `npm run build` setelah mengubahnya.
- Deploy: jalankan `php artisan filament:upgrade` (menyalin aset Filament ke `public/`).

## 14. Konvensi

- Nama kode (kelas, tabel, kolom) dalam bahasa Inggris. Teks UI dalam Bahasa Indonesia.
- Otorisasi lewat Policy dan Gate; jangan cek peran langsung di controller. Di controller pakai `Gate::authorize()`, di halaman Livewire/Filament `$this->authorize()` (keduanya 403 kalau ditolak); `Gate::allows()` hanya untuk keputusan tampilan (mis. `->visible()`).
- Semua waktu disimpan di DB dalam UTC dan ditampilkan dalam WITA.
- Jangan menambah dependency besar tanpa alasan yang ditulis di PR atau commit.
- Jangan menjalankan migrasi destruktif (`migrate:fresh`) di produksi.
- Eloquent ketat di luar produksi (`AppServiceProvider`): lazy loading (N+1) dan mengisi atribut yang tidak fillable langsung menjadi exception di lokal dan test. Muat relasi dengan `with()`/`load()`.
- Keacakan memakai `Random\Randomizer` (CSPRNG), bukan `shuffle()`/`rand()`; dicek oleh `tests/Unit/ArchTest.php`.
- Analisis statis: `vendor/bin/phpstan analyse --memory-limit=1G` (Larastan level 6, juga di CI). Method relasi wajib diberi tipe generik, mis. `/** @return BelongsTo<Exam, $this> */`. Temuan diperbaiki di kodenya, tanpa `@phpstan-ignore` atau baseline. Array dan Collection diberi tipe isinya; bentuk data yang dipakai di beberapa tempat ditulis sebagai `@phpstan-type` (mis. `RecapRow` di `ExamResultsQuery`, `EditorQuestion` di `EditExamQuestions`).

## 15. Keputusan yang masih terbuka

- Format impor SIATA (perlu dicek apakah SIATA bisa impor Excel).
- Apakah nilai boleh langsung ditampilkan ke mahasiswa setelah submit (default: tidak; diatur per ujian).
