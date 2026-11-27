{{-- Tombol × untuk menutup drawer sidebar di layar < 1024px (topbar disembunyikan tema). --}}
<button type="button" class="ik-sidebar-close" x-data="{}" x-on:click="$store.sidebar.close()"
    aria-controls="fi-main-sidebar" aria-label="Tutup menu">
    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
</button>
