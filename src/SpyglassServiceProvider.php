<?php

namespace Keepsuit\Spyglass;

use Illuminate\Auth\Middleware\Authorize as AuthorizeAbility;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpClient;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Alerts\ScheduledMonitor;
use Keepsuit\Spyglass\Commands\AdvisoriesCommand;
use Keepsuit\Spyglass\Commands\DigestCommand;
use Keepsuit\Spyglass\Commands\ExceptionsCommand;
use Keepsuit\Spyglass\Commands\ForgetCommand;
use Keepsuit\Spyglass\Commands\HealthCommand;
use Keepsuit\Spyglass\Commands\HttpCallsCommand;
use Keepsuit\Spyglass\Commands\JobsCommand;
use Keepsuit\Spyglass\Commands\LogsCommand;
use Keepsuit\Spyglass\Commands\MonitorCommand;
use Keepsuit\Spyglass\Commands\NotificationsCommand;
use Keepsuit\Spyglass\Commands\PruneCommand;
use Keepsuit\Spyglass\Commands\RequestTracesCommand;
use Keepsuit\Spyglass\Commands\ResolveCommand;
use Keepsuit\Spyglass\Commands\RetryCommand;
use Keepsuit\Spyglass\Commands\ScheduleCommand;
use Keepsuit\Spyglass\Commands\StatusCommand;
use Keepsuit\Spyglass\Http\Controllers\AlertsController;
use Keepsuit\Spyglass\Http\Controllers\DashboardController;
use Keepsuit\Spyglass\Http\Controllers\MonitoringController;
use Keepsuit\Spyglass\Http\Controllers\OverviewController;
use Keepsuit\Spyglass\Http\Middleware\AcceptJson;
use Keepsuit\Spyglass\Http\Middleware\Authorize;
use Keepsuit\Spyglass\Http\Middleware\CheckCsrfToken;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Storage\Buffer;
use Keepsuit\Spyglass\Support\Sources;
use Monolog\Handler\NoopHandler;
use Monolog\Logger;
use PDO;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class SpyglassServiceProvider extends PackageServiceProvider
{
    /** Connect timeout of the storage, in seconds: without one a server that does not answer holds the process for 30. */
    protected const int STORAGE_TIMEOUT = 2;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-spyglass')
            ->hasConfigFile()
            ->hasMigrations(['create_spyglass_tables', 'create_spyglass_alert_mutes_table'])
            ->hasCommands([
                PruneCommand::class,
                MonitorCommand::class,
                DigestCommand::class,
                StatusCommand::class,
                ExceptionsCommand::class,
                JobsCommand::class,
                ScheduleCommand::class,
                LogsCommand::class,
                HealthCommand::class,
                HttpCallsCommand::class,
                NotificationsCommand::class,
                RequestTracesCommand::class,
                ResolveCommand::class,
                RetryCommand::class,
                ForgetCommand::class,
                AdvisoriesCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(Sources::class);
        $this->app->singleton(Modules::class);
        $this->app->singleton(ScheduledMonitor::class);
        // Apart from the `Http` facade: the application's tracing of its calls would record the URLs, which hold the tokens.
        $this->app->singleton('spyglass.http', fn () => new HttpClient);

        // At register time: a provider booting earlier can log, which resolves the stack.
        if (! config()->has('logging.channels.spyglass')) {
            config()->set('logging.channels.spyglass', ['driver' => 'spyglass']);
        }

        $this->app->singleton(Spyglass::class, function ($app) {
            $config = $app['config'];
            $connection = $config->get('spyglass.storage.connection') ?? $config->get('database.default');

            $storage = $config->get("database.connections.{$connection}");
            $storage = is_string($storage) ? ['url' => $storage] : $storage;
            // A malformed url must fail the connection, not the boot of the application.
            $driver = rescue(fn () => (new ConfigurationUrlParser)->parseConfiguration($storage)['driver'] ?? null, $storage['driver'] ?? null, report: false);

            // A connection of its own keeps writes out of the application's transactions: a rollback
            // or a deadlock on either side must not affect the other. SQLite allows a single writer,
            // so a second connection would wait on the application's own locks.
            if ($driver !== 'sqlite') {
                // Only the drivers known to accept it: an unsupported attribute fails the connection.
                if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
                    $storage['options'] = ($storage['options'] ?? []) + [PDO::ATTR_TIMEOUT => static::STORAGE_TIMEOUT];
                }

                $config->set('database.connections.spyglass', $storage);
                $connection = 'spyglass';
            }

            return new Spyglass(
                connection: $connection,
                cacheStore: $config->get('spyglass.cache') ?? $config->get('cache.default'),
                enabled: (bool) $config->get('spyglass.enabled'),
            );
        });
    }

    public function packageBooted(): void
    {

        // Not through `hasViews()`, which would also offer the view for publishing: the page is internal.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'spyglass');

        // Resolving here pins the connection and cache store names before anything
        // (e.g. tenancy) can switch the application defaults at runtime.
        $spyglass = $this->app->make(Spyglass::class);

        // Even when disabled: a `stack` listing an unknown driver sends every record to the emergency logger
        // instead of its other channels. The logs module replaces it when enabled.
        $this->callAfterResolving('log', function (LogManager $log) {
            // Noop, not Null: a NullHandler stops the record from reaching the channels after it in the stack.
            $log->extend('spyglass', fn () => new Logger('spyglass', [new NoopHandler]));
        });

        if (! config('spyglass.enabled')) {
            return;
        }

        // Before the modules, which read it in their listeners on the same events.
        $this->app->make(Sources::class)->register();

        $this->app->instance(Spyglass::BOOTED, true);

        // Modules first, so their listeners on lifecycle-ending events run before the flush.
        $this->app->make(Modules::class)->boot();

        $this->registerLifecycle($spyglass);
        $this->registerAuthorization();
        $this->registerRoutes();

        // Without a priority it keeps its place in the group, before a session or a throttle that a route adds. Right
        // after the session, or, in an application priority without it, before what follows it in Laravel's own.
        $this->callAfterResolving(HttpKernel::class, function (object $kernel) {
            if ($kernel instanceof Kernel && in_array(StartSession::class, $kernel->getMiddlewarePriority(), true)) {
                $kernel->addToMiddlewarePriorityAfter(StartSession::class, CheckCsrfToken::class);
            } elseif ($kernel instanceof Kernel) {
                $kernel->addToMiddlewarePriorityBefore([
                    ShareErrorsFromSession::class,
                    AuthenticatesRequests::class,
                    ThrottleRequests::class,
                    ThrottleRequestsWithRedis::class,
                    AuthenticatesSessions::class,
                    SubstituteBindings::class,
                    AuthorizeAbility::class,
                ], CheckCsrfToken::class);
            }
        });

        if (config('spyglass.schedule_monitor')) {
            $monitorCron = Monitor::cron();
            $digestAt = (string) config('spyglass.alerts.digest.at', '08:00');
            $digestTimezone = config('spyglass.alerts.digest.timezone') ?? config('app.timezone');

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($monitorCron, $digestAt, $digestTimezone) {
                // The scheduler still runs in maintenance mode.
                $schedule->call(fn () => app(ScheduledMonitor::class)->heartbeat())->name('spyglass:monitor')->cron($monitorCron)->evenInMaintenanceMode();
                // In the background, not to delay the minute's other tasks.
                $schedule->command(DigestCommand::class)->dailyAt($digestAt)->timezone($digestTimezone)->onOneServer()->evenInMaintenanceMode()->runInBackground();
            });

            Event::listen(CommandFinished::class, function (CommandFinished $event) {
                if ($event->command === 'schedule:run') {
                    app(ScheduledMonitor::class)->evaluate();
                }
            });

            // A command that calls `schedule:run` itself fires no event for it.
            $this->app->terminating(fn () => $this->app->resolved(ScheduledMonitor::class) && app(ScheduledMonitor::class)->evaluate());
        }

        if (config('spyglass.schedule_prune')) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command(PruneCommand::class)->daily()->runInBackground();
            });
        }

        if (Advisories::enabled()) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command(AdvisoriesCommand::class)->daily()->runInBackground();
            });
        }
    }

    /**
     * Also at the start of each job, scheduled task and Octane request, so nothing is carried over from a previous
     * lifecycle, except the recent counters of a worker.
     */
    protected function registerLifecycle(Spyglass $spyglass): void
    {
        $flush = fn () => $spyglass->flush();

        // Also ends console commands. Not `CommandFinished`: `Artisan::call()` fires it inside the
        // calling request or job, whose lifecycle still owns the entries.
        $this->app->terminating($flush);

        // After Laravel's own shutdown handler, which reports fatal errors, and after `terminating` callbacks
        // registered later, such as `dispatch()->afterResponse()`.
        register_shutdown_function($flush);

        Event::listen([
            WorkerStopping::class,
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
            ScheduledTaskSkipped::class,
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\RequestTerminated',
        ], $flush);

        // `queue:work --once` fires neither event, so it stores its counters at the end of the job.
        $defersCounters = false;
        Event::listen(WorkerStarting::class, function (WorkerStarting $event) use (&$defersCounters) {
            $blockFor = config("queue.connections.{$event->connectionName}.block_for");
            // `Looping` does not come while the worker waits for a job, and 0 waits forever. A failover connection
            // pops from the connections inside it, whose `block_for` is not read here.
            $defersCounters = config("queue.connections.{$event->connectionName}.driver") !== 'failover'
                && ($blockFor === null || ($blockFor > 0 && $blockFor <= Buffer::COUNTERS_DELAY));
        });
        Event::listen(WorkerStopping::class, function () use (&$defersCounters) {
            $defersCounters = false;
        });

        $flushBetweenJobs = function () use ($spyglass, &$defersCounters): void {
            $defersCounters ? $spyglass->flushUnlessOnlyRecentCounters() : $spyglass->flush();
        };

        // The worker reports a job's exception after `JobAttempted`.
        Event::listen(Looping::class, $flushBetweenJobs);

        // Sync jobs run inside the dispatching lifecycle, which flushes them.
        Event::listen([JobProcessing::class, JobAttempted::class], function (JobProcessing|JobAttempted $event) use ($flushBetweenJobs) {
            if (! $event->job instanceof SyncJob) {
                $flushBetweenJobs();
            }
        });
    }

    protected function registerAuthorization(): void
    {
        $this->callAfterResolving(Gate::class, function (Gate $gate) {
            if (! $gate->has('viewSpyglass')) {
                $gate->define('viewSpyglass', fn ($user = null) => $this->app->environment('local'));
            }
        });
    }

    protected function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        // Outside the dashboard's domain and middleware: an in-cluster scrape uses the pod's own host name.
        Route::prefix(trim((string) config('spyglass.path'), '/').'/monitoring')->name('spyglass.monitoring.')->group(function () {
            foreach (['metrics', 'health'] as $endpoint) {
                if (MonitoringController::enabled($endpoint)) {
                    Route::get($endpoint, [MonitoringController::class, $endpoint])
                        ->name($endpoint)
                        ->middleware(config("spyglass.monitoring.{$endpoint}.middleware", []));
                }
            }
        });

        Route::domain(config('spyglass.domain'))
            ->prefix(config('spyglass.path'))
            ->middleware([...config('spyglass.middleware', []), Authorize::class])
            ->name('spyglass.')
            ->group(function () {
                Route::get('/', [DashboardController::class, 'index'])->name('index');
                Route::get('assets/{file}', [DashboardController::class, 'asset'])->name('asset');

                Route::prefix('api')->middleware(AcceptJson::class)->name('api.')->group(function () {
                    // The overview leads the list: the dashboard opens on its first entry.
                    Route::get('/', fn (Modules $modules) => ['modules' => [
                        ['key' => 'overview', 'label' => 'Overview'],
                        ['key' => 'alerts', 'label' => 'Alerts'],
                        ...collect($modules->enabled())->map(fn (string $class, string $name) => ['key' => $name, 'label' => $class::label()])->values()->all(),
                    ]])->name('modules');

                    Route::get('overview', [OverviewController::class, 'index'])->name('overview');

                    Route::prefix('alerts')->name('alerts.')->group(function () {
                        Route::get('/', [AlertsController::class, 'index'])->name('index');
                        Route::middleware(CheckCsrfToken::class)->group(function () {
                            Route::post('{condition}/{hash}/mute/{duration}', [AlertsController::class, 'mute'])->name('mute');
                            Route::post('{condition}/{hash}/unmute', [AlertsController::class, 'unmute'])->name('unmute');
                        });
                    });

                    app(Modules::class)->routes();
                });

                // Client-side routes. Unknown API paths stay JSON 404s.
                Route::get('{view}', [DashboardController::class, 'index'])->where('view', '(?!api(/|$)|assets/|monitoring(/|$)).*')->name('view');
            });
    }
}
