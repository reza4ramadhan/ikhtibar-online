<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Http\Controllers\Guru\AnswerSheetsController;
use App\Http\Controllers\Guru\ExamPreviewController;
use App\Http\Controllers\Guru\ItemAnalysisPrintController;
use App\Http\Middleware\EnsureMfaWhenRequired;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Panel guru & admin (G-01 sampai G-10). Siswa tidak pernah masuk ke sini.
 * Warna dari design system Ikhtibar: sage-ink sebagai primary, tomato untuk bahaya.
 */
class GuruPanelProvider extends PanelProvider
{
    /**
     * Palet 50–950 dari satu warna token: lebih terang dicampur putih, lebih gelap dicampur hitam.
     *
     * @return array<int, string>
     */
    public static function palette(string $hex, int $base = 600): array
    {
        $rgb = sscanf(ltrim($hex, '#'), '%02x%02x%02x');
        $mix = fn (array $to, float $t) => sprintf('#%02x%02x%02x', ...array_map(
            fn ($c, $d) => (int) round($c + ($d - $c) * $t), $rgb, $to,
        ));
        $shades = [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950];
        $white = [0.95, 0.88, 0.75, 0.58, 0.38, 0.18];
        $palette = [];
        foreach ($shades as $shade) {
            $steps = array_search($shade, $shades) - array_search($base, $shades);
            $palette[$shade] = match (true) {
                $steps === 0 => $hex,
                $steps < 0 => $mix([255, 255, 255], $white[count($white) + $steps] ?? 0.95),
                default => $mix([0, 0, 0], min(0.85, 0.18 * $steps)),
            };
        }

        return $palette;
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('guru')
            ->path('guru')
            ->viteTheme('resources/css/filament/guru/theme.css')
            ->login(Login::class)
            ->profile(isSimple: false)
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable()->brandName('Ikhtibar Sekolah Dai')],
                isRequired: true,
            )
            // MFA opsional per akun pengajar (DECISIONS #24); admin selalu wajib.
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureMfaWhenRequired::class)
            ->brandName('Ikhtibar · Sekolah Dai')
            ->brandLogo(fn () => view('filament.partials.brand'))
            ->brandLogoHeight('auto')
            // Kerangka seperti prototype: tanpa topbar, sidebar 240px, nama guru + Keluar di bawah sidebar.
            ->topbar(false)
            ->userMenu(false)
            ->globalSearch(false)
            ->darkMode(false)
            ->sidebarWidth('15rem')
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn () => view('filament.partials.sidebar-footer'))
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_AFTER, fn () => view('filament.partials.sidebar-close'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => Blade::render("@vite('resources/js/guru-editor.js')"))
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_START, fn () => view('filament.partials.login-logo'))
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn () => view('filament.partials.login-footer'))
            ->favicon(asset('images/logo-sekolah-dai.jpg'))
            ->font('Plus Jakarta Sans')
            ->colors([
                // Palet dari token design system (shade 600 = warna token). Color::hex()
                // menaikkan saturasi sehingga sage berubah jadi hijau terang.
                'primary' => static::palette('#4E6240'),
                'success' => static::palette('#4E6240'),
                'danger' => static::palette('#B8301E'),
                'warning' => static::palette('#E8412C', base: 500),
                'gray' => Color::Stone,
            ])
            // G-07 Pratinjau dan lembar jawaban siap cetak (G-10): di luar tata letak panel, tetap login + MFA.
            ->authenticatedRoutes(function (Panel $panel) {
                Route::middleware($panel->getMultiFactorAuthenticationRequiredMiddleware())->group(function () {
                    Route::get('exams/{exam}/pratinjau', ExamPreviewController::class)->name('exams.preview');
                    Route::get('exams/{exam}/lembar-jawaban', AnswerSheetsController::class)->name('exams.answer-sheets');
                    Route::get('exams/{exam}/analisis-butir', ItemAnalysisPrintController::class)->name('exams.item-analysis');
                });
            })
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
