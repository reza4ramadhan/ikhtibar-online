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

### #10 — Subdomain deploy: `ujian.simtad.or.id`
**Status:** Diterima (2026-11-23)
Subdomain sudah dibuat di hPanel akun SIMTAD dengan folder bawaan `~/domains/simtad.or.id/public_html/ujian`. Folder itu juga terjangkau lewat `simtad.or.id/ujian/`, jadi **kode Laravel tidak boleh ditaruh di sana**. Kode aplikasi diletakkan di luar `public_html` (usulan: `~/domains/simtad.or.id/ikhtibar/`); folder `public_html/ujian` hanya berisi isi `public/` (path di `index.php` disesuaikan) atau diganti symlink ke `ikhtibar/public`. Uji setelah deploy: `https://ujian.simtad.or.id/.env` dan `https://simtad.or.id/ujian/.env` harus 404/403. SSL subdomain perlu dicek di hPanel.

---

## Pertanyaan terbuka

- [ ] Format impor SIATA: bisa impor Excel atau tidak?
- [ ] Konfirmasi #7 (waktu berjalan saat terkunci).
- [ ] Nilai boleh langsung terlihat oleh mahasiswa setelah submit? (default: tidak)
- [x] Subdomain tujuan deploy → `ujian.simtad.or.id` (#10).
- [ ] Penyedia LLM untuk impor PDF.
- [ ] Masa simpan data (jawaban, log) — keputusan lembaga.
- [ ] Kontak pelaporan celah keamanan (`docs/SECURITY.md` §18).
- [ ] Perangkat mahasiswa: HP, laptop, atau campuran?
- [ ] Ada soal esai di ujian-ujian awal?
