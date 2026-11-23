<?php

namespace App\Exports;

use App\Exports\Sheets\ExamRecapSheet;

/**
 * Ekspor untuk impor ke SIATA (GUIDE §9). FORMAT SIATA BELUM DIKONFIRMASI (DECISIONS,
 * pertanyaan terbuka): kelas ini sengaja terpisah dan untuk sementara sama dengan lembar
 * Rekap. Ubah kolom di sini setelah format resmi diketahui; jangan menebak.
 * Belum dipakai di antarmuka.
 */
class SiataExport extends ExamRecapSheet {}
