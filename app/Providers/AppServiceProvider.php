<?php

namespace App\Providers;

use App\Billing\CostCalculator;
use App\Models\User;
use App\Services\Pixelforge\PixelforgeClientService;
use App\Services\Pixelforge\WebhookSignatureService;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PixelforgeClientService::class, fn (): PixelforgeClientService => new PixelforgeClientService(
            baseUrl: (string) config('services.pixelforge.base_url'),
            apiKey: config('services.pixelforge.api_key'),
            timeoutSeconds: (int) config('services.pixelforge.timeout_seconds'),
        ));

        $this->app->bind(WebhookSignatureService::class, fn (): WebhookSignatureService => new WebhookSignatureService(
            secret: (string) config('services.pixelforge.webhook_secret'),
            toleranceSeconds: (int) config('services.pixelforge.webhook_tolerance_seconds'),
        ));

        $this->app->bind(CostCalculator::class, fn (): CostCalculator => new CostCalculator(
            markupPercent: (int) config('billing.markup_percent'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();

        Gate::define('view-admin', fn (User $user): bool => $user->is_admin);
    }

    /**
     * One named limiter per action. The plain "throttle:N,1" form keys every route by the
     * user alone, so they would share one counter: typing on the Generate page (estimates)
     * would use up the allowance for buying credits. Named limiters each get their own.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('generation-estimates', fn (Request $request): Limit => Limit::perMinute(120)->by($this->rateLimitKey($request)));
        RateLimiter::for('generations', fn (Request $request): Limit => Limit::perMinute(20)->by($this->rateLimitKey($request)));
        RateLimiter::for('credit-purchases', fn (Request $request): Limit => Limit::perMinute(10)->by($this->rateLimitKey($request)));
    }

    private function rateLimitKey(Request $request): string
    {
        return (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
