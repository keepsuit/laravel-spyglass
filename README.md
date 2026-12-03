# Spyglass: lightweight monitoring dashboard for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/keepsuit/laravel-spyglass.svg?style=flat-square)](https://packagist.org/packages/keepsuit/laravel-spyglass)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/keepsuit/laravel-spyglass/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/keepsuit/laravel-spyglass/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/keepsuit/laravel-spyglass/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/keepsuit/laravel-spyglass/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)

Spyglass is one dashboard for a Laravel application in production: scheduled tasks, queues, exceptions, logs and health checks. It is meant to replace Telescope, Horizon's dashboard and Pulse with something that is safe to keep enabled in production.

> [!NOTE]
> Spyglass is in its `0.x` releases: a minor version can include breaking changes. Read the [changelog](CHANGELOG.md) before upgrading.

- **Low overhead.** Entries are buffered in memory and written in one batch at the end of each request, job or command. Nothing is pushed to the queue, and a storage failure never breaks the application.
- **Driver agnostic.** Data comes from Laravel events, so queue metrics are the same with `queue:work` and with Horizon. Redis is not required.
- **Multi-tenant aware.** Chosen [Context](https://laravel.com/docs/context) keys are stored with every entry, and a resolver turns them into a scope to filter by, for example the current tenant.
- **Everything optional.** Each module can be turned off.
- **Ready for coding agents.** Console commands, a [Laravel Boost](https://github.com/laravel/boost) skill and browser tools give an agent the same reports as the dashboard.

## Contents

- [Modules](#modules)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Stored data](#stored-data)
- [Coding agents](#coding-agents)
- [Known limitations](#known-limitations)
- [Development](#development)

## Modules

| Module | Shows |
|---|---|
| **Schedule** | Every scheduled task with its last run, duration, outcome and output, the next run and missed runs |
| **Queue** | Queued, processed, failed, released and timed out jobs per queue and job class, pending, running and delayed sizes, failed jobs with retry and delete |
| **Exceptions** | Exceptions grouped by class and location, with their occurrences, sources and trace, first and last seen, resolve, and reopen on a new occurrence |
| **Logs** | What the application logs at `warning` and above through the `spyglass` channel |
| **Health** | Database and cache latency, pending jobs per queue, debug mode in production, PHP, Laravel and package versions, the deployed version |

Not available yet: scheduler and queue heartbeats, alerts, on-demand request tracing, and an API for custom modules.

## Requirements

- PHP 8.3+
- Laravel 12.41+ or 13
- MySQL/MariaDB, PostgreSQL or SQLite. SQL Server is not supported.

## Installation

Install the package with Composer:

```bash
composer require keepsuit/laravel-spyglass
```

Publish and run the migration, which creates every Spyglass table:

```bash
php artisan vendor:publish --tag="spyglass-migrations"
php artisan migrate
```

The tables are created on the `SPYGLASS_DB_CONNECTION` connection, or on the default connection when it is not set. In a multi-tenant application, keep the migration with the central migrations (for example `database/migrations`, not a tenant migrations path): Spyglass stores the entries of every tenant in one place, filterable by scope.

Optionally publish the config file:

```bash
php artisan vendor:publish --tag="spyglass-config"
```

### Authorization

The dashboard is served at `/spyglass` (`SPYGLASS_PATH`, optionally on `SPYGLASS_DOMAIN`) and is open only in the `local` environment until you define the `viewSpyglass` gate, for example in `AppServiceProvider::boot()`:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewSpyglass', fn (User $user) => $user->is_admin);
```

To decide from the request instead, pass a callback to `Spyglass::auth()`. It replaces the gate:

```php
use Illuminate\Http\Request;
use Keepsuit\Spyglass\Facades\Spyglass;

Spyglass::auth(fn (Request $request) => $request->user()?->is_admin === true);
```

The dashboard routes use the `middleware` option, `web` by default. The actions check the CSRF token, so the middleware must start the session. The dashboard assets ship prebuilt in the package, so there is nothing to publish.

### Logs

Spyglass declares a `spyglass` log channel, and records logs only when that channel is in the stack the application logs to. With the default `config/logging.php`, set both variables in `.env`:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=stderr,spyglass
```

`LOG_CHANNEL` must be `stack`. With another channel, for example `LOG_CHANNEL=stderr`, `LOG_STACK` is ignored and nothing reaches Spyglass. Keep in `LOG_STACK` the channels the application already writes to: `stderr` here, `single` in the default configuration.

With a customised `config/logging.php`, add the channel to the stack instead:

```php
'stack' => ['driver' => 'stack', 'channels' => ['stderr', 'spyglass']],
```

## Configuration

Every option is described in [`config/spyglass.php`](config/spyglass.php). `SPYGLASS_ENABLED=false` turns Spyglass off entirely: no listeners, routes or schedules.

### Modules

Modules are listed in `spyglass.modules`, keyed by class, in dashboard order. Each one can be turned off with its `SPYGLASS_<MODULE>_ENABLED` variable, for example `SPYGLASS_LOGS_ENABLED=false`.

A module missing from a published config file is disabled. After an upgrade that adds a module, copy its entry from the package config to enable it.

### Scope

List the Context keys to store with every entry in `context`, then derive a scope from them in a service provider. Hidden Context is never stored.

```php
// config/spyglass.php
'context' => ['tenant_id'],
```

```php
use Keepsuit\Spyglass\Facades\Spyglass;

Spyglass::resolveScopeUsing(fn (array $context) => isset($context['tenant_id'])
    ? "tenant:{$context['tenant_id']}"
    : null);
```

The exceptions, queue and logs pages can then be filtered by scope, and the console commands take `--scope`. Queue counters are kept per scope only with the `aggregate_by_scope` option of the queue module, which adds a row per active scope.

To show names instead of ids, return a label for each scope. The callback receives the scopes on the page; a scope without a label is shown as it is.

```php
Spyglass::resolveScopeLabelsUsing(fn (array $scopes) => Tenant::query()
    ->whereIn('id', array_map(fn (string $scope) => Str::after($scope, 'tenant:'), $scopes))
    ->pluck('name', 'id')
    ->mapWithKeys(fn ($name, $id) => ["tenant:{$id}" => $name])
    ->all());
```

### Exceptions

An exception is located, and grouped, at its first frame of application code outside `vendor/`. When an error thrown inside a package reads better in that package, for example a CMS in `vendor/` that the application wraps, list the package in the `application_packages` option of the exceptions module. `*` is allowed:

```php
'application_packages' => ['acme/cms', 'acme-modules/*'],
```

The files of those packages then count as application code. After you add a package, the exceptions thrown inside it form new groups: the old groups receive no more occurrences and are pruned with their retention.

Query string values are stored as `***`, except for the keys listed in `query_allowlist`.

### Storage and cache

Entries are written through a copy of the storage connection, registered as `spyglass`, so they stay outside the application's transactions: a rollback or a deadlock on either side does not affect the other. On SQLite, which allows a single writer, the connection itself is used. The connection and the cache store are resolved once at boot, so switching the defaults at runtime (for example to per-tenant databases) does not affect them.

The cache throttles repeated exceptions and log messages across processes, and holds queue sizes for a few seconds. Set `SPYGLASS_CACHE_STORE=array` to keep it per process. `SPYGLASS_CACHE_STORE=null` does not disable it: `env()` reads it as `null`, which selects the application's default store.

With stancl/tenancy, set `SPYGLASS_CACHE_STORE` to a store that its `CacheTenancyBootstrapper` does not separate per tenant. In practice this is often the `database` store on the central connection, with which the throttle holds per process only (see [Known limitations](#known-limitations)).

### Pruning

`spyglass:prune` deletes the entries older than each module's retention, and is scheduled daily. To run it on your own schedule, set `schedule_prune` to `false` and schedule the command yourself:

```php
Schedule::command('spyglass:prune')->dailyAt('03:00');
```

## Stored data

Spyglass never stores job payloads, query bindings or the driver message of query errors: only their SQLSTATE, the driver error code and the SQL with placeholders. It masks query string values unless they are allowed by `query_allowlist`.

It does store exception messages, the authenticated user id of an occurrence, log messages with their context, and the configured Context keys. These can hold personal data, so treat the Spyglass tables like application logs for retention and access.

## Coding agents

Spyglass gives a coding agent the same reports as the dashboard, from the console or from the browser. Spyglass never calls an AI model itself.

### Console commands

| Command | Shows |
|---|---|
| `spyglass:status` | What needs attention in each enabled module: unresolved exceptions, failed jobs and warning+ logs in the last 24 hours, failing scheduled tasks and health checks |
| `spyglass:exceptions` | Exception groups (`--since`, `--scope`, `--unresolved`, `--limit`) |
| `spyglass:exception {fingerprint}` | An exception with its application frames, sources and latest occurrences (`--scope`, `--limit`, default 5) |
| `spyglass:jobs --failed` | Failed jobs, or one with `spyglass:jobs {uuid}` |
| `spyglass:schedule --failed` | Scheduled tasks whose last run failed or was interrupted, or that missed a run, or one with its last failed run with `spyglass:schedule {key}` |
| `spyglass:logs` | Log entries at `--level` (default `warning`) and above (`--since`, `--scope`, `--limit`) |
| `spyglass:retry {uuid}`, `spyglass:forget {uuid}` | Retries or deletes a failed job, as the dashboard does. Laravel's `queue:retry` and `queue:forget` leave the job in the Spyglass list until it is pruned |
| `spyglass:resolve {fingerprint}` | Resolves an exception in every scope, or reopens it with `--reopen` |

The read commands print compact Markdown, or JSON with `--json`. Lists default to 20 items from the last 24 hours: `--since` takes `30m`, `24h`, `7d` or a date, and `--limit` goes up to 100. Long messages are cut at 1000 characters. The commands show only what the dashboard shows: of a job payload, only its retry and timeout settings.

### Laravel Boost skill

The package ships a [Laravel Boost](https://github.com/laravel/boost) skill, `spyglass`, in `resources/boost/skills`. It points the agent at `spyglass:status --json` first.

The commands read the database of the environment they run in. Document in the application's `AGENTS.md` how to run Artisan in production, for example a `kubectl exec` or `ssh` prefix: the skill tells the agent to look for it there.

### In the dashboard

The same reports are available from the browser, behind the same authorization:

- **JSON API.** The read endpoints under `/spyglass/api` (`overview`, `exceptions`, `exceptions/{fingerprint}`, `queue`, `queue/failed-jobs/{uuid}`, `schedule`, `schedule/{key}`, `logs`) answer `?format=agent` with the report of the matching command, and `?format=agent-markdown` with its Markdown. They take the command options as query values: `since`, `scope`, `limit`, `unresolved`, `failed`, `level`.
- **Copy prompt.** The pages of an exception, of a failed job and of a scheduled task whose last run failed or was interrupted have a "Copy prompt" button. It copies an instruction and the Markdown report of the page, within the page's scope filter, to paste into a coding agent. A failed job missing from the Spyglass index, because it failed before the queue module was enabled, has no report and no "Copy prompt".
- **WebMCP tools.** When the browser exposes [WebMCP](https://github.com/webmachinelearning/webmcp) (`document.modelContext`), the dashboard registers tools for the enabled modules: `spyglass_status`, `spyglass_list_exceptions`, `spyglass_get_exception`, `spyglass_failed_jobs`, `spyglass_schedule` and `spyglass_search_logs` to read, and `spyglass_resolve_exception`, `spyglass_reopen_exception`, `spyglass_retry_job` and `spyglass_forget_job` to write. Each write asks the user to confirm in the page first. Without WebMCP the dashboard is unchanged.

## Known limitations

- Exceptions with their own `report()` method, or stopped by an application `reportable` callback registered earlier (returning `false` or calling `stop()`), are not recorded.
- With a `database` cache store, occurrences and log entries are throttled per process only, so several processes can store the same one in a minute, and a cache query inside an open transaction could abort it on PostgreSQL. With stancl/tenancy this is often the store in use: see [Storage and cache](#storage-and-cache).
- A process killed by a signal loses the entries still in memory. Queue workers stop gracefully on `SIGTERM` and lose nothing; a scheduled task interrupted this way loses its logs and exceptions, and its run shows as interrupted after `interrupted_after`. To try Spyglass from tinker, run `php artisan tinker --execute="..."` or leave the session with `exit`.
- With a scope filter, exception counts are approximate (a lower bound), and resolving or reopening an exception applies to every scope.
- `Bus::batch()` on the `database` queue driver does not fire `JobQueued`, so the `queued` counter undercounts batched jobs there.

<details>
<summary>Edge cases</summary>

#### Schedule

- On Laravel 12, a background run skipped for overlap mid-execution shows as interrupted.
- On Laravel 12, a sub-minute task skipped for overlap right after a failed execution can be recorded as failed.
- On Laravel 12, a task skipped by `onOneServer` on the losing host emits no skip event.
- Concurrent runs appending to the same output file can capture each other's output.
- Identical tasks sharing a mutex but writing to different output files can store each other's output.
- During a rolling deploy, a host still running the old code can republish the previous cron expression until it stops.
- Sub-minute slots are computed as aligned to the start of the minute.
- Successful runs of sub-minute tasks are not stored as runs, only as the last run of the task: a crash during one shows as a missed run, not as an interrupted one. The `source_id` of entries from those runs points to no run.
- A background task whose `after()` callback throws is never closed by `schedule:finish`, so its run shows as interrupted.
- A task left out because the application was down is reported as missed when a task of the same tick brings the application back up.
- The task list shows at most 1000 tasks.
- Scheduled tasks with the same command, description or closure line share one row, as one task at several times. Jobs of the same class are told apart only by constructor arguments kept in a property of the same name, and objects only by their class.
- With the schedule module disabled, exceptions and logs of scheduled tasks have the `schedule:run` command as their source, not the task.

#### Queue

- The `Pending` card reads the queue backend at request time, cached for a few seconds: it has no history.
- On SQLite, a worker timeout inside an open database transaction loses the counters of that attempt.
- A worker started directly on the target of a queue forward (`Queue::forward('a', 'b')`, worker on `b`) counts the attempts under `b`, while `queued` is counted under `a`.

#### Exceptions

- A manual `Log::error(..., ['exception' => $e])` after `report($e)` is skipped as already recorded.
- With a scope filter, the exception list and page take counts, last seen and message from the occurrences stored in that scope, throttled per exception and scope and pruned after their retention. The sources of an exception are counted across scopes: its page shows them unfiltered.
- An exception thrown in the `catch()` callback of a queued closure is located in the closure's file, at a wrong line.
- Exceptions of queued closures run synchronously (`sync` driver, `dispatchSync()`) are located at the `dispatch()` call, not at the throw.
- Closures run by `Concurrency::run()` with the `process` driver are not supported: their exceptions are located in `artisan`.

</details>

## Development

Run the PHP tests with:

```bash
composer test
```

The dashboard is a React application in `resources/js`. CI builds it into `dist/` and commits the build on `main`; pull requests never carry `dist/`, which is ignored. Build it locally to try a change in an application:

```bash
npm install
npm run build   # or `npm run dev` to rebuild on change
npm test
```

To look at it with demo data for every module, serve the Testbench workbench and open http://localhost:8000/spyglass:

```bash
composer serve   # builds a SQLite database, seeds it and starts the server
composer build   # reseeds without restarting: the demo data is relative to now
```

The workbench lives in `workbench/`: `WorkbenchServiceProvider` opens the gate and resolves a tenant scope, and `DatabaseSeeder` writes the demo data. With `npm run dev` running in another terminal, reloading the page picks up frontend changes.

## Changelog

See the [changelog](CHANGELOG.md) for what has changed in each release.

## Credits

- [Fabio Capucci](https://github.com/cappuc)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
