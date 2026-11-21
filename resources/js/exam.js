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
        this.applyStatus(this.config.status);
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
        if (this.items.length > 0) {
            this.view = 'working';
            this.flush();
        } else if (this.resume) {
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
        } catch {
            // jaringan putus: coba lagi
        }
        const delay = this.view === 'locked' ? LOCKED_POLL_MS : LOBBY_POLL_MS;
        this.pollTimer = setTimeout(() => this.checkStatus(), delay);
    },

    handleRejection(status) {
        if (status === 423) this.applyStatus('locked');
        else if (status === 409 || status === 410) this.checkStatus();
    },

    begin() {
        if (!this.started) return;
        const el = document.documentElement;
        if (el.requestFullscreen && window.matchMedia('(pointer: fine)').matches) {
            el.requestFullscreen().catch(() => {});
        }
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
            } else if ([409, 410, 423].includes(res.status)) {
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

/** Lembar jawaban siap cetak (G-10). */
Alpine.data('printPage', () => ({
    print() {
        window.print();
    },
}));

window.Alpine = Alpine;
Alpine.start();
