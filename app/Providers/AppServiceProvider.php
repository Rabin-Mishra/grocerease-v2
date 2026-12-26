<?php

namespace App\Providers;

use App\Support\DemoMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->refuseDebugInProduction();
        $this->usePublicHttpsUrl();

        if (DemoMode::enabled()) {
            DemoMode::assertSandboxPayments();
        }

        $this->configureRateLimits();
    }

    /**
     * Debug pages expose source code and environment values.
     */
    private function refuseDebugInProduction(): void
    {
        if ($this->app->environment('production') && config('app.debug')) {
            // Switch it off first, or this error would itself be a debug page.
            config(['app.debug' => false]);

            throw new RuntimeException('Refusing to start: APP_DEBUG must be false when APP_ENV=production.');
        }
    }

    /**
     * Behind a TLS-terminating proxy the app itself receives plain HTTP. With an
     * https APP_URL every generated URL, including the payment callbacks, uses
     * it, whatever Host or X-Forwarded-* headers a request carries.
     */
    private function usePublicHttpsUrl(): void
    {
        if ($this->app->environment('production') && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');
        }
    }

    private function configureRateLimits(): void
    {
        // 5 per minute for one account from one address. The second limit stops one
        // address from trying many accounts or registering in bulk.
        RateLimiter::for('auth', function (Request $request) {
            $identifier = $request->input('identifier', $request->input('email'));
            $identifier = is_string($identifier) ? Str::lower(trim($identifier)) : '';

            return [
                Limit::perMinute(5)->by($request->path().'|'.$request->ip().'|'.hash('sha256', $identifier)),
                Limit::perMinute(20)->by($request->path().'|'.$request->ip()),
            ];
        });

        // One shared budget for placing orders and starting payments.
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('payment-callback', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
    }
}
