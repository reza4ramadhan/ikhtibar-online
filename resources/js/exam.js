/*
 * Halaman siswa: Alpine build CSP (DECISIONS #5) — tanpa eval, semua logika di Alpine.data().
 *
 * Prinsip (docs/GUIDE.md §4, §5, §7):
 * - Server sumber kebenaran untuk status dan waktu; browser hanya menampilkan.
 * - Jawaban ditulis ke localStorage dulu, lalu dikirim ke server (debounce, antre, backoff).
 * - Satu request simpan berjalan pada satu waktu, supaya urutan kiriman terjaga.
 */
import Alpine from '@alpinejs/csp';

const LOBBY_POLL_MS = 5000;
const LOCKED_POLL_MS = 3000;
const HEARTBEAT_MS = 25000;
const SAVE_DEBOUNCE_MS = 800;
const MAX_BACKOFF_MS = 30000;
const CRITICAL_SECONDS = 5 * 60;

// ---- layar penuh (GUIDE §6, DECISIONS #23) -------------------------------------
// Semua perangkat yang mendukung (laptop, Android, iPad). iPhone tidak mendukung layar penuh
// untuk halaman web; di sana hanya pemicu kunci lain yang berlaku.
function fullscreenSupported() {
    const el = document.documentElement;
    return !!(document.fullscreenEnabled || document.webkitFullscreenEnabled)
        && !!(el.requestFullscreen || el.webkitRequestFullscreen);
}

function fullscreenElement() {
    return document.fullscreenElement || document.webkitFullscreenElement || null;
}

/** Harus dipanggil langsung dari klik siswa (aturan browser). Hasilnya selalu Promise. */
function requestFullscreen() {
    const el = document.documentElement;
    try {
        const result = el.requestFullscreen
            ? el.requestFullscreen({ navigationUI: 'hide' })
            : el.webkitRequestFullscreen();
        return Promise.resolve(result);
    } catch (e) {
        return Promise.reject(e);
    }
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

async function request(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(options.body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() } : {}),
            ...(options.headers ?? {}),
        },
    });
    let data = null;
    try {
        data = await response.json();
    } catch {
        data = null;
    }
    return { status: response.status, ok: response.ok, data };
}

function readStore(key) {
    try {
        return JSON.parse(localStorage.getItem(key) ?? '{}') ?? {};
    } catch {
        return {};
    }
}

function writeStore(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Penyimpanan penuh/diblokir: jawaban tetap dikirim ke server.
    }
}

/**
 * Klik kanan, tahan lama (menu Salin/Telusuri/Google Lens), seleksi, salin/potong/tempel, dan seret
 * dimatikan di halaman ujian (DECISIONS #29). Kolom isian (alasan "Minta dibuka") dikecualikan.
 * Pelengkap CSS .no-copy; fitur sistem (Circle to Search, screenshot) tetap di luar jangkauan halaman web.
 */
const isEditable = (target) => target instanceof Element && !!target.closest('input, textarea, [contenteditable="true"]');
function guardContent(root) {
    ['contextmenu', 'copy', 'cut', 'paste', 'dragstart', 'selectstart'].forEach((name) => {
        root.addEventListener(name, (event) => {
            if (!isEditable(event.target)) event.preventDefault();
        });
    });
}

Alpine.data('pickName', () => ({
    query: '',
    selected: '',

    init() {
        const checked = this.$el.querySelector('input[type="radio"]:checked');
        if (checked) this.selected = checked.dataset.label;
    },

    matches(label) {
        const q = this.query.trim().toLowerCase();
        return q === '' || (label ?? '').toLowerCase().includes(q);
    },

    select(label) {
        this.selected = label;
    },
}));

Alpine.data('examApp', () => ({
    config: {},
    view: 'lobby', // lobby | loading | working | locked
    started: false,
    // Halaman dibuka saat ujian sudah berjalan (muat ulang/terkunci): muat soal tanpa menunggu tombol Mulai.
    resume: false,

    items: [],
    labels: [],
    pos: 0,
    // { [questionId]: { o: optionId|null, f: bool, t: ms, dirty: bool } }
    answers: {},
    // soal yang sudah ditinggalkan saat "Tutup soal yang sudah dijawab" aktif
    closed: {},

    deadlineMs: null,
    clockOffsetMs: 0,
    nowMs: Date.now(),

    saving: false,
    saveFailed: false,
    backoffMs: 2000,
    saveTimer: null,
    retryTimer: null,
    pollTimer: null,

    confirming: false,
    submitting: false,
    submitError: '',

    // Fase 2: kunci layar (GUIDE §6) dan S-05
    lockNote: '',
    lockNoteSent: false,
    lockNoteError: '',
    sendingNote: false,
    resumeNeeded: false,
    blurTimer: null,
    wasFullscreen: false,
    inFullscreen: false,
    fullscreenAvailable: false,

    init() {
        this.config = JSON.parse(this.$el.dataset.config);
        const stored = readStore(this.config.storageKey);
        this.answers = stored.answers ?? {};
        this.closed = stored.closed ?? {};
        this.pos = stored.pos ?? 0;
        this.syncClock(this.config.deadlineAt, this.config.serverNow);
        this.resume = this.config.status !== 'waiting';

        setInterval(() => {
            this.nowMs = Date.now();
            if (this.view === 'working' && this.remainingSeconds === 0) this.checkStatus();
        }, 1000);
        setInterval(() => {
            if (this.view === 'working') this.flush(true);
        }, HEARTBEAT_MS);
        window.addEventListener('online', () => this.flush());

        this.$watch('pos', () => this.paintBody());
        this.$watch('items', () => this.paintBody());
        this.lockNoteSent = !!this.config.lockNoteSent;
        this.fullscreenAvailable = fullscreenSupported();
        this.inFullscreen = !!fullscreenElement();
        this.armLockTriggers();
        guardContent(this.$el);
        this.applyStatus(this.config.status);
    },

    // ---- kunci layar (GUIDE §6) ---------------------------------------------------

    /**
     * Soal hanya tampil dalam layar penuh (perangkat yang mendukung, kunci aktif). Kalau belum,
     * tampil layar "Masuk layar penuh": browser hanya mengizinkan layar penuh dari klik siswa.
     */
    get fullscreenGate() {
        return this.view === 'working' && this.config.lockEnabled && this.fullscreenAvailable && !this.inFullscreen;
    },

    enterFullscreen() {
        this.resumeNeeded = false;
        requestFullscreen().catch(() => {
            // Ditolak browser: layar "Masuk layar penuh" tetap tampil, siswa bisa mencoba lagi.
        });
    },

    armLockTriggers() {
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') this.triggerLock('tab_hidden');
        });
        // Debounce ±500 ms untuk mengurangi false positive (mis. notifikasi sesaat).
        window.addEventListener('blur', () => {
            clearTimeout(this.blurTimer);
            this.blurTimer = setTimeout(() => {
                if (!document.hasFocus()) this.triggerLock('window_blur');
            }, 500);
        });
        window.addEventListener('focus', () => clearTimeout(this.blurTimer));
        const onFullscreenChange = () => {
            this.inFullscreen = !!fullscreenElement();
            if (this.inFullscreen) {
                this.wasFullscreen = true;
            } else if (this.wasFullscreen) {
                // Termasuk tombol Back di Android dan Esc di laptop.
                this.wasFullscreen = false;
                this.triggerLock('fullscreen_exit');
            }
        };
        document.addEventListener('fullscreenchange', onFullscreenChange);
        document.addEventListener('webkitfullscreenchange', onFullscreenChange);
        window.addEventListener('pagehide', () => this.triggerLock('page_hide', true));
    },

    triggerLock(reason, beacon = false) {
        if (!this.config.lockEnabled || this.view !== 'working' || this.submitting) return;

        // Kunci langsung aktif di browser: soal disembunyikan sebelum server menjawab.
        this.view = 'locked';
        this.confirming = false;
        this.lockNoteSent = false;
        this.lockNote = '';
        this.lockNoteError = '';

        const clientTime = new Date().toISOString();
        if (beacon && navigator.sendBeacon) {
            const form = new FormData();
            form.append('_token', csrfToken());
            form.append('reason', reason);
            form.append('client_time', clientTime);
            navigator.sendBeacon(this.config.urls.lock, form);
        } else {
            request(this.config.urls.lock, {
                method: 'POST',
                keepalive: true,
                body: JSON.stringify({ reason, client_time: clientTime }),
            })
                .then((res) => {
                    // Kunci dinonaktifkan untuk ujian ini / sesi sudah selesai: ikuti server.
                    if (res.ok && res.data?.status && res.data.status !== 'locked') this.applyStatus(res.data.status);
                })
                .catch(() => {});
        }
        clearTimeout(this.pollTimer);
        this.pollTimer = setTimeout(() => this.checkStatus(), LOCKED_POLL_MS);
    },

    get noteTooShort() {
        return this.lockNote.trim().length < 5;
    },

    async sendNote() {
        if (this.noteTooShort || this.sendingNote) {
            this.lockNoteError = 'Alasan minimal 5 karakter.';
            return;
        }
        this.sendingNote = true;
        this.lockNoteError = '';
        try {
            const res = await request(this.config.urls.note, { method: 'POST', body: JSON.stringify({ note: this.lockNote.trim() }) });
            if (res.ok) {
                this.lockNoteSent = true;
            } else if (res.status === 409 && res.data?.status) {
                this.applyStatus(res.data.status);
            } else {
                this.lockNoteError = res.data?.message ?? 'Gagal mengirim. Coba lagi.';
            }
        } catch {
            this.lockNoteError = 'Koneksi terputus. Coba lagi.';
        } finally {
            this.sendingNote = false;
        }
    },

    /** Setelah dibuka pengawas: masuk layar penuh lagi lewat klik (aturan browser). */
    continueAfterUnlock() {
        this.enterFullscreen();
    },

    // ---- status dari server ----------------------------------------------------

    applyStatus(status) {
        clearTimeout(this.pollTimer);

        if (status === 'submitted' || status === 'expired') {
            window.location.reload();
            return;
        }
        if (status === 'locked') {
            this.view = 'locked';
            this.pollTimer = setTimeout(() => this.checkStatus(), LOCKED_POLL_MS);
            return;
        }
        if (status === 'waiting') {
            this.view = 'lobby';
            this.started = false;
            this.pollTimer = setTimeout(() => this.checkStatus(), LOBBY_POLL_MS);
            return;
        }
        // active
        this.started = true;
        // Baru dibuka dari terkunci (juga setelah reload): judul layar penuh menyebut kunci dibuka.
        if (this.view === 'locked' && this.config.lockEnabled) this.resumeNeeded = true;
        if (this.items.length > 0) {
            this.view = 'working';
            this.paintBody();
            this.flush();
        } else if (this.resume || this.view !== 'lobby') {
            // Belum ada soal di memori (muat ulang, atau terkunci sebelum soal termuat): muat sekarang.
            // Di lobi, siswa tetap menekan "Mulai ujian" sendiri.
            this.resume = false;
            this.loadQuestions();
        }
        // Selain itu: tetap di lobi, tombol Mulai aktif.
    },

    async checkStatus() {
        try {
            const res = await request(this.config.urls.status);
            if (res.ok && res.data) {
                this.syncClock(res.data.deadline_at, res.data.now);
                this.applyStatus(res.data.status);
                return;
            }
            if (res.status === 403) {
                this.handleRejection(403);
                return;
            }
        } catch {
            // jaringan putus: coba lagi
        }
        const delay = this.view === 'locked' ? LOCKED_POLL_MS : LOBBY_POLL_MS;
        this.pollTimer = setTimeout(() => this.checkStatus(), delay);
    },

    handleRejection(status) {
        // 403: sesi ini sudah dipindahkan ke perangkat lain (atau direset pengawas).
        if (status === 403) {
            clearTimeout(this.pollTimer);
            clearTimeout(this.retryTimer);
            this.view = 'moved';
            return;
        }
        if (status === 423) this.applyStatus('locked');
        else if (status === 409 || status === 410) this.checkStatus();
    },

    begin() {
        if (!this.started) return;
        // Diminta langsung di klik "Mulai ujian". Kalau ditolak, soal tertahan di layar
        // "Masuk layar penuh" (fullscreenGate) sampai siswa mengklik lagi.
        if (this.fullscreenAvailable) requestFullscreen().catch(() => {});
        this.loadQuestions();
    },

    async loadQuestions() {
        this.view = 'loading';
        try {
            const res = await request(this.config.urls.questions);
            if (!res.ok) {
                this.handleRejection(res.status);
                if (res.status !== 423) this.view = 'lobby';
                return;
            }
            this.items = res.data.items;
            this.labels = this.buildLabels(res.data.items);
            this.mergeServerAnswers(res.data.answers ?? {});
            this.syncClock(res.data.deadline_at, res.data.now);
            if (this.pos >= this.items.length) this.pos = 0;
            this.view = 'working';
            this.flush();
        } catch {
            this.view = 'lobby';
            this.pollTimer = setTimeout(() => this.loadQuestions(), LOBBY_POLL_MS);
        }
    },

    buildLabels(items) {
        let n = 0;
        return items.map((item) => (item.type === 'info' ? 'i' : String(++n)));
    },

    mergeServerAnswers(serverAnswers) {
        for (const [qid, a] of Object.entries(serverAnswers)) {
            const local = this.answers[qid];
            // Yang belum terkirim dari perangkat ini lebih baru daripada server.
            if (local && local.dirty) continue;
            this.answers[qid] = { o: a.option_id, f: !!a.flagged, t: 0, dirty: false };
            if (a.closed) this.closed[qid] = true;
        }
        this.persist();
    },

    // ---- waktu -------------------------------------------------------------------

    syncClock(deadlineAt, serverNow) {
        if (serverNow) this.clockOffsetMs = Date.parse(serverNow) - Date.now();
        this.deadlineMs = deadlineAt ? Date.parse(deadlineAt) : null;
    },

    get remainingSeconds() {
        if (this.deadlineMs === null) return null;
        return Math.max(0, Math.floor((this.deadlineMs - (this.nowMs + this.clockOffsetMs)) / 1000));
    },

    get timerText() {
        const s = this.remainingSeconds;
        if (s === null) return '--:--';
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const sec = s % 60;
        const mm = String(m).padStart(2, '0');
        const ss = String(sec).padStart(2, '0');
        return h > 0 ? `${h}:${mm}:${ss}` : `${mm}:${ss}`;
    },

    get timerClass() {
        const s = this.remainingSeconds;
        return s !== null && s < CRITICAL_SECONDS ? 'critical' : '';
    },

    // ---- soal yang sedang dibuka ---------------------------------------------------

    get current() {
        return this.items[this.pos] ?? null;
    },

    get currentIsInfo() {
        return this.current?.type === 'info';
    },

    get currentLines() {
        return (this.current?.body ?? '').split(/\r?\n/);
    },

    /**
     * Isi soal adalah HTML yang sudah disanitasi server (SECURITY §8). Build CSP Alpine melarang
     * x-html, jadi isi dipasang di sini setiap kali soal berganti.
     */
    paintBody() {
        this.$nextTick(() => {
            const el = this.$root.querySelector('[data-question-body]');
            if (el) el.innerHTML = this.current?.body ?? '';
        });
    },

    get currentHeading() {
        if (!this.current) return '';
        if (this.currentIsInfo) return 'Petunjuk';
        const total = this.labels.filter((l) => l !== 'i').length;
        return `Soal ${this.labels[this.pos]} dari ${total}`;
    },

    get currentTypeLabel() {
        const type = this.current?.type;
        const label = { mcq: 'Pilihan ganda', true_false: 'Benar/salah' }[type];
        if (!label) return '';
        // Bobot ditampilkan seperti prototype S-04 ("Pilihan ganda · bobot 2").
        const points = Number(this.current.points ?? 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });
        return `${label} · bobot ${points}`;
    },

    get currentReadOnly() {
        return !!(this.current && this.config.lockAnswered && this.closed[this.current.id]);
    },

    get currentFlagged() {
        return !!(this.current && this.answers[this.current.id]?.f);
    },

    get currentFlaggedAttr() {
        return this.currentFlagged ? 'true' : 'false';
    },

    get atStart() {
        return this.pos === 0;
    },

    get atEnd() {
        return this.pos >= this.items.length - 1;
    },

    /**
     * Arah teks dari huruf "kuat" pertama (seperti dir="auto"), tapi eksplisit supaya
     * CSS [dir='rtl'] bisa memilih font Arab (minifier CSS mengubah :dir() menjadi :lang()).
     */
    textDir(text) {
        const m = /[A-Za-z\u00C0-\u024F]|[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/.exec(text ?? '');
        return m && /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/.test(m[0]) ? 'rtl' : 'ltr';
    },

    optionLabel(index, body) {
        return this.current?.type === 'true_false' ? body : `${String.fromCharCode(65 + index)}. ${body}`;
    },

    isChosenAttr(optionId) {
        return this.current && this.answers[this.current.id]?.o === optionId ? 'true' : 'false';
    },

    isCurrentAttr(index) {
        return index === this.pos ? 'true' : 'false';
    },

    numClass(questionId) {
        const a = this.answers[questionId];
        return [a && a.o ? 'answered' : '', a && a.f ? 'flagged' : ''].join(' ');
    },

    numAriaLabel(index) {
        const item = this.items[index];
        if (!item) return '';
        if (item.type === 'info') return 'Petunjuk';
        const a = this.answers[item.id];
        const state = a && a.o ? 'terjawab' : 'belum dijawab';
        return `Soal ${this.labels[index]}, ${state}${a && a.f ? ', ragu-ragu' : ''}`;
    },

    get scoredItems() {
        return this.items.filter((i) => i.type !== 'info');
    },

    get answeredCount() {
        return this.scoredItems.filter((i) => this.answers[i.id]?.o).length;
    },

    get answeredText() {
        return `${this.answeredCount}/${this.scoredItems.length} terjawab`;
    },

    // ---- navigasi -----------------------------------------------------------------

    go(index) {
        if (index < 0 || index >= this.items.length || index === this.pos) return;
        this.leaveCurrent();
        this.pos = index;
        this.persist();
        window.scrollTo({ top: 0 });
    },

    prev() {
        this.go(this.pos - 1);
    },

    next() {
        this.go(this.pos + 1);
    },

    leaveCurrent() {
        const q = this.current;
        if (q && this.config.lockAnswered && this.answers[q.id]?.o) {
            this.closed[q.id] = true;
        }
    },

    // ---- menjawab dan menyimpan -------------------------------------------------------

    choose(optionId) {
        const q = this.current;
        if (!q || this.currentReadOnly || this.view !== 'working') return;
        const prev = this.answers[q.id] ?? { o: null, f: false };
        this.answers[q.id] = { o: optionId, f: prev.f, t: Date.now(), dirty: true };
        this.persist();
        this.scheduleSave();
    },

    toggleFlag() {
        const q = this.current;
        if (!q || this.currentIsInfo) return;
        const prev = this.answers[q.id] ?? { o: null, f: false };
        this.answers[q.id] = { o: prev.o, f: !prev.f, t: Date.now(), dirty: true };
        this.persist();
        this.scheduleSave();
    },

    persist() {
        writeStore(this.config.storageKey, { answers: this.answers, closed: this.closed, pos: this.pos });
    },

    scheduleSave() {
        clearTimeout(this.saveTimer);
        this.saveTimer = setTimeout(() => this.flush(), SAVE_DEBOUNCE_MS);
    },

    get pendingIds() {
        return Object.keys(this.answers).filter((id) => this.answers[id].dirty);
    },

    get hasPending() {
        return this.pendingIds.length > 0;
    },

    get saveStateText() {
        if (this.saveFailed || (this.hasPending && !navigator.onLine)) return 'Belum tersimpan';
        if (this.saving || this.hasPending) return 'Menyimpan…';
        return 'Tersimpan otomatis';
    },

    get saveStateClass() {
        return this.saveFailed ? 'pending' : '';
    },

    /** Kirim jawaban yang belum tersimpan. `heartbeat` = kirim walau kosong (last_seen_at). */
    async flush(heartbeat = false) {
        if (this.saving || this.view !== 'working') return;
        const ids = this.pendingIds;
        if (ids.length === 0 && !heartbeat) return;

        const sent = ids.map((id) => ({ id, t: this.answers[id].t }));
        const body = {
            answers: ids.map((id) => ({
                question_id: Number(id),
                option_id: this.answers[id].o,
                flagged: !!this.answers[id].f,
                client_saved_at: this.answers[id].t || null,
            })),
        };

        this.saving = true;
        clearTimeout(this.retryTimer);
        try {
            const res = await request(this.config.urls.answers, { method: 'POST', body: JSON.stringify(body) });
            if (res.ok) {
                for (const { id, t } of sent) {
                    // Hanya tandai tersimpan kalau tidak diubah lagi selama request berjalan.
                    if (this.answers[id] && this.answers[id].t === t) this.answers[id].dirty = false;
                }
                this.persist();
                this.saveFailed = false;
                this.backoffMs = 2000;
                if (res.data) this.syncClock(res.data.deadline_at, res.data.now);
            } else if (res.status === 409 && res.data?.closed_question_id) {
                // Server menolak mengubah soal yang sudah ditutup: kembalikan ke jawaban server.
                const id = String(res.data.closed_question_id);
                this.closed[id] = true;
                if (this.answers[id]) this.answers[id].dirty = false;
                this.persist();
                this.loadQuestions();
            } else if ([403, 409, 410, 423].includes(res.status)) {
                this.handleRejection(res.status);
            } else {
                this.retryLater();
            }
        } catch {
            this.retryLater();
        } finally {
            this.saving = false;
        }
        if (this.hasPending && !this.saveFailed) this.scheduleSave();
    },

    retryLater() {
        this.saveFailed = true;
        this.retryTimer = setTimeout(() => {
            this.saveFailed = false;
            this.flush();
        }, this.backoffMs);
        this.backoffMs = Math.min(this.backoffMs * 2, MAX_BACKOFF_MS);
    },

    // ---- kumpulkan ---------------------------------------------------------------------

    get confirmText() {
        const unanswered = this.scoredItems.length - this.answeredCount;
        return unanswered > 0
            ? `Masih ada ${unanswered} soal yang belum dijawab. Setelah dikumpulkan, jawaban tidak bisa diubah.`
            : 'Semua soal sudah dijawab. Setelah dikumpulkan, jawaban tidak bisa diubah.';
    },

    askSubmit() {
        this.submitError = '';
        this.confirming = true;
        this.flush();
    },

    cancelSubmit() {
        this.confirming = false;
    },

    async submit() {
        this.submitting = true;
        this.submitError = '';
        await this.flush();
        if (this.hasPending) {
            this.submitting = false;
            return;
        }
        try {
            const res = await request(this.config.urls.submit, { method: 'POST', body: '{}' });
            if (res.ok || res.status === 409 || res.status === 410) {
                try {
                    localStorage.removeItem(this.config.storageKey);
                } catch {
                    // abaikan
                }
                window.location.reload();
                return;
            }
            if (res.status === 423) {
                this.confirming = false;
                this.applyStatus('locked');
            } else {
                this.submitError = 'Gagal mengumpulkan. Coba lagi.';
            }
        } catch {
            this.submitError = 'Koneksi terputus. Coba lagi.';
        } finally {
            this.submitting = false;
        }
    },
}));

/** G-07 Pratinjau guru: navigasi dan pilihan jawaban hanya di browser, tidak ada request ke server. */
Alpine.data('previewApp', () => ({
    items: [],
    labels: [],
    pos: 0,
    answers: {},

    init() {
        this.items = JSON.parse(this.$el.dataset.items ?? '[]');
        let n = 0;
        this.labels = this.items.map((item) => (item.type === 'info' ? 'i' : String(++n)));
        this.$watch('pos', () => this.paintBody());
        guardContent(this.$el);
    },

    get current() {
        return this.items[this.pos] ?? null;
    },
    get currentIsInfo() {
        return this.current?.type === 'info';
    },
    get currentLines() {
        return (this.current?.body ?? '').split(/\r?\n/);
    },
    /**
     * Isi soal adalah HTML yang sudah disanitasi server (SECURITY §8). Build CSP Alpine melarang
     * x-html, jadi isi dipasang di sini setiap kali soal berganti.
     */
    paintBody() {
        this.$nextTick(() => {
            const el = this.$root.querySelector('[data-question-body]');
            if (el) el.innerHTML = this.current?.body ?? '';
        });
    },
    get currentHeading() {
        if (!this.current) return '';
        if (this.currentIsInfo) return 'Petunjuk';
        return `Soal ${this.labels[this.pos]} dari ${this.labels.filter((l) => l !== 'i').length}`;
    },
    get currentTypeLabel() {
        const label = { mcq: 'Pilihan ganda', true_false: 'Benar/salah' }[this.current?.type];
        if (!label) return '';
        return `${label} · bobot ${Number(this.current.points ?? 0).toLocaleString('id-ID', { maximumFractionDigits: 2 })}`;
    },
    get atStart() {
        return this.pos === 0;
    },
    get atEnd() {
        return this.pos >= this.items.length - 1;
    },
    get answeredText() {
        const scored = this.items.filter((i) => i.type !== 'info');
        return `${scored.filter((i) => this.answers[i.id]).length}/${scored.length} terjawab`;
    },
    textDir(text) {
        const m = /[A-Za-z\u00C0-\u024F]|[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/.exec(text ?? '');
        return m && /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/.test(m[0]) ? 'rtl' : 'ltr';
    },
    optionLabel(index, body) {
        return this.current?.type === 'true_false' ? body : `${String.fromCharCode(65 + index)}. ${body}`;
    },
    isChosenAttr(optionId) {
        return this.current && this.answers[this.current.id] === optionId ? 'true' : 'false';
    },
    isCurrentAttr(index) {
        return index === this.pos ? 'true' : 'false';
    },
    numClass(questionId) {
        return this.answers[questionId] ? 'answered' : '';
    },
    choose(optionId) {
        if (this.current) this.answers[this.current.id] = optionId;
    },
    go(index) {
        if (index >= 0 && index < this.items.length) this.pos = index;
    },
    prev() {
        this.go(this.pos - 1);
    },
    next() {
        this.go(this.pos + 1);
    },
}));

/** Menunggu izin pindah perangkat (S-02 → G-08 "Izinkan / Tolak"). */
Alpine.data('deviceWait', () => ({
    state: 'pending',

    init() {
        this.state = this.$el.dataset.rejected === '1' ? 'rejected' : 'pending';
        if (this.state === 'pending') this.poll();
    },

    async poll() {
        try {
            const res = await request(this.$el.dataset.statusUrl);
            if (res.ok && res.data?.status === 'approved') {
                window.location = this.$el.dataset.examUrl;
                return;
            }
            if (res.ok && res.data?.status === 'rejected') {
                this.state = 'rejected';
                return;
            }
        } catch {
            // jaringan putus: coba lagi
        }
        setTimeout(() => this.poll(), 3000);
    },
}));

/** S-01: tampilkan isi satu input kode sebagai enam kotak. */
Alpine.data('codeEntry', () => ({
    init() {
        const input = this.$root.querySelector('input');
        const slots = [...this.$root.querySelectorAll('.code-slots span')];
        const toEnd = () => {
            const end = input.value.length;
            if (input.selectionStart === input.selectionEnd && input.selectionStart !== end) {
                input.setSelectionRange(end, end);
            }
        };
        const paint = () => {
            // Nilai hanya ditulis ulang kalau perlu, supaya papan ketik Android tidak terganggu.
            const clean = input.value.replace(/[^a-z0-9]/gi, '').slice(0, slots.length);
            if (clean !== input.value) {
                input.value = clean;
            }
            slots.forEach((slot, i) => {
                slot.textContent = clean[i] ?? '';
                slot.classList.toggle('filled', i < clean.length);
                slot.classList.toggle('current', i === Math.min(clean.length, slots.length - 1));
            });
        };

        // Batas panjang ditegakkan setelah spasi dibuang, jadi tempelan "ABC 234" tetap utuh.
        input.removeAttribute('maxlength');
        input.addEventListener('input', paint);
        // Kursor selalu di akhir karena posisinya tidak terlihat di kotak.
        ['focus', 'click', 'keyup'].forEach((name) => input.addEventListener(name, toEnd));
        window.addEventListener('pageshow', paint);
        this.$root.classList.add('is-ready');
        // Cookie diblokir: kode akan "hilang" setelah dikirim (DECISIONS #28), jadi beri tahu sejak awal.
        if (!navigator.cookieEnabled) {
            const warning = document.querySelector('[data-cookie-warning]');
            if (warning) warning.hidden = false;
        }
        paint();
        toEnd();
    },
}));

/** Lembar jawaban siap cetak (G-10). */
Alpine.data('printPage', () => ({
    print() {
        window.print();
    },
}));

window.Alpine = Alpine;
Alpine.start();
