<?php

use Keepsuit\Spyglass\Modules;

return [

    /*
     * When disabled Spyglass registers no listeners, routes or schedules.
     */
    'enabled' => env('SPYGLASS_ENABLED', true),

    /*
     * Domain (null = any), URI prefix and middleware of the dashboard. The middleware must start the session: the
     * actions check the CSRF token. Access is checked with the `viewSpyglass` gate or the `Spyglass::auth()` callback.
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
     * Register `spyglass:monitor` (every minute) and `spyglass:digest` (daily) in the application schedule. The monitor
     * sends the alerts and records the scheduler heartbeat. Set a number of minutes, up to 30, to run it less often: the
     * alerts can arrive that much later. It runs in the process of `schedule:run`, and starts another
     * to send, or past 10 seconds.
     */
    'schedule_monitor' => true,

    /*
     * Endpoints for external monitoring, under `{path}/monitoring` on any domain: `health` answers 200 or 503,
     * `metrics` in the Prometheus text format. They skip the dashboard middleware, and are open without a token.
     */
    'monitoring' => [
        'health' => [
            'enabled' => env('SPYGLASS_MONITORING_HEALTH_ENABLED', false),
            'token' => env('SPYGLASS_MONITORING_HEALTH_TOKEN'),
            'middleware' => [],
            // Seconds since the last scheduler heartbeat before the health endpoint fails.
            'scheduler_late_after' => 300,
        ],

        'metrics' => [
            'enabled' => env('SPYGLASS_MONITORING_METRICS_ENABLED', false),
            'token' => env('SPYGLASS_MONITORING_METRICS_TOKEN'),
            'middleware' => [],
        ],
    ],

    /*
     * Alerts evaluated by `spyglass:monitor`. An immediate alert goes to every channel, the others to the daily digest,
     * mailed to the `mail` route. `channels` maps each Laravel notification channel to its route: one without a route
     * is skipped. Slack needs `laravel/slack-notification-channel`. The `alerts` option of each module turns its
     * conditions on or off: `true`, `false`, or an array overriding their `severity` (`immediate` or `digest`), `grace`
     * and `cooldown` (in minutes).
     */
    'alerts' => [
        'channels' => [
            // Comma-separated.
            'mail' => array_values(array_filter(array_map('trim', explode(',', (string) env('SPYGLASS_ALERTS_MAIL', ''))))),
            'slack' => env('SPYGLASS_ALERTS_SLACK'),
            // Live channels: the message is marked once the alert resolves, and the mail gets only the digest.
            'telegram' => [
                'token' => env('SPYGLASS_ALERTS_TELEGRAM_TOKEN'),
                'chat' => env('SPYGLASS_ALERTS_TELEGRAM_CHAT'),
            ],
            // The URL of an incoming webhook.
            'google_chat' => env('SPYGLASS_ALERTS_GOOGLE_CHAT'),
        ],
        // Hours between reminders of an immediate alert still failing. Null: no reminder.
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
            // Runs kept per task, within the retention. Failed includes interrupted.
            'keep_per_task' => [
                'successful' => 10,
                'failed' => 100,
            ],
            // Seconds after a due time before a task that did not run is reported as missed. Keep it above 60: skips of
            // sub-minute tasks are written at most every 30 seconds.
            'missed_after' => 90,
            // Options by task label: `missed_after`, and `immediate` to send its `failing` alerts right away.
            'tasks' => [
                // 'backup:run' => ['missed_after' => 600, 'immediate' => true],
            ],
            // Seconds after which a run without an outcome is shown as interrupted.
            'interrupted_after' => 86400,
            'alerts' => [
                // A task failed, interrupted or missed: in the digest.
                'failing' => true,
            ],
        ],

        Modules\Queue\QueueModule::class => [
            'enabled' => env('SPYGLASS_QUEUE_ENABLED', true),
            'retention' => [
                'counters' => 7,
                'failed_jobs' => 30,
            ],
            // Also keep the counters per scope: adds a row per active scope.
            'counters_by_scope' => false,
            // Seconds the oldest pending job can wait before its queue is stuck, by `connection:queue`, `*` for the
            // others.
            'stuck_after' => [
                '*' => 600,
            ],
            'alerts' => [
                // A queue stuck for 15 minutes.
                'stuck' => true,
                // A failed job, at most once a day per job class. To alert from a number of failed jobs within 15
                // minutes:
                // ['threshold' => ['*' => 1, App\Jobs\Sync::class => 5]]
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
            // Composer packages whose files count as application code, such as `acme/*`, to locate and group
            // exceptions.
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
                // A log message at `critical` or above, at most once a day per message.
                'critical' => false,
            ],
        ],

        // Records the failed calls of Laravel's HTTP client: no response, or a status at or above `min_status`.
        Modules\HttpCalls\HttpCallsModule::class => [
            'enabled' => env('SPYGLASS_HTTP_CALLS_ENABLED', true),
            'retention' => [
                'calls' => 7,
            ],
            // Lowest status recorded: 400 includes the client errors.
            'min_status' => 500,
            // Query string keys stored with their value. Every other value is stored as `***`.
            'query_allowlist' => [],
            'alerts' => [
                // Failed calls of a call group in 3 distinct minutes within 15, at most once a day per group. To change
                // the minutes, by `{method} {host} {status}`:
                // ['threshold' => ['*' => 3, 'POST api.example.com *' => 1]]
                'failing' => true,
            ],
        ],

        // Records everything that happens in the HTTP requests chosen by a trace rule or by `Spyglass::traceWhen()`,
        // query bindings included. Rules are read from the cache: share it between servers.
        Modules\RequestTraces\RequestTracesModule::class => [
            'enabled' => env('SPYGLASS_REQUEST_TRACES_ENABLED', false),
            // Trace rules of the dashboard, read from the cache on every request. Off: only `Spyglass::traceWhen()`
            // applies.
            'rules' => env('SPYGLASS_REQUEST_TRACES_RULES', true),
            'retention' => [
                'traces' => 1,
            ],
            // Request traces kept per minute, across processes.
            'per_minute' => 10,
            // Trace events kept per request trace.
            'max_events' => 500,
            // Request headers stored as `***`.
            'mask_headers' => ['authorization', 'cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'php-auth-pw'],
            // Store the request body, at most 16 KB, with the values of `mask_keys` as `***`. Turning it on is a
            // privacy decision of the application.
            'capture_body' => false,
            'mask_keys' => ['password', 'password_confirmation', 'current_password', 'token', 'secret', '_token'],
        ],

        // Records every mail and notification sent, failed or skipped, or those `Spyglass::recordSendWhen()` chooses:
        // never a body or a header.
        Modules\Notifications\NotificationsModule::class => [
            'enabled' => env('SPYGLASS_NOTIFICATIONS_ENABLED', false),
            'retention' => [
                'sends' => 7,
            ],
            // Mail addresses: `masked` (m***@example.com) or `full`, a privacy decision of the application.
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
                // A security advisory affecting an installed package: in the digest.
                'advisories' => true,
            ],
        ],
    ],

];
