<?php

namespace Azimio\Messaging\Providers;

use Azimio\Messaging\Console\Commands\CheckSmsFailureRate;
use Azimio\Messaging\Console\Commands\NotifyLowSmsBalance;
use Azimio\Messaging\Console\Commands\PollDeliveryReports;
use Azimio\Messaging\DriverManager;
use Azimio\Messaging\Notifications\Channels\SmsChannel;
use Azimio\Messaging\Services\CreditLedger;
use Azimio\Messaging\Services\QuietHours;
use Azimio\Messaging\Services\SendPlanner;
use Azimio\Messaging\Services\SmsSender;
use Azimio\Messaging\Support\PhoneNormalizer;
use Azimio\Messaging\Support\SegmentCounter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * AzimioCustomers — Text Messaging (SMS) module.
 *
 * Mirrors the structure of Azimio\Tenancy. The one deliberate difference is
 * routing: this module has three distinct route surfaces (tenant admin,
 * super admin, public webhooks) with different middleware stacks, so they
 * live in separate files under src/Routes rather than inline in this class.
 *
 * Specification: AZIMIO_TODO.md Phase 8.
 */
class MessagingServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../Config/messaging.php',
            'messaging'
        );

        /**
         * The manager is a singleton; the drivers it builds are not. Each
         * driver instance carries one sender profile's credentials, so
         * sharing one across tenants would send through the wrong account.
         */
        $this->app->singleton(DriverManager::class);

        $this->app->singleton(CreditLedger::class);
        $this->app->singleton(QuietHours::class);
        $this->app->singleton(PhoneNormalizer::class);
        $this->app->singleton(SegmentCounter::class);
        $this->app->singleton(SendPlanner::class);
        $this->app->singleton(SmsSender::class);
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'messaging');

        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'messaging');

        $this->registerRoutes();

        $this->registerListeners();

        $this->publishes([
            __DIR__.'/../Config/messaging.php' => config_path('messaging.php'),
        ], 'messaging-config');

        if ($this->app->runningInConsole()) {
            $this->registerCommands();
        }
    }

    /**
     * Three route surfaces, three middleware stacks.
     *
     * The tenant stack matches the admin group established in Phase 3.4
     * ('tenant' before 'admin_locale', so tenant context exists before any
     * config read). Webhooks are public and therefore carry no session: they
     * are signature-verified in the controller and resolve tenant context
     * from the sender profile, never from the request body.
     */
    protected function registerRoutes(): void
    {
        $adminPath = config('app.admin_path');

        // Tenant-facing SMS module.
        Route::middleware(['web', 'user', 'tenant', 'admin_locale'])
            ->prefix($adminPath)
            ->group(__DIR__.'/../Routes/admin.php');

        // Platform-admin SMS control.
        Route::middleware(['web', 'user', 'super_admin', 'admin_locale'])
            ->prefix($adminPath.'/super')
            ->group(__DIR__.'/../Routes/super.php');

        // Public provider callbacks.
        if (config('messaging.webhooks.enabled')) {
            Route::middleware(['throttle:'.config('messaging.webhooks.rate_limit')])
                ->prefix('messaging/webhook')
                ->group(__DIR__.'/../Routes/webhook.php');
        }
    }

    /**
     * Event listeners (delivery reports, workflow hooks, notification
     * channel registration). Populated from 8.19 and 8.20 onward.
     */
    protected function registerListeners(): void
    {
        $this->registerNotificationChannel();

        $this->registerPhoneValidation();
    }

    /**
     * Tighten the browser-side phone rule for Tanzania (9.6.1).
     *
     * Krayin's own `phone` rule accepts any run of digits, and its docblock
     * invites an override. Rendering the override at this hook — which fires
     * after @stack('scripts') but before app.mount() — redefines the rule
     * for every phone field in the admin, present and future, without
     * editing an upstream Vue component.
     */
    protected function registerPhoneValidation(): void
    {
        Event::listen(
            'admin.layout.vue-app-mount.before',
            fn ($manager) => $manager->addTemplate('messaging::admin.phone-validation')
        );
    }

    /**
     * Make `sms` usable in a notification's via() (8.20).
     *
     * The channel routes through SmsSender, so an automated send is subject
     * to the same opt-out, credit and cap checks as a hand-written one.
     */
    protected function registerNotificationChannel(): void
    {
        Notification::resolved(function (ChannelManager $service) {
            $service->extend('sms', fn ($app) => $app->make(SmsChannel::class));
        });
    }

    /**
     * Console commands (batch dispatch, delivery-report polling, credit
     * reconciliation). Populated from 8.5, 8.15 and 8.19 onward.
     */
    protected function registerCommands(): void
    {
        $this->commands([
            PollDeliveryReports::class,
            NotifyLowSmsBalance::class,
            CheckSmsFailureRate::class,
        ]);

        $this->scheduleCommands();
    }

    /**
     * Scheduled from the package rather than the app's Kernel, so the
     * module brings its own schedule and an upstream merge cannot drop it.
     *
     * Delivery reports are POLLED because Beem has no callback for them
     * (8.19). Every ten minutes keeps statuses fresh without hammering the
     * provider — recall each message is one request, so a large batch is
     * spread over several runs by the command's own --limit.
     */
    protected function scheduleCommands(): void
    {
        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);

            if (config('messaging.delivery_reports.enabled', true)) {
                $schedule->command('azimio:sms:poll-delivery-reports')
                    ->everyTenMinutes()
                    ->withoutOverlapping();
            }

            $schedule->command('azimio:sms:notify-low-balance')
                ->dailyAt('08:30')
                ->withoutOverlapping();

            // Catches a failing integration from our side: otherwise a
            // tenant just assumes SMS does not work and says nothing.
            $schedule->command('azimio:sms:check-failure-rate')
                ->hourly()
                ->withoutOverlapping();
        });
    }
}
