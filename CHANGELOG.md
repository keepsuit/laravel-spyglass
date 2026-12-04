# Changelog

All notable changes to `laravel-spyglass` will be documented in this file.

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
