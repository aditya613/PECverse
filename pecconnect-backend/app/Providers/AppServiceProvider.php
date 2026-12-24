<?php

namespace App\Providers;

use App\Services\ReviewerAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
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
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid) => $isValid && ReviewerAccess::allowsToken($token)
        );

        // A named limiter has its own counter. Plain throttle:5,1 would share one per IP with the other public routes.
        RateLimiter::for('reviewer-login', fn (Request $request) => ReviewerAccess::enabled() ? [
            Limit::perMinute(5)->by('minute|' . $request->ip()),
            Limit::perHour(20)->by('hour|' . $request->ip()),
        ] : Limit::none());
    }
}
