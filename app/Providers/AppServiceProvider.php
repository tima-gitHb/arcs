<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Services\AllowanceService;
use App\Services\EntryRequirementChecker;
use App\Services\JourneyService;
use App\Services\Payments\FakeCardGateway;
use App\Support\SettingStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Test mode: no real card is ever charged.
        $this->app->bind(PaymentGateway::class, FakeCardGateway::class);

        // BUG-037: one instance per request / test — caches reset automatically.
        $this->app->scoped(SettingStore::class);
        $this->app->scoped(AllowanceService::class);
        $this->app->scoped(JourneyService::class);
        $this->app->scoped(EntryRequirementChecker::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // SR-38: every new password (reset, profile, accounts created by the Manager).
        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        // BUG-037: catch N+1 on pages in local/testing (not production).
        // In PHPUnit, only throw when the load happens under HTTP/View/Mail/PDF —
        // factory assertions and seed helpers still lazy-load by design.
        Model::preventLazyLoading(! $this->app->isProduction());
        if ($this->app->runningUnitTests()) {
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 25) as $frame) {
                    $file = $frame['file'] ?? '';
                    if ($file === '') {
                        continue;
                    }
                    if (str_contains($file, DIRECTORY_SEPARATOR.'Http'.DIRECTORY_SEPARATOR)
                        || str_contains($file, DIRECTORY_SEPARATOR.'View'.DIRECTORY_SEPARATOR)
                        || str_contains($file, DIRECTORY_SEPARATOR.'views'.DIRECTORY_SEPARATOR)
                        || str_contains($file, DIRECTORY_SEPARATOR.'Mail'.DIRECTORY_SEPARATOR)
                        || str_contains($file, DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'Pdf.php')) {
                        throw new LazyLoadingViolationException($model, $relation);
                    }
                }
            });
        }
    }
}
