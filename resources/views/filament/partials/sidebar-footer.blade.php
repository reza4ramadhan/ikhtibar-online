@php($user = filament()->auth()->user())
<div class="ik-sidebar-footer">
    <span class="ik-user">{{ $user?->name }}</span>
    <a href="{{ filament()->getProfileUrl() }}" class="ik-link">Profil &amp; MFA</a>
    <form method="POST" action="{{ filament()->getLogoutUrl() }}">
        @csrf
        <button type="submit" class="ik-link">Keluar</button>
    </form>
</div>
