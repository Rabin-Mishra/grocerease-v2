<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        $this->configureRateLimits();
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
