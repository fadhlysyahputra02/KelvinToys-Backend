<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use App\Support\ApiResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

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
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        RateLimiter::for('auth-login', function (Request $request): Limit {
            $username = strtolower((string) $request->input('username', ''));

            return Limit::perMinute(5)
                ->by($username.'|'.$request->ip())
                ->response(fn () => ApiResponse::error(
                    'RATE_LIMITED',
                    'Terlalu banyak percobaan login. Silakan coba lagi nanti.',
                    429,
                ));
        });

        RateLimiter::for('auth-change-password', function (Request $request): Limit {
            $key = (string) ($request->user()?->id ?? $request->ip());

            return Limit::perMinute(5)
                ->by($key.'|'.$request->ip())
                ->response(fn () => ApiResponse::error(
                    'RATE_LIMITED',
                    'Terlalu banyak percobaan mengganti kata sandi. Silakan coba lagi nanti.',
                    429,
                ));
        });

        RateLimiter::for('admin-sensitive', function (Request $request): Limit {
            $key = (string) ($request->user()?->id ?? $request->ip());

            return Limit::perMinute(30)
                ->by($key)
                ->response(fn () => ApiResponse::error(
                    'RATE_LIMITED',
                    'Terlalu banyak permintaan. Silakan coba lagi nanti.',
                    429,
                ));
        });

        RateLimiter::for('warehouse-actions', function (Request $request): Limit {
            $key = (string) ($request->user()?->id ?? $request->ip());

            return Limit::perMinute(120)
                ->by($key)
                ->response(fn () => ApiResponse::error(
                    'RATE_LIMITED',
                    'Terlalu banyak permintaan. Silakan coba lagi nanti.',
                    429,
                ));
        });

        RateLimiter::for('app-update', function (Request $request): Limit {
            return Limit::perMinute(60)
                ->by($request->ip())
                ->response(fn () => ApiResponse::error(
                    'RATE_LIMITED',
                    'Terlalu banyak permintaan. Silakan coba lagi nanti.',
                    429,
                ));
        });

        RateLimiter::for('recovery-lookup', function (Request $request): Limit {
            $key = ($request->user()?->id ?? 'guest').'|'.$request->ip();

            return Limit::perMinute(20)
                ->by($key)
                ->response(fn () => ApiResponse::error(
                    'RATE_LIMITED',
                    'Terlalu banyak permintaan pemulihan. Tunggu sebentar lalu coba lagi.',
                    429,
                ));
        });
    }
}
