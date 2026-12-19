<?php

namespace App\Providers;

use App\Contracts\QuestionExtractor;
use App\Models\User;
use App\Services\QuestionImport\DeepSeekQuestionExtractor;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(QuestionExtractor::class, fn () => new DeepSeekQuestionExtractor((array) config('services.deepseek')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // Eloquent ketat di luar produksi (dokumentasi Laravel "Configuring Eloquent Strictness"):
        // lazy loading (N+1) dan atribut yang tidak fillable langsung menjadi exception saat
        // pengembangan dan test, bukan diam-diam lambat atau terbuang. Produksi tidak berubah.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        $this->configureRateLimiting();

        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });

        // SECURITY §3: minimal 10 karakter; cek kebocoran (HIBP, k-anonymity) hanya di produksi.
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->uncompromised()
            : Password::min(10));
    }

    /** Batas di docs/SECURITY.md §9. */
    private function configureRateLimiting(): void
    {
        // Throttle berjalan sebelum route model binding: parameter bisa masih berupa id.
        $sessionKey = function (Request $request): string {
            $param = $request->route('examSession');

            return (string) ($param instanceof Model ? $param->getKey() : $param);
        };

        // Satu kelas berbagi IP WiFi, jadi batas ketat per session browser, longgar per IP.
        RateLimiter::for('exam-entry', fn (Request $request) => [
            Limit::perMinute(10)->by('entry:'.$request->session()->getId()),
            Limit::perMinute(120)->by('entry-ip:'.$request->ip()),
        ]);

        RateLimiter::for('exam-pick-name', fn (Request $request) => Limit::perMinute(10)
            ->by('pick:'.$request->session()->getId()));

        RateLimiter::for('exam-answers', fn (Request $request) => Limit::perMinute(120)
            ->by('answers:'.$sessionKey($request)));

        RateLimiter::for('exam-status', fn (Request $request) => Limit::perMinute(40)
            ->by('status:'.$sessionKey($request)));

        // Fase 2: laporan pemicu kunci dan alasan siswa (S-05).
        RateLimiter::for('exam-lock', fn (Request $request) => Limit::perMinute(20)
            ->by('lock:'.$sessionKey($request)));
        RateLimiter::for('exam-note', fn (Request $request) => Limit::perMinute(10)
            ->by('note:'.$sessionKey($request)));
        RateLimiter::for('exam-device-wait', fn (Request $request) => Limit::perMinute(40)
            ->by('devwait:'.$request->session()->getId()));
    }
}
