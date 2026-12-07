<?php

namespace Keepsuit\Spyglass;

use Illuminate\Auth\Middleware\Authorize as AuthorizeAbility;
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
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Keepsuit\Spyglass\Commands\ExceptionCommand;
use Keepsuit\Spyglass\Commands\ExceptionsCommand;
use Keepsuit\Spyglass\Commands\ForgetCommand;
use Keepsuit\Spyglass\Commands\JobsCommand;
use Keepsuit\Spyglass\Commands\LogsCommand;
use Keepsuit\Spyglass\Commands\MonitorCommand;
use Keepsuit\Spyglass\Commands\PruneCommand;
use Keepsuit\Spyglass\Commands\ResolveCommand;
use Keepsuit\Spyglass\Commands\RetryCommand;
use Keepsuit\Spyglass\Commands\ScheduleCommand;
use Keepsuit\Spyglass\Commands\StatusCommand;
use Keepsuit\Spyglass\Http\Controllers\DashboardController;
use Keepsuit\Spyglass\Http\Controllers\MonitoringController;
use Keepsuit\Spyglass\Http\Controllers\OverviewController;
use Keepsuit\Spyglass\Http\Middleware\AcceptJson;
use Keepsuit\Spyglass\Http\Middleware\Authorize;
use Keepsuit\Spyglass\Http\Middleware\CheckCsrfToken;
use Keepsuit\Spyglass\Http\Middleware\EnsureModuleEnabled;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Sources;
use Monolog\Handler\NoopHandler;
use Monolog\Logger;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class SpyglassServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-spyglass')
            ->hasConfigFile()
            ->hasMigrations(['create_spyglass_tables', 'create_spyglass_alerts_table'])
            ->hasCommands([
                PruneCommand::class,
                MonitorCommand::class,
                StatusCommand::class,
                ExceptionsCommand::class,
                ExceptionCommand::class,
                JobsCommand::class,
                ScheduleCommand::class,
                LogsCommand::class,
                ResolveCommand::class,
                RetryCommand::class,
                ForgetCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(Sources::class);

        // At register time: a provider booting earlier can log, which resolves the stack.
        if (! config()->has('logging.channels.spyglass')) {
            config()->set('logging.channels.spyglass', ['driver' => 'spyglass']);
        }

        $this->app->singleton(Spyglass::class, function ($app) {
            $config = $app['config'];
            $connection = $config->get('spyglass.storage.connection') ?? $config->get('database.default');

            // A connection of its own keeps writes out of the application's transactions: a rollback
            // or a deadlock on either side must not affect the other. SQLite allows a single writer,
            // so a second connection would wait on the application's own locks.
            if ($config->get("database.connections.{$connection}.driver") !== 'sqlite') {
                $config->set('database.connections.spyglass', $config->get("database.connections.{$connection}"));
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
        foreach ($spyglass->modules() as $module) {
            $module->boot();
        }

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
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                // The scheduler still runs in maintenance mode: its heartbeat must not go stale. In the background:
                // its work must not delay the other tasks of the minute.
                $schedule->command(MonitorCommand::class)->everyMinute()->evenInMaintenanceMode()->runInBackground();
            });
        }

        if (config('spyglass.schedule_prune')) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command(PruneCommand::class)->daily();
            });
        }
    }

    /**
     * Flush at the end of each request, job, console command, scheduled task and worker loop, and at the
     * start of each job, scheduled task and Octane request so nothing is carried over from a previous lifecycle.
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
            // The worker reports a job's exception after `JobAttempted`.
            Looping::class,
            WorkerStopping::class,
            ScheduledTaskStarting::class,
            ScheduledTaskFinished::class,
            ScheduledTaskFailed::class,
            ScheduledTaskSkipped::class,
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\RequestTerminated',
        ], $flush);

        // Sync jobs run inside the dispatching lifecycle, which flushes them.
        Event::listen([JobProcessing::class, JobAttempted::class], function (JobProcessing|JobAttempted $event) use ($spyglass) {
            if (! $event->job instanceof SyncJob) {
                $spyglass->flush();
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

        // Without the dashboard's domain, middleware and gate: an in-cluster scrape reaches the service by its own
        // host name, and the endpoints check their token themselves, statelessly.
        Route::prefix(trim((string) config('spyglass.path'), '/').'/monitoring')
            ->middleware(config('spyglass.monitoring.middleware', []))
            ->name('spyglass.monitoring.')->group(function () {
                foreach (['metrics', 'health'] as $endpoint) {
                    if (MonitoringController::token($endpoint) !== null) {
                        Route::get($endpoint, [MonitoringController::class, $endpoint])->name($endpoint);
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
                    Route::get('/', fn (Spyglass $spyglass) => ['modules' => [
                        ['key' => 'overview', 'label' => 'Overview'],
                        ...array_map(fn (string $module) => ['key' => $module, 'label' => Str::headline($module)], array_keys($spyglass->modules())),
                    ]])->name('modules');

                    Route::get('overview', [OverviewController::class, 'index'])->name('overview');

                    // Disabled and shipped modules too: routes are registered once, and may be cached, while the
                    // middleware reads the config at request time.
                    foreach (Spyglass::allModuleClasses() as $class) {
                        $name = $class::name();
                        $group = "spyglass.api.{$name}.";
                        $root = trim(Route::getLastGroupPrefix(), '/')."/{$name}";

                        Route::prefix($name)
                            ->name("{$name}.")
                            ->middleware([EnsureModuleEnabled::class.':'.$name, CheckCsrfToken::class])
                            ->group(fn () => app($class)->routes());

                        // A route without a name of its own takes the group's, trailing dot included: only the first
                        // read at the module root keeps one, so no two routes share it.
                        $named = false;

                        foreach (Route::getRoutes()->getRoutes() as $route) {
                            if ($route->getName() === $group) {
                                $action = $route->getAction();
                                unset($action['as']);
                                $isRoot = ! $named && $route->uri() === $root && in_array('GET', $route->methods(), true);
                                $route->setAction($isRoot ? ['as' => "spyglass.api.{$name}"] + $action : $action);
                                $named = $named || $isRoot;
                            }
                        }
                    }

                    // Names were indexed as each route was added, before the renames above.
                    Route::getRoutes()->refreshNameLookups();
                });

                // Client-side routes. Unknown API paths stay JSON 404s.
                Route::get('{view}', [DashboardController::class, 'index'])->where('view', '(?!api(/|$)|assets/|monitoring(/|$)).*')->name('view');
            });
    }
}
