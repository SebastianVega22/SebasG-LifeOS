<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinutes(15, 5)->by(
                'login:'.strtolower((string) $request->input('email')).'|'.$request->ip(),
            );
        });

        RateLimiter::for('register', function (Request $request): Limit {
            return Limit::perHour(5)->by('register:'.$request->ip());
        });

        RateLimiter::for('password-reset', function (Request $request): Limit {
            return Limit::perMinutes(15, 3)->by(
                'password-reset:'.strtolower((string) $request->input('email')).'|'.$request->ip(),
            );
        });

        RateLimiter::for('password-reset-ip', function (Request $request): Limit {
            return Limit::perMinutes(15, 10)->by('password-reset-ip:'.$request->ip());
        });

        RateLimiter::for('api', function (Request $request): Limit {
            return Limit::perMinute(120)->by(
                'api:'.($request->user()?->id ?: $request->ip()),
            );
        });

        RateLimiter::for('ai', function (Request $request): Limit {
            return Limit::perMinute(20)->by(
                'ai:'.($request->user()?->id ?: $request->ip()),
            );
        });
    }
}
