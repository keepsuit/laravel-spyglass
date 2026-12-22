<?php

use Keepsuit\Spyglass\Modules;

return [

    /*
     * Master switch. When disabled Spyglass registers no listeners, routes or schedules.
     */
    'enabled' => env('SPYGLASS_ENABLED', true),

    /*
     * Dashboard domain (null = any), URI prefix and route middleware. Access is always checked with the
     * `viewSpyglass` gate or the `Spyglass::auth()` callback. The middleware must start the session (`web`):
     * the actions check the CSRF token.
     */
    'domain' => env('SPYGLASS_DOMAIN'),

    'path' => env('SPYGLASS_PATH', 'spyglass'),

    'middleware' => ['web'],

    /*
     * Database connection for the entries (null = application default), resolved once at boot.
     */
    'storage' => [
        'connection' => env('SPYGLASS_DB_CONNECTION'),
    ],

    /*
     * Cache store (null = application default), resolved once at boot. `array` keeps it per process.
     */
    'cache' => env('SPYGLASS_CACHE_STORE'),

    /*
     * Laravel Context keys stored with every entry. Hidden context is never stored.
     * Use `Spyglass::resolveScopeUsing()` to derive a filterable scope from them.
     */
    'context' => [],

    /*
     * Register `spyglass:prune` in the application schedule (daily).
     */
    'schedule_prune' => true,

    /*
     * Register `spyglass:monitor` in the application schedule (every minute), and `spyglass:digest` (daily at
     * `alerts.digest.at`). The monitor's last run is the scheduler heartbeat, and it sends the alerts: without it, the
     * heartbeat is unknown and no alert is sent.
     */
    'schedule_monitor' => true,

    /*
     * Endpoints for external monitoring, under `{path}/monitoring` on any domain, outside the dashboard middleware:
     * each runs its own `middleware` instead, e.g. `throttle:60,1` or an IP allowlist. Each endpoint is registered
     * only once enabled. With a token it requires it, else it is open. `metrics`: Prometheus text format, with the
     * token as a bearer token. `health`: 200 or 503, with the token as a bearer token or the `token` query parameter.
     */
    'monitoring' => [
        'health' => [
            'enabled' => env('SPYGLASS_MONITORING_HEALTH_ENABLED', false),
            'token' => env('SPYGLASS_MONITORING_HEALTH_TOKEN'),
            'middleware' => [],
            // Seconds since the last scheduler heartbeat before the health endpoint fails. Unknown always fails.
            'scheduler_late_after' => 300,
        ],

        'metrics' => [
            'enabled' => env('SPYGLASS_MONITORING_METRICS_ENABLED', false),
            'token' => env('SPYGLASS_MONITORING_METRICS_TOKEN'),
            'middleware' => [],
        ],
    ],

    /*
     * Alerts evaluated by `spyglass:monitor`. An immediate alert is sent to every channel once its key has failed for
     * its grace period; the others, and every recovery, go to the daily digest, mailed to the `mail` route. `channels`
     * maps each Laravel notification channel to its route, as `Notification::route()`; a channel without a route is
     * skipped, and without any no alert is evaluated. Slack needs `laravel/slack-notification-channel`. Each module
     * turns its own conditions on or off under its `alerts` option: `true`, `false`, or an array that turns it on
     * unless its `enabled` is false and overrides its `severity` (`immediate` or `digest`), `grace` (minutes) and, for
     * a condition counting events, `cooldown` (minutes): a condition with a state, such as `queue.stuck`, ignores it.
     */
    'alerts' => [
        'channels' => [
            // Comma-separated.
            'mail' => array_values(array_filter(array_map('trim', explode(',', (string) env('SPYGLASS_ALERTS_MAIL', ''))))),
            'slack' => env('SPYGLASS_ALERTS_SLACK'),
            // Live channels: the message is marked as resolved with the alert. With one of them the mail gets only the
            // digest. Telegram needs both the token of the bot and the id of the chat.
            'telegram' => [
                'token' => env('SPYGLASS_ALERTS_TELEGRAM_TOKEN'),
                'chat' => env('SPYGLASS_ALERTS_TELEGRAM_CHAT'),
            ],
            // The URL of an incoming webhook of the space.
            'google_chat' => env('SPYGLASS_ALERTS_GOOGLE_CHAT'),
        ],
        // Hours between reminders while an immediate alert is still failing. Null: no reminder.
        'remind_after' => null,
        // Sent only when there is something to report. Timezone null: `app.timezone`.
        'digest' => [
            'at' => '08:00',
            'timezone' => null,
        ],
    ],

    /*
     * Modules, in dashboard order. A module left out is disabled. Retention values are in days.
     */
    'modules' => [
        Modules\Schedule\ScheduleModule::class => [
            'enabled' => env('SPYGLASS_SCHEDULE_ENABLED', true),
            'retention' => [
                'runs' => 30,
            ],
            // Runs kept per task, newest first, within the retention. Not successful: failed or interrupted.
            'keep_per_task' => [
                'successful' => 10,
                'failed' => 100,
            ],
            // Seconds after a due time before a task without a run or a skip is reported as missed.
            // Keep it above 60: skips of sub-minute tasks are written at most every 30 seconds.
            'missed_after' => 90,
            // Options per task, by its label as the dashboard shows it: `missed_after`, and `immediate` to send its
            // `failing` alerts right away instead of in the digest.
            'tasks' => [
                // 'backup:run' => ['missed_after' => 600, 'immediate' => true],
            ],
            // Seconds after which a run that never reported an outcome is shown as interrupted.
            'interrupted_after' => 86400,
            'alerts' => [
                // A scheduled task failed, interrupted or missed: in the digest.
                'failing' => true,
            ],
        ],

        Modules\Queue\QueueModule::class => [
            'enabled' => env('SPYGLASS_QUEUE_ENABLED', true),
            'retention' => [
                'counters' => 7,
                'failed_jobs' => 30,
            ],
            // Also keep the counters per scope, next to the totals. Adds a row per active scope.
            'counters_by_scope' => false,
            // Seconds the oldest pending job of a queue can wait before the queue is stuck, by `connection:queue`;
            // `*` for the others. Behind a `failover` connection, the backend's key wins over the failover's.
            'stuck_after' => [
                '*' => 600,
            ],
            'alerts' => [
                // A queue stuck for 15 minutes.
                'stuck' => true,
                // A job failed after its last attempt, sent at most once a day per job class (`cooldown`, in minutes);
                // each failed job is counted in the digest. A threshold of failed jobs within 15 minutes, per job class:
                // ['threshold' => ['*' => 1, App\Jobs\Sync::class => 5]], where `*` matches any part.
                'failed_jobs' => true,
            ],
        ],

        Modules\Exceptions\ExceptionsModule::class => [
            'enabled' => env('SPYGLASS_EXCEPTIONS_ENABLED', true),
            'retention' => [
                'occurrences' => 30,
                'resolved_groups' => 30,
            ],
            // Query string keys stored with their value. Every other value is stored as `***`.
            'query_allowlist' => [],
            // Composer packages whose files count as application code, for the location and the grouping of
            // exceptions: `*` matches any part of a name (`acme/*`).
            'application_packages' => [],
            'alerts' => [
                // A new exception group, or one reopened by a new occurrence.
                'new' => true,
            ],
        ],

        // Records what reaches the `spyglass` log channel: add it to the application's log stack.
        Modules\Logs\LogsModule::class => [
            'enabled' => env('SPYGLASS_LOGS_ENABLED', true),
            'retention' => [
                'entries' => 7,
            ],
            // Lowest level stored.
            'level' => 'warning',
            'alerts' => [
                // A log message at `critical` and above, sent at most once a day per message (`cooldown`, in minutes);
                // each message is counted in the digest.
                'critical' => false,
            ],
        ],

        // Records the failed calls of Laravel's HTTP client: no response, or a status at or above `min_status`.
        Modules\HttpCalls\HttpCallsModule::class => [
            'enabled' => env('SPYGLASS_HTTP_CALLS_ENABLED', true),
            'retention' => [
                'calls' => 7,
            ],
            // Lowest response status recorded: 400 includes the client errors.
            'min_status' => 500,
            // Query string keys stored with their value. Every other value is stored as `***`.
            'query_allowlist' => [],
            'alerts' => [
                // Failed calls of a call group in 3 distinct minutes within 15 minutes, sent at most once a day per call
                // group (`cooldown`, in minutes); the minutes with failed calls are counted in the digest. Minutes per
                // call group: ['threshold' => ['*' => 3, 'POST api.example.com *' => 1]], matching `{method} {host} {status}`.
                'failing' => true,
            ],
        ],

        // Records everything that happens in the HTTP requests chosen by a trace rule of the dashboard or by
        // `Spyglass::traceWhen()`, query bindings included. Rules are read from the cache: share it between servers.
        Modules\RequestTraces\RequestTracesModule::class => [
            'enabled' => env('SPYGLASS_REQUEST_TRACES_ENABLED', false),
            // Trace rules of the dashboard, read from the cache on every request. Off: only `Spyglass::traceWhen()`
            // chooses the requests to trace, and a request that it does not choose costs nothing more.
            'rules' => env('SPYGLASS_REQUEST_TRACES_RULES', true),
            'retention' => [
                'traces' => 1,
            ],
            // Request traces kept per minute, across processes.
            'per_minute' => 10,
            // Trace events kept per request trace: the others are only counted.
            'max_events' => 500,
            // Request headers stored as `***`, matched case-insensitively.
            'mask_headers' => ['authorization', 'cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'php-auth-pw'],
            // Store the request body, at most 16 KB, with the values of `mask_keys` stored as `***` at any depth and
            // files reduced to their name, type and size. Turning it on is a privacy decision of the application.
            'capture_body' => false,
            'mask_keys' => ['password', 'password_confirmation', 'current_password', 'token', 'secret', '_token'],
        ],

        // Records every mail and notification sent, failed or skipped, to debug sending: never a body or a
        // header. `Spyglass::recordSendWhen()` chooses the sends recorded.
        Modules\Notifications\NotificationsModule::class => [
            'enabled' => env('SPYGLASS_NOTIFICATIONS_ENABLED', false),
            'retention' => [
                'sends' => 7,
            ],
            // Mail addresses: `masked` (m***@example.com) or `full`, which allows searching a recipient. Storing them
            // in full is a privacy decision of the application.
            'recipients' => env('SPYGLASS_NOTIFICATIONS_RECIPIENTS', 'masked'),
        ],

        Modules\Health\HealthModule::class => [
            'enabled' => env('SPYGLASS_HEALTH_ENABLED', true),
            // Deployed version (a git tag or commit), hidden when empty. The keepsuit/laravel chart sets APP_VERSION.
            'app_version' => env('APP_VERSION'),
            // Composer packages whose installed version is shown, keyed by label.
            'packages' => [
                'Spyglass' => 'keepsuit/laravel-spyglass',
            ],
            // Database connections and cache stores checked. Null: the application default and the one Spyglass uses.
            // A Spyglass connection left out is still connected to, without a check, for the checks of the modules.
            'connections' => null,
            'cache_stores' => null,
            // Security advisories of the installed packages, refreshed daily by `spyglass:advisories`.
            'advisories' => [
                // Sends the names of the installed packages to packagist.org once a day.
                'enabled' => env('SPYGLASS_HEALTH_ADVISORIES_ENABLED', false),
                // Advisory ids (PKSA-…) or CVE ids never reported.
                'ignore' => [],
            ],
            'alerts' => [
                // A health check in error for a minute.
                'error' => true,
                // A security advisory affecting an installed package, while `advisories.enabled` is on: in the digest.
                'advisories' => true,
            ],
        ],
    ],

];
