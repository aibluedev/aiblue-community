<?php

namespace App\Providers;

use App\Contracts\AffiliatePaymentAuthority;
use App\Contracts\BillingHost;
use App\Contracts\CustomerBillingStatus;
use App\Contracts\CustomerCreditPurchases;
use App\Contracts\CustomerExecutionPolicy;
use App\Contracts\CustomerPaymentVerification;
use App\Contracts\CustomerSubscriptionAccess;
use App\Contracts\CustomerToolAccess;
use App\Contracts\CustomerUsage;
use App\Contracts\LanguageCatalogs;
use App\Contracts\RecordingTranscription;
use App\Contracts\ScopedExecution;
use App\Contracts\ScopedExecutionExpiry;
use App\Contracts\ScopedExecutionQuote;
use App\Contracts\TrackingConsent;
use App\Contracts\WorkingMemory;
use App\Infrastructure\AI\ProviderRouter;
use App\Models\User;
use App\Platform\AI\Provider;
use App\Platform\AI\ScopedExecutions;
use App\Platform\AI\WorkingMemoryBridge;
use App\Platform\Commerce\Referrals;
use App\Platform\Commerce\UnavailablePaymentAuthority;
use App\Platform\Credits\CreditPurchaseBridge;
use App\Platform\Credits\CreditReports;
use App\Platform\Credits\NeutralBillingStatus;
use App\Platform\Credits\NeutralExecutionPolicy;
use App\Platform\Credits\UnavailableCustomerPaymentVerification;
use App\Platform\Identity\BillingHostBridge;
use App\Platform\Identity\ManagementEvents;
use App\Platform\Installation\BrandingSettings;
use App\Platform\Installation\InstallerConfiguration;
use App\Platform\Localization\CatalogLoader;
use App\Platform\Localization\CatalogRegistry;
use App\Platform\Localization\LanguagePacks;
use App\Platform\Modules\CustomerToolPlans;
use App\Platform\Privacy\PrivacyPreferences;
use App\Platform\Privacy\TrackingInventory;
use App\Platform\Processing\Recordings;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(BillingHost::class, BillingHostBridge::class);
        $this->app->bind(CustomerSubscriptionAccess::class, BillingHostBridge::class);
        $this->app->bind(CustomerToolAccess::class, CustomerToolPlans::class);
        $this->app->bind(CustomerExecutionPolicy::class, NeutralExecutionPolicy::class);
        $this->app->bind(ScopedExecution::class, ScopedExecutions::class);
        $this->app->bind(ScopedExecutionExpiry::class, ScopedExecutions::class);
        $this->app->bind(ScopedExecutionQuote::class, ScopedExecutions::class);
        $this->app->bind(CustomerUsage::class, CreditReports::class);
        $this->app->bind(CustomerBillingStatus::class, NeutralBillingStatus::class);
        $this->app->bind(CustomerCreditPurchases::class, CreditPurchaseBridge::class);
        $this->app->bind(CustomerPaymentVerification::class, UnavailableCustomerPaymentVerification::class);
        $this->app->make(InstallerConfiguration::class)->apply();
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(BrandingSettings::class);
        $this->app->scoped(TrackingInventory::class);
        $this->app->scoped(PrivacyPreferences::class);
        $this->app->bind(TrackingConsent::class, fn ($app) => $app->make(PrivacyPreferences::class));
        $this->app->scoped(CatalogRegistry::class);
        $this->app->scoped(LanguagePacks::class);
        $this->app->bind(LanguageCatalogs::class, fn ($app) => $app->make(CatalogRegistry::class));
        $this->app->extend('translation.loader', fn ($loader) => new CatalogLoader($loader));
        $this->app->bind(Provider::class, ProviderRouter::class);
        $this->app->bind(WorkingMemory::class, WorkingMemoryBridge::class);
        $this->app->bind(AffiliatePaymentAuthority::class, UnavailablePaymentAuthority::class);
        $this->app->bind(RecordingTranscription::class, Recordings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        if (is_file(config('installer.path').'/configuration.encrypted')) {
            URL::forceRootUrl(config('app.url'));
            $scheme = parse_url(config('app.url'), PHP_URL_SCHEME);
            if (! in_array($scheme, ['http', 'https'], true)) {
                throw new \RuntimeException('installation_origin_unavailable');
            }
            URL::forceScheme($scheme);
        }
        foreach (['installation-read' => 30, 'installation-locale' => 20, 'installation-claim' => 5, 'installation-initialize' => 3] as $name => $limit) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($limit)->by(hash('sha256', $name.':'.$request->ip())));
        }
        View::composer('app', function ($view) {
            $view->with('installationBrand', app(BrandingSettings::class)->public());
        });
        User::created(function ($user) {
            ManagementEvents::record('user.created', $user->id, ['source' => 'platform'], key: 'user.created:'.$user->id);
        });
        Event::listen(Login::class, function ($event) {
            DB::transaction(function () use ($event) {
                DB::table('users')->where('id', $event->user->id)->update(['last_login_at' => now()]);
                ManagementEvents::record('user.signed_in', $event->user->id);
            });
        });
        Event::listen(Registered::class, function ($event) {
            if (request()->route() !== null && request()->hasCookie(Referrals::COOKIE)) {
                $cookie = request()->cookie(Referrals::COOKIE);
                app(Referrals::class)->registered($event->user, is_string($cookie) ? $cookie : null);
            }
        });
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
