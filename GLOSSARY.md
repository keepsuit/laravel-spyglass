# Spyglass

A monitoring dashboard that lives inside one Laravel application and shows what happened in it in production: scheduled tasks, queues, exceptions, logs, failed HTTP calls, request traces and health.

## Language

### Collection

**Module**:
One area of the dashboard with its own data, configuration and retention. Spyglass ships Schedule, Queue, Exceptions, Logs, HTTP calls, Request traces, Notifications and Health; an application or a package can add a **Custom module**.
_Avoid_: Watcher, recorder, feature

**Custom module**:
A **Module** added by an application or a package rather than shipped with Spyglass.
_Avoid_: Plugin, extension

**Entry**:
One thing recorded by a **Module**: an **Occurrence**, a **Log entry**, a **Failed call**, a **Request trace**, a **Run**, a **Failed job**, a **Send** or a queue counter.
_Avoid_: Record, event, row

**Source**:
The specific unit of work an **Entry** was recorded in, such as `POST /checkout` or one job class.
_Avoid_: Origin, caller

**Source type**:
The kind of a **Source**: a request, a job, a console command or a scheduled **Task**.
_Avoid_: Context type, origin type

**Context keys**:
The Laravel Context values the application chooses to store with every **Entry**.
_Avoid_: Metadata

**Scope**:
A value derived from the **Context keys** that partitions the data, such as a tenant, so every page can be filtered by it.
_Avoid_: Tenant, partition

**Scope label**:
The human name shown for a **Scope** in place of its value.
_Avoid_: Scope name

**Application code**:
The code an **Exception group** is located in: the application's own files outside `vendor/`, plus the packages the application declares as its own.
_Avoid_: User code, project code

**Tag**:
The short category an **Entry** or a counter is filtered by, with the same meaning in every shared table: a log level, an HTTP status, an exception class, a queue.
_Avoid_: Label, category

**Bucket**:
A span of time, in UTC, that a counter adds up its **Entries** over, such as the 5 minutes of a queue counter. Each **Module** chooses the size of its buckets.
_Avoid_: Interval, window, slot

**Retention**:
How long a **Module** keeps its **Entries** before pruning them.
_Avoid_: TTL, expiry

### Exceptions

**Exception group**:
All the **Occurrences** of one exception class thrown at the same place in **Application code**, identified by its **Fingerprint**. The dashboard titles its page "Exceptions".
_Avoid_: Issue, error group

**Fingerprint**:
The identity of a group of entries, such as an **Exception group**, a **Log group** or a **Call group**. For an exception it ignores the message; for a log it is the level and the message; for a failed call its method, host and status.
_Avoid_: Hash, signature

**Occurrence**:
One time an exception of an **Exception group** was reported, with its **Source**, user, **Scope** and trace.
_Avoid_: Instance, event, hit

**Location**:
The first frame of **Application code** in an exception's trace, skipping the entry points (`artisan`, `index.php`) as calling frames, else the throw site, shown as file and line.
_Avoid_: Origin, culprit

**Cause**:
The innermost previous exception wrapped by an **Occurrence**.
_Avoid_: Root exception, inner exception

**Resolved**:
The status of an **Exception group** marked as handled. A new **Occurrence** makes it **Unresolved** again (reopened).
_Avoid_: Closed, fixed, ignored

**Unresolved**:
The status of an **Exception group** that has **Occurrences** nobody marked as handled yet.
_Avoid_: Open, active

**Ongoing**:
An **Unresolved** **Exception group** whose last **Occurrence** is recent compared with how often it occurs.
_Avoid_: Active, live, firing

### Logs

**Log entry**:
One message the application logged at the configured minimum level or above through the Spyglass log channel.
_Avoid_: Log line, log record

**Log group**:
All the **Log entries** with the same level and message, identified by their **Fingerprint**.
_Avoid_: Log signature, message group

### Schedule

**Task**:
One entry of the application's schedule, as the dashboard lists it: a command, a job or a closure with its frequencies.
_Avoid_: Cron job, scheduled job, event

**Run**:
One execution of a **Task**, with its outcome, duration, exit code and output.
_Avoid_: Execution, invocation

**Interrupted**:
The outcome of a **Run** that started but never reported how it ended.
_Avoid_: Crashed, stuck, timed out

**Missed**:
The state of a **Task** that was due and neither ran nor was skipped. There is no **Run** for it.
_Avoid_: Missed run, late, overdue

**Skipped**:
The state of a **Task** that was due but did not run on purpose: overlapping, maintenance mode, another server, a filter.
_Avoid_: Ignored, cancelled

**Removed**:
The state of a **Task** that is no longer in the application's schedule, still listed with its past **Runs**.
_Avoid_: Stale, deleted

**Scheduler heartbeat**:
The last run of `spyglass:monitor`, which the package schedules every minute, in the process of `schedule:run`, unless told not to: its age tells whether the scheduler still runs.
_Avoid_: Ping, scheduler check

**Sub-minute task**:
A **Task** that runs more than once a minute.
_Avoid_: Frequent task, seconds task

### Queue

**Queued**:
A job pushed onto a queue. Jobs run synchronously or after the response are not queued.
_Avoid_: Dispatched, enqueued

**Attempt**:
One time a worker picks up a job. Each attempt ends **Processed**, **Failed**, **Released** or **Timed out**.
_Avoid_: Try, execution

**Processed**:
An **Attempt** that completed the job.
_Avoid_: Succeeded, completed

**Released**:
An **Attempt** that put the job back on the queue to retry it later.
_Avoid_: Requeued

**Timed out**:
An **Attempt** stopped by the worker timeout.
_Avoid_: Killed, expired

**Retried**:
An **Attempt** after which the job will run again: **Released** or **Timed out**.
_Avoid_: Requeued, repeated

**Failed job**:
A job that ran out of **Attempts** or failed explicitly, kept by Laravel's failer until it is retried or forgotten.
_Avoid_: Dead job, errored job

**Pending**:
The jobs on a queue ready to be picked up by a worker right now, read from the queue backend.
_Avoid_: Backlog, waiting

**Running**:
The jobs on a queue currently picked up by a worker, read from the queue backend.
_Avoid_: Reserved, in progress

**Delayed**:
The jobs on a queue waiting for their delay to pass before they become **Pending**.
_Avoid_: Scheduled, deferred

**Queue heartbeat**:
The age of the oldest **Pending** job of a queue, read from the queue backend and shared for a few seconds, and whether the queue is **Stuck**. Unavailable when the driver cannot report it.
_Avoid_: Queue lag, wait time

**Stuck**:
A queue whose oldest **Pending** job has waited longer than the queue's threshold, read from its **Queue heartbeat**. Workers are not checked: a stuck queue is the signal that no worker takes its jobs. On redis the age counts from when the job was queued, delays and releases included, so a delayed or released job can read as stuck as soon as it becomes pending.
_Avoid_: Stalled, blocked, late

### HTTP calls

**Failed call**:
One outgoing HTTP call made with Laravel's HTTP client that got no response (a connection failure) or a response with a status at or above the module's threshold.
_Avoid_: Request, outgoing request, HTTP error

**Call group**:
All the **Failed calls** with the same method, host and status, `connection` for connection failures. The path stays on each **Failed call**.
_Avoid_: Endpoint, integration

### Notifications

**Send**:
One mail or notification handed to one channel, with its **Outcome**, recorded by the Notifications module. A notification sent by mail is one **Send** on the `mail` channel.
_Avoid_: Delivery (Spyglass never knows whether it arrived), message, dispatch

**Outcome**:
How a **Send** ended: sent, failed or skipped (the notification declined to be sent). A plain mailable is only ever sent: its failures are **Occurrences**.
_Avoid_: Status, result

### Request traces

**Request trace**:
Everything that happened in one HTTP request chosen by a **Trace rule** or by `Spyglass::traceWhen()`: its request data and the **Trace events** of its timeline. The **Entries** recorded during the request share its uuid as their `source_id`.
_Avoid_: Trace (an exception's stack trace), profile

**Trace event**:
One thing in the timeline of a **Request trace**: a query with its bindings, a log message, an exception, an outgoing HTTP call, a mail or a **Queued** job, with its offset from the start of the request.
_Avoid_: Span, entry, step

**Trace rule**:
A pattern created and changed from the dashboard that makes the matching requests candidates for a **Request trace**, optionally for one user and one **Scope**, until it expires or has kept its maximum of request traces.
_Avoid_: Filter, trigger, Alert condition

### Health

**Health check**:
One live probe of the application, such as a database, a cache store, a queue or a version, with a status of ok, info, warning or error. Any **Module** can declare its own, keyed `{module}:{key}`; the Health module's keep bare keys.
_Avoid_: Test, monitor, probe

**Health check result**:
What one run of a **Health check** returns: its status, an optional value and an optional message.
_Avoid_: Outcome, check status

**Advisory**:
A security advisory published for a Composer package that affects the installed version, identified by its Packagist id (`PKSA-…`).
_Avoid_: Vulnerability, CVE, issue

### Alerts

**Alert condition**:
One thing `spyglass:monitor` checks on every run, declared by a **Module** and named `{module}.{condition}`, such as a **Stuck** queue (`queue.stuck`) or a **Health check** in error (`health.error`), per key: a **Fingerprint**, a **Task**, a queue, a check, a job class. Each run reads a key as failing, ok or unknown; unknown keeps its last state. A key is kept as pending (failing for less than its **Grace period**), failing (an open **Alert**, also while **Settling**) or closed (no longer failing, kept until the next **Digest** reports its recovery, also from within its **Grace period**, and its **Cooldown** expires). A condition with a state, such as a **Task** or a queue, has a recovery; one counting events, such as **Failed jobs** or exceptions, has none.
_Avoid_: Rule, trigger, monitor

**Alert**:
What an **Alert condition** reports for a failing key: a subject, a few lines of detail and a link to the dashboard. An immediate one is sent to the channels once the key failed for its **Grace period**, and again every `alerts.remind_after` hours, if set, unless the key is **Muted**. It resolves once the key reads ok for 5 minutes in a row, never with a notification: a recovery is listed in the next **Digest**.
_Avoid_: Incident, page

**Live channel**:
A chat, Telegram or Google Chat, where the message of an **Alert** is marked as resolved with it. Immediate **Alerts** go to it instead of the mail.
_Avoid_: Realtime channel, bot

**Severity**:
Where the **Alerts** of an **Alert condition** go: immediate, to the channels, or digest, only to the **Digest**. A **Task** can be made immediate on its own.
_Avoid_: Priority, level

**Grace period**:
The minutes a key must stay failing on every run before its **Alert** opens. A key that recovers sooner sends nothing.
_Avoid_: Delay, confirmation, debounce

**Settling**:
An open **Alert** whose key reads ok, for less than the 5 minutes that resolve it. A failure meanwhile continues the same **Alert**, an unknown reading starts the 5 minutes anew.
_Avoid_: Confirming, recovering

**Threshold**:
What opens an **Alert** for a job class or a **Call group** within 15 minutes: failed jobs for a job class, 1 by default, and distinct minutes with a **Failed call** for a **Call group**, 3 by default. Below it, the failures are only counted in the **Digest**.
_Avoid_: Limit, rate

**Cooldown**:
The minutes after a notification during which an **Alert condition** counting events, such as one for a **Failed job**, does not send the same key again, a day by default. Its failures meanwhile are only counted in the **Digest**. The key is kept until the cooldown expires.
_Avoid_: Throttle, snooze, rate limit

**Digest**:
The daily mail of what the **Alerts** did: the open ones, the events of the last 24 hours with counts, the ones resolved since the last digest, with how long each failed, and the number of **Muted** keys. Sent only when there is something to report. The **Advisories** of one package share a line, in the open and in the resolved ones; each keeps its own **Alert**.
_Avoid_: Summary, report, newsletter

**Muted**:
A key of an **Alert condition** silenced from the dashboard for 24 hours, 7 days or forever: still evaluated and listed in the **Digest**, never sent to a channel.
_Avoid_: Snoozed, ignored, acknowledged

### Monitoring endpoints

**Health endpoint**:
The URL an uptime monitor calls, with its token if one is set: ok, or failing with a **Scheduler heartbeat** that is late, unknown or unreadable and the **Health checks** in error.
_Avoid_: Health check, status page, ping

**Metrics endpoint**:
The URL Prometheus scrapes, with its token if one is set, exposing the **Scheduler heartbeat** and the **Metric families** of the enabled modules as gauges.
_Avoid_: Exporter, stats

**Metric family**:
A gauge a **Module** declares for the **Metrics endpoint**, exposed as `spyglass_{name}` with one value per set of labels, such as the oldest pending job age of each queue. Read on every scrape.
_Avoid_: Metric (the overview's figures), series, counter

### Dashboard and agents

**Report**:
The data of one dashboard page, prepared for a coding agent as JSON or compact Markdown.
_Avoid_: Export, dump, summary

**Status summary**:
What a **Module** reports as needing attention since a given time, for `spyglass:status`: a count, the first items and the command that lists the rest.
_Avoid_: Status (the outcome of a **Health check** or an **Alert condition** key), attention, **Digest**

**Copy prompt**:
A dashboard button that copies an instruction and the **Report** of the page, to paste into a coding agent.
_Avoid_: Share, AI button
