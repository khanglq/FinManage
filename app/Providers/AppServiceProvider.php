<?php

namespace App\Providers;

use App\Contracts\Auth\PermissionProvider;
use App\Contracts\Scopes\ScopeAccessResolver;
use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Infrastructure\Auth\SpatiePermissionProvider;
use App\Services\Scopes\ConfiguredScopeAccessResolver;
use App\Services\Scopes\BusinessClock;
use Carbon\CarbonImmutable;
use App\Services\Scopes\ConfiguredScopeCapabilityResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use App\Models\FinanceScope;
use App\Models\Project;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\Scopes\CurrencyChangeEngine::class, fn () => config('finmanage.currency_change_enabled', false)
            ? new \App\Services\Scopes\ScopedCurrencyChangeEngine()
            : new \App\Services\Scopes\DisabledCurrencyChangeEngine());
        $this->app->bind(PermissionProvider::class, SpatiePermissionProvider::class);
        $this->app->bind(ScopeCapabilityResolver::class, ConfiguredScopeCapabilityResolver::class);
        $this->app->bind(ScopeAccessResolver::class, ConfiguredScopeAccessResolver::class);
        $this->app->scoped(BusinessClock::class, fn () => new BusinessClock(CarbonImmutable::now('UTC')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::useBuildDirectory(config('finmanage.vite_build_directory', 'build'));
        Route::bind('team', static function (string $value): FinanceScope {
            return FinanceScope::query()->where('type', 'team')
                ->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($value)])->firstOrFail();
        });
        Route::bind('organization', static function (string $value): FinanceScope {
            return FinanceScope::query()->where('type', 'organization')
                ->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($value)])->firstOrFail();
        });
        Route::bind('project', static function (string $value): Project {
            return Project::query()->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($value)])->firstOrFail();
        });
        foreach (['login' => 'login_rate_per_minute', 'invitation-view' => 'invitation_view_rate_per_minute', 'invitation-action' => 'invitation_action_rate_per_minute', 'password-recovery' => 'password_recovery_rate_per_minute'] as $name => $setting) {
            RateLimiter::for($name, function (Request $request) use ($name, $setting): Limit {
                $actor = $request->user() ? 'user:'.$request->user()->getAuthIdentifier() : 'ip:'.$request->ip();
                return Limit::perMinute((int) config('finmanage.identity.'.$setting))->by($name.':'.$actor);
            });
        }

        if (config('permission.teams')) {
            app(PermissionProvider::class)->setSystem();
        }
    }
}
