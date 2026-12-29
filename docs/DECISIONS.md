# Catatan Keputusan — Ikhtibar Online Sekolah Dai

Keputusan desain yang sudah diambil beserta alasannya. Tambahkan entri baru di bawah; jangan hapus entri lama. Kalau sebuah keputusan diganti, tandai entri lamanya sebagai **Diganti oleh #N**.

---

### #1 — Tujuan utama: nilai cepat, bukan anti-curang
**Status:** Diterima (2026-11-21)
Masalah yang diselesaikan adalah nilai ujian manual yang terlambat dibagikan. Prioritas pengerjaan: soal → ujian → nilai otomatis → ekspor. Fitur kunci layar menyusul di Fase 2.

### #2 — Ujian selalu tatap muka; pengawas membuka kunci dari perangkatnya sendiri
**Status:** Diterima
Pengawas ada di ruangan, sehingga deteksi keluar layar yang keliru masih bisa diterima. Tidak memakai PIN di perangkat mahasiswa.

### #3 — Stack: Laravel + Filament, bukan Next.js
**Status:** Diterima (2026-11-21)
Hosting Business Hostinger mendukung Node.js, tapi tetap **tanpa inbound WebSocket dan tanpa background worker**, dan aplikasi Node berbagi kuota proses (NPROC) dengan situs lain di akun ini (termasuk SIMTAD). Jadi Node.js tidak memberi kemampuan real-time tambahan. Laravel dipilih karena:
- PHP berjalan per-request, tidak memakai kuota proses Node.js;
- Filament menyediakan panel admin, sehingga kode yang perlu direview lebih sedikit;
- sudah dipakai di proyek lain.
Pengembangan memakai Claude Code, jadi kecepatan menulis kode bukan faktor penentu.

### #4 — Real-time memakai polling
**Status:** Diterima
Konsekuensi dari #3. Hanya mahasiswa yang sedang terkunci yang mengecek status tiap 3 detik; halaman monitoring pengawas polling tiap 5 detik. Kalau suatu saat butuh push sungguhan: layanan eksternal (mis. Pusher) atau pindah ke VPS.

### #5 — Halaman ujian: Blade + Alpine.js (build CSP), bukan Livewire
**Status:** Diterima
Halaman ujian harus tahan WiFi putus-putus (simpan ke localStorage dulu, kirim ulang otomatis). Build CSP Alpine dipakai agar Content-Security-Policy tidak perlu `unsafe-eval`. Konsekuensinya, logika ditulis sebagai komponen `Alpine.data()`, bukan ekspresi panjang di atribut HTML.

### #6 — Server adalah sumber kebenaran
**Status:** Diterima
Status kunci, timer, dan skor ditentukan server. Endpoint simpan jawaban menolak (423) selama sesi terkunci. Kunci jawaban tidak pernah dikirim ke browser.

### #7 — Waktu ujian tetap berjalan selama terkunci
**Status:** Diterima sebagai default — **perlu konfirmasi**
Pengawas bisa menambah waktu per mahasiswa (`extra_minutes`).

### #8 — Impor soal dari PDF memakai AI, dengan review wajib
**Status:** Diterima — Fase 3
PDF dikirim langsung ke model (bukan diekstrak teksnya dulu) karena teks Arab sering rusak saat diekstrak. Hasilnya hanya draft; setiap soal wajib di-approve pengajar. Penyedia model belum dipilih.

### #9 — Hosting: Hostinger Business (akun SIMTAD)
**Status:** Diterima
Deploy ke subdomain di akun yang sama dengan simtad.or.id. Database dan user database terpisah. **Paket berakhir 2026-12-05 — perpanjang sebelum itu.**

### #10 — Siswa masuk dengan kode ujian + pilih nama, tanpa akun
**Status:** Diterima (2026-11-21)
Mengikuti desain (S-01, S-02). Siswa tidak punya akun atau password: memasukkan kode ujian 6 karakter, lalu memilih namanya dari daftar kelas. Identitas sesi diikat ke `device_token` (perangkat). Siswa disimpan di tabel `students` terpisah dari `users`; `users` hanya untuk admin dan pengajar, yang login dengan email.
Alasan: ujian selalu tatap muka dan diawasi, dan mengelola password ±40 siswa per angkatan lebih merepotkan daripada risikonya.
Risiko yang diterima: siswa bisa memilih nama temannya. Kontrolnya: nama yang sudah dipakai tidak bisa dipilih lagi, pengawas melihat daftar siswa di lobi beserta jam masuknya, dan pindah perangkat butuh izin pengawas (Fase 2). Pengawas bisa me-reset sesi.

### #11 — Lobi dan mulai serentak
**Status:** Diterima (2026-11-21)
Mengikuti desain (G-08 Lobi, S-03). Status ujian `ready` membuka lobi; siswa yang masuk menunggu (`waiting`). Pengawas menekan "Mulai ujian", lalu waktu berjalan serentak: `deadline_at = min(exams.ends_at, exams.started_at + duration + extra_minutes)`. Siswa yang terlambat mendapat sisa waktu. Menggantikan rumus per siswa di `docs/GUIDE.md` §5 versi awal.

### #12 — Soal milik ujian, bukan bank soal per mata pelajaran
**Status:** Diterima (2026-11-21)
Mengikuti desain (G-05). Soal ditulis di dalam editor ujian (`questions.exam_id`) dengan tipe `mcq`, `true_false`, dan `info` (blok petunjuk). Bobot ada di `questions.points`; pivot `exam_questions` dihapus. Pengajar juga mengelola kelas dan daftar siswa (G-03).
Konsekuensi: soal tidak dipakai ulang antar-ujian; fitur "Duplikat" ujian menyalin soalnya. Larangan mengedit soal setelah ujian `open` tetap berlaku.

### #13 — "PDF jawaban per siswa" lewat cetak browser
**Status:** Diterima (2026-11-21)
G-10 meminta PDF jawaban per siswa. Daripada menambah pustaka PDF di server (berat untuk shared hosting dan butuh font Arab terpasang), aplikasi menyediakan halaman siap cetak (satu siswa per halaman) dan guru memilih "Simpan sebagai PDF" di browser. Teks Arab tampil dengan font yang sama seperti di halaman ujian.

### #14 — Langkah "1. Info" persis prototype G-04
**Status:** Diterima (2026-11-21)
Field: Mata pelajaran, Periode ujian (teks bebas, mis. "UTS", "Ujian Level 1" → `exams.exam_label`), Pengampu (`exams.created_by`; hanya admin yang bisa mengganti), Kelas peserta, Durasi. Judul dibentuk otomatis "Mapel — Periode ujian". Periode akademik (`period_id`, untuk rekap per periode) diisi otomatis dengan periode aktif. "Pengawas lain" pindah ke langkah 3. Batas akhir mutlak (`ends_at`) tetap ada di skema tetapi tidak ditampilkan.

### #15 — Bobot soal ditampilkan ke siswa
**Status:** Diterima (2026-11-21)
Mengikuti prototype S-04 ("Pilihan ganda · bobot 2"). Bobot bukan rahasia dan membantu siswa membagi waktu. Mengubah GUIDE §5 aturan 6 dan SECURITY §4: respons soal ke siswa kini berisi `id`, `type`, `body`, `points`, dan opsi (`id`, `body`). Kunci jawaban dan pembahasan tetap tidak pernah dikirim.

### #16 — Isi soal berformat (G-05: B · I · Gambar · Arab RTL)
**Status:** Diterima (2026-11-21) — editor dan toolbar **diganti oleh #18**; sanitasi dan aturan gambar tetap berlaku
`questions.body` adalah HTML yang disanitasi dengan allowlist (`App\Support\QuestionHtml`, memakai `symfony/html-sanitizer`) saat disimpan dan lagi saat ditampilkan. Diizinkan: `p[dir]`, `br`, `b/strong`, `i/em`, `img[src,alt]` dengan `src` hanya dari `/media/soal/{exam}/{nama acak}`. Setiap paragraf diberi `dir` eksplisit. Tempel dari Word dimasukkan sebagai teks biasa (Arab & harakat tetap). Gambar: PNG/JPG/WebP ≤ 2 MB, disimpan di disk privat, hanya diberikan kepada guru ber-MFA yang berhak atau perangkat siswa dengan sesi aktif. Halaman siswa memasang isi lewat kode (build CSP Alpine melarang `x-html`).

### #17 — Pindah perangkat lewat izin pengawas
**Status:** Diterima (2026-11-21)
Mengikuti prototype S-02/G-08. Nama yang sedang dipakai tetap bisa dipilih (ditandai "sedang dipakai"). Memilihnya membuat `device_requests` (status `pending`) dan perangkat baru menunggu di "Menunggu izin pengawas". Kalau sesi sedang berjalan, sesi langsung dikunci dengan alasan `second_device` (GUIDE §5 aturan 5). Di G-08 pengawas memilih **Izinkan** (hash token sesi diganti dengan token perangkat baru; perangkat lama mendapat 403 dan layar "Sesi dipindahkan") atau **Tolak** (permintaan ditolak; kunci `second_device` dari permintaan itu dilepas karena pengawas sudah memeriksa). Semua keputusan tercatat di audit log.

### #18 — Editor soal G-05: kolom "Teks Arab" terpisah, toolbar B · I · U
**Status:** Diterima (2026-11-23)
Mengikuti prototype G-05 terbaru. Editor soal punya dua kolom: "Teks Arab (opsional, kanan-ke-kiri)" (teks polos, Amiri, RTL) dan "Teks soal" dengan toolbar **B · I · U** (garis bawah ditambahkan atas permintaan). Tombol "Gambar" dan "Arab (RTL)" dihapus dari toolbar, begitu juga unggah gambar dari editor.
Di DB tetap satu `questions.body` (tidak ada kolom baru): setiap baris teks Arab disimpan sebagai `<p dir="rtl">` di awal body (`QuestionHtml::joinArabic`), dan dipisah lagi saat dibuka (`splitArabic`). Paragraf RTL yang berformat atau berisi gambar tidak dipindah ke kolom Arab supaya formatnya tidak hilang. Karena itu halaman siswa, penilaian, ekspor, dan cetak tidak berubah. Allowlist sanitasi ditambah `<u>`. Gambar yang sudah ada di soal tetap tampil (rute media dan aturan aksesnya tidak berubah).
Tambahan dari prototype: tombol ↑/↓ di kepala editor, pil "Kurang" (detailnya di tooltip), placeholder "Opsi A/B/…", tombol "Tutup" di kepala editor ujian, status ujian sebagai pil di eyebrow, dan jumlah masalah kelengkapan sebagai badge di langkah "3. Setelan & cek".

### #19 — Impor soal dari PDF: DeepSeek, draf ditinjau per soal di editor G-05
**Status:** Diterima (2026-11-23)
Penyedia model: **DeepSeek** (`deepseek-flash`, saat ini DeepSeek-V4.1-Flash), dipilih pengguna. DeepSeek tidak menerima PDF langsung di dalam request; PDF diunggah ke Files API-nya dengan `purpose = text_recognition` (DeepSeek yang membaca PDF, termasuk teks Arab), lalu dirujuk dengan `file_id` di Chat Completions dengan JSON mode. Ini tetap memenuhi GUIDE §10 (tidak mengekstrak teks dengan library PHP). File di DeepSeek dihapus setelah dipakai dan kedaluwarsa sendiri dalam 1 jam. Biaya kecil: parsing 1,5 yuan per 1.000 halaman plus token. Saldo DeepSeek harus terisi; kalau habis, batch gagal dengan pesan "Saldo DeepSeek habis".
Format keluaran ditambah `type` (`mcq`/`true_false`) dan `arabic` (masuk ke kolom "Teks Arab", #18), dibungkus objek `{"questions": [...]}` karena JSON mode mewajibkan objek. Soal esai dan blok info tidak diimpor. Catatan AI per soal disimpan di `questions.ai_notes` (tidak pernah dikirim ke siswa).
Prototype tidak punya frame untuk impor, jadi tampilannya memakai komponen design system yang ada di G-05: tombol "Impor dari PDF" di bawah daftar soal, kartu status impor di atas editor (polling 5 detik selama diproses), pil "Draf AI", dan kotak "Draf dari impor AI" dengan tombol **Setujui soal**. Persetujuan per soal (tanpa "setujui semua") supaya setiap soal benar-benar diperiksa. Saat menyimpan, editor tidak menghapus soal hasil impor yang selesai setelah halaman dibuka.

### #20 — Fase 4: analisis butir soal dulu, soal esai ditunda
**Status:** Diterima (2026-11-23)
Pengguna belum membutuhkan soal esai, jadi Fase 4 dimulai dengan analisis butir soal. Esai dan koreksi manualnya ditunda (skema `grading_status` tetap ada).
Analisis dihitung dari sesi yang sudah mengumpulkan (`submitted`/`expired`); soal tidak dijawab dihitung salah; memakai `answers.is_correct` (ikut berubah setelah "Perbaiki kunci"). Ukuran yang dipakai (lazim di sekolah di Indonesia):
- Tingkat kesulitan p = proporsi benar: < 0,30 sukar, 0,30–0,70 sedang, > 0,70 mudah.
- Daya beda D = p kelompok atas − p kelompok bawah, masing-masing 27% skor tertinggi/terendah (seri diurutkan id sesi): ≥ 0,40 sangat baik, 0,30 baik, 0,20 cukup, < 0,20 jelek, negatif = periksa kunci.
- Pengecoh berfungsi kalau dipilih ≥ 5% peserta.
- Reliabilitas KR-20 dari skor benar/salah tanpa bobot (≥ 0,70 baik, 0,50 cukup).
- Saran per soal; tombol "Ubah kunci" hanya muncul kalau penyebabnya kemungkinan kunci (D negatif, atau hampir semua salah).
Dengan ±40 mahasiswa, kelompok atas/bawah hanya ±11 orang; di bawah 20 peserta halaman menandai hasilnya belum stabil.
Prototype tidak punya frame analisis, jadi tampilannya memakai komponen G-10: tab keempat "Analisis butir" (ringkasan + cara membaca, lalu tabel per soal) dan lembar "Analisis butir" di ekspor Excel.

### #21 — Deploy: rsync lewat SSH, composer di server, aplikasi di luar public_html
**Status:** Diterima (2026-11-23)
Aplikasi di `~/ikhtibar`, dan folder subdomain diganti symlink ke `~/ikhtibar/public`, supaya `.env` dan kode tidak pernah berada di folder publik. `scripts/deploy.sh` mengirim isi commit (git archive, tanpa test) dan `public/build` hasil build lokal lewat rsync, lalu menjalankan `composer install --no-dev` (memakai PHP server, jadi ekstensi ikut teruji), migrasi, dan cache di server. Deploy ditolak kalau ada ujian di lobi atau sedang berjalan.
Tidak memakai git clone di server karena repo belum punya remote, dan supaya kredensial Git tidak perlu disimpan di hosting bersama.
Server butuh **PHP 8.4.1+** (bukan 8.3 seperti tertulis sebelumnya). Backup terenkripsi disimpan di server (8 terbaru) dan **disalin manual** ke penyimpanan lembaga setelah setiap ujian; tujuan otomatis di luar server (Drive/S3) bisa ditambahkan kalau lembaga sudah memilih tempatnya.
Pemeriksaan konfigurasi dikumpulkan di `php artisan ikhtibar:check`, dan admin pertama dibuat dengan `php artisan ikhtibar:make-admin`. Seluruh langkah server sudah digladikan secara lokal (paket rilis tanpa dependency dev, `.env` produksi, MySQL): gladi ini menemukan dan memperbaiki satu bug (tanda cron disimpan sebagai objek, padahal cache produksi menolak objek).

### #22 — Subdomain `ujian.simtad.or.id`; folder subdomain = symlink ke `~/ikhtibar/public`
**Status:** Diterima (2026-11-23); pengalihan `simtad.or.id/ujian/…` **diganti oleh #35**
Subdomain sudah dibuat di hPanel akun SIMTAD dengan folder bawaan `~/domains/simtad.or.id/public_html/ujian`. Folder itu juga terjangkau lewat `simtad.or.id/ujian/`, jadi **kode Laravel tidak boleh ditaruh di sana**. Kode aplikasi di `~/ikhtibar` (#21, di luar `public_html`). Rencana awal: folder `public_html/ujian` diganti symlink ke `~/ikhtibar/public`. Pada deploy pertama (2026-11-23) **Hostinger tidak mengikuti symlink itu (404)**, jadi dipakai alternatifnya: folder `public_html/ujian` berisi **salinan `public/`** yang diperbarui `scripts/deploy.sh` (`DEPLOY_PUBLIC_DIR`) di setiap deploy, dengan `index.php` yang menunjuk ke `~/ikhtibar` lewat path absolut. Skrip menolak `DEPLOY_PUBLIC_DIR` yang bukan tepat satu subfolder di dalam `public_html`, supaya file SIMTAD tidak tersentuh.
Akses lewat `simtad.or.id/ujian/…` dialihkan (301) ke `https://ujian.simtad.or.id/…` oleh `public/.htaccess`, supaya cookie dan URL selalu memakai satu alamat. `php artisan ikhtibar:check --http` juga memeriksa alamat kedua itu (`APP_ALT_URLS`): `.env` harus 404/403 dari kedua alamat. SSL subdomain perlu dicek di hPanel.
**PHP:** SIMTAD berjalan di PHP 7.4, dan versi PHP di hPanel berlaku untuk situs utama, jadi tidak diubah. Atas saran support Hostinger, `ujian.simtad.or.id` memakai PHP 8.4 lewat `SetHandler application/x-lsphp84` di `public/.htaccess`, dibungkus `<IfModule LiteSpeed>` supaya di server lain kode PHP tidak terkirim mentah. Batas upload dan memori juga diatur di blok yang sama. CLI, composer, dan cron memakai path lengkap PHP 8.4 (`DEPLOY_PHP`). Catatan: PHP 7.4 untuk SIMTAD sudah tidak mendapat pembaruan keamanan, dan berbagi akun dengan Ikhtibar (SECURITY §10); menaikkannya dijadwalkan terpisah.

### #23 — Layar penuh di semua perangkat yang mendukung, termasuk HP
**Status:** Diterima (2026-11-23), mengganti "layar penuh hanya di desktop" di GUIDE §6
Uji coba di HP Samsung A13 menunjukkan layar penuh tidak pernah diminta di HP, karena kode hanya memintanya di perangkat bermouse. Atas permintaan pengguna, layar penuh kini diminta di semua perangkat yang mendukung (Chrome/Samsung Internet di Android, laptop, iPad); iPhone tidak mendukung layar penuh untuk halaman web, jadi di sana hanya pemicu kunci lain yang berlaku.
- Browser hanya mengizinkan layar penuh dari klik siswa, jadi layar penuh diminta pada klik "Mulai ujian", bukan saat pengawas memulai.
- **Soal hanya tampil selama layar penuh aktif.** Kalau browser menolak, atau siswa baru dibuka kuncinya, tampil layar "Masuk layar penuh" (soal tersembunyi, waktu tetap berjalan). Sebelumnya penolakan diabaikan, sehingga ujian bisa berjalan tanpa layar penuh dan pemicu `fullscreen_exit` tidak pernah aktif.
- Keluar dari layar penuh mengunci ujian di semua perangkat (termasuk tombol Back di Android). False positive tetap bisa diterima karena pengawas ada di ruangan (#2).
- Ditambah dukungan `webkitRequestFullscreen` untuk Safari lama.
Diuji di Chrome (laptop dan emulasi Galaxy): mulai → layar penuh; keluar → terkunci dan dilaporkan; dibuka pengawas → "Kunci sudah dibuka pengawas" → klik → layar penuh lagi; penolakan browser → layar "Masuk layar penuh". Perlu dicoba sekali di HP Android sungguhan.

### #24 — MFA opsional per akun pengajar
**Status:** Diterima (2026-11-23), melonggarkan SECURITY §3 untuk pengajar
Pengguna meminta opsi menonaktifkan MFA karena memasukkan kode setiap login merepotkan; bentuk yang dipilih adalah **opsional per akun**, bukan global.
- Hanya admin, dari menu Akun guru: **Nonaktifkan MFA** (alasan wajib) dan **Wajibkan MFA**. Keduanya tercatat di audit log (`user.mfa_disabled`, `user.mfa_required`); reset MFA kini juga tercatat (`user.mfa_reset`).
- Hanya untuk akun **pengajar**. Akun **admin selalu wajib MFA** (`User::requiresMfa()`), karena admin bisa mengubah semua ujian dan nilai.
- Menonaktifkan MFA juga menghapus autentikator akun itu, supaya kode benar-benar tidak diminta lagi. Pengajar tetap bisa mengaktifkannya sendiri dari Profil.
- Teknis: panel tetap `isRequired: true`; middleware penegaknya diganti `EnsureMfaWhenRequired` yang melewati akun dengan `mfa_required = false`. Rute di luar tata letak panel (pratinjau, lembar jawaban) memakai middleware yang sama.
Risiko yang diterima: kata sandi pengajar tanpa MFA yang bocor cukup untuk membuka soal dan mengubah kunci atau nilai ujian yang ia pegang (SECURITY §2 baris 5). Mitigasi: hanya akun tertentu, beralasan, tercatat, dan ditandai "Tidak wajib" di daftar akun serta di `ikhtibar:check`.

### #25 — Tampilan S-01 (masuk ujian) berilustrasi
**Status:** Diterima (2026-11-25), mengganti tampilan S-01 di canvas
Gambar acuan dari pengguna, lalu pengguna memilih **desain A ("Enam kotak")** dari pratinjau: ilustrasi tinta, pena bulu, dan kitab di kiri; formulir rata kiri tanpa kartu di kanan; kode ditampilkan dalam enam kotak; lalu bintang delapan dan kutipan "Ujian bukan sekadar mengukur…". Di layar ≤ 900px ilustrasi tidak ditampilkan (dan tidak diunduh).
Enam kotak hanya tampilan di atas **satu input asli** (`Alpine.data('codeEntry')`), supaya tempel, pembaca layar, dan papan ketik HP tetap bekerja; tanpa JavaScript yang tampil input biasa. Ilustrasi (`public/images/masuk-ilustrasi.webp`) dipotong dari gambar acuan. Tidak ada style inline (CSP). Layar siswa lain tidak berubah.

### #26 — G-08: detail siswa di panel kanan, tanpa pindah halaman
**Status:** Diterima (2026-11-27)
Atas permintaan pengguna, klik nama siswa di Monitoring/Lobi (G-08) menampilkan detailnya di kolom kanan, di bawah kartu kode ujian: status, progres, sisa waktu, aksi (Buka kunci, +5/+10 menit, Paksa kumpul, Reset sesi), dan log kejadian G-09. Pengawas tetap melihat seluruh daftar, dan panel ikut diperbarui oleh polling 5 detik. Kolom kanan menempel (sticky) saat daftar digulir; di layar sempit panel berada di bawah tabel dan halaman digulir ke sana. Menu ⋯ → Detail membuka panel yang sama; halaman G-09 penuh tetap ada lewat tautan "Buka di halaman penuh". Sesi yang dipilih tersimpan di URL (`?siswa=`) dan selalu dicari lewat ujian itu (cegah IDOR).
Prototype tidak punya frame untuk panel ini, jadi tampilannya memakai komponen G-09 yang ada.
Konsekuensi: setiap klik nama adalah request Livewire, jadi batas G-08 dinaikkan dari 30 ke **60/menit** per user (SECURITY §9); polling sendiri 12/menit. G-09 tetap 30/menit.

### #27 — Build aset menarget browser lama (Chrome 87 / Safari 14)
**Status:** Diterima (2026-11-27)
Seorang siswa melihat halaman ujian dua kolom di HP: kolom soal selebar satu huruf dan navigasi soal menutupinya. Penyebabnya, Vite 8 secara default menulis CSS untuk browser modern (Chrome 111+), sehingga `@media (max-width: 900px)` menjadi `@media (width<=900px)`. Browser sebelum Chrome 104 (termasuk WebView dan Samsung Internet lama) mengabaikan seluruh blok itu dan memakai tata letak laptop.
`vite.config.js` kini menetapkan `build.target`/`build.cssTarget` ke Chrome 87, Edge 88, Firefox 78, Safari 14 (ES2020). CSS ditulis ulang ke `min-width`/`max-width` dan diberi fallback. Konsekuensi: CSS panel guru naik dari ±75 kB menjadi ±85 kB (gzip); CSS halaman siswa praktis tidak berubah.

### #28 — S-01: beri tahu siswa kalau browser tidak menyimpan cookie
**Status:** Diterima (2026-11-27)
Pada ujian 2026-11-27 beberapa siswa memasukkan kode yang benar, lalu kembali ke halaman masuk dengan kode kosong dan tanpa pesan. Data sesi di server menunjukkan browser mereka tidak pernah mengirim balik cookie sesi: setiap request menjadi sesi baru. Laravel 13 tetap menerima formulir itu (CSRF lolos lewat `Sec-Fetch-Site: same-origin`), tetapi ujian yang dicatat di sesi dan pesan errornya hilang di request berikutnya. Penyebab di perangkat (pengaturan cookie, browser turunan Chrome, penghemat data) tidak terlihat dari server.
Karena identitas siswa memang bergantung pada cookie (`device_token`, SECURITY §5), alurnya tidak diubah menjadi tanpa cookie. Yang ditambahkan:
- `POST /masuk` dengan token formulir yang tidak cocok dengan sesi dialihkan ke `/masuk?cek=cookie`. Pesannya dibawa lewat URL karena pesan di sesi tidak akan sampai. Halaman yang dibiarkan terbuka melewati masa sesi juga kena, dan cukup menekan Masuk sekali lagi.
- Halaman masuk juga menampilkan pesan yang sama sejak awal kalau `navigator.cookieEnabled` bernilai false.
- Kejadian ini dicatat di log (`exam.entry_without_session_cookie`, level warning, berisi IP dan user agent; tanpa kode ujian).

### #29 — Halaman ujian: klik kanan, tahan lama, seleksi, dan salin dimatikan
**Status:** Diterima (2026-11-27)
Atas permintaan pengguna. Di HP, tahan lama pada teks soal memunculkan menu Salin/Bagikan/Telusuri dengan Google, dan pada gambar memunculkan Google Lens. Memilihnya memang memindahkan siswa ke aplikasi lain (ujian terkunci), tetapi lebih baik menunya tidak muncul.
Di S-04 (dan Pratinjau G-07 supaya tetap persis), pembungkus komponen diberi kelas `.no-copy` (`user-select: none`, `-webkit-touch-callout: none`, gambar tidak bisa diseret), dan `guardContent()` di `resources/js/exam.js` membatalkan `contextmenu`, `copy`, `cut`, `paste`, `dragstart`, `selectstart`. Kolom isian (alasan "Minta dibuka") dikecualikan. Opsi jawaban berupa tombol, jadi menjawab tidak terganggu.
Tidak bisa dicegah halaman web dan tetap jadi urusan pengawas (SECURITY §2): panel notifikasi Android, Circle to Search/Asisten, screenshot, DevTools di laptop. Saran untuk pengawas: Sematkan aplikasi (App pinning) dan mode Jangan Ganggu di HP siswa.

### #30 — G-08 di HP: daftar "Perlu tindakan" dengan alasan kunci
**Status:** Diterima (2026-11-27)
Atas permintaan pengguna, Monitoring di layar < 768px dioptimalkan untuk pengawas yang memegang HP. Desktop tidak berubah (tabel yang sama di 768px ke atas).
- Tabel diganti daftar khusus HP (`resources/views/filament/exams/partials/monitor-mobile.blade.php`). Di atas: **Perlu tindakan**, satu kartu per siswa terkunci/minta pindah perangkat, berisi jenis kejadian ("keluar karena: keluar layar penuh"), pesan siswa dari S-05 (atau "Siswa belum menulis alasan"), sisa waktu, progres, jumlah kunci, dan tombol **Buka kunci** besar + "+5" (atau Izinkan/Tolak). Di bawah: siswa lain, ketuk untuk panel detail (+10 menit, Paksa kumpul, Reset sesi, log).
- Jenis kejadian dan pesan diambil dari `lock_events` yang belum dibuka (satu query tambahan untuk sesi terkunci saja).
- Kartu statistik di HP dibuat 2×2 mendatar (label kiri, angka kanan), karena empat sejajar terlalu sempit untuk label seperti "Mengerjakan" di HP 360px. Tombol ✕ panel detail di HP menggulir kembali ke daftar.
- Aturan tampil daftar HP ditulis di dalam media query karena aturan tema berada di luar `@layer` dan mengalahkan `md:hidden`.

### #31 — G-02: klik baris ujian mengikuti statusnya
**Status:** Diterima (2026-11-27)
Atas permintaan pengguna. Sebelumnya klik baris di tabel Ujian selalu membuka editor. Kini: **Draf** → editor (1. Info), **Siap/Dibuka** → Lobi/Monitoring (G-08), **Ditutup/Diarsipkan** → Hasil (G-10). Tujuannya sama dengan tombol utama di kolom Aksi. Kalau pengguna tidak berhak atas halaman tujuan (mis. pengawas yang bukan pembuat pada draf), klik jatuh ke editor bila boleh mengedit, atau baris tidak bisa diklik. Logika di `ExamsTable::recordUrl()`.

### #32 — Peran Pengawas Umum (`pengawas`)
**Status:** Diterima (2026-11-29), melonggarkan SECURITY §3 dan §4 untuk peran ini
Atas permintaan pengguna: satu jenis akun guru yang bisa mengawasi semua ujian tanpa harus ditambahkan sebagai pengawas di tiap ujian, dan login tanpa MFA. Dipilih peran ketiga (bukan bendera di akun pengajar) supaya aturan pengajar tidak berubah.
- **Melihat dan mengawasi semua ujian yang bukan draf** (Siap, Dibuka, Ditutup, Diarsipkan): lobi/monitoring, mulai ujian, buka kunci, tambah waktu, paksa kumpul, reset sesi, tutup pintu masuk, **akhiri ujian**, lihat hasil dan ekspor. Soal ujian orang lain hanya dibaca lewat Pratinjau G-07. Teknis: `ExamPolicy::view` (dan `supervise`) + `ExamResource::getEloquentQuery()`.
- **Draf milik orang lain tidak terlihat** (mitigasi yang dipilih pengguna): soal baru bisa dibuka Pengawas Umum setelah pembuatnya membuka lobi, yaitu di hari ujian. Ini membatasi kebocoran soal jauh sebelum ujian kalau kata sandi akun ini bocor.
- **Mengedit hanya ujian buatannya sendiri** (`ExamPolicy::update` tidak berubah): bisa membuat ujian dan soalnya (G-04–G-06), membuka lobi, merilis hasil, Perbaiki nilai/kunci, seperti pengajar. Buka lobi, Kembalikan ke Draf, Buka ulang, Rilis, dan Perbaiki nilai/kunci ujian orang lain tetap tertutup. Admin bisa menjadikannya pengampu ujian.
- **Tidak mengelola kelas dan siswa** (G-03 tersembunyi; `CohortPolicy`, `StudentPolicy`). Kelas peserta tetap bisa dipilih saat membuat ujian.
- **MFA:** bawaannya tidak diwajibkan. Saat admin membuat akun Pengawas Umum atau mengganti peran akun menjadi Pengawas Umum, `mfa_required` = false, autentikator dihapus, dan tercatat `user.mfa_disabled`. Admin bisa memakai "Wajibkan MFA" / "Nonaktifkan MFA" seperti pada pengajar (#24). Mengganti peran mengembalikan kewajiban MFA ke bawaan peran baru (pengajar/admin: wajib). Pembuatan akun (`user.created`) dan pergantian peran (`user.role_changed`) kini tercatat di audit log (SECURITY §7).
- Gambar soal kini juga tampil untuk akun yang MFA-nya tidak diwajibkan (sebelumnya selalu butuh MFA, sehingga gambar tidak tampil untuk pengajar #24).
Risiko yang diterima: kata sandi Pengawas Umum yang bocor cukup untuk membaca soal semua ujian yang lobinya sedang dibuka dan mengakhiri ujian apa pun yang sedang berjalan. Mitigasi: draf tidak terlihat, akun dibuat hanya oleh admin dan ditandai "Tidak wajib" di daftar akun serta di `ikhtibar:check`, semua aksi pengawasan tercatat di `lock_events`/audit log.

### #33 — S-01: tautan "Masuk sebagai guru"
**Status:** Diterima (2026-11-29), tambahan pada tampilan S-01 (#25)
Atas permintaan pengguna. Di bawah tombol Masuk ada baris "Guru atau pengawas? **Masuk sebagai guru**" yang menuju `/guru`: guru yang belum login diarahkan ke halaman login panel, yang sudah login langsung ke panel. Sebelumnya guru harus mengetik `/guru` sendiri.
Canvas S-01 tidak punya elemen ini, jadi tampilannya memakai gaya tautan halaman siswa (warna sage, tebal), rata kiri seperti formulirnya, dengan area sentuh minimal 44px. Tidak ada data baru yang terbuka di halaman siswa.

### #34 — Folder subdomain `public_html/ikhtibar-web`, bukan `public_html/ujian`
**Status:** **Diganti oleh #35** (2026-12-01), tidak pernah diterapkan di server
Menu SIMTAD "Ujian Tahfidz" (`simtad.or.id/ujian/ziyadah`) dan "Ujian Kenaikan Jilid/Juz" (`/ujian/kenaikanjilid`) terlempar ke `ujian.simtad.or.id/ziyadah` dan berakhir 404. Penyebabnya, folder bawaan subdomain `public_html/ujian` bernama sama dengan awalan URL modul ujian SIMTAD:
- `.htaccess` SIMTAD hanya meneruskan request ke aplikasinya kalau folder dengan nama itu tidak ada, jadi semua `/ujian/...` masuk ke folder Ikhtibar;
- di sana aturan pengalihan dari #22 (`simtad.or.id/...` → `ujian.simtad.or.id/...`, 301) melempar pengunjung ke Ikhtibar.
Waktu #22 diputuskan, `simtad.or.id/ujian/` dianggap hanya jalan pintas ke folder subdomain; awalan URL SIMTAD tidak diperiksa.
Perbaikan: subdomain dibuat ulang dengan custom folder `public_html/ikhtibar-web` (nama yang tidak dipakai SIMTAD), `DEPLOY_PUBLIC_DIR` dan `APP_ALT_URLS` ikut diganti, lalu folder lama dipindah ke luar `public_html`. Alamat Ikhtibar tetap `ujian.simtad.or.id`. `.htaccess` utama SIMTAD tidak diubah, supaya aplikasi yang sedang dipakai tidak ikut berisiko. Aturan pengalihan tetap dipakai untuk `simtad.or.id/ikhtibar-web/`. Langkahnya di `docs/DEPLOY.md` §F.
Folder subdomain di luar `public_html` (saran awal) tidak dipilih: custom folder subdomain Hostinger berada di dalam `public_html` **(cek)**, dan symlink ke luar tidak diikuti (#22).
Konsekuensi: pengalihan lama berstatus 301, jadi browser yang pernah membukanya bisa menyimpan pengalihan itu sampai cache dibersihkan.

### #35 — Request `simtad.or.id/ujian/…` dikembalikan ke SIMTAD lewat `.htaccess`; folder subdomain tetap `public_html/ujian`
**Status:** Diterima (2026-12-01), mengganti #34 dan pengalihan di #22
Rencana #34 (subdomain dibuat ulang dengan folder lain) dibatalkan sebelum dijalankan. hPanel tidak bisa mengganti folder subdomain; satu-satunya cara adalah menghapus subdomain, dan dialog hapusnya menyatakan DNS, akun email, dan **database terkait** ikut terhapus permanen. Di bawah website itu tercatat database Ikhtibar dan database SIMTAD (`…_siata`), jadi risikonya tidak sepadan.
Gantinya, folder tetap `public_html/ujian`, dan aturan di `public/.htaccess` untuk host `simtad.or.id` diubah dari pengalihan 301 ke `ujian.simtad.or.id` menjadi penerusan internal ke front controller SIMTAD: `RewriteRule ^(.*)$ /index.php/ujian/$1 [L]`. SIMTAD (CodeIgniter 3, `.htaccess` SIMTAD sendiri memakai `index.php/$1`) membaca URL aslinya, sehingga `/ujian/ziyadah` dan `/ujian/kenaikanjilid` kembali ke modul ujian SIMTAD dan dijalankan dengan PHP 7.4 milik SIMTAD. Sudah diuji di server: kedua menu dijawab SIMTAD (`X-Powered-By: PHP/7.4.33`, 307 ke `/auth/logout` tanpa login, sama seperti `/kbm/ziyadah`), dan `ujian.simtad.or.id` tidak berubah. `.htaccess` utama SIMTAD tidak disentuh.
Efek samping yang menguntungkan: file Ikhtibar di folder itu (`build/`, `index.php`) tidak lagi terbuka lewat `simtad.or.id/ujian/`.
`ikhtibar:check --http` kini memastikan `APP_ALT_URLS` (`https://simtad.or.id/ujian`) **tidak** dilayani Ikhtibar: tidak dialihkan ke `APP_URL`, tanpa cookie Laravel, dan `.env` tidak terbuka.
Konsekuensi: aturan ini mengikat Ikhtibar pada nama folder `ujian` dan pada cara SIMTAD dipanggil (`index.php/…`). Kalau SIMTAD pindah framework atau folder subdomain berubah, aturannya perlu disesuaikan. Pengalihan lama berstatus 301, jadi CDN Hostinger dan browser yang pernah membukanya bisa menyimpannya sampai cache dibersihkan (hPanel → CDN → Flush cache).

### #36 — Pengunjung menu ujian SIMTAD yang tersesat ke `ujian.simtad.or.id` dikembalikan ke SIMTAD
**Status:** Diterima (2026-12-01), tambahan pada #35
Setelah #35 terpasang, server sudah benar, tetapi menu "Ujian Tahfidz" di browser pengguna masih menuju `ujian.simtad.or.id/ziyadah`. Pengalihan lama (#22) berstatus 301, dan browser menyimpannya tanpa batas waktu, sehingga tidak bertanya ke server lagi. Ini mengenai setiap pengguna SIMTAD yang membuka menu itu selama masalah berlangsung, dan membersihkan cache satu per satu merepotkan.
`public/.htaccess` kini menangkap `/ziyadah…` dan `/kenaikanjilid…` di host `ujian.simtad.or.id`, lalu mengalihkan dengan **302** ke `https://simtad.or.id/index.php/ujian/…`. Alamat `index.php/ujian/…` berbeda dari alamat yang tersimpan di browser, jadi tidak berputar, dan SIMTAD (CodeIgniter) menjawabnya sama seperti `/ujian/…`. Dipakai 302 supaya tidak ikut tersimpan permanen. Hanya dua awalan menu SIMTAD itu yang ditangkap; Ikhtibar tidak punya rute dengan nama tersebut, dan path lain tetap 404 dari Ikhtibar. Sudah diuji di server.
Konsekuensi: di bilah alamat pengguna yang terdampak tampil `…/index.php/ujian/ziyadah`. Kalau SIMTAD menambah menu `/ujian/…` lain, awalannya perlu ditambahkan ke aturan ini. Aturan ini boleh dihapus setelah cache browser pengguna diperkirakan sudah berganti (misalnya setelah satu semester).

### #37 — Siswa bisa kembali ke S-06 untuk melihat skor yang dirilis
**Status:** Diterima (2026-12-01)
Pengguna melaporkan skor tidak tampil ke siswa. Logika di server sudah benar (skor tampil kalau setelan "Skor saja", hasil sudah dirilis, dan sesi sudah dikumpulkan), tetapi siswa tidak pernah sampai ke halaman itu: S-06 tidak memuat ulang sendiri, sedangkan hasil baru bisa dirilis setelah ujian ditutup, dan saat itu kode ujian sudah ditolak. Alamat `/ujian/{sesi}` tidak diketahui siswa.
- **Kode ujian mengembalikan perangkat ke sesinya** walau pintu masuk ditutup atau ujian sudah Ditutup/Diarsipkan (`ExamLifecycle::findByAccessTokenForReturn`), asalkan perangkat memegang cookie `device_token` yang cocok dengan sesi di ujian itu. Tanpa cookie yang cocok, kode tetap ditolak dengan pesan generik yang sama; ujian draf tidak pernah. Ini juga memperbaiki siswa yang tabnya tertutup setelah pengawas menutup pintu masuk.
- **S-06 memuat ulang sendiri setiap 30 detik** (`<meta http-equiv="refresh">`, tanpa JavaScript sehingga CSP tidak berubah) selama setelan "Skor saja" dan hasil belum dirilis. Berhenti begitu skor tampil.
- Kalau setelan "Tidak ditampilkan", S-06 menulis "Tidak ditampilkan di aplikasi untuk ujian ini", bukan "Dibagikan pengawas setelah ujian ditutup" yang menjanjikan sesuatu yang tidak akan terjadi.
Batas yang tersisa: cookie perangkat berlaku 12 jam (SECURITY §5), jadi hasil yang dirilis lebih dari 12 jam setelah siswa masuk tidak bisa dilihat siswa di aplikasi.

### #38 — Font Amiri dimuat lewat `400.css`, bukan `arabic-400.css`
**Status:** Diterima (2026-12-02)
Pengguna melaporkan teks Arab berkurung tampil `)لاَ يَنْظُرُ اللهُ)`: kurung buka tampil sebagai kurung tutup, di editor guru maupun halaman ujian siswa. Teks soal di DB benar.
Penyebabnya, `@fontsource/amiri/arabic-400.css` tidak memiliki `unicode-range`, sehingga file subset Arab dipakai untuk semua karakter. Subset itu memuat `(` tetapi tidak memuat `)`, `[ ]`, `{ }`, sehingga di baris RTL `(` dan `)` dibentuk menjadi glyph yang sama (diperiksa dengan fontTools/HarfBuzz dan Chrome).
Perbaikan: `exam.css` dan tema guru mengimpor `@fontsource/amiri/400.css` dari paket yang sama, yang membagi Amiri ke subset Arab, Latin, dan Latin-ext dengan `unicode-range`. Kurung diambil dari subset Latin, yang punya kedua kurung dan dicerminkan dengan benar. Subset Latin (±20 kB) hanya diunduh kalau halaman memuat karakter Latin di teks Arab. Usulan alternatif (font kurung terpisah lewat `local()`) tidak dipakai karena bergantung pada font yang terpasang di HP siswa. Test di `PrototypeAlignmentTest` mencegah impor lama kembali.

### #39 — Lobi tanpa siswa tidak menghalangi deploy
**Status:** Diterima (2026-12-02), melonggarkan pemeriksaan deploy di #21
Atas keputusan pengguna. Ujian sering dibuka lobinya jauh sebelum dimulai, dan pemeriksaan lama menolak deploy selama ada ujian berstatus Siap. `ikhtibar:check --before-deploy` kini hanya menolak kalau ada ujian **Dibuka**, atau ujian **Siap yang sudah punya sesi siswa** (siswa menunggu di lobi). Lobi kosong ditampilkan sebagai baris "Lobi kosong (boleh deploy)".
Risiko yang diterima: siswa yang sedang mengetik kode atau memilih nama tepat saat deploy melihat halaman pemeliharaan sebentar (±1 menit) dan perlu mencoba lagi; belum ada sesi yang terputus.

### #40 — "Buka ulang ujian" kembali ke lobi dengan kode baru dan durasi penuh
**Status:** Diterima (2026-12-07)
Pengguna melaporkan siswa yang belum sempat ujian tidak mendapat waktu setelah ujian dibuka ulang. Sebelumnya "Buka ulang ujian" (G-10) langsung mengembalikan ujian ke Dibuka dengan waktu mulai semula, jadi siswa yang masuk belakangan mendapat sisa waktu dari putaran pertama, biasanya nol.
Kini buka ulang:
- mengembalikan ujian ke **Siap (lobi)** dengan **kode ujian baru** (kode lama tidak berlaku lagi), pintu masuk terbuka, dan rilis hasil dibatalkan;
- waktu mulai dihitung ulang saat pengawas menekan **Mulai ujian**, sehingga semua siswa di lobi mendapat **durasi penuh** (rumus #11 tidak berubah, hanya `exams.started_at` yang baru);
- sesi yang sudah dikumpulkan tetap beserta nilainya; perangkat mereka yang memasukkan kode baru kembali ke S-06 (#37);
- soal **tetap terkunci** walau status Siap: `Exam::questionsEditable()` mensyaratkan `started_at` kosong, dan `started_at` putaran sebelumnya baru diganti saat mulai lagi. "Kembalikan ke Draf" dan "Edit soal" disembunyikan di lobi ini;
- audit log `exam.reopened` mencatat alasan, waktu mulai sebelumnya, jumlah sesi selesai, dan bahwa kode dibuat ulang.
Ini juga dipakai untuk **ujian susulan** (siswa yang tidak hadir). Waktu mulai putaran pertama tetap terlihat di audit log dan di `exam_sessions.started_at` tiap siswa.

### #41 — Remedial di ujian yang sama, soal sama, nilai akhir maksimal 60
**Status:** Diterima (2026-12-07)
Keputusan pengguna: remedial memakai **ujian yang sama dengan soal yang sama**, dan nilai akhirnya adalah **nilai remedial dengan batas 60, tetapi kalau nilai remedial lebih rendah dari ujian pertama, yang dipakai nilai ujian pertama**: `nilai akhir = max(pertama, min(remedial, 60))`. Pilihan lain yang ditimbang: remedial sebagai ujian terpisah lewat Duplikat (soal bisa diganti), dan nilai tertinggi tanpa batas.
- **Skema:** `exam_sessions.attempt` (1 = ujian pertama termasuk susulan, 2 = remedial) dan `exam_sessions.remedial_allowed_at` di sesi pertama; unik `(exam_id, student_id, attempt)`. Keduanya tidak fillable. Nilai pertama tidak pernah ditimpa.
- **Alur:** di G-10, "Buka ulang ujian" (#40) kini punya daftar "Izinkan remedial" berisi siswa yang sudah mengumpulkan dan belum pernah remedial; siswa dengan nilai di bawah 60 tercentang otomatis. Ujian kembali ke lobi dengan kode baru. Siswa yang diizinkan memasukkan kode, memilih namanya (bertanda "remedial" di S-02), dan mendapat sesi remedial; perangkat yang masih memegang sesi pertamanya dibawa ke daftar nama, bukan ke S-06. Siswa lain yang sudah mengumpulkan tetap tidak bisa memilih namanya. Remedial hanya sekali per siswa.
- **Nilai:** `ScoringService::finalScore()`. Rekap G-10 menampilkan nilai akhir dengan baris kecil "pertama · remedial"; Excel lembar Rekap menambah kolom "Nilai ujian pertama" dan "Nilai remedial" di ujung (kolom GUIDE §9 tidak berubah), dan lembar Jawaban menambah kolom "Ujian"; rekap per periode dan S-06 memakai nilai akhir. "Jawaban per siswa", "Perbaiki nilai", dan lembar jawaban cetak memilih per sesi, jadi sesi remedial bisa diperiksa dan diperbaiki terpisah. "Perbaiki kunci" menilai ulang kedua sesi.
- **Analisis butir** hanya memakai ujian pertama, karena peserta remedial sudah pernah melihat soalnya.
- G-08 menampilkan sesi remedial sebagai sesi siswa itu, dengan label "· remedial".
Prototype tidak punya frame remedial; tampilannya memakai komponen G-10 yang ada (modal Filament dengan tema, pil, teks `ik-muted`).
Batas 60 ditulis sebagai konstanta `ScoringService::REMEDIAL_MAX_SCORE`; kalau lembaga mengubahnya, nilai akhir lama ikut berubah karena dihitung saat ditampilkan.

### #42 — "Cetak analisis" di tab Analisis butir lewat cetak browser
**Status:** Diterima (2026-12-29)
Atas permintaan pengguna. Tombol "Cetak analisis" di kartu Ringkasan (G-10, tab Analisis butir) membuka halaman siap cetak di tab baru, dengan cara yang sama seperti lembar jawaban (#13), tanpa pustaka PDF. Isinya sama dengan tab (dari `ItemAnalysis`), tetapi teks soal ditulis utuh, dan kunci serta pengecoh yang jarang dipilih ditandai dengan tulisan supaya terbaca di cetakan hitam-putih.
Aksesnya mengikuti halaman Hasil (`ExamPolicy::view`, MFA panel), dan setiap kali halaman dibuka tercatat di audit log (`exam.results_exported`, format `print_analysis`).
Prototype tidak punya frame untuk ini; tampilannya memakai gaya lembar jawaban.

---

## Pertanyaan terbuka

- [ ] Format impor SIATA: bisa impor Excel atau tidak?
- [ ] Konfirmasi #7 (waktu berjalan saat terkunci).
- [ ] Nilai boleh langsung terlihat oleh mahasiswa setelah submit? (default: tidak)
- [x] Subdomain tujuan deploy → `ujian.simtad.or.id` (#22).
- [x] Penyedia LLM untuk impor PDF: DeepSeek (#19).
- [ ] Masa simpan data (jawaban, log) — keputusan lembaga.
- [ ] Kontak pelaporan celah keamanan (`docs/SECURITY.md` §18).
- [ ] Perangkat mahasiswa: HP, laptop, atau campuran?
- [x] Ada soal esai di ujian-ujian awal? Belum dibutuhkan; esai ditunda (#20).
- [ ] "Peserta uji coba" di G-10: siapa yang dihitung sebagai peserta uji coba (mis. akun pengajar)?
- [ ] Setelan "Tampilan" di G-06: perlu mode selain satu soal per layar?
