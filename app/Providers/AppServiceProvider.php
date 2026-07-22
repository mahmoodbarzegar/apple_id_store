<?php

namespace App\Providers;

use App\Services\WebhookSignatureVerifier;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WebhookSignatureVerifier::class, function () {
            return new WebhookSignatureVerifier(
                secret: (string) config('services.payment_webhook.secret')
            );
        });
    }

    public function boot(): void
    {
        // Checkout: keyed by authenticated user (falls back to IP, which
        // shouldn't happen since the route requires auth:sanctum). Limits
        // how fast one customer can hammer the endpoint - generous enough
        // for legitimate retry behavior, tight enough to blunt a script
        // trying to snipe the last unit of stock via rapid-fire requests.
        RateLimiter::for('checkout', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Webhook: keyed by IP since there's no authenticated user here.
        // Real payment gateways call from a small set of known IPs and
        // rarely exceed a handful of calls per minute per merchant, so
        // this is generous for legitimate traffic while still capping
        // abuse (e.g. someone hammering the endpoint trying to guess a
        // valid signature, or a misbehaving retry loop).
        RateLimiter::for('webhook', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });
    }
}
