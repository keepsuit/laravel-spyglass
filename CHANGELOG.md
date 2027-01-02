# Changelog

All notable changes to `laravel-spyglass` will be documented in this file.

## [Unreleased](https://github.com/keepsuit/laravel-spyglass/compare/v1.0.0...HEAD)

### Upgrade

Publish and run the new migration (`php artisan vendor:publish --tag=spyglass-migrations`, then `php artisan migrate`): `create_spyglass_alert_mutes_table` adds `spyglass_alert_mutes`. The existing tables are unchanged.

Alerts are quieter by default (#86):

- **No recovery is sent as a notification any more.** A recovery is listed in the next daily digest, only for the conditions with a state (`schedule.failing`, `queue.stuck`, `health.error`, `health.advisories`); the conditions counting events have none.
- **Scheduled tasks and security advisories go to the daily digest**, not to the channels. Set `'failing' => ['severity' => 'immediate']` in the schedule module's `alerts`, or `immediate` for one task under the new `tasks` option, to keep them immediate.
- **`queue.stuck` alerts after 15 minutes stuck** instead of two runs in a row, and `health.error` after a minute.
- **`queue.failed_jobs` and `http-calls.failing` are on by default.** `queue.failed_jobs` alerts at the first failed job of a job class, recorded after its last attempt, and `http-calls.failing` at failed calls of a call group in 3 distinct minutes within 15 minutes, whatever their number; below that, the failures are counted in the digest. Each sends a key at most once a day (see Cooldown below). **An application with jobs or HTTP calls that fail all the time starts getting these alerts after upgrading.** Turn a condition off with `'failed_jobs' => false` in the queue module's `alerts`, or `'failing' => false` in the http-calls module's; or raise its threshold for every key or for the noisy ones only, as `'failed_jobs' => ['threshold' => ['*' => 1, App\Jobs\SyncCrm::class => 10]]`, or `'failing' => ['threshold' => ['*' => 3, 'GET api.example.com *' => 10]]`, in minutes.
- **A key resolves after 5 minutes reading ok**: a key flapping meanwhile stays one alert.
- **The daily digest** is mailed to the `mail` route of `alerts.channels` at 08:00 in `app.timezone`, when there is something to report. `spyglass:digest` is scheduled with `spyglass:monitor` under `schedule_monitor`: an application that schedules the monitor itself must schedule `spyglass:digest` too.

A published 1.0 config file sets `'failed_jobs' => false` in the queue module's `alerts` and `'failing' => false` in the http-calls module's: set them to `true`, or remove them, to get the new defaults.

**Without a `mail` route**, such as an installation with only Slack, `schedule.failing` and `health.advisories` are sent nowhere: the digest is mailed only. They are still listed on the Alerts page. Add a `mail` route to `alerts.channels`, or keep them immediate with `'failing' => ['severity' => 'immediate']` in the schedule module's `alerts` and `'advisories' => ['severity' => 'immediate']` in the health module's.

A recovery 1.0 still owed to a channel is listed in the first digest after the upgrade.

An installation that turned on `logs.critical` now gets its 24-hour cooldown: at most one notification a day per log message, the others counted in the digest. Set `'critical' => ['cooldown' => 60]` in the logs module's `alerts` for a shorter one.

A custom module that declares an alert condition replaces `confirm: true` with `grace: 1`, its closest equivalent. A custom module can no longer be named `alerts`. A published config file keeps working; add `alerts.digest` to change the time of the digest, and the schedule module's `tasks` for per-task options.

### Added

- **Severity.** Each alert condition is `immediate` or `digest`, overridable in its module's `alerts` option, which also accepts an array of options.
- **Grace period.** Minutes a key must stay failing before it alerts, per condition, overridable; a key recovering sooner sends nothing.
- **Thresholds** for `queue.failed_jobs`, in failed jobs, and `http-calls.failing`, in distinct minutes with failed calls, overridable per job class or call group. The digest reports the minutes with failed calls of each call group.
- **Cooldown.** `queue.failed_jobs`, `http-calls.failing` and `logs.critical` send a key at most once every `cooldown` minutes, 1440 by default, overridable per condition; the failures meanwhile are counted in the digest. `logs.critical` messages are now counted in the digest too.
- A key of `schedule.failing`, `queue.stuck`, `health.error` or `health.advisories` that recovers within its grace period is listed in the next digest, with how long it failed; the digest shows how long each resolved alert failed, one line per key however many times it recovered.
- `schedule.failing` reads a task still running by its last finished run, so a frequent task always running when the monitor does can resolve.
- **Per-task options** for scheduled tasks: `missed_after` and `immediate`.
- **Mute.** Mute an alert key for 24 hours, 7 days or forever from the dashboard, and unmute it. A muted key is still evaluated and listed in the digest.
- **Alerts page** in the dashboard, with the open alerts, the keys recently alerted and cooling down, those resolved since the last digest and the muted keys, each with the mute actions, and the `spyglass_alerts`, `spyglass_mute_alert` and `spyglass_unmute_alert` WebMCP tools.
- **Daily digest**, `spyglass:digest`, at `alerts.digest.at` in `alerts.digest.timezone`.
- The digest lists the security advisories as one line per package, open or resolved, after the other alerts and the most severe first, with their number and the highest severity. An open line adds the installed version, the version that fixes them all when it can be derived, and how many are new in the last 24 hours or muted; a resolved one how long they failed. Alerts, mutes, the Alerts page and immediate notifications stay per advisory (#103).
- `queue.stuck` alerts link to the status report for a coding agent.
- **New mails** for the alerts and the digest, with a layout of their own: the error as code, the details in a table, links to the report for a coding agent and to the Alerts page, to mute the key. Their text is shown as it is, never read as Markdown. They no longer use the application's `mail` components or theme.
- `Alert` takes a `message`, the error's own words, shown as code in the mail.
- **Live channels**, `telegram` and `google_chat`: an alert is posted to the chat, and its message is marked as resolved with it, edited on Telegram and with a reply in its thread on Google Chat, without another notification. With one of them, immediate alerts are no longer mailed: the mail gets only the digest. Set `SPYGLASS_ALERTS_TELEGRAM_TOKEN` and `SPYGLASS_ALERTS_TELEGRAM_CHAT`, or `SPYGLASS_ALERTS_GOOGLE_CHAT`; a published config file needs the two new `alerts.channels`.
- `schedule_monitor` accepts a number of minutes, up to 30, to run `spyglass:monitor` less often. It still runs every minute by default.
- `Widget::action()` takes a `menu`: the actions with the same one share a dropdown.

### Changed

- `Condition::$confirm` is replaced by `Condition::$grace`, `$severity`, `$recovery`, `$counts` and `$cooldown`, and `Alert` takes an optional `$severity` (experimental API).
- The `state` of an alert notification's `toArray()` is `failing` or `reminder`: `resolved` is no longer sent.
- A queue worker writes the job counters, and any other row of `spyglass_buckets`, at most every 5 seconds between jobs instead of after each job. During a long job, the counters of the jobs before it wait for its end. Counters not yet written are lost when the worker is killed with `SIGKILL`. An idle worker writes them after its current poll, so a `block_for` of up to 5 seconds or a long `--sleep` can add to the 5 seconds. On a `failover` connection, or with a `block_for` of `0` or above 5 on its queue connection, a worker writes them after each job as before.
- The `spyglass` connection has a 2 second connect timeout on MySQL, MariaDB and PostgreSQL, unless the storage connection sets `PDO::ATTR_TIMEOUT` in its `options`. It bounds the wait for a server that does not accept the connection, not for one that accepts it and then stays silent on MySQL. After a failed connection, what the process would write in the next 5 seconds is lost.
- `spyglass:prune` and `spyglass:advisories` are scheduled in the background. Where the container ends with `schedule:run`, such as a Kubernetes CronJob, both can be cut short: for the prune, set `schedule_prune` to `false` and schedule the command without `runInBackground()`; run `spyglass:advisories` as the foreground command of its own CronJob.
- The scheduled `spyglass:monitor` no longer boots the application on its own: it runs in the process of `schedule:run`, which evaluates the alerts after the other due tasks and starts a second process only when there is something to send or the evaluation takes more than 10 seconds. On the Schedule page it becomes a new task, whose duration covers only the heartbeat; the previous one shows as Removed until its retention ends. The command run by hand is unchanged (#98).

### Fixed

- The database check of the Health module reads the `url` of a connection, such as the one from `DB_URL`, or a connection configured as a URL string. It ignored the first, checking the `host` and `database` options instead, and failed on the second.
- Booting Spyglass no longer opens the default queue connection on Laravel 12 and on Laravel 13 before 13.30. An application whose default queue driver is registered by a provider that boots after Spyglass failed to boot there.

## [v1.0.0](https://github.com/keepsuit/laravel-spyglass/compare/v0.6.0...v1.0.0) - 2026-12-17

### Upgrade

> \[!WARNING\]
> **Upgrade to 1.0 from 0.6 only.** 1.0 no longer ships the migrations that bring older tables to its schema: an installation on 0.5 or older that upgrades straight to 1.0 gets no migration to run, and Spyglass then fails to read and write its tables, whose columns keep their old names. Upgrade to 0.6 first (`composer require keepsuit/laravel-spyglass:^0.6`), publish and run its migrations (`php artisan vendor:publish --tag=spyglass-migrations`, then `php artisan migrate`), and only then upgrade to 1.0. `php artisan migrate:status` lists `update_spyglass_tables_for_0_6` as ran once the installation is ready.
>
A 0.6 installation already has the 1.0 schema: no migration to publish or run.

1.0 publishes a single migration, `create_spyglass_tables`, with the whole schema. The five migrations published by 0.x keep working, but an installation can optionally align with the migrations the package publishes. Overwrite the published `create_spyglass_tables` with the 1.0 one: it keeps its file name, so its row in the `migrations` table stays valid, but any change made to it by hand is lost:

```bash
php artisan vendor:publish --tag=spyglass-migrations --force
```
Delete the other four from `database/migrations` (`*_create_spyglass_alerts_table.php`, `*_create_spyglass_trace_rules_table.php`, `*_update_spyglass_tables_for_0_5.php`, `*_update_spyglass_tables_for_0_6.php`), then their rows, for example with `php artisan tinker`:

```php
DB::table(config('database.migrations.table'))->where(fn ($query) => collect([
    'create_spyglass_alerts_table', 'create_spyglass_trace_rules_table', 'update_spyglass_tables_for_0_5', 'update_spyglass_tables_for_0_6',
])->each(fn (string $name) => $query->orWhere('migration', 'like', "%_{$name}")))->delete();
```
### Changed

- The 0.x migrations are merged into a single `create_spyglass_tables`, the only migration a fresh installation publishes (#29).

## [v0.6.0](https://github.com/keepsuit/laravel-spyglass/compare/v0.5.0...v0.6.0) - 2026-12-17

### Upgrade

Any 0.x installation upgrades to 0.6 in one step: publishing the migrations adds those it lacks, and `migrate` runs them in order. An installation older than 0.5 also follows the upgrade notes of the versions in between. Spyglass 1.0 will ship a single migration and upgrade from 0.6 only.

Publish and run the new migrations (`php artisan vendor:publish --tag=spyglass-migrations`, then `php artisan migrate`): `update_spyglass_tables_for_0_6` renames `signature` to `fingerprint` in `spyglass_entries` and `spyglass_groups`, with the indexes that contain it, renames the kinds of the stored rows `exception` to `exceptions`, `log` to `logs` and `request-trace` to `request-traces`, and adds the `ref` column to `spyglass_entries`. The kinds are renamed in chunks, so it takes longer on a large `spyglass_entries`, and building the index on `ref` blocks writes to `spyglass_entries` on PostgreSQL while it builds. Run it during a deploy with the processes that record to Spyglass stopped (web, queue workers, scheduler), or accept losing the entries they write meanwhile: those of processes still running an older version fail once the columns are renamed. Each step commits on its own: after a failure, fix the cause and run `migrate` again, and the migration resumes where it stopped. Its `down()` restores the 0.5 schema and kinds. The migrations already published stay as they are.

A custom module that writes the shared tables must use `fingerprint` in place of `signature`, and read the exception occurrences, log entries and request traces under their new kinds.

Three environment variables are renamed: `SPYGLASS_REQUEST_TRACE_RULES` to `SPYGLASS_REQUEST_TRACES_RULES`, `SPYGLASS_SLACK_WEBHOOK` to `SPYGLASS_ALERTS_SLACK` and `SPYGLASS_ADVISORIES_ENABLED` to `SPYGLASS_HEALTH_ADVISORIES_ENABLED`. In the queue module options, `retention.aggregates` becomes `retention.counters` and `aggregate_by_scope` becomes `counters_by_scope`. Rename them in a published config file too: with the old option names the queue counters are no longer pruned and are never kept per scope, and the file keeps reading the old variables.

`spyglass:exception {fingerprint}`, the hidden alias of `spyglass:exceptions {fingerprint}`, is removed.

### Added

- **Failed call links.** An exception thrown for a stored failed call, such as the `RequestException` of `->throw()` or a `ConnectionException`, even when wrapped by the application, takes the failed call's `ref`. Its occurrence links to the failed call on the exception group page, and the failed call links to its exception group, when both are stored and the other module is enabled.

### Changed

- **Shared tables.** `signature` becomes `fingerprint` in `spyglass_entries` and `spyglass_groups`. `spyglass_entries` gains `ref`, a ULID shared by entries recorded together (26 characters, indexed). The shipped kinds follow their module names: `exceptions`, `logs` and `request-traces`. The glossary's fingerprint is the identity of any group.
- A custom module can be named `exception`, `log` or `request-trace`: only `heartbeat` stays reserved among the kinds. It cannot be named `database`, `cache` or `package`, the prefixes of the Health module's own check keys.
- The `Spyglass` methods meant for custom modules (`insert`, `upsert`, `captureContext`, `storageAvailable`, `utc` and `stamp`) are marked experimental, and the middleware and alert notification classes internal.
- The request traces report lists the entries of the exceptions and logs modules under their new kinds, `exceptions` and `logs`.

### Removed

- The hidden `spyglass:exception` command: use `spyglass:exceptions {fingerprint}`.

### Experimental API

The shared tables change shape: `signature` becomes `fingerprint`, `spyglass_entries` gains `ref`, and the shipped kinds are plural.

## [v0.5.0](https://github.com/keepsuit/laravel-spyglass/compare/v0.4.0...v0.5.0) - 2026-12-14

### Upgrade

Publish and run the new migrations (`php artisan vendor:publish --tag=spyglass-migrations`, then `php artisan migrate`): `create_spyglass_trace_rules_table` creates `spyglass_trace_rules`, and `update_spyglass_tables_for_0_5` reshapes the shared tables (see Changed). The second one rewrites every exception occurrence and exception group in chunks, so it takes longer on a large `spyglass_entries`, moves the details of the stored security advisories from `source` to `data`, and copies the queue counters to `spyglass_buckets` before it drops `spyglass_queue_aggregates`. On MySQL and SQLite, widening `tag` in `spyglass_entries` copies the whole table and blocks writes to it until done; PostgreSQL only changes the column's metadata, but rebuilds the indexes on `tag`, which blocks writes while they build. Run it during a deploy with the processes that record to Spyglass stopped (web, queue workers, scheduler), or accept losing the counts and entries they write meanwhile: with them running, the copy to `spyglass_buckets` can also fail on a duplicate key, and `migrate` must be run again. Each step commits on its own: after a failure, fix the cause and run `migrate` again, and the migration resumes where it stopped. Its `down()` restores the 0.4 schema and moves the data back, except that it drops the rows of custom kinds in `spyglass_buckets` and clips to 16 characters the `tag` values of `spyglass_entries` that are longer.

A custom module that writes the shared tables must use the new columns: `tag` in place of `level` in `spyglass_entries` and of `class` in `spyglass_groups`, whose values the migration keeps. The migration moves `cause_class` and `cause_message` only for exception occurrences, and `file` and `line` only for exception groups: those of a custom kind are dropped.

A published config file leaves the new request traces and notifications modules out: copy their `Modules\RequestTraces\RequestTracesModule` and `Modules\Notifications\NotificationsModule` entries from the package config to use them. Both are off by default.

The monitoring endpoints move under `monitoring`: `health` becomes `monitoring.health` and `metrics` becomes `monitoring.metrics`, with their `enabled`, `token`, `middleware` and `scheduler_late_after` options. Their variables are renamed: `SPYGLASS_HEALTH_ENABLED` and `SPYGLASS_HEALTH_TOKEN` become `SPYGLASS_MONITORING_HEALTH_ENABLED` and `SPYGLASS_MONITORING_HEALTH_TOKEN`, `SPYGLASS_METRICS_ENABLED` and `SPYGLASS_METRICS_TOKEN` become `SPYGLASS_MONITORING_METRICS_ENABLED` and `SPYGLASS_MONITORING_METRICS_TOKEN`. The old keys and variables are not read: a published config file without `monitoring` gets the package default, which reads only the new variables, so both endpoints answer 404 until they are set. Copy `monitoring` from the package config before setting them: the package default has no `middleware`, and the old `health` and `metrics` options, middleware included, are ignored. `SPYGLASS_HEALTH_ENABLED` now switches only the Health module.

The metric family `spyglass_schedule_failing_tasks` is renamed `spyglass_schedule_tasks_failing`: update the Prometheus rules and dashboards that read it.

A custom module's `Check` closures must return a `Keepsuit\Spyglass\Health\Result`, built with `Result::ok()`, `info()`, `warning()` or `error()`, instead of the `[status, value, message]` array. A closure that still returns an array is reported as an `error` check, which fails the health endpoint and the `health.error` alert condition.

`spyglass:exception {fingerprint}` becomes `spyglass:exceptions {fingerprint}`. `spyglass:exception` still works as a hidden alias.

### Added

- **Request traces module.** Off by default. Records everything that happens in the HTTP requests chosen by a trace rule, created, edited and deleted on its page with a pattern on the path, route URI or route name, an optional user and scope, an expiry (1 hour by default) and a maximum of request traces (50 by default), or by the new `Spyglass::traceWhen()` callback. `Spyglass::keepTraceWhen()` keeps only some of them once the response is sent. A request trace holds the request's route, status, duration, user, scope and masked headers (`mask_headers`), the request body only with `capture_body` (16 KB at most, `mask_keys` masked at any depth), and a timeline of queries with their bindings, log messages at every level, exceptions, outgoing HTTP calls, mails and queued jobs. The occurrences, log entries and failed calls recorded during the request take its uuid as source id: the trace lists them, and an occurrence links to its trace. At most 10 request traces a minute and 500 trace events each by default, kept 1 day. Active rules are read from the Spyglass cache store once per request: `rules` set to `false` (`SPYGLASS_REQUEST_TRACE_RULES=false`) leaves only `traceWhen()`, without that read (#28).
- **Request traces for coding agents.** `spyglass:request-traces` lists the request traces, or shows one with `spyglass:request-traces {uuid}`: its timeline and the entries recorded during it, without the query bindings, request headers and body, and mail recipients. The request traces pages answer `?format=agent` and `agent-markdown`, a request trace has a "Copy prompt" button, the request traces report lists the trace rules, the dashboard registers the `spyglass_request_traces` WebMCP tool and the `spyglass_add_trace_rule`, `spyglass_update_trace_rule` and `spyglass_delete_trace_rule` tools, which ask the user to confirm, and the Boost skill lists the command.
- The dashboard registers the `spyglass_http_calls` and `spyglass_health` WebMCP tools, which read the failed HTTP calls and run the health checks.
- **Notifications module.** Off by default. Records every mail and notification send on every channel with its outcome, `sent`, `failed` (linked to its exception group) or `skipped` (Laravel 13 only), its class, channel, subject, mailer, notifiable and source, never the body, headers or attachments. Mail addresses are masked (`m***@example.com`) unless `recipients` is `full`, which also allows searching a recipient; the route of an on-demand notification is never stored. At most 100 sends are stored per request, job, scheduled task or minute, while the counts per hour and class stay exact. `Spyglass::recordSendWhen()` chooses the sends recorded. `spyglass:notifications`, the agent reports and the `spyglass_notifications` WebMCP tool show sends without their recipients or notifiable, a request trace lists the sends recorded during it, and sends are kept 7 days (#30).
- `Widget::action()` takes `fields`: the action opens a form in a dialog, then posts the filled fields, which start with their `value` or the row's. `Widget::table()` takes `toolbar` actions, shown by its heading, that act on the table rather than a row.

### Changed

- **Shared tables.** `tag` is the short, indexed category to filter on in every shared table. In `spyglass_entries`, `level` becomes `tag`, up to 64 characters, and the exception occurrences keep their cause in `body`, now `{trace, cause}`, instead of `cause_class` and `cause_message`. In `spyglass_groups`, `class` becomes `tag`, and the new `data` JSON column holds the values shown but never filtered on: the `file` and `line` of the exception groups, which it replaces, and the details of the security advisories, so far in `source`. The new `spyglass_buckets` (`kind`, `bucket`, `scope`, `tag`, `subject`, `count`, `sum`, `max`) replaces `spyglass_queue_aggregates`: the Queue module writes a row per outcome (`queue:queued`, `queue:processed`, `queue:failed`, `queue:released`, `queue:timed_out`), with `connection:queue` as `tag` and the job class as `subject`, and its pages, totals, queue heartbeats and metrics read from it. The dashboard, the reports and the commands show the same data as before. The README tells custom modules how to use `tag`, `data` and `spyglass_buckets` (#74).
- `prunable()` takes a list of kinds as `kind`, for a module that writes several kinds in a shared table, as the Queue module does in `spyglass_buckets` (#74).
- **Monitoring endpoints configuration.** The health and metrics endpoints are configured under `monitoring.health` and `monitoring.metrics`, as their `{path}/monitoring/...` URLs, with the `SPYGLASS_MONITORING_HEALTH_*` and `SPYGLASS_MONITORING_METRICS_*` variables. `SPYGLASS_HEALTH_ENABLED` no longer switches the health endpoint, only the Health module (#73).
- The metric family `spyglass_schedule_failing_tasks` is renamed `spyglass_schedule_tasks_failing`, as `spyglass_exception_groups_unresolved` (#73).
- `spyglass:exceptions {fingerprint}` shows one exception group, as `spyglass:jobs`, `spyglass:http-calls`, `spyglass:request-traces` and `spyglass:schedule` show one item. `spyglass:exception` remains as a hidden alias. The Boost skill and the actions of the failed job reports use the new form (#73).
- Health checks return a readonly `Keepsuit\Spyglass\Health\Result`, with the `ok()`, `info()`, `warning()` and `error()` constructors, each `(mixed $value = null, ?string $message = null)`, instead of a positional array. The shipped health checks use it too (#73).
- `Spyglass::cacheStore()`, `withScopeLabels()` and `scopeLabels()` are now `@internal`, and `scopeLabels()` is gone from the facade docblock. The docblocks and the README tell `Spyglass::utc()`, to the second for the tables of a module's own, from `Spyglass::stamp()`, with milliseconds as the shared tables require (#73).
- The README states what the compatibility of the custom module API covers: the required parameters by position and the optional parameters by name, with new parameters, field types and keys of returned arrays always added as optional. The format of `--json` and `?format=agent` is not covered by semantic versioning and can change in a minor release: the Boost skill ships with the package and follows it (#73).

### Fixed

- Failed jobs indexed by `spyglass:prune` from the failer, which have no fingerprint and may have no readable exception class, store null in `spyglass_queue_failed_jobs` instead of an empty string. The migration turns the empty strings already stored into null (#36).

### Experimental API

The shared tables change shape: `level` and `class` become `tag`, `cause_class`, `cause_message`, `file` and `line` are gone, `spyglass_groups` gains `data`, and `spyglass_buckets` is open to custom kinds. `prunable()` accepts a list of kinds. `Widget::action()` gains `fields` and `Widget::table()` gains `toolbar`. `Result` joins the custom module API, and a `Check` closure returns it instead of an array.

## [v0.4.0](https://github.com/keepsuit/laravel-spyglass/compare/v0.3.0...v0.4.0) - 2026-12-12

### Upgrade

A published config file leaves the new HTTP calls module disabled: copy its `Modules\HttpCalls\HttpCallsModule` entry from the package config to enable it. No migrations to publish. The security advisories are off until `advisories.enabled` is added to the Health module's entry.

### Added

- **HTTP calls module.** Records the outgoing calls of Laravel's HTTP client that fail: a connection failure, or a response at or above `min_status` (500 by default, 400 to include client errors). Each failed call keeps its method, host, path, masked query string (`query_allowlist` of the module), status, duration and source, never a body or a header, and is grouped by method, host and status. Throttled and capped as log entries are. It has its own page, an overview card, a `spyglass:status` section, the `spyglass:http-calls` command and agent report, and an `http-calls.failing` alert condition, off by default (#26).
- **Module labels.** A module can override the static `label()` of `Keepsuit\Spyglass\Modules\Module` to set its text in the menu and in its `Unavailable` metric on the overview, the headline of its name by default. The HTTP calls module reads "HTTP calls" (#66).
- **Security advisories.** An opt-in part of the Health module (`advisories.enabled`, off by default): `spyglass:advisories`, scheduled daily, sends the names of the installed packages, without dev requirements and metapackages, to Packagist's security advisories API and stores the advisories that affect the installed versions, matched with `composer/semver`, now required. They show on the Health page, in `spyglass:status`, in the new `spyglass:health` command and `?format=agent` report of the Health page and in the `health.advisories` alert condition, on by default. The `advisories` health check warns with their number, or when the last successful refresh is older than 2 days; it never fails the health endpoint. An advisory whose affected versions cannot be read is discarded and logged as a warning, and a stored one keeps its row. `advisories.ignore` lists advisory or CVE ids never reported (#27).
- A `link` value of a widget whose URL starts with `http://` or `https://` opens that address in a new tab, instead of a dashboard path.
- `Widget::field()` takes a `width`, in characters, that caps a text column.

### Fixed

- **Health checks with the storage left out.** When `health.connections` leaves the Spyglass connection out, the health checks still connect to it, with the 2 second connect timeout and no check of its own, so the module checks that read the Spyglass tables, such as the Queue module's list of queues, run instead of treating the storage as unavailable (#69).

### Experimental API

`Module::label()` and the `width` of `Widget::field()` join the custom module API: they can change in any `0.x` or `1.x` release until a later `1.x` marks them stable.

## v0.3.0 - 2026-12-08

### Upgrade

Publish the migrations again and run them: they add `create_spyglass_alerts_table`, which creates `spyglass_alerts`. The migration already published stays as it is.

```bash
php artisan vendor:publish --tag="spyglass-migrations"
php artisan migrate
```
A published config file keeps working: the new options take their defaults. `spyglass:monitor` is added to the application schedule every minute (`schedule_monitor`).

A custom module that implements `status()` must now return a `Keepsuit\Spyglass\Status\Summary` instead of an array: `Summary::of($label, $count, $items, $hasMore, $next)` builds the same line. See [Status summary](https://github.com/keepsuit/laravel-spyglass#status-summary).

### Added

- **Heartbeats.** The scheduler heartbeat is the last run of `spyglass:monitor`. Each queue's heartbeat is the age of its oldest pending job, read from the queue backend (`database`, `redis`, and `failover` over them), with a stuck threshold per queue (`stuck_after`, default 10 minutes). Stuck queues show in `spyglass:status` and on the Queue page (#24, #48).
- **Alerts.** `spyglass:monitor` evaluates the alert conditions of the enabled modules every minute and notifies the `alerts.channels` (mail and Slack built in, any Laravel notification channel) when a condition starts failing and when it recovers, with an optional reminder (`remind_after`). On by default: new or reopened exception groups, failing scheduled tasks, stuck queues, health checks in error. Off by default: failed jobs per job class, critical logs. The state is stored in `spyglass_alerts`, so a cache flush does not resend anything (#23, #49).
- **Monitoring endpoints.** `{path}/monitoring/metrics` (Prometheus) and `{path}/monitoring/health` (200 or 503, by key and status only), off until `enabled`. With a token set they require it; without one they are open on purpose, to restrict with their `middleware` or the network. The README has a `ServiceMonitor` and a `PrometheusRule` example (#25, #50).
- **Module health checks.** `Module::healthChecks()` lets a module declare checks, keyed `{module}:{key}`, run within the same time budget as the shipped ones and shown wherever they are. The queue checks now come from the Queue module, so they are gone when it is disabled. A check is a `Keepsuit\Spyglass\Health\Check` with an optional unit. `Spyglass::storageAvailable()` tells a check whether the Spyglass tables answered (#51, #53, #60).
- `Spyglass::stamp()`: a datetime as stored in the shared tables, UTC with milliseconds (#52).
- `Alert::forKeys()` builds the alerts of a condition from the failing keys of its rows (#60).

### Changed

- `Module::status()` returns a `Summary`, validated like the other hooks: a module that returns anything else is reported as failed (#60).
- `Spyglass::report()`, `chunkSize()`, `isIgnoring()`, `cache()` and `check()` are now `@internal`. `Spyglass::enabled()` and `Spyglass::utc()` are documented as public (#60).

### Experimental API

`Module::alerts()`, `Module::metrics()`, `Module::healthChecks()`, `Condition`, `Alert`, `Family`, `Check` and `Summary` join the custom module API: they can change in any `0.x` or `1.x` release until a later `1.x` marks them stable.

### Fixed

- A custom module whose `boot()`, `overview()` or `status()` throws no longer breaks the application boot, the overview or `spyglass:status`: it shows as unavailable and the failure is reported (#58).
- `spyglass:monitor` still evaluates the alerts when the scheduler heartbeat cannot be stored, and then fails (#52).

## v0.2.1 - 2026-12-06

No migrations to publish.

### Fixed

- `spyglass:prune` keeps pruning the other modules when one of them fails, such as on a missing table. The failure is logged and shown next to the module's name, and the command returns a failure exit code instead of throwing: a schedule `onFailure` hook now fires there (#47).

### Documentation

- Custom modules: registering only when Spyglass is installed, with `suggest` and `conflict`; datetimes in the shared tables (UTC with milliseconds); testing a module (#47).

## v0.2.0 - 2026-12-06

No migrations to publish.

### Added

- **Custom modules (experimental).** An application or a package can add a module of its own with `Spyglass::module()`: it records entries through the Spyglass buffer, describes its pages with the same widgets as the shipped modules, without a frontend build, and appears in the menu, the overview, `spyglass:status` and `spyglass:prune`. It can store its entries in the shared `spyglass_entries` and `spyglass_groups` tables or in tables of its own. `Module`, `Widget`, `Spyglass::module()` and the shared tables are experimental: they can change in any `0.x` or `1.x` release until a later `1.x` marks them stable. See [Custom modules](https://github.com/keepsuit/laravel-spyglass#custom-modules) (#22, #41, #42, #46).

### Changed

- The overview and `spyglass:status` follow the order of `spyglass.modules` (default: schedule, queue, exceptions, logs) (#41).
- Every unsafe request to the dashboard API checks the CSRF token, whatever the `middleware` option. With a stack other than `web`, a request without a token to a disabled or unauthorized module now gets 419 instead of 404 or 403, the same order as the `web` group (#42).

### Fixed

- When the database rejects one row of a batch, only that row is lost and logged. Before, the other rows stored in the same statement were lost too (#46).

## v0.1.1 - 2026-12-04

No migrations to publish.

### Upgrade note

Exceptions thrown in vendor code, whose only application frame was an entry point (`artisan`, `public/index.php`), are now located where they are thrown. Their fingerprint changes: new occurrences go to new exception groups, and the old groups merged under `artisan:35` or `public/index.php` stop receiving occurrences until retention prunes them. They can be marked resolved.

### Fixed

- Exceptions with no application frame are no longer located at the entry point and merged into one group (#34, #37).
- `spyglass:prune` adds to the failed jobs index the jobs already in the failer, such as those that failed before Spyglass was installed. Supported with the `database-uuids` and `file` failers. Run `php artisan spyglass:prune` once after upgrading to index them (#36, #40).

### Added

- Exception groups say whether they are ongoing, how often they occur (`interval`) and in how many of the last 60 minutes they occurred (`active_minutes`), in the console commands, the agent reports and the dashboard, with an "Ongoing" badge in the list (#35, #39).
- `spyglass:exception`, `spyglass:jobs {uuid}` and `spyglass:schedule {key}` show the first 5 frames from the throw site even when they are vendor frames. `spyglass:exception --full` prints the whole stored trace. Only new occurrences store the throw site (#33, #38).

## v0.1.0 - 2026-12-03

First release. Spyglass is one dashboard for a Laravel application in production, meant to replace Telescope, Horizon's dashboard and Pulse with something safe to keep enabled.

As a `0.x` release, a minor version can include breaking changes.

### Modules

- **Schedule**: every scheduled task with its last run, duration, outcome and output, the next run and missed runs.
- **Queue**: queued, processed, failed, released and timed out jobs per queue and job class, pending, running and delayed sizes, failed jobs with retry and delete.
- **Exceptions**: grouped by class and location, with occurrences, sources and trace, resolve, and reopen on a new occurrence.
- **Logs**: `warning` and above through the `spyglass` log channel.
- **Health**: database and cache latency, pending jobs per queue, debug mode in production, PHP, Laravel and package versions, the deployed version.

### Highlights

- Entries are buffered in memory and written in one batch per request, job or command, outside the application's transactions. A storage failure never breaks the application.
- Queue metrics come from Laravel events: the same with `queue:work` and Horizon, no Redis required.
- Multi-tenant scope from Context keys, with labels, to filter exceptions, queues and logs.
- Coding agents: `spyglass:*` console commands (Markdown or `--json`), a Laravel Boost skill, `?format=agent` on the dashboard API, "Copy prompt" buttons and WebMCP tools.

### Requirements

PHP 8.3+, Laravel 12.41+ or 13, MySQL/MariaDB, PostgreSQL or SQLite.

See the [README](https://github.com/keepsuit/laravel-spyglass#installation) to install.
