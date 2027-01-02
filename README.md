# Spyglass: lightweight monitoring dashboard for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/keepsuit/laravel-spyglass.svg?style=flat-square)](https://packagist.org/packages/keepsuit/laravel-spyglass)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/keepsuit/laravel-spyglass/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/keepsuit/laravel-spyglass/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/keepsuit/laravel-spyglass/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/keepsuit/laravel-spyglass/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)

Spyglass is one dashboard for a Laravel application in production: scheduled tasks, queues, exceptions, logs, failed HTTP calls, request traces, mail and notification sends and health checks. It is meant to replace Telescope, Horizon's dashboard and Pulse with something that is safe to keep enabled in production.

- **Low overhead.** Entries are buffered in memory and written in one batch at the end of each request, job or command. Between jobs, a queue worker writes the job counters at most every 5 seconds. Nothing is pushed to the queue, and a storage failure never breaks the application.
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
- [Custom modules](#custom-modules)
- [Coding agents](#coding-agents)
- [Known limitations](#known-limitations)
- [Development](#development)

## Modules

| Module | Shows |
|---|---|
| **Schedule** | Every scheduled task with its last run, duration, outcome and output, the next run and missed tasks |
| **Queue** | Queued, processed, failed, released and timed out jobs per queue and job class, pending, running and delayed sizes, the age of the oldest pending job and stuck queues, failed jobs with retry and delete |
| **Exceptions** | Exceptions grouped by class and location, with their occurrences, sources and trace, first and last seen, whether they are ongoing and how often they occur, resolve, and reopen on a new occurrence |
| **Logs** | What the application logs at `warning` and above through the `spyglass` channel |
| **HTTP calls** | Outgoing calls of Laravel's HTTP client that fail, grouped by method, host and status, with their path, duration and sources |
| **Request traces** | Off by default. Everything that happens in the HTTP requests chosen by a trace rule of the dashboard or by `Spyglass::traceWhen()`: queries with their bindings, logs at every level, exceptions, outgoing HTTP calls, mails and queued jobs, on a timeline |
| **Notifications** | Off by default. Every mail and notification sent, failed or skipped, on every channel, with its class, subject and masked recipients, to debug sending |
| **Health** | Database and cache latency, pending jobs per queue (with the Queue module), debug mode in production, PHP, Laravel and package versions, the deployed version, the checks of custom modules, and, once enabled, the security advisories of the installed packages |

Spyglass also sends [alerts](#alerts) by mail, Telegram, Google Chat, Slack or any Laravel notification channel. [Monitoring endpoints](#monitoring-endpoints) give uptime monitors a health endpoint and Prometheus a metrics endpoint to scrape. An application or a package can add its own module with the experimental [custom module API](#custom-modules).

## Requirements

- PHP 8.3+
- Laravel 12.41+ or 13
- MySQL/MariaDB, PostgreSQL or SQLite. SQL Server is not supported.

## Installation

Install the package with Composer:

```bash
composer require keepsuit/laravel-spyglass
```

Publish and run the migrations, which create every Spyglass table:

```bash
php artisan vendor:publish --tag="spyglass-migrations"
php artisan migrate
```

When upgrading, publish the tag again and run `php artisan migrate`: it adds the migrations of the new version, if any, and leaves those already published as they are. A `0.x` installation upgrades to 0.6 and runs its migrations before upgrading to 1.0. The [changelog](CHANGELOG.md) lists the steps of each version.

The tables are created on the `SPYGLASS_DB_CONNECTION` connection, or on the default connection when it is not set. In a multi-tenant application, keep the migration with the central migrations (for example `database/migrations`, not a tenant migrations path): Spyglass stores the entries of every tenant in one place, filterable by scope.

Optionally publish the config file:

```bash
php artisan vendor:publish --tag="spyglass-config"
```

To index the failed jobs already in the failer (`database-uuids` and `file` only), run `php artisan spyglass:prune` once.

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

Modules are listed in `spyglass.modules`, keyed by class, in dashboard order. Each one can be turned on or off with its variable: `SPYGLASS_SCHEDULE_ENABLED`, `SPYGLASS_QUEUE_ENABLED`, `SPYGLASS_EXCEPTIONS_ENABLED`, `SPYGLASS_LOGS_ENABLED`, `SPYGLASS_HTTP_CALLS_ENABLED`, `SPYGLASS_REQUEST_TRACES_ENABLED`, `SPYGLASS_NOTIFICATIONS_ENABLED` and `SPYGLASS_HEALTH_ENABLED`, for example `SPYGLASS_LOGS_ENABLED=false`.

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

The exceptions, queue, logs and HTTP calls pages can then be filtered by scope, and the console commands take `--scope`. Queue counters are kept per scope only with the `counters_by_scope` option of the queue module, which adds a row per active scope.

To show names instead of ids, return a label for each scope. The callback receives the scopes on the page; a scope without a label is shown as it is.

```php
Spyglass::resolveScopeLabelsUsing(fn (array $scopes) => Tenant::query()
    ->whereIn('id', array_map(fn (string $scope) => Str::after($scope, 'tenant:'), $scopes))
    ->pluck('name', 'id')
    ->mapWithKeys(fn ($name, $id) => ["tenant:{$id}" => $name])
    ->all());
```

### Exceptions

An exception is located, and grouped, at its first frame of application code outside `vendor/`. The entry points (`artisan` and `index.php` in the public path) do not count as calling frames, because every request or command passes through them; an exception thrown in an entry point is still located there. Without another frame of application code, the exception is located where it was thrown. When an error thrown inside a package reads better in that package, for example a CMS in `vendor/` that the application wraps, list the package in the `application_packages` option of the exceptions module. `*` is allowed:

```php
'application_packages' => ['acme/cms', 'acme-modules/*'],
```

The files of those packages then count as application code. After you add a package, the exceptions thrown inside it form new groups: the old groups receive no more occurrences and are pruned with their retention. The same happens to the groups located at an entry point, which earlier versions created for exceptions thrown in vendor code.

Query string values are stored as `***`, except for the keys listed in `query_allowlist`.

### HTTP calls

The HTTP calls module records the failed calls of Laravel's HTTP client (`Http::get()` and the like): a connection failure, recorded with the status `connection`, or a response whose status is at or above `min_status`. The default, `500`, records server errors; set `400` to include client errors. Every attempt counts: with `retry(3)`, three failed attempts are three failed calls.

Each failed call keeps its method, host (with the port when it is not the scheme's default), path, query string, status, duration and source. Query string values are stored as `***`, except for the keys listed in the module's own `query_allowlist`. Request and response bodies and headers are never stored. Failed calls are grouped by method, host and status: the path stays on each call, so ids in URLs do not split a group. As log entries, they are stored at most once a minute per group, scope and source, and at most 100 per request, job or task, while the counts of their sources stay exact.

Calls made with Guzzle or another client directly are not recorded. A call made with `->throw()` whose exception the application does not handle is also recorded as an exception occurrence: the occurrence links to its failed call, and the failed call to its exception group, when both are stored. That occurrence's message is Laravel's: it includes the start of the response body (120 characters by default, all of it with `dontTruncateExceptions()`). The duration of a connection failure is known only with Guzzle 7, which reports it.

The `http-calls.failing` alert condition alerts for each group with failed calls in 3 distinct minutes within 15 minutes, at most once a day per group, and counts its minutes with failed calls in the daily digest: set `alerts.failing` to `false` in the module options to turn it off, or raise its threshold (see [Alerts](#alerts)). Failed calls and their sources are kept for `retention.calls` days, 7 by default.

### Request traces

The request traces module records everything that happens in chosen HTTP requests, so a problem that only one user or one tenant meets can be seen in production. It is off by default: set `SPYGLASS_REQUEST_TRACES_ENABLED=true`, or `enabled` in its entry of `spyglass.modules`.

A request is traced when a trace rule matches it, or when the `Spyglass::traceWhen()` callback accepts it:

- **Trace rules** are created, edited and deleted in the "Trace rules" table of the module's page, the first two in a dialog. A pattern starting with `/` matches the path or the route URI (`/orders/*`, `/orders/{order}`), any other the route name (`orders.*`); `*` matches any part. A rule can be limited to one user id and one scope, and stops after its minutes (60 by default) or once it has kept its maximum of request traces (50 by default). Changing a rule replaces its pattern, user and scope, restarts its expiry when minutes are given and keeps its count of request traces.
- **`traceWhen()`** covers what a rule cannot express. It receives the request once it is routed.

Each request trace says what chose it: the number of its rule, such as `#3`, with the pattern on hover, or `Code` for `traceWhen()`. Agent reports give `traced_by` (`rule #3` or `code`) and the rule's pattern.

```php
use Illuminate\Http\Request;
use Keepsuit\Spyglass\Facades\Spyglass;
use Symfony\Component\HttpFoundation\Response;

Spyglass::traceWhen(fn (Request $request) => $request->hasHeader('X-Debug-Trace'));

// Keep only the failing ones, once the response is sent.
Spyglass::keepTraceWhen(fn (Request $request, Response $response) => $response->getStatusCode() >= 500);
```

Recording starts when the route is matched: queries run by global middleware before that are not traced. The user and the scope of a rule are checked when the request ends, once the session user is known, then `keepTraceWhen()`; a request trace that fails either is discarded. The dashboard's own requests are never traced.

A request trace holds the request's route, status, duration, user and scope, its headers with those of `mask_headers` stored as `***`, and a timeline of trace events: queries with their bindings (strings cut at 256 characters, binary values replaced with their size) except those on the Spyglass connection, log messages at every level, even without the `spyglass` channel in the stack, exceptions linked to their exception group, outgoing HTTP calls of Laravel's HTTP client without headers or bodies and with masked query strings, mails with their subject and recipients, and queued jobs with their class and queue. The occurrences, log entries, failed calls and sends recorded during the request share its uuid as their source id: the trace lists them, and an occurrence links to its trace. `spyglass:request-traces` and the [agent reports](#coding-agents) show request traces without the query bindings, request headers and body, and mail recipients, which stay on the dashboard.

With `capture_body` on, the request body is stored too, at most 16 KB: the values of `mask_keys` become `***` at any depth, matched case-insensitively, and files are reduced to their name, type and size. Setting `mask_headers` or `mask_keys` replaces the default list.

At most `per_minute` request traces (10) are kept each minute and at most `max_events` trace events (500) each, the others counted as dropped. Request traces are kept for `retention.traces` days, 1 by default, and expired rules are pruned with them. Active rules are read from the cache once per request while the module is enabled: with several servers, use a shared cache store, or a rule reaches only the server that cached it last. The store is the one set by `SPYGLASS_CACHE_STORE`, the application's default without it (see [Storage and cache](#storage-and-cache)). With the `database` store that read is a query. With a store kept per process, such as `array`, each PHP-FPM request reads the rules from their table, and an Octane worker keeps the rules it read until the first one expires, or for good when it read none, without seeing those added since. With `rules` set to `false` (`SPYGLASS_REQUEST_TRACES_RULES=false`), only `traceWhen()` chooses the requests to trace: no cache read, no rules on the page, and their endpoints answer 404.

### Notifications

The Notifications module, off by default (`SPYGLASS_NOTIFICATIONS_ENABLED=true`), records a send for every mail and every notification handed to a channel: a `Mailable` or a mail sent with `Mail::send()`, and a notification on each of its channels, `mail`, `database`, Slack or any other. A notification sent by mail is one send on the `mail` channel, not two. Each send has an outcome:

- `sent`: Laravel handed it to the mail transport or the channel, which does not mean it was delivered. A mail notification to a notifiable without a mail address is `sent` too, with no recipients: Laravel's mail channel sends nothing and still reports it sent;
- `failed`: the channel threw, linked to the exception group of the exception it threw (the exception is reported as usual);
- `skipped`: the notification's `shouldSend()`, or a `NotificationSending` listener, declined it. Only on Laravel 13: Laravel 12 fires no event for it, so a skipped send is not recorded.

A plain mailable is only ever `sent`: Laravel signals no failure for it, and a failed transport shows up as an exception occurrence only.

A send keeps its class, channel, outcome, subject, mailer, notifiable (a model as `App\Models\User#42`) and source, never the body, the headers or the attachments. Mail addresses (to, cc and bcc) are stored lowercase and masked, as `m***@example.com`. With `recipients` set to `full` (`SPYGLASS_NOTIFICATIONS_RECIPIENTS=full`) they are stored whole and the page can search an exact address: storing them is a privacy decision of the application. On the other channels only the notifiable is stored, never the route of an on-demand notification (`Notification::route()`): webhook URLs, phone numbers and tokens are secrets or personal data.

At most 100 sends are stored per request, job, scheduled task or minute: the page's counts per hour and per class include the others. `Spyglass::recordSendWhen()` chooses the sends recorded. It receives a `Keepsuit\Spyglass\Modules\Notifications\Send` with `class`, `channel`, `outcome`, `notifiable` and the unmasked `recipients`; a send it rejects is neither stored nor counted:

```php
use App\Notifications\InvoicePaid;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Notifications\Send;

// Only the invoices, while debugging how they are sent.
Spyglass::recordSendWhen(fn (Send $send) => $send->class === InvoicePaid::class);
```

The page lists the sends, filtered by outcome, class, channel, scope and, with `full`, recipient, with the counts per outcome and the classes sent the most. A send's own page shows its subject, recipients and notifiable; the list shows the recipients only with `full`. Recipients never leave the dashboard: `spyglass:notifications` and the [agent reports](#coding-agents) show sends without their mail addresses or notifiable. A [request trace](#request-traces) lists the sends recorded during its request. Sends and their counts are kept for `retention.sends` days, 7 by default.

### Security advisories

The Health module can show the security advisories published on Packagist for the installed versions of the application's packages. It is off by default, as it sends the names of the installed packages to packagist.org:

```dotenv
SPYGLASS_HEALTH_ADVISORIES_ENABLED=true
```

`spyglass:advisories` reads the installed packages from Composer's `InstalledVersions`, leaving out the dev requirements and the metapackages, and posts their names, never their versions, to `https://packagist.org/api/security-advisories/`, 500 per request. The versions are matched locally against each advisory's affected versions, as `composer audit` does: neither the Composer binary nor `composer.lock` is needed in production, only outbound access to packagist.org. The command is scheduled daily, in the background, while the Health module and the option are on; run it by hand to refresh right away, for example after a deploy. Where the container ends with `schedule:run`, such as a Kubernetes CronJob, it can be cut short: run it there as the foreground command of its own CronJob. A failed refresh, such as Packagist unreachable or an answer it cannot read, keeps the advisories already stored and the time of the last successful refresh, is logged, and exits non-zero. An advisory whose affected versions constraint cannot be read is discarded, and the refresh still succeeds: it is listed in one warning of the application's log, and an advisory already stored keeps its row as it was, so its alert does not recover.

```php
Modules\Health\HealthModule::class => [
    // ...
    'advisories' => [
        'enabled' => env('SPYGLASS_HEALTH_ADVISORIES_ENABLED', false),
        // Advisory ids (PKSA-…) or CVE ids never reported.
        'ignore' => ['PKSA-xxxx-xxxx-xxxx', 'CVE-2026-12345'],
    ],
],
```

The advisories are stored in `spyglass_groups` (kind `health`), so a cache flush does not reset them, and replaced on each successful refresh: an advisory no longer reported is deleted. They show in a "Security advisories" table on the Health page, in the Health section of `spyglass:status` and in the `health.advisories` alert condition, which lists the advisories in the daily digest and reports them as resolved once they no longer apply, such as after an upgrade.

The digest has one line per package, such as `symfony/http-foundation 7.1.3: 8 security advisories`, with under it `critical · fixed in 7.4.27 · 2 new · 1 muted`: the highest severity (`unknown severity` when none is known), the version that fixes them all, how many opened in the last 24 hours and how many are muted. The fixed version is the first one, going up from the installed one through the exclusive upper bounds (`<X`) of the affected versions, that none of the open advisories of the package affects; it can be in a later major version, and is not checked to be released or installable with the application's constraints. It is left out when a bound is missing, as with `<=4.0.5`, or when the advisories of the package were refreshed against different installed versions. The resolved advisories of a package share a line too, such as `symfony/http-foundation: 5 security advisories no longer apply`, with their highest severity and the longest time one of them failed. Package lines come after the other alerts, the most severe first, then by name, and count as one in the subject. Only the digest groups them: alerts, mutes, the Alerts page and immediate notifications stay per advisory.

The `advisories` health check is `ok` without advisories, and `warning` with their number, or when the last successful refresh is older than 2 days or never happened. It is never `error`: an advisory does not fail the [health endpoint](#monitoring-endpoints) nor trigger `health.error`. While the Spyglass storage does not answer, the Health page, its report and `spyglass:status` still show the other checks, and the advisories as unreadable.

### Storage and cache

Entries are written through a copy of the storage connection, registered as `spyglass`, so they stay outside the application's transactions: a rollback or a deadlock on either side does not affect the other. On SQLite, which allows a single writer, the connection itself is used. The connection and the cache store are resolved once at boot, so switching the defaults at runtime (for example to per-tenant databases) does not affect them.

On MySQL, MariaDB and PostgreSQL the copy has a 2 second connect timeout, so a storage server that does not accept the connection does not hold a request or a job for long. On MySQL, a server that accepts it and then stays silent still holds the process. Set `PDO::ATTR_TIMEOUT` in the `options` of the storage connection to change the timeout, or in those of its `read` or `write` when they have `options` of their own. After a failed connection, what the process would write in the next 5 seconds is lost.

The cache throttles repeated exceptions, log messages and failed HTTP calls across processes, holds queue sizes for a few seconds, and holds the active trace rules and the minute's count of request traces. Set `SPYGLASS_CACHE_STORE=array` to keep it per process. `SPYGLASS_CACHE_STORE=null` does not disable it: `env()` reads it as `null`, which selects the application's default store.

With stancl/tenancy, set `SPYGLASS_CACHE_STORE` to a store that its `CacheTenancyBootstrapper` does not separate per tenant. In practice this is often the `database` store on the central connection, with which the throttle holds per process only (see [Known limitations](#known-limitations)).

### Pruning

`spyglass:prune` deletes the entries older than each module's retention, and is scheduled daily, in the background. It also reconciles the failed jobs index with the failer: it removes the jobs no longer there and adds the ones missing from the index. To run it on your own schedule, set `schedule_prune` to `false` and schedule the command yourself.

Where the container ends with `schedule:run`, such as a Kubernetes CronJob, a command in the background can be cut short, and the tables grow. Set `schedule_prune` to `false` there and schedule the prune without `runInBackground()`:

```php
Schedule::command('spyglass:prune')->dailyAt('03:00');
```

### Heartbeats

A stopped scheduler or a stuck queue produces no event, so Spyglass reads them as heartbeats.

- **Scheduler heartbeat.** The `spyglass:monitor` task is scheduled every minute, also in maintenance mode, and stores the time of its last run in `spyglass_groups` (kind `heartbeat`): a cache flush does not reset it. It runs in the process of `schedule:run`, which then evaluates the [alerts](#alerts) once the other due tasks have run. A stopped scheduler also stops it, so this heartbeat is meant to be checked from outside the application, with the [monitoring endpoints](#monitoring-endpoints). Set `schedule_monitor` to a number of minutes, up to 30, to run it less often, as on a server shared by many applications: the alerts can arrive that much later. With `schedule_monitor` set to `false`, schedule `spyglass:monitor` yourself, every minute, or the heartbeat stays unknown, and `spyglass:digest` once a day (see [Alerts](#alerts)).
- **Queue heartbeats.** The age of the oldest pending job of each queue, read live from the queue backend with `creationTimeOfOldestPendingJob()`. A queue is stuck when it is older than its threshold in the queue module's `stuck_after` option, in seconds, keyed by `connection:queue`, with `*` for the others (default 600, 10 minutes). Behind a `failover` connection the queue is looked up as `<backend connection>:<queue>`, then `<failover connection>:<queue>` for each failover connection that reaches the backend, then `*`. Worker presence is not checked: zero workers can be normal with an autoscaler, which reacts to a pending job. `spyglass:status` shows every queue seen in the counters retention, plus the default queue of the default connection even before its first job (of every connection it reaches when it is a `failover`, as a job pushed during an outage of the first one stays on a later one; `sync`, `null`, `deferred` and `background` connections run the job in place and are skipped), and counts the stuck ones in its queue `count`. The queue page shows the first 20 queues seen in the last 24 hours. An age is unavailable when the driver cannot report it, or when the oldest pending job has no creation time, such as a raw redis payload.

| Queue driver | Oldest pending job age |
|---|---|
| `database` | Supported, from the job's `available_at`: a released job counts from when it became available again |
| `redis` | Supported, from the `createdAt` of the job at the head of the queue, set when the job is queued: a delayed or released job counts from when it was first queued, so it can read as stuck as soon as it becomes pending |
| `failover` | As the connection that stores the jobs, the first one while it works. If an existing connection is turned into a `failover` wrapper, its retained `<old connection>:<queue>` counters can count a stuck queue twice until they age out of `retention.counters` |
| `sqs`, `beanstalkd`, `sync`, `null` and other drivers | Unavailable: Laravel does not report it, and Spyglass shows it as unavailable |

### Alerts

`spyglass:monitor` also evaluates the alert conditions of the enabled modules on every run. The scheduled one evaluates them at the end of `schedule:run` and sends nothing itself: when there is something to send, or after 10 seconds of evaluation, it starts the `spyglass:monitor` command in a process of its own, which does the rest without holding the scheduler. That process is not listed on the Schedule page, and its errors are logged. With sub-minute tasks due, `schedule:run` ends with the minute, and the evaluation happens then. An alert is sent right away only when someone must act soon; everything else waits for the daily digest or stays on the dashboard's Alerts page.

```php
'alerts' => [
    'channels' => [
        'mail' => ['ops@example.com'],
        'slack' => env('SPYGLASS_ALERTS_SLACK'),
        'telegram' => [
            'token' => env('SPYGLASS_ALERTS_TELEGRAM_TOKEN'),
            'chat' => env('SPYGLASS_ALERTS_TELEGRAM_CHAT'),
        ],
        'google_chat' => env('SPYGLASS_ALERTS_GOOGLE_CHAT'),
    ],
    'remind_after' => null,
    'digest' => [
        'at' => '08:00',
        'timezone' => null,
    ],
],
```

`channels` maps `telegram`, `google_chat` (see [Live channels](#live-channels)) and any Laravel notification channel to its route, and the notification is sent on demand, as `Notification::route()` does. `SPYGLASS_ALERTS_MAIL` takes a comma-separated list of addresses. A channel without a route is skipped, and without any channel no condition is evaluated: the heartbeat is still recorded. Mail and Slack are built in; Slack needs `laravel/slack-notification-channel` (`composer require laravel/slack-notification-channel`), with a webhook URL or, with a bot token in `services.slack.notifications`, a channel name as the route. Another installed channel works by adding its key when it builds its message from the notification's `toArray()`: `subject`, `state` (`failing` or `reminder`), `lines`, `url` and `prompt_url`.

- **Severity.** Each condition is `immediate` or `digest`. An immediate alert is sent to every channel once its key has failed for the whole grace period of its condition. A digest alert is never sent on a channel: it is listed in the daily digest and on the Alerts page.
- **Grace period.** Minutes a key must stay failing, on every run of `spyglass:monitor`, no more than 150 seconds apart, before it alerts. A key that recovers, or reads unknown, within its grace period sends nothing at all, and starts it again when it fails again. A key of a condition with a state that recovers within its grace period is still listed in the next digest, with how long it failed, also after an unknown reading, so short outages are not lost. Minutes are counted on the runs, which start at any second of their minute: a grace period of 1 minute takes two failing runs in a row.
- **Resolution.** A failing key is resolved once it reads ok on 5 minutes of runs in a row. A failure in between continues the same alert, without a new notification; an unknown reading, a gap between runs or an outage restarts the count. No recovery is ever sent as a notification of its own: a [live channel](#live-channels) marks the message of the alert, a condition with a state (`schedule`, `queue.stuck`, `health`) reports its recovery in the next digest, and a condition counting events (exceptions, failed jobs, HTTP calls, logs) has none.
- **Reminders.** With `alerts.remind_after` set to a number of hours, an immediate alert still failing is sent again every that many hours (off by default); an exception only when it occurred again since the last notification.
- **Cooldown.** `queue.failed_jobs`, `http-calls.failing` and `logs.critical` send a key at most once every `cooldown` minutes, 1440 (a day) by default, reminders included: a job class that fails in the evening and again the next morning is sent only in the evening. A key that starts failing during its cooldown is sent once the cooldown expires, if it still fails. The failures meanwhile are counted in the digest. A key cooling down is kept until its cooldown expires, even past the 24 hours below. The other conditions have no cooldown: an exception group alerts once, and again only when reopened.
- **Mute.** From the Alerts page, anyone with dashboard access can mute one key for 24 hours, 7 days or forever, and unmute it. A muted key is still evaluated, listed on the Alerts page and in the digest, and never sent on a channel; once its mute expires or is removed, a key still failing is sent on the next run. Mutes are kept in `spyglass_alert_mutes`.
- **Digest.** `spyglass:digest` mails the `mail` route of `channels` once a day at `digest.at`, in `digest.timezone` (`app.timezone` by default), on one server, and only when there is something to report: the alerts still open, since when and whether muted, the events of the last 24 hours grouped with counts (failed jobs per job class, minutes with failed HTTP calls per call group, critical log messages and failed runs per task, for the conditions turned on), the [security advisories](#security-advisories) one line per package, the alerts resolved since the last digest, one line per key, with how many times it recovered, how long it failed in total, from when in `digest.timezone`, and whether it was never sent, and the number of muted keys. A muted open alert alone sends a digest. Muted keys alone send no digest. It is scheduled with `spyglass:monitor`, under `schedule_monitor`: when you schedule the monitor yourself, schedule `spyglass:digest` too, as `Schedule::command('spyglass:digest')->dailyAt('08:00')->onOneServer()`. Without a `mail` route no digest is sent.
- **Routing.** Immediate alerts go to every configured channel, digest alerts and recoveries only to the digest. With a [live channel](#live-channels), immediate alerts are not mailed: the mail gets only the digest.

| Condition | Key | Failing | Severity | Grace | Cooldown | Default |
|---|---|---|---|---|---|---|
| `exceptions.new` | Fingerprint | A group first seen in the last hour, or a resolved group first seen again in the last hour (reopened), until resolved | Immediate | 0 | | On |
| `schedule.failing` | Task | The last run failed or was interrupted, or the task is missed; ok once it no longer fails or is removed. While a run is still running, the last finished one counts | Digest | 0 | | On |
| `queue.stuck` | `connection:queue` | Stuck | Immediate | 15 | | On |
| `health.error` | Check | A health check in error; ok when ok or info | Immediate | 1 | | On |
| `health.advisories` | Advisory | A [security advisory](#security-advisories) affects an installed package, with the option on | Digest | 0 | | On |
| `queue.failed_jobs` | Job class | A failed job of the class within 15 minutes, then until no job of the class failed for an hour | Immediate | 0 | 1440 | On |
| `http-calls.failing` | Fingerprint | Failed calls of the call group in 3 distinct minutes within 15 minutes, then until none failed for an hour | Immediate | 0 | 1440 | On |
| `logs.critical` | Log level and message | An entry at `critical` or above in the last hour, until none for an hour | Immediate | 0 | 1440 | Off |

A condition is named `{module}.{condition}`, and turned on or off by the `alerts` option of its module, which it needs enabled. The option is `true`, `false`, or an array that turns it on, unless its `enabled` is `false`, and overrides its `severity`, `grace` and, for a condition counting events, `cooldown`, which a condition with a state ignores:

```php
Modules\Logs\LogsModule::class => [
    // ...
    'alerts' => [
        'critical' => ['severity' => 'digest'],
    ],
],

Modules\Queue\QueueModule::class => [
    // ...
    'alerts' => [
        'stuck' => ['grace' => 5],
        // 1 by default; `*` matches any part of a job class.
        'failed_jobs' => ['threshold' => ['*' => 1, App\Jobs\SyncCrm::class => 5, 'App\Jobs\Import*' => 3], 'cooldown' => 360],
    ],
],
```

`'alerts' => false` turns off every condition of the module. A custom module can declare conditions of its own (see [Alert conditions](#alert-conditions)).

- **Thresholds.** `queue.failed_jobs` alerts for a job class once it has `threshold` failed jobs within 15 minutes, 1 by default, as a job is recorded as failed only after its last attempt. `http-calls.failing` alerts for a call group once it has failed calls in `threshold` distinct minutes within 15 minutes, 3 by default, whatever their number, so a burst of retries is one minute; 1 alerts on the first failed call. Below it, the failures are only counted in the digest. `threshold` is one number for every key, or a map of patterns, where `*` matches any part, to their threshold: the first matching pattern other than `*` wins, then `*`. A job class is matched by its name, a call group by `{method} {host} {status}`, such as `POST api.example.com 503` (`connection` for a connection failure). Minutes are counted from the recorded calls, at most one a minute per call group, scope and source and at most 100 per request, job or task, so a call group past that cap can miss minutes.
- **Tasks.** The schedule module option `tasks` sets options per task, by its label as the dashboard shows it: `missed_after`, in seconds, in place of the global one, and `immediate`, which sends its `schedule.failing` alerts right away, for a task such as a backup:

```php
Modules\Schedule\ScheduleModule::class => [
    // ...
    'tasks' => [
        'backup:run' => ['missed_after' => 600, 'immediate' => true],
    ],
],
```

- **Alerts page.** Lists the open alerts with their severity, since when they fail and since when they read ok, the keys recently alerted by a condition counting events with when they were notified and until when they cool down, the alerts resolved since the last digest with when they failed, and the muted keys, each under the title its alert had when muted. Each key can be muted from any of these lists, and unmuted from the muted keys. The digest links to it.
- **Unknown is not ok.** A queue whose age is unavailable and a health check with a warning, such as one skipped for the time budget, neither start nor end an alert. A key its condition no longer reports for 24 hours, such as a removed connection, and every key of a condition turned off or of a disabled module, is forgotten: if it fails again, it is a new failure. The 24 hours count from the last evaluation of the alerts, not from the last run of `spyglass:monitor`: after a longer gap, such as an outage or a day without a channel route, the first run back evaluates every key and restarts its 24 hours. A resolved key is kept until the digest reports it, for 48 hours at most, and a key cooling down until its cooldown expires. The state is kept in `spyglass_alerts`, not in the cache, so a cache flush does not send everything again.
- **Queues.** On redis the age counts from when the job was queued, so a delayed job reaching the head of the queue reads as stuck for a moment, and a worker restart leaves jobs waiting for a few minutes: a queue alerts once it has been stuck for its grace period, 15 minutes by default. While the cache is down, queue sizes are read live.
- **The first run.** Exceptions, failed jobs and logs only start an alert from what happened in the last hour, at most 100 per condition and run, latest first, so enabling alerts does not alert every past failure. An unresolved exception group first seen before that and never resolved does not alert, even when it occurs again. The same hour bounds every run: exception groups first seen more than an hour before `spyglass:monitor` runs again are never alerted. The late [scheduler heartbeat](#heartbeats) on the [health endpoint](#monitoring-endpoints) covers that outage.
- **Failures.** A channel that throws is logged at most once a minute and retried on the next run; the channels already told are not sent the same alert again. A condition that throws, a key whose state cannot be saved or deleted, or a failure to forget the keys past their retention, does not stop the others. When the mutes cannot be read, muted keys are sent: an alert sent beats an alert lost. Alerts and the digest are sent right away, never queued: an alert for a stuck queue must not wait in it. A run stops sending after 4 minutes, and the next run sends the rest.
- **Overlapping runs.** A cache lock of 10 minutes keeps two runs from sending the same alerts. With several scheduler hosts, use a cache store they share, as Laravel's `onOneServer()` requires. When the cache cannot lock, the run goes on without the lock: a duplicate during a cache outage beats no alert.
- **Content.** The application name, the condition and a few lines of detail, a link to the dashboard page and, for exceptions, stuck queues, failed or interrupted tasks and failed jobs, to the Markdown report that the page's "Copy prompt" button copies: for a stuck queue, the status report, which lists every queue heartbeat. Of every text, only its first line, clipped to 200 characters, whatever module the alert comes from. A task is named by its description, else by its Artisan command name alone, without arguments or any redirection; a shell command is never sent, only "shell command". Never a trace, a log context or the Context keys: alerts and the digest end up in mailboxes and chats.

#### Live channels

Telegram and Google Chat are live channels: when an alert resolves, the message already sent shows it, without another notification. With either of them, immediate alerts are no longer mailed, and the `mail` route gets only the digest. Both need no package, and nothing calls the application: the buttons of a message are links to the dashboard, to the page of the alert and to the Alerts page, to mute its key.

**Telegram.** The message is edited once the alert resolves.

1. Create a bot with [@BotFather](https://t.me/BotFather) (`/newbot`) and set its token as `SPYGLASS_ALERTS_TELEGRAM_TOKEN`.
2. Add the bot to a group and send `/start@your_bot` there, or send it `/start` in a private chat.
3. Open `https://api.telegram.org/bot<token>/getUpdates` and set the `chat.id` of that message, a negative number for a group, as `SPYGLASS_ALERTS_TELEGRAM_CHAT`.

Without the token or the chat the channel is skipped. A group that becomes a supergroup gets another id. Telegram refuses links to `localhost`: with such an `APP_URL` the messages have no buttons.

**Google Chat.** An incoming webhook cannot edit a message, so the resolution is a reply in the thread of the alert: it notifies only who follows that thread or gets every message of the space. Each alert starts a thread of its own.

1. In the space, open "Apps & integrations", then "Add webhooks". It needs Google Workspace, and an administrator who allows webhooks.
2. Set its URL, with the `key` and the `token`, as `SPYGLASS_ALERTS_GOOGLE_CHAT`.

- **What is marked.** An alert of a condition with a state, and an exception once its group is resolved. `queue.failed_jobs`, `http-calls.failing` and `logs.critical` count events, which only stop happening: their messages stay as sent.
- **Limits.** Telegram accepts 20 messages a minute in a group, Google Chat one a second in a space. Those to Google Chat are sent a second apart. Once a channel refuses a message for this, the others wait for the next run.
- **Failures.** An edit or a reply that fails is retried on every run, for 48 hours at most, and given up when the chat refuses it, as for a message someone deleted. After 3 messages without an answer in a run, the channel waits for the next one, so it does not hold the others back. The bot token and the webhook URL are left out of the errors logged, and the calls do not go through the `Http` facade, whose tracing would record them.
- **No fallback.** An alert that a live channel keeps refusing, as with a wrong chat id or a removed webhook, is not mailed instead: only the log and the digest show it. Check the channel after changing it, or configure two.
- **Mutes.** Muting a key stops its next alerts. A message already sent is still marked once the alert resolves.

### Monitoring endpoints

Two endpoints let external monitoring check the application, including a stopped scheduler, which `spyglass:monitor` cannot report on its own. They are configured under `monitoring.health` and `monitoring.metrics`. `enabled` (default `false`) turns an endpoint on, and only then is it registered. With a token set, the endpoint requires it. Without a token it is open on purpose, such as for a scrape from inside the cluster: restrict it with its `middleware` (see below) or the network.

```dotenv
SPYGLASS_MONITORING_METRICS_ENABLED=true
SPYGLASS_MONITORING_METRICS_TOKEN=a-long-random-string
SPYGLASS_MONITORING_HEALTH_ENABLED=true
SPYGLASS_MONITORING_HEALTH_TOKEN=another-long-random-string
```

| Endpoint | URL | Token |
|---|---|---|
| Health | `/spyglass/monitoring/health` | `Authorization: Bearer <token>`, or `?token=<token>` |
| Prometheus metrics | `/spyglass/monitoring/metrics` | `Authorization: Bearer <token>` only |

The URLs follow `path` (`SPYGLASS_PATH`) but not `domain`, and answer on any host: an in-cluster scrape reaches the pod by its own address. They skip the dashboard's `middleware` and gate, with no session, cookie or CSRF check; the application's global middleware still runs. The tokens are compared in constant time. A blank token counts as none, and one that is not a string keeps its endpoint off. Laravel reads a bearer token up to its first comma: use one without commas, such as `openssl rand -hex 32`. In maintenance mode Laravel answers both with 503, while the scheduler heartbeat keeps running: to keep them up during a deploy, exclude them in `bootstrap/app.php` with `$middleware->preventRequestsDuringMaintenance(except: ['spyglass/monitoring/*'])`. With `route:cache`, enable the endpoints before caching the routes: a route cached while disabled stays unregistered, and one disabled afterwards answers 404. The tokens are read on each request.

**Health** answers `200` with `{"status": "ok", "failing": []}` when everything is fine, and `503` with the failing checks otherwise, by key and status only, never their message: it is meant for uptime monitors on the internet.

```json
{"status": "failing", "failing": [{"key": "scheduler", "status": "late"}, {"key": "database:mysql", "status": "error"}]}
```

- `scheduler` is `late` when the [scheduler heartbeat](#heartbeats) is older than `monitoring.health.scheduler_late_after` seconds (default 300, and at least two runs when `schedule_monitor` is a number of minutes), `unknown` when `spyglass:monitor` never ran, and `unavailable` when it cannot be read. Unknown fails: a scheduler that never started is not fine.
- Each health check in `error` fails, with the health module enabled. A warning, such as a check skipped for the time budget, does not. The keys name the application's connections, stores and queues, such as `database:mysql` or `queue:redis:emails`, as the configuration does. The queue checks come from the Queue module: with it disabled there are none. A [custom module](#health-checks)'s checks are keyed `{module}:{key}`.
- Stuck queues do not fail it: on redis a delayed job reaching the head of the queue reads stuck for a moment, and the endpoint keeps no state to apply a grace period as the alerts do. Watch the queue age with the metrics endpoint or the `queue.stuck` alert.

The query form suits uptime monitors that cannot set headers, but the token then ends up in access logs, proxies' included: prefer the header where you can, and keep this token apart from the metrics one.

**Metrics** are in the Prometheus text format (`text/plain; version=0.0.4`), every metric family a gauge read live when scraped, queue sizes from their 5 second cache:

| Metric family | Labels | Value |
|---|---|---|
| `spyglass_scheduler_heartbeat_age_seconds` | | Seconds since the last run of `spyglass:monitor`. Absent when it never ran |
| `spyglass_queue_oldest_pending_job_age_seconds` | `connection`, `queue` | Age of the oldest pending job, 0 without one. Absent when the driver cannot report it |
| `spyglass_queue_oldest_pending_job_age_available` | `connection`, `queue` | 1 when the driver reports the age, else 0 |
| `spyglass_queue_stuck_after_seconds` | `connection`, `queue` | The queue's `stuck_after` threshold |
| `spyglass_queue_failed_jobs` | | Failed jobs kept until retried, forgotten or pruned |
| `spyglass_exception_groups_unresolved` | | Unresolved exception groups |
| `spyglass_schedule_tasks_failing` | | Tasks whose last run failed or was interrupted, or missed |
| `spyglass_health_check_status` | `check`, `status` | 1 for the current status (`ok`, `info`, `warning` or `error`) of each health check, 0 for the others |

The queues are those of the [heartbeats](#heartbeats): every queue seen within the counters retention, each costing two calls to its queue backend (the pending size and the oldest pending job) and three samples per scrape. Each metric family but the scheduler heartbeat comes from its module, and a [custom module](#metric-families) can add its own. The metric families of a disabled module are left out, and so are those that cannot be read, such as those stored in an unreachable database: the failed jobs and the queue ages are read apart, so one is still served when the other fails. The failures are logged, and the other modules are still served; logs are throttled to one a minute per process, so when several parts fail at once, some of their logs are lost. Every pod reads the same application-wide values, apart from the health checks, run by the pod scraped, which can take up to 8 seconds. On each host, both endpoints share one run of the health checks for 5 seconds through the cache: never across hosts, as each pod checks its own connections. Results are shared per hostname, so replicas must have distinct hostnames (Kubernetes pods and Docker replicas do); without a hostname the checks run on every request. They run live while the cache is down.

Both endpoints run without the dashboard middleware: `monitoring.health.middleware` and `monitoring.metrics.middleware` list the middleware each runs instead, empty by default, such as `throttle:60,1` against token guessing or an IP allowlist to keep `metrics` internal while `health` stays reachable by uptime monitors. Spyglass does not reject proxied requests to tell an in-cluster call from one through the ingress: restrict the network with `middleware`, or in the infrastructure, such as ingress rules or a `NetworkPolicy`. For an in-cluster `/metrics` without a token, an application middleware can allow the private addresses only:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class PrivateNetworkOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! IpUtils::checkIp((string) $request->ip(), ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'])) {
            return response('Forbidden', 403);
        }

        return $next($request);
    }
}
```

```php
'monitoring' => [
    // 'health' => [...],
    'metrics' => [
        'enabled' => env('SPYGLASS_MONITORING_METRICS_ENABLED', false),
        'token' => env('SPYGLASS_MONITORING_METRICS_TOKEN'),
        'middleware' => [App\Http\Middleware\PrivateNetworkOnly::class],
    ],
],
```

`$request->ip()` is the client's address only when the ingress is among the application's trusted proxies; otherwise a request through the ingress comes from the ingress's private address and passes.

With the Prometheus Operator, a `ServiceMonitor` scrapes it with the token from a Secret:

```yaml
apiVersion: monitoring.coreos.com/v1
kind: ServiceMonitor
metadata:
  name: app
spec:
  # The `job` label of the rules below.
  jobLabel: app.kubernetes.io/name
  selector:
    matchLabels:
      app.kubernetes.io/name: app
  endpoints:
    - port: http
      path: /spyglass/monitoring/metrics
      interval: 60s
      # Above the 8 second budget of the health checks.
      scrapeTimeout: 15s
      authorization:
        type: Bearer
        credentials:
          name: app-spyglass
          key: metrics-token
```

The token comes from the Secret at runtime, read on each request. `SPYGLASS_MONITORING_METRICS_ENABLED` must be set before `route:cache`: when the routes are cached while building the image, set it there too.

A `PrometheusRule` then alerts on the scheduler heartbeat and the queue age, against each queue's own threshold. `absent()` covers a scheduler that never ran and missing queue metric families, and `max` the same value read from several pods. A queue whose age cannot be read, such as a backend that stops answering, has no age sample to compare, so the rule also fires when `spyglass_queue_oldest_pending_job_age_available` is 0. That includes the drivers that never report an age, such as `sqs` or `sync`: leave their connections out by `connection`, as below with a connection named `sqs`:

```yaml
apiVersion: monitoring.coreos.com/v1
kind: PrometheusRule
metadata:
  name: app-spyglass
spec:
  groups:
    - name: spyglass
      rules:
        - alert: SchedulerHeartbeatLate
          expr: max(spyglass_scheduler_heartbeat_age_seconds{job="app"}) > 300 or absent(spyglass_scheduler_heartbeat_age_seconds{job="app"})
          for: 2m
          annotations:
            summary: The scheduler of app has not run for over 5 minutes.
        - alert: QueueStuck
          expr: |
            max by (connection, queue) (spyglass_queue_oldest_pending_job_age_seconds{job="app"})
              > max by (connection, queue) (spyglass_queue_stuck_after_seconds{job="app"})
            or min by (connection, queue) (spyglass_queue_oldest_pending_job_age_available{job="app", connection!="sqs"}) == 0
            or absent(spyglass_queue_oldest_pending_job_age_available{job="app"})
          for: 5m
          annotations:
            summary: "Queue {{ $labels.connection }} / {{ $labels.queue }} of app is stuck or cannot be read, or its queue metric families are missing."
```

## Stored data

Outside request traces, Spyglass never stores job payloads, query bindings or the driver message of query errors: only their SQLSTATE, the driver error code and the SQL with placeholders. It masks query string values unless they are allowed by `query_allowlist`, and never stores the bodies or headers of HTTP calls.

A [request trace](#request-traces) stores much more, only for the requests a rule or `traceWhen()` chooses, while the module is enabled: the query bindings, unmasked, the request path, the request headers except those of `mask_headers`, every log message, the subject and recipients of the mails sent and, with `capture_body`, the request body except the values of `mask_keys`.

The [Notifications module](#notifications), while enabled, stores the subject of every mail and the masked addresses of its recipients, or the whole addresses with `recipients` set to `full`.

With the [security advisories](#security-advisories) on, the names of the installed packages are sent to packagist.org once a day.

It does store exception messages, the authenticated user id of an occurrence, log messages with their context, and the configured Context keys. These can hold personal data, so treat the Spyglass tables like application logs for retention and access.

## Custom modules

> [!WARNING]
> Experimental. The API in this section can change in any `1.x` release until a later `1.x` marks it stable: `Module`, `Widget`, `Summary`, `Condition`, `Alert`, `Family`, `Check`, `Result`, the shared tables, and on the `Spyglass` facade `module()`, `enabled()`, `insert()`, `upsert()`, `flush()`, `captureContext()`, `ignore()`, `connection()`, `connectionName()`, `storageAvailable()`, `stamp()` and `utc()`. Anything else in the package is internal.

Compatibility covers the required parameters by position and the optional parameters by name: pass the optional ones as named arguments. New parameters, field types and keys of returned arrays are always added as optional.

An application or a package can add a module of its own: it records its entries through the Spyglass buffer, describes its pages with the same widgets as the shipped modules, without a frontend build, and appears in the overview, in `spyglass:status`, in `spyglass:prune`, in the alerts, in the health checks and in the metrics endpoint.

### Registering a module

Extend `Keepsuit\Spyglass\Modules\Module` and register the class from the `register()` method of a service provider, with the defaults of its options:

```php
use Keepsuit\Spyglass\Facades\Spyglass;

public function register(): void
{
    Spyglass::module(DeploysModule::class, [
        'retention' => ['entries' => 30],
    ]);
}
```

A package that integrates with Spyglass without requiring it registers the module only when Spyglass is installed, and lists it under `suggest`. As the API is experimental, it also declares the Spyglass versions it does not support under `conflict`, such as `"keepsuit/laravel-spyglass": "<1.0 || >=1.1"`:

```php
if (class_exists(\Keepsuit\Spyglass\Spyglass::class)) {
    Spyglass::module(DeploysModule::class, [/* defaults */]);
}
```

The defaults go under the module's entry in `spyglass.modules`, and `enabled` defaults to `true`. Whatever the application sets in its own `spyglass.modules` entry for the class wins, `'enabled' => false` included, merged key by key: a list or a scalar the application sets replaces the default whole, so `[]` empties a list. A module the application does not list comes after the others in the dashboard. The registration also holds with `config:cache`. Call it from `register()`, in any order with Spyglass's own provider: the defaults are in the config as soon as it returns. A deferred provider is not supported: loaded once Spyglass has booted, its module has no routes or listeners, and Spyglass, when enabled, logs a warning. A module can also be listed in `config/spyglass.php` directly, like the shipped ones, but its name is then not checked as below.

The module's static `name()` is its key in URLs and in the API, and the kind of its entries in the shared tables. Use a plural, as the shipped modules do, of at most 16 lowercase ASCII letters, digits, `-` and `_`, starting with a letter. `Spyglass::module()` throws when the name breaks these rules, when another module has it, or when it is `overview`, `alerts` or `modules`, taken by the dashboard API, `monitoring`, taken by the [monitoring endpoints](#monitoring-endpoints), `heartbeat`, the kind of the heartbeats, or `database`, `cache` or `package`, the prefixes of the Health module's own check keys.

### Hooks

| Method | Purpose |
|---|---|
| `static name(): string` | Key of the module. Required |
| `static label(): string` | Display text of the module in the menu and in its `Unavailable` metric on the overview. Optional: the headline of the name by default, so `http-calls` reads "Http Calls"; override it for an acronym, as `HTTP calls`. Return constant text: like `name()`, it is not isolated |
| `boot(): void` | Registers event listeners. Called at boot, only while the module is enabled |
| `routes(): void` | Registers the API routes of its pages (see [Pages](#pages)) |
| `overview(): array` | `metrics`, a list of one or two `Widget::metric()` with a link to the module's page, joins the overview's metric row. `group`, a `Widget::group()` with a chart or a short table, `width: 'half'` and `more: '{name}'`, joins its cards. Both are optional |
| `status(CarbonInterface $since): ?Summary` | Its section of `spyglass:status`, for what needs attention since `$since` (see [Status summary](#status-summary)). `null` leaves it out |
| `alerts(): array` | Its alert conditions, a list of `Condition` (see [Alert conditions](#alert-conditions)) |
| `metrics(): array` | Its metric families on the metrics endpoint, a list of `Family` (see [Metric families](#metric-families)) |
| `healthChecks(): array` | Its health checks, a list of `Check` (see [Health checks](#health-checks)) |
| `prunable(): array` | Tables pruned by `spyglass:prune`: `[table => ['column' => ..., 'retention' => key, 'kind' => ...]]` deletes the rows whose datetime column (in UTC) is older than `retention.{key}` days, only those of `kind` when it is set, a kind or a list of kinds |
| `prune(): array` | Cleanup that a retention cannot express, run by `spyglass:prune`. Returns the outcome by table: a count of deleted rows, or a text |
| `static config(string $key, mixed $default = null)` | Reads an option from the module's entry in `spyglass.modules` |

Spyglass builds one instance of each module per process, shared by its listeners and its hooks. Every hook but `routes()` and the static `name()` and `label()` runs isolated: when it throws, or the module cannot be built, the failure is logged and the other modules carry on. The module shows as `Unavailable` in the overview's metric row and as `could not be read` in `spyglass:status`, and a failing `boot()` leaves it without listeners. `routes()` is not isolated: a failing declaration fails every request and `route:cache`, so it shows before a deploy rather than leaving the module without pages.

### Recording entries

Write entries through the Spyglass buffer, never straight to the database: it stores them in batches at the end of the request, job, command or scheduled task, and whenever more than 1,000 are waiting. A storage failure never reaches the application. A row the database rejects, such as a value longer than its column on a strict database, is lost and logged, without the other rows of its batch: clip strings to their column.

- `Spyglass::insert(string $table, array $row)` buffers a row and adds the `scope` and `context` columns captured now, unless the row already has a `scope`.
- `Spyglass::upsert(string $table, array $key, array $values = [], array $increment = [], array $max = [], array $min = [])` buffers an upsert on the unique `$key` columns. Calls with the same key are merged in memory: the last `$values` win, `$increment` is summed, `$max` keeps the greatest and `$min` the smallest. It captures no context: merge `Spyglass::captureContext()` into `$values` when needed.
- `Spyglass::captureContext(?array $context = null)` returns the `scope` and `context` columns for the configured Context keys, or for the given values.
- `Spyglass::connectionName()` is the database connection of the Spyglass tables, to read them back, and `Spyglass::connection()` the connection itself.
- `Spyglass::ignore(Closure $callback)` runs the callback without recording, so the queries and logs of your own reads never feed back into Spyglass.
- `Spyglass::enabled(string $module)` tells whether the module with that name is enabled, such as `exceptions` before linking to its page.
- `Spyglass::stamp(CarbonInterface $time)` is a datetime in UTC with milliseconds, `Y-m-d H:i:s.v`, required by the [shared tables](#storage). `Spyglass::utc(CarbonInterface $time)` is a datetime in UTC to the second, `Y-m-d H:i:s`, for the datetime columns with second precision of a module's own tables.

### Storage

A module stores its entries in one of two ways:

- **The shared tables.** `spyglass_entries` holds single entries, `spyglass_groups` counts per group and `spyglass_buckets` counters per time bucket, all told apart by `kind`: the module's name, optionally followed by `:` and a suffix (`deploys`, `deploys:failed`), 16 characters at most. Their schema is part of the experimental API: read it in the package migrations. In all three, `tag` is a short, indexed category to filter on, such as a log level, an HTTP status, an exception class or a queue. `spyglass_entries` requires `kind`, `fingerprint` (40 characters, such as a `sha1()`), `recorded_at` and `message`. `spyglass_groups` is unique on `kind`, `fingerprint`, `source_type` and `source_hash` (both `''` on the total row) and requires `last_seen_at`. `spyglass_buckets` is unique on `kind`, `bucket`, `scope`, `tag` and `subject`, so `Spyglass::upsert()` counts into it. Give `prunable()` the `kind`, or the list of the module's kinds, so pruning leaves the other modules' rows alone.

  In `spyglass_entries`, a custom kind can use `tag` (64 characters), `message` (text), `body` (text or JSON, up to 16 MB), `source_type` (16), `source` (text), `source_id` (64), `ref` (26, such as a `Str::ulid()` shared by entries recorded together), `route` (255) and `user_id` (191) with meanings of its own. `scope` and `context` are reserved: `Spyglass::insert()` fills them from the Context keys, so a module's own context goes in `body`.

  In `spyglass_groups`, a custom kind can use `tag` (255), `message` (text), `data` (JSON) for the values it shows but never filters on, `count`, `first_seen_at`, and `resolved_at` as a state of its own.

  In `spyglass_buckets`, `bucket` is a UTC datetime cut to the bucket size the module chooses, `scope` is `''` on the total of every scope, `tag` (191) and `subject` (255) are its two dimensions, both `''` by default, and `count`, `sum` and `max` its counters. `Spyglass::upsert()` captures no context: write the total row, and a row per scope only when the module keeps them, with `scope` in the key. The Queue module writes a row per outcome, as `queue:processed`, with the `connection:queue` as `tag`, the job class as `subject` and the duration as `sum` and `max`:

  ```php
  Spyglass::upsert('spyglass_buckets', [
      'kind' => 'deploys:finished',
      'bucket' => Spyglass::utc(now('UTC')->startOfHour()),
      'scope' => '',
      'tag' => $environment,
      'subject' => $application,
  ], increment: ['count' => 1, 'sum' => $milliseconds], max: ['max' => $milliseconds]);
  ```

  Datetimes in the shared tables are UTC with milliseconds: write and compare them as `Spyglass::stamp($time)`. On SQLite, a value to the second compares as earlier than the same second with milliseconds. The `bucket` of `spyglass_buckets` is the exception, to the second: write it as `Spyglass::utc($time)`.
- **Tables of its own.** Create them with standard Laravel migrations in the package or application, on the Spyglass connection: return `Spyglass::connectionName()` from the migration's `getConnection()`, as the Spyglass migration does. Write their datetimes in UTC: `Spyglass::utc($time)` for a column to the second, such as Laravel's `dateTime()`, `Spyglass::stamp($time)` for a column with milliseconds, `dateTime(precision: 3)`.

### Pages

`routes()` registers routes with the `Route` facade, with paths relative to `api/{name}`. Spyglass groups them behind the dashboard authorization, names them under `spyglass.api.{name}.` and answers 404 while the module is disabled. The module's menu entry opens the `GET` route at its root, `api/{name}`, which is named `spyglass.api.{name}` unless it has a name of its own. A page returns `Widget::page()` with `Widget::metric()`, `Widget::table()`, `Widget::series()`, `Widget::details()` and `Widget::group()`. Their links and action URLs are relative to the API root, and actions are `POST` requests. An action given `fields` takes input: it opens a form in a dialog, then posts the filled fields; a field starts with its `value`, or on a table row with the row's value of its key. Actions given the same `menu`, without `fields`, share a dropdown with that label. A table's `toolbar` actions act on the table rather than a row, by its heading. A `link` value whose URL starts with `http://` or `https://` leads elsewhere on the web, in a new tab. `Widget::field()` takes a `width`, in characters, to keep a text column narrow.

Requests with unsafe methods, such as the actions, check the CSRF token, whatever the `middleware` option. To exempt a route, for example one called from outside the dashboard, register it `withoutMiddleware()` the framework's CSRF middleware (`PreventRequestForgery` on Laravel 13, `ValidateCsrfToken` on Laravel 12).

```php
public function routes(): void
{
    Route::get('/', [DeploysController::class, 'index']);
    Route::get('{id}', [DeploysController::class, 'show'])->name('show');
    Route::post('{id}/rollback', [DeploysController::class, 'rollback'])->name('rollback');
}
```

Prefer controller actions to closures: `route:cache` cannot serialize two closures declared on the same line. The module itself can be the controller (`[self::class, 'index']`).

### Status summary

`status()` returns a `Keepsuit\Spyglass\Status\Summary`, the module's section of `spyglass:status`:

```php
use Carbon\CarbonInterface;
use Keepsuit\Spyglass\Status\Summary;

public function status(CarbonInterface $since): ?Summary
{
    $failed = Deploy::failedSince($since);

    return Summary::of(
        'failed deploys',
        $failed->count(),
        $failed->latest()->limit(Summary::LISTED)->get()->map(fn (Deploy $deploy) => ['app' => $deploy->app, 'failed_at' => $deploy->failed_at->toIso8601ZuluString()])->all(),
        next: 'deploys:failed',
    );
}
```

- **`Summary::of(string $label, int $count, array $items = [], bool $hasMore = false, ?string $next = null)`.** Its line reads `{count} {label}`, or `{count}+ {label}` with `$hasMore`, when the count is only a lower bound. `$next` is the console command that lists the rest.
- **`new Summary(string $summary, int $count, bool $hasMore = false, array $items = [], ?string $next = null, array $details = [])`.** A line of your own. `$details` are other fields of the section, after the items.
- **Items.** Flat arrays, at most 5 (`Summary::LISTED`): the others are dropped. In the Markdown output keys ending in `_at` and prose keys such as `summary` and `status` print as text, other strings as code: give datetimes as ISO 8601 UTC strings (`toIso8601ZuluString()`).

### Alert conditions

`alerts()` returns the module's alert conditions. `spyglass:monitor` evaluates them on every run while the module is enabled, with the same state, severity, grace period, resolution, mutes, digest, channels, reminders and failure handling as the shipped ones (see [Alerts](#alerts)):

```php
use Carbon\CarbonInterface;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;

public function alerts(): array
{
    return [new Condition('failed', $this->failedDeploys(...))];
}

/**
 * @param  list<string>  $failing
 * @return array<string, Alert|false>
 */
protected function failedDeploys(array $failing, CarbonInterface $since, int $limit): array
{
    // Ok unless they failed again since `$since`.
    return Alert::forKeys($failing, Deploy::failedSince($since)->latest()->limit($limit)->get(), 'app', fn (Deploy $deploy) => new Alert(
        subject: "Deploy failed: {$deploy->app}",
        resolved: "Deploy recovered: {$deploy->app}",
        lines: ["Release: {$deploy->release}"],
        path: "deploys/{$deploy->id}",
    ));
}
```

- **`new Condition(string $name, Closure $evaluate, bool $enabledByDefault = true, int $grace = 0, Severity $severity = Severity::Immediate, bool $recovery = true, ?Closure $counts = null, ?int $cooldown = null)`.** The name is unique in the module, up to 32 lowercase ASCII letters, digits, `-` and `_`, starting with a letter. Declaring it twice is an error, reported as a throwing `alerts()`. The condition is stored as `{module}.{name}` and turned on or off by the module option `alerts.{name}`, which defaults to `$enabledByDefault` and, as an array, overrides `$grace`, `$severity` and `$cooldown`; the module option `alerts` set to `false` turns off all of them. `$grace` is the minutes a key must stay failing before it alerts, as a stuck queue does. `$severity` (`Keepsuit\Spyglass\Alerts\Severity`) is `Immediate` or `Digest`. `$recovery` false, for a condition counting events, forgets a resolved key instead of listing it in the digest. `$counts(CarbonInterface $since): list<string>` returns the digest lines of what happened since `$since`, the last 24 hours, grouped with counts, such as `App\Jobs\SyncCrm: 4 failed jobs`; a closure that throws is reported and leaves its lines out. `$cooldown`, for a condition counting events, is the minutes after a notification before the same key is sent again, ignored when `$recovery` is true; its failures meanwhile are only in `$counts`.
- **`$evaluate(list<string> $failing, CarbonInterface $since, int $limit): array<string, Alert|false|null>`.** It gets the keys failing so far, the start of the last hour and the number of keys it should start failing at most (100). It returns each key it read: an `Alert` while it fails, `false` once it is ok. A key it leaves out or returns as `null` is unknown and keeps its state: return `false` for the keys of `$failing` that recovered, or they are never resolved and are forgotten after 24 hours. Past 100 new failing keys in a run, the others stay unknown and start on the next runs. A closure that throws is reported and skips only its condition. A text that names the window derives it from `$since`, as `(int) round($since->diffInMinutes(now()))`, like the shipped conditions.
- **`new Alert(string $subject, string $resolved, array $lines = [], ?string $path = null, ?string $prompt = null, ?string $episode = null, ?DateTimeInterface $activeAt = null, ?Severity $severity = null, ?string $message = null)`.** `$subject` while it fails and `$resolved` for the recovery in the digest. `$lines` are the details of the failure: the mail shows one such as `Release: 42` in a table, and any other as text. `$message` is the error's own words, such as an exception's, shown as code. `$severity`, when set, replaces the condition's for this key, as `schedule.failing` does for a task marked `immediate`. `$path` is the dashboard page, relative to the dashboard (null links to the dashboard), and `$prompt` its Markdown report, relative to the dashboard's `api/`; a leading `/` is ignored, and one with whitespace or over 2,048 characters is dropped. `$episode`, when it changes, makes a key that never read ok a new failure, as an exception group resolved and reopened between two runs. `$activeAt` is the last time the failure showed: a reminder is sent only when it changed since the last one.
- **Content.** Spyglass keeps only the first line of `$subject`, `$resolved`, `$message` and each of the first 10 non-blank `$lines`, clipped to 200 characters, with invalid UTF-8 replaced, so a message with a stack trace never reaches a channel. A blank subject or recovery becomes `{module}.{name}: {key}`. A context, a secret or personal data is still up to the module to leave out.
- **Turned off.** The alerts of a condition turned off or no longer declared, or of a disabled module, are forgotten. When `alerts()` throws, it is reported, the other modules are still evaluated, and the module's alerts are kept as unknown on that run.

### Metric families

`metrics()` returns the module's metric families, gauges read on every scrape of the [metrics endpoint](#monitoring-endpoints) while the module is enabled: keep them cheap, such as one count query, with no call to an external service. A fatal error, such as a timeout or running out of memory, cannot be caught and fails the whole scrape.

```php
use Keepsuit\Spyglass\Metrics\Family;

public function metrics(): array
{
    return [
        new Family('deploys_failed', 'Failed deploys in the last day, by app.', Deploy::failedSince(now()->subDay())->get()
            ->countBy('app')->map(fn (int $count, string $app) => [['app' => $app], $count])->values()->all()),
    ];
}
```

- **`new Family(string $name, string $help, array $samples = [])`.** It is exposed as `spyglass_{name}`, with `# HELP` and `# TYPE … gauge`. The name has ASCII letters, digits and `_`, does not start with a digit, and leaves out the `spyglass_` prefix, which Spyglass adds. Start it with a name of your own, ideally the module name, such as `deploys_failed`, so it does not collide with another module's: this is not enforced. An invalid name throws.
- **`$samples`.** A list of `[labels, value]`: the labels as `array<string, string>` (`[]` for none), named like a metric family but not starting with `__`, and an `int` or `float` value (`NAN`, `INF` and `-INF` included). Anything else throws: cast a `null` from an empty table. Label values are escaped and replaced with valid UTF-8. Take them from a small bounded set, such as apps or queues, never ids, URLs or user input: Prometheus keeps every set of label values apart. Two samples of a family cannot have the same labels. A family without samples is exposed with its `# HELP` and `# TYPE` lines only.
- **Failures.** When `metrics()` throws, an invalid `Family` included, it is reported and the module's metric families are left out, while the other modules are still served. Something that is not a `Family`, or a name already exposed, by the scheduler heartbeat or by a module earlier in `spyglass.modules`, is reported and left out.

### Health checks

`healthChecks()` returns the module's health checks, a list of `Keepsuit\Spyglass\Health\Check`, each with a key unique in the module, a label, a closure and optionally a unit. The closure returns a `Keepsuit\Spyglass\Health\Result`, built with `Result::ok()`, `Result::info()`, `Result::warning()` or `Result::error()`, each `(mixed $value = null, ?string $message = null)`: the value is shown on the Health page, followed by the unit when it is a number:

```php
use Illuminate\Support\Facades\Http;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;

public function healthChecks(): array
{
    return [
        new Check('gateway', 'Payment gateway', function () {
            $start = hrtime(true);
            $ok = Http::timeout(2)->get(config('services.gateway.health_url'))->successful();
            $ms = round((hrtime(true) - $start) / 1_000_000, 1);

            return $ok ? Result::ok(value: $ms) : Result::error(value: $ms, message: 'The gateway did not answer 2xx.');
        }, unit: 'ms'),
        // Reads the Spyglass tables: only while the storage answers.
        ...Spyglass::storageAvailable() ? [new Check('backlog', 'Deploy backlog', fn () => Result::ok(value: Deploy::pending()->count()), unit: 'pending')] : [],
    ];
}
```

- **Where.** The checks appear wherever the shipped ones do while the module is enabled: on the Health page, on the [health endpoint](#monitoring-endpoints) and in the `spyglass_health_check_status` metric family, by key and status only, and in the `health.error` alert condition, with the first line of the message. Each is keyed `{module}:{key}`, such as `deploys:gateway`, apart from another module's. The Queue module's checks, `queue:{connection}:{queue}`, come from this hook too.
- **When.** `healthChecks()` is called on every run of the checks, after the database and cache checks; the closures then run one by one. They share the 8 second time budget of the shipped checks: once it is spent, the checks left are a warning, "Skipped: time budget exhausted.", without running. While they run, new phpredis and mysqlnd connections get 2 second connect and read timeouts; any other client, such as an HTTP call, needs a timeout of its own. A connection opened before, such as the application's default database connection, keeps its own timeouts.
- **Storage.** `Spyglass::storageAvailable()` is false during the run unless the database check of the Spyglass connection just answered ok, within the budget and with no database check failed. When the `health.connections` config leaves the Spyglass connection out, such as `[]`, Spyglass still connects to it once, with the 2 second connect timeout, under the same conditions, and shows no check for it. The Spyglass connection has none of the read timeouts above, so check it in `healthChecks()` and in the closures before reading the Spyglass tables, as the Queue module does for its list of queues: without it, it checks only the default queue.
- **Failures.** A closure that throws, or returns anything but a `Result`, gives an `error` check with the exception class and message, shown on the Health page only. When `healthChecks()` itself throws, returns something that is not a `Check`, repeats a key, or the module cannot be built, the module gets one `error` check keyed by its name. A blank key throws. A key already taken by an earlier check, such as `database:mysql` from a module named `database`, is left out.

### Testing a module

With Orchestra Testbench, register the provider that calls `Spyglass::module()` and Spyglass's own provider, and load the Spyglass migration from `vendor/keepsuit/laravel-spyglass/database/migrations`, or the module's own migrations. Entries recorded during a test request are stored when it ends. Entries recorded outside a request, such as from a dispatched event in the test itself, stay in the buffer until `Spyglass::flush()`. `spyglass:prune` prunes every enabled module, and a module that fails is reported without stopping the others.

## Coding agents

Spyglass gives a coding agent the same reports as the dashboard, from the console or from the browser. Spyglass never calls an AI model itself.

The format of `--json` and `?format=agent` is not covered by semantic versioning and can change in a minor release. The [Boost skill](#laravel-boost-skill) ships with the package and follows it.

### Console commands

| Command | Shows |
|---|---|
| `spyglass:status` | What needs attention in each enabled module: unresolved exceptions, failed jobs, warning+ logs and failed HTTP calls in the last 24 hours, failing scheduled tasks and health checks, the [security advisories](#security-advisories) once enabled, and the age of the oldest pending job of each queue, with the stuck ones counted in the queue summary |
| `spyglass:exceptions` | Exception groups (`--since`, `--scope`, `--unresolved`, `--limit`), or one with `spyglass:exceptions {fingerprint}`: the first frames of its trace, its application frames, sources and latest occurrences (`--scope`, `--limit`, default 5, `--full` for every stored frame) |
| `spyglass:jobs --failed` | Failed jobs, or one with `spyglass:jobs {uuid}`, which includes the trace of its exception, shown as in `spyglass:exceptions {fingerprint}` |
| `spyglass:schedule --failed` | Scheduled tasks whose last run failed or was interrupted, or that missed their due time, or one with its last failed run with `spyglass:schedule {key}`, which includes the trace of its exception, shown as in `spyglass:exceptions {fingerprint}` |
| `spyglass:logs` | Log entries at `--level` (default `warning`) and above (`--since`, `--scope`, `--limit`) |
| `spyglass:health` | The health checks, run now, and the stored [security advisories](#security-advisories) once enabled, without asking Packagist. It exits 0 even with a check in `error` |
| `spyglass:http-calls` | Failed HTTP calls (`--since`, `--status`, `--host`, `--scope`, `--limit`), or one with the sources and latest failed calls of its group with `spyglass:http-calls {id}` |
| `spyglass:notifications` | Mail and notification sends (`--since`, `--outcome`, `--class`, `--channel`, `--scope`, `--limit`), or one with `spyglass:notifications {id}`, without their recipients |
| `spyglass:request-traces` | Request traces (`--since`, `--scope`, `--limit`), or one with its timeline and the entries recorded during it with `spyglass:request-traces {uuid}`, without the query bindings, request headers and body, and mail recipients |
| `spyglass:retry {uuid}`, `spyglass:forget {uuid}` | Retries or deletes a failed job, as the dashboard does. Laravel's `queue:retry` and `queue:forget` leave the job in the Spyglass list until it is pruned |
| `spyglass:resolve {fingerprint}` | Resolves an exception in every scope, or reopens it with `--reopen` |

Every exception group in these reports has `ongoing`, `interval` and `active_minutes`. `interval` is the average time between occurrences, in seconds in JSON and rounded (`~2m`, `~24h`) in Markdown, null after a single occurrence. An unresolved group is `ongoing` while its last occurrence is no older than twice its interval, and at least 5 minutes. `active_minutes` is how many of the last 60 minutes have a recorded occurrence: a lower bound, as occurrences are throttled. With `--scope` the three come from the occurrences of that scope. `spyglass:exceptions {fingerprint}` says in `occurrences_sampling` that its occurrences are throttled to one a minute per scope.

The read commands print compact Markdown, or JSON with `--json`. Lists default to 20 items from the last 24 hours: `--since` takes `30m`, `24h`, `7d` or a date, and `--limit` goes up to 100. Long messages are cut at 1000 characters. The commands show only what the dashboard shows: of a job payload, only its retry and timeout settings.

### Laravel Boost skill

The package ships a [Laravel Boost](https://github.com/laravel/boost) skill, `spyglass`, in `resources/boost/skills`. It points the agent at `spyglass:status --json` first.

The commands read the database of the environment they run in. Document in the application's `AGENTS.md` how to run Artisan in production, for example a `kubectl exec` or `ssh` prefix: the skill tells the agent to look for it there.

### In the dashboard

The same reports are available from the browser, behind the same authorization:

- **JSON API.** The read endpoints under `/spyglass/api` (`overview`, `alerts`, `exceptions`, `exceptions/{fingerprint}`, `queue`, `queue/failed-jobs/{uuid}`, `schedule`, `schedule/{task}`, `logs`, `http-calls`, `http-calls/{id}`, `request-traces`, `request-traces/{uuid}`, `health`) answer `?format=agent` with the report of the matching command, and `?format=agent-markdown` with its Markdown. They take the command options as query values: `since`, `scope`, `limit`, `unresolved`, `failed`, `level`, `status`, `host`. `health` reports the same as `spyglass:health`: its checks, run on the request, and its [security advisories](#security-advisories) once enabled. `alerts` reports the open alerts, those resolved since the last digest and the muted keys, with the `condition` and `key_hash` the mute and unmute actions take.
- **Copy prompt.** The pages of an exception, of a failed job, of a failed HTTP call, of a request trace and of a scheduled task whose last run failed or was interrupted have a "Copy prompt" button. It copies an instruction and the Markdown report of the page, within the page's scope filter, to paste into a coding agent. A failed job missing from the Spyglass index, because it failed before the queue module was enabled, has no report and no "Copy prompt".
- **WebMCP tools.** When the browser exposes [WebMCP](https://github.com/webmachinelearning/webmcp) (`document.modelContext`), the dashboard registers tools for the enabled modules: `spyglass_status`, `spyglass_alerts`, `spyglass_list_exceptions`, `spyglass_get_exception`, `spyglass_failed_jobs`, `spyglass_schedule`, `spyglass_search_logs`, `spyglass_http_calls`, `spyglass_request_traces`, `spyglass_notifications` and `spyglass_health` to read, and `spyglass_mute_alert`, `spyglass_unmute_alert`, `spyglass_resolve_exception`, `spyglass_reopen_exception`, `spyglass_retry_job`, `spyglass_forget_job`, `spyglass_add_trace_rule`, `spyglass_update_trace_rule` and `spyglass_delete_trace_rule` to write. Each write asks the user to confirm in the page first. Without WebMCP the dashboard is unchanged.

## Known limitations

- Exceptions with their own `report()` method, or stopped by an application `reportable` callback registered earlier (returning `false` or calling `stop()`), are not recorded.
- With a `database` cache store, occurrences, log entries and failed HTTP calls are throttled per process only, so several processes can store the same one in a minute, and a cache query inside an open transaction could abort it on PostgreSQL. With stancl/tenancy this is often the store in use: see [Storage and cache](#storage-and-cache).
- A console command stopped by a signal (Ctrl+C, the `SIGTERM` of a Kubernetes pod) loses the entries still in memory. Queue workers and the scheduler are not affected: they finish the current job or task first. To try Spyglass from tinker, run `php artisan tinker --execute="..."` or leave the session with `exit`.
- A queue worker killed with `SIGKILL`, such as by the out-of-memory killer, loses the job counters not yet written: they are written between jobs, at most every 5 seconds, so those of the jobs before a long one wait for its end. An idle worker writes them after its current poll, so a `block_for` of up to 5 seconds or a long `--sleep` can add to the 5 seconds. A worker on a `failover` connection, or whose queue connection has a `block_for` of `0` or above 5, writes them after each job. Failed jobs, exceptions, logs and timed out attempts are stored right away, and a worker stopped with `SIGTERM` stores everything.
- With a scope filter, exception counts are approximate (a lower bound), and resolving or reopening an exception applies to every scope.
- Custom modules have no `?format=agent` report, no range or scope filter and no WebMCP tools of their own.
- Request traces start when the route is matched: queries of global middleware are not in them. Trace rules are read from the cache, so several servers need a shared cache store.
- `Bus::batch()` on the `database` queue driver does not fire `JobQueued`, so the `queued` counter undercounts batched jobs there.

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
