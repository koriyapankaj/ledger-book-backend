<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Only the browser login flow is needed.
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Behind a proxy PHP may see plain http; OAuth addresses must be the public https ones.
        URL::forceHttps(Str::startsWith((string) config('app.url'), 'https://'));

        $this->configureRateLimits();
        $this->configureOAuth();
    }

    private function configureOAuth(): void
    {
        Passport::authorizationView(fn (array $parameters) => view('connect.authorize', $parameters));
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::defaultScopes('mcp:use');
    }

    private function configureRateLimits(): void
    {
        $perEmail = fn (Request $request): string => Str::lower((string) $request->string('email')).'|'.$request->ip();

        // Per email and address, so nobody can lock the owner out from elsewhere.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login-email:'.$perEmail($request)),
            Limit::perMinute(20)->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('google-login', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        RateLimiter::for('email-code', fn (Request $request) => [
            Limit::perMinute(5)->by($request->path().':'.$perEmail($request)),
            Limit::perMinute(20)->by($request->path().':'.$request->ip()),
        ]);

        // Everything that checks the current password of a logged-in user shares one limit.
        RateLimiter::for('password-check', fn (Request $request) => Limit::perMinute(5)->by('password-check:'.$request->user()->id));

        RateLimiter::for('oauth', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(30)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
    }
}
