/*
 * Editor "Teks soal" (G-05): toolbar B · I · U. Teks Arab punya kolom sendiri di atasnya.
 * Panel guru memakai Alpine bawaan Livewire. Hasil HTML selalu disanitasi di server
 * (App\Support\QuestionHtml) saat disimpan; editor ini hanya alat bantu menulis.
 */
document.addEventListener('alpine:init', () => {
    /*
     * Hitung mundur "Sisa waktu" (G-08, G-09). Halaman mengambil data dari server tiap 5 detik
     * (GUIDE §4); di antaranya angka dihitung mundur per detik di browser. Berangkat dari sisa
     * detik yang dihitung server (bukan jam perangkat guru), jadi selisih jam tidak berpengaruh.
     * Elemen diberi wire:key berisi nilai server, sehingga setiap polling memulai ulang dari
     * angka server terbaru (mis. setelah tambah waktu).
     */
    window.Alpine.data('ikCountdown', (seconds) => ({
        left: seconds,
        end: 0,
        timer: null,
        init() {
            this.end = Date.now() + seconds * 1000;
            this.timer = setInterval(() => {
                this.left = Math.max(0, Math.round((this.end - Date.now()) / 1000));
                if (this.left === 0) clearInterval(this.timer);
            }, 1000);
        },
        destroy() {
            clearInterval(this.timer);
        },
        get text() {
            const m = Math.floor(this.left / 60);
            const s = this.left % 60;
            return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
        },
    }));

    window.Alpine.data('ikRichEditor', (key, readOnly) => ({
        key,
        readOnly,
        savedRange: null,
        timer: null,
        lastSent: null,

        init() {
            const area = this.$refs.area;
            area.innerHTML = this.$wire.get(`questions.${key}.body`) ?? '';
            if (readOnly) return;
            this.ensureParagraph();

            area.addEventListener('focus', () => {
                // <p> untuk baris baru dan <b>/<i>/<u> (bukan <span style>) untuk format.
                document.execCommand('defaultParagraphSeparator', false, 'p');
                document.execCommand('styleWithCSS', false, false);
                this.ensureParagraph();
            });
            area.addEventListener('input', () => this.sync());
            // Klik tombol (mis. "Lanjut ke Setelan") membuat editor kehilangan fokus: kirim isi
            // sekarang juga, supaya ketikan 500 ms terakhir ikut tersimpan.
            area.addEventListener('blur', () => this.syncNow());
            // Tempel dari Word: ambil teks saja (Arab & harakat tetap), buang format Word.
            area.addEventListener('paste', (e) => {
                e.preventDefault();
                const text = (e.clipboardData || window.clipboardData).getData('text/plain');
                document.execCommand('insertText', false, text);
            });
            document.addEventListener('selectionchange', () => {
                const sel = window.getSelection();
                if (sel.rangeCount && area.contains(sel.anchorNode)) this.savedRange = sel.getRangeAt(0).cloneRange();
            });
        },

        /** Teks selalu berada di dalam paragraf, supaya Enter membuat baris (<p>) baru. */
        ensureParagraph() {
            const area = this.$refs.area;
            if (area.innerHTML.trim() === '' || area.innerHTML.trim() === '<br>') {
                area.innerHTML = '<p><br></p>';
                return;
            }
            [...area.childNodes].forEach((node) => {
                if (node.nodeType === 3 && node.textContent.trim() !== '' || (node.nodeType === 1 && !['P', 'DIV'].includes(node.tagName))) {
                    const p = document.createElement('p');
                    area.replaceChild(p, node);
                    p.appendChild(node);
                }
            });
        },

        sync() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.syncNow(), 500);
        },

        syncNow() {
            clearTimeout(this.timer);
            const html = this.$refs.area.innerHTML;
            if (html !== this.lastSent) {
                this.lastSent = html;
                this.$wire.set(`questions.${this.key}.body`, html);
            }
        },

        restore() {
            this.$refs.area.focus();
            if (this.savedRange) {
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(this.savedRange);
            }
        },

        exec(command) {
            this.restore();
            document.execCommand(command);
            this.sync();
        },
    }));
});
