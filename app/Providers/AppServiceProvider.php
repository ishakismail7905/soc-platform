<?php

namespace App\Providers;

use App\Enums\AlertChannel;
use App\Enums\Permission;
use App\Models\User;
use App\Services\AlertIngestor;
use App\Support\ClientFilter;
use App\Support\EscalationBanner;
use App\Support\Navigation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use LogicException;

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
        // Production and staging serve only HTTPS (NFR-1): every generated link uses https://.
        if ($this->app->environment(['production', 'staging'])) {
            URL::forceScheme('https');
        }

        // One Laravel Gate per permission, so routes can use e.g. can:users.manage.
        // A user with no role is denied everything (fail closed).
        foreach (Permission::cases() as $permission) {
            Gate::define(
                $permission->value,
                fn (User $user) => $user->role?->allows($permission) ?? false
            );
        }

        // Every time the sidebar is drawn, give it the menu for the signed-in user's role.
        View::composer('layouts.partials.sidebar', fn ($view) => $view->with('navigation', Navigation::for(auth()->user())));

        // FR-9: cases near or past target, for the people who assign cases (D-2).
        View::composer('layouts.partials.escalation-banner', fn ($view) => $view->with('escalations', EscalationBanner::for(auth()->user())));

        // "Client: All" chip (D-6) for all-client roles, on the dashboard.
        View::composer('layouts.partials.topbar', fn ($view) => $view->with('clientChip', ClientFilter::chip(auth()->user())));

        Paginator::useBootstrapFive();

        $this->configureApiRateLimits();

        // Client comments in the portal (D-3): 10 a minute per viewer.
        RateLimiter::for('portal-comment', fn (Request $request) => Limit::perMinute(10)->by('portal-comment:'.$request->user()?->id));

        // Making a PDF takes a few seconds of CPU: 10 a minute per person (FR-16).
        RateLimiter::for('report-generate', fn (Request $request) => Limit::perMinute(10)->by('report-generate:'.$request->user()?->id));
    }

    /**
     * NFR-1: rate limiting on the API. Per IP before the key is checked (slows key guessing),
     * then per source. 60 requests a minute of up to 100 alerts each is 6,000 alerts a minute,
     * well above NFR-4's 1,000 in 60 seconds. Hitting a limit is logged once a minute per caller,
     * so a flood of requests does not also flood the activity log.
     */
    private function configureApiRateLimits(): void
    {
        $refuse = fn (string $limiterKey) => function (Request $request, array $headers) use ($limiterKey) {
            if (Cache::add('alert-api-429:'.$limiterKey, true, 60)) {
                app(AlertIngestor::class)->rejected(AlertChannel::Api, 429, 'rate_limited', [
                    'source' => $request->attributes->get('alert_source'),
                ]);
            }

            return response()->json(['message' => 'Too many requests.'], 429, $headers);
        };

        RateLimiter::for('alert-api-ip', fn (Request $request) => Limit::perMinute(120)
            ->by('ip:'.$request->ip())->response($refuse('ip:'.$request->ip())));

        RateLimiter::for('alert-api-source', function (Request $request) use ($refuse) {
            // Must run after source.key. Without a source every caller would share one count (F-10), so fail loudly.
            $source = $request->attributes->get('alert_source') ?? throw new LogicException('The per-source limit ran before the key check.');
            $key = 'source:'.$source->id;

            return Limit::perMinute(60)->by($key)->response($refuse($key));
        });
    }
}
