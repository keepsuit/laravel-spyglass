<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Keepsuit\Spyglass\Alerts\DigestNotification;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\TestModule;
use Keepsuit\Spyglass\Tests\TestCase;
use Symfony\Component\Process\Process;

uses(TestCase::class)->in(__DIR__);

function pruneEvents(?Application $app = null): array
{
    return array_values(array_filter(
        ($app ?? app())->make(Schedule::class)->events(),
        fn (Event $event) => str_contains($event->command ?? '', 'spyglass:prune'),
    ));
}

function moduleKey(string $name): string
{
    foreach ([...array_keys((require __DIR__.'/../config/spyglass.php')['modules']), TestModule::class] as $class) {
        if ($class::name() === $name) {
            return 'spyglass.modules.'.$class;
        }
    }

    throw new InvalidArgumentException("Unknown module [{$name}].");
}

// Not `hasListeners()`: framework wildcard listeners make it always true.
function listens(Application $app, string $event): bool
{
    return array_key_exists($event, $app['events']->getRawListeners());
}

/**
 * @param  array<string, string>  $env
 */
function fixtureProcess(string $scenario, array $env = []): Process
{
    return new Process([PHP_BINARY, __DIR__.'/Fixtures/process.php', $scenario], env: $env + ['CACHE_STORE' => 'array'], timeout: 30);
}

/**
 * Run a scenario that ends its process against a fresh SQLite file, and connect to that file.
 */
function runToProcessEnd(string $scenario): Connection
{
    $file = tempnam(sys_get_temp_dir(), 'spyglass');
    register_shutdown_function(fn () => @unlink($file));

    $process = fixtureProcess($scenario, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file]);
    $process->run();

    config()->set('database.connections.process', ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']);

    return DB::connection('process');
}

/**
 * Exception group totals, with the columns `ExceptionQueries` returns but `data` for `file` and `line`: see `withLocation()`.
 */
function exceptionGroupsTable(?Connection $db = null): Builder
{
    return ($db ?? DB::connection())->table(Sources::GROUPS)
        ->select(['id', 'fingerprint', 'tag as class', 'message', 'data', 'count', 'first_seen_at', 'last_seen_at', 'resolved_at'])
        ->where('kind', 'exceptions')
        ->where('source_type', '');
}

/**
 * Exception occurrences, with the columns `ExceptionQueries` returns but `body` for `trace` and the cause: see `withTrace()`.
 */
function exceptionOccurrencesTable(?Connection $db = null): Builder
{
    return ($db ?? DB::connection())->table(Sources::ENTRIES)
        ->select([
            'id', 'fingerprint', 'recorded_at as occurred_at', 'message', 'body',
            'source_type', 'source', 'source_id', 'route', 'user_id', 'scope', 'context',
        ])
        ->where('kind', 'exceptions');
}

function withLocation(object $group): object
{
    $data = json_decode((string) $group->data, true);
    unset($group->data);
    $group->file = $data['file'] ?? null;
    $group->line = $data['line'] ?? null;

    return $group;
}

function withTrace(object $occurrence): object
{
    $body = json_decode((string) $occurrence->body, true);
    unset($occurrence->body);
    $occurrence->trace = json_encode($body['trace'] ?? null, JSON_UNESCAPED_SLASHES);
    $occurrence->cause_class = $body['cause']['class'] ?? null;
    $occurrence->cause_message = $body['cause']['message'] ?? null;

    return $occurrence;
}

function logEntriesTable(): Builder
{
    return DB::table(Sources::ENTRIES)
        ->select(['id', 'tag as level', 'message', 'body as log_context', 'recorded_at as logged_at', 'source_type', 'source', 'source_id', 'scope', 'context'])
        ->where('kind', 'logs');
}

/**
 * Source rows of exception groups and log messages, without the totals.
 */
function sourcesTable(): Builder
{
    return DB::table(Sources::GROUPS)
        ->select(['id', 'kind', 'fingerprint', 'source_type', 'source_hash', 'source', 'count', 'last_seen_at'])
        ->where('source_type', '!=', '');
}

function seedExceptionGroup(string $fingerprint, array $group = [], array $scopes = []): void
{
    DB::table(Sources::GROUPS)->insert([
        'kind' => 'exceptions',
        'fingerprint' => $fingerprint,
        'tag' => RuntimeException::class,
        'message' => 'Boom',
        'data' => json_encode(['file' => 'app/Foo.php', 'line' => 1]),
        'count' => 1,
        'first_seen_at' => '2026-03-01 10:00:00',
        'last_seen_at' => '2026-03-01 10:00:00',
        ...$group,
    ]);

    foreach ($scopes as $scope) {
        DB::table(Sources::ENTRIES)->insert([
            'kind' => 'exceptions',
            'fingerprint' => $fingerprint,
            'recorded_at' => '2026-03-01 10:00:00',
            'message' => 'Boom',
            'body' => '{"trace":[],"cause":null}',
            'source_type' => 'command',
            'scope' => $scope,
        ]);
    }
}

/**
 * Datetimes to the second: drivers differ in how they return the milliseconds.
 */
function toSeconds(object $row): array
{
    return array_map(fn ($value) => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', $value) ? substr($value, 0, 19) : $value, (array) $row);
}

/**
 * Store queue counters given as one row per bucket, queue, job and scope, with a column per counter, `duration_sum`
 * and `duration_max`, as the queue module's `spyglass_buckets` rows. The durations go on the first attempt counter.
 *
 * @param  array<string, mixed>|list<array<string, mixed>>  $rows
 */
function insertQueueAggregates(array $rows): void
{
    $inserts = [];

    foreach (array_is_list($rows) ? $rows : [$rows] as $row) {
        $counters = array_intersect_key($row, QueueModule::COUNTERS) ?: ['queued' => 0];
        $durations = ['sum' => $row['duration_sum'] ?? 0, 'max' => $row['duration_max'] ?? 0];

        if (array_keys($counters) === ['queued'] && $durations !== ['sum' => 0, 'max' => 0]) {
            $counters['processed'] = 0;
        }

        foreach ($counters as $counter => $count) {
            $inserts[] = [
                'kind' => "queue:{$counter}",
                'bucket' => $row['bucket'],
                'scope' => $row['scope'] ?? '',
                'tag' => "{$row['connection']}:{$row['queue']}",
                'subject' => $row['job'],
                'count' => $count,
                ...($counter === 'queued' ? ['sum' => 0, 'max' => 0] : $durations),
            ];

            if ($counter !== 'queued') {
                $durations = ['sum' => 0, 'max' => 0];
            }
        }
    }

    foreach (array_chunk($inserts, 100) as $chunk) {
        DB::table(Buckets::TABLE)->insert($chunk);
    }
}

/**
 * The queue module's `spyglass_buckets` rows, back to one row per bucket, queue, job and scope, with `$columns` among
 * `bucket`, `connection`, `queue`, `job`, `scope`, a column per counter, `duration_sum` and `duration_max`.
 *
 * @param  list<string>|null  $columns
 */
function queueAggregates(?array $columns = null): array
{
    $rows = [];

    foreach (DB::table(Buckets::TABLE)->whereIn('kind', QueueModule::kinds())->orderBy('id')->get() as $row) {
        [$connection, $queue] = explode(':', $row->tag, 2);
        $key = implode("\0", [$row->bucket, $row->scope, $row->tag, $row->subject]);
        $rows[$key] ??= ['bucket' => $row->bucket, 'connection' => $connection, 'queue' => $queue, 'job' => $row->subject, 'scope' => $row->scope]
            + array_fill_keys(array_keys(QueueModule::COUNTERS), 0) + ['duration_sum' => 0, 'duration_max' => 0];
        $rows[$key][substr($row->kind, strlen('queue:'))] += (int) $row->count;
        $rows[$key]['duration_sum'] += (int) $row->sum;
        $rows[$key]['duration_max'] = max($rows[$key]['duration_max'], (int) $row->max);
    }

    return array_values(array_map(fn (array $row) => $columns === null ? $row : array_combine($columns, array_map(fn (string $column) => $row[$column], $columns)), $rows));
}

/**
 * @param  list<array{title: string, note: ?string, path: ?string}>  $rows
 * @return list<string>
 */
function digestLines(array $rows): array
{
    return array_map(fn (array $row) => $row['title'].($row['note'] === null ? '' : " ({$row['note']})"), $rows);
}

function sentDigest(): ?DigestNotification
{
    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $notifications) {
        foreach ($notifications[DigestNotification::class] ?? [] as $sent) {
            return $sent['notification'];
        }
    }

    return null;
}

function monitor(): void
{
    test()->artisan('spyglass:monitor')->assertSuccessful();
}

function monitorEveryMinute(int $runs): void
{
    foreach (range(1, $runs) as $run) {
        monitor();
        test()->travel(1)->minutes();
    }
}
