<?php

use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithQueueModule;

uses(WithQueueModule::class);

/**
 * A failed job that reached the failer while Spyglass was not recording.
 *
 * @param  array<string, mixed>  $payload
 */
function failerLog(string $uuid = 'job-1', array $payload = [], ?Throwable $exception = null): string
{
    $payload = json_encode([
        'uuid' => $uuid,
        'displayName' => QueueJob::class,
        'data' => ['commandName' => QueueJob::class],
        'attempts' => 3,
        ...$payload,
    ]);

    return app('queue.failer')->log('database', 'emails', $payload, $exception ?? new RuntimeException('Boom'));
}

/**
 * @return array<string, mixed>
 */
function failedJobsReport(array $parameters = []): array
{
    expect(Artisan::call('spyglass:jobs', ['--failed' => true, '--json' => true, ...$parameters]))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('indexes the failed jobs already in the failer when pruning', function () {
    failerLog();

    expect(failedJobsReport()['total'])->toBe(0);

    $this->artisan('spyglass:prune')->assertSuccessful();

    $report = failedJobsReport();

    expect($report['total'])->toBe(1)
        ->and($report['items'][0])->toMatchArray([
            'uuid' => 'job-1',
            'connection' => 'database',
            'queue' => 'emails',
            'job' => QueueJob::class,
            'attempts' => 3,
            'exception_class' => RuntimeException::class,
            'failed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
});

it('reads an indexed failed job without exception group or exception class when they are unknown', function () {
    $this->enableModule($this->app, ExceptionsModule::class);
    failerLog();
    DB::table('failed_jobs')->update(['exception' => 'not an exception text']);
    $this->artisan('spyglass:prune')->assertSuccessful();

    $job = failedJobsReport()['items'][0];
    Artisan::call('spyglass:jobs', ['uuid' => 'job-1', '--json' => true]);
    $detail = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($job)->toMatchArray(['exception_class' => null, 'fingerprint' => null])
        ->and($detail)->toMatchArray(['exception_class' => null, 'fingerprint' => null, 'exception' => null])
        ->and($detail['actions'])->toBe(['php artisan spyglass:retry job-1', 'php artisan spyglass:forget job-1']);
});

it('retries and forgets an indexed failed job', function (string $command) {
    failerLog();
    $this->artisan('spyglass:prune')->assertSuccessful();

    $this->artisan($command, ['uuid' => 'job-1'])->assertSuccessful();

    expect(failedJobsReport()['total'])->toBe(0)
        ->and(app('queue.failer')->find('job-1'))->toBeNull();
})->with(['spyglass:retry', 'spyglass:forget']);

it('indexes the failed jobs of the file failer', function () {
    $path = tempnam(sys_get_temp_dir(), 'spyglass-failed-');
    config()->set(['queue.failed.driver' => 'file', 'queue.failed.path' => $path]);
    app()->forgetInstance('queue.failer');

    failerLog();
    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(failedJobsReport()['items'][0])->toMatchArray(['uuid' => 'job-1', 'queue' => 'emails', 'job' => QueueJob::class, 'attempts' => 3, 'exception_class' => RuntimeException::class]);

    unlink($path);
});

it('leaves a job already in the index untouched', function () {
    QueueJob::dispatch('throw');
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0]);
    $before = DB::table(QueueModule::FAILED_JOBS)->get()->all();

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(DB::table(QueueModule::FAILED_JOBS)->get()->all())->toEqual($before)
        ->and($before[0]->fingerprint)->toHaveLength(40);
});

it('does not index a failed job older than the failed jobs retention', function () {
    failerLog('old');
    failerLog('recent');
    DB::table('failed_jobs')->where('uuid', 'old')->update(['failed_at' => now()->subDays(31)]);
    DB::table('failed_jobs')->where('uuid', 'recent')->update(['failed_at' => now()->subDays(29)]);

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(DB::table(QueueModule::FAILED_JOBS)->pluck('uuid')->all())->toBe(['recent']);
});

it('indexes the failed jobs in chunks, without a cap', function () {
    DB::table('failed_jobs')->insert(array_map(fn (int $i) => [
        'uuid' => "job-{$i}", 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['uuid' => "job-{$i}"]),
        'exception' => 'RuntimeException: Boom in file.php:1', 'failed_at' => now(),
    ], range(1, 1201)));

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(DB::table(QueueModule::FAILED_JOBS)->count())->toBe(1201);
});

it('rebuilds the scope and context of an indexed job from the context it was dispatched with', function () {
    config()->set('spyglass.context', ['tenant']);
    Spyglass::resolveScopeUsing(fn (array $context) => isset($context['tenant']) ? "tenant:{$context['tenant']}" : null);

    Context::add('tenant', 'acme');
    Context::add('secret', 'not configured');
    QueueJob::dispatch('throw');
    Context::flush();
    QueueJob::dispatch('throw');

    foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $i => $payload) {
        app('queue.failer')->log('database', 'default', $payload, new RuntimeException('Boom'));
    }

    $this->artisan('spyglass:prune')->assertSuccessful();

    $rows = DB::table(QueueModule::FAILED_JOBS)->orderBy('id')->get(['scope', 'context']);
    $withContext = $rows->firstWhere('scope', 'tenant:acme');

    expect($rows)->toHaveCount(2)
        ->and(json_decode($withContext->context, true))->toBe(['tenant' => 'acme'])
        ->and($rows->firstWhere('scope', null)->context)->toBeNull();
});

it('indexes an exception text it cannot parse with a null exception class', function (string $text) {
    failerLog();
    DB::table('failed_jobs')->update(['exception' => $text]);

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(failedJobsReport()['items'][0]['exception_class'])->toBeNull();
})->with(['', 'not an exception text', 'Some message without a class: in file.php:1']);

it('parses the exception class of an exception text', function (string $text, string $class) {
    failerLog();
    DB::table('failed_jobs')->update(['exception' => $text]);

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(failedJobsReport()['items'][0]['exception_class'])->toBe($class);
})->with([
    ['App\\Exceptions\\PaymentFailed: Card declined in /app/Pay.php:12'."\nStack trace:\n#0 {main}", 'App\\Exceptions\\PaymentFailed'],
    ['App\\Exceptions\\NoMessage in /app/Pay.php:12', 'App\\Exceptions\\NoMessage'],
]);

it('adds nothing for a failer that cannot list every id', function () {
    $failer = Mockery::mock(FailedJobProviderInterface::class);
    app()->instance('queue.failer', $failer);
    app()->instance(FailedJobProviderInterface::class, $failer);

    $this->artisan('spyglass:prune')->expectsOutputToContain('0 added')->assertSuccessful();

    expect(DB::table(QueueModule::FAILED_JOBS)->count())->toBe(0);
});

it('reports how many failed jobs were added when pruning', function () {
    failerLog('job-1');
    failerLog('job-2');

    $this->artisan('spyglass:prune')->expectsOutputToContain('2 added')->assertSuccessful();
    $this->artisan('spyglass:prune')->expectsOutputToContain('0 added')->assertSuccessful();
});
