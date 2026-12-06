# Changelog

All notable changes to `laravel-spyglass` will be documented in this file.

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
