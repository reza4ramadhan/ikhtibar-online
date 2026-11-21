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

---

## Pertanyaan terbuka

- [ ] Format impor SIATA: bisa impor Excel atau tidak?
- [ ] Konfirmasi #7 (waktu berjalan saat terkunci).
- [ ] Nilai boleh langsung terlihat oleh mahasiswa setelah submit? (default: tidak)
- [ ] Subdomain tujuan deploy.
- [ ] Penyedia LLM untuk impor PDF.
- [ ] Masa simpan data (jawaban, log) — keputusan lembaga.
- [ ] Kontak pelaporan celah keamanan (`docs/SECURITY.md` §18).
- [ ] Perangkat mahasiswa: HP, laptop, atau campuran?
- [ ] Ada soal esai di ujian-ujian awal?
- [ ] "Peserta uji coba" di G-10: siapa yang dihitung sebagai peserta uji coba (mis. akun pengajar)?
- [ ] Setelan "Tampilan" di G-06: perlu mode selain satu soal per layar?
