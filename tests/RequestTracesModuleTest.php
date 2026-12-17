<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\TestJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithRequestTracesModule;

uses(WithRequestTracesModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
});

/**
 * Create a trace rule from the dashboard.
 *
 * @param  array<string, mixed>  $rule
 */
function traceRule(array $rule): int
{
    return test()->postJson('/spyglass/api/request-traces/rules', $rule)->assertCreated()->json('id');
}

/**
 * @return list<array<string, mixed>>
 */
function requestTraces(): array
{
    return DB::table(Sources::ENTRIES)->where('kind', 'request-traces')->orderBy('id')->get()
        ->map(fn ($row) => ['body' => json_decode($row->body, true)] + (array) $row)
        ->all();
}

/**
 * @return list<array<string, mixed>>
 */
function traceEvents(string $type, ?array $trace = null): array
{
    return array_values(array_filter(($trace ?? requestTraces()[0])['body']['timeline'], fn (array $event) => $event['type'] === $type));
}

it('keeps a trace of a request chosen by traceWhen, with its queries and bindings', function () {
    Spyglass::traceWhen(fn ($request) => $request->is('orders/*'));
    Route::get('/orders/{order}', fn (string $order) => DB::table('spyglass_test_entries')->where('name', $order)->get() ? 'ok' : 'none')->name('orders.show');
    Route::get('/other', fn () => DB::select('select 1'));

    $this->get('/orders/12?token=secret')->assertOk();
    $this->get('/other')->assertOk();

    $traces = requestTraces();

    expect($traces)->toHaveCount(1)
        ->and($traces[0])->toMatchArray([
            'source_type' => 'request',
            'source' => 'GET /orders/{order}?token=***',
            'route' => 'orders.show',
            'tag' => '200',
            'message' => 'GET /orders/12',
        ])
        ->and($traces[0]['source_id'])->toBeString()
        ->and($traces[0]['body']['duration_ms'])->toBeInt()
        ->and(traceEvents('query', $traces[0]))->toHaveCount(1)
        ->and(traceEvents('query', $traces[0])[0])->toMatchArray(['bindings' => ['12']])
        ->and(traceEvents('query', $traces[0])[0]['text'])->toContain('spyglass_test_entries');
});

it('links the entries recorded during a traced request to its trace, and only those', function () {
    Spyglass::traceWhen(fn ($request) => $request->is('traced'));
    Route::get('/traced', function () {
        logger()->warning('Low stock');

        throw new RuntimeException('Out of stock');
    });
    Route::get('/untraced', fn () => logger()->warning('Low stock elsewhere') ?? 'ok');

    $this->get('/traced')->assertServerError();
    $this->get('/untraced')->assertOk();

    $trace = requestTraces()[0];
    $uuid = $trace['source_id'];

    expect(logEntriesTable()->orderBy('id')->pluck('source_id')->all())->toBe([$uuid, null])
        ->and(exceptionOccurrencesTable()->pluck('source_id')->all())->toBe([$uuid])
        ->and(traceEvents('log', $trace)[0])->toMatchArray(['text' => 'Low stock', 'level' => 'warning'])
        ->and(traceEvents('exception', $trace)[0])->toMatchArray([
            'text' => 'RuntimeException: Out of stock',
            'fingerprint' => exceptionGroupsTable()->first()->fingerprint,
        ]);
});

it('records every log level in a trace, whatever the minimum level of the logs module', function () {
    Spyglass::traceWhen(fn () => true);
    Route::get('/debug', fn () => logger()->debug('Cart loaded') ?? 'ok');

    $this->get('/debug')->assertOk();

    expect(traceEvents('log'))->toHaveCount(1)
        ->and(logEntriesTable()->count())->toBe(0);
});

it('traces the requests matching a rule by path or route name, up to its maximum', function () {
    Route::get('/orders/{order}', fn () => 'ok')->name('orders.show');
    Route::get('/invoices/{invoice}', fn () => 'ok')->name('invoices.show');
    $rule = traceRule(['pattern' => '/orders/*', 'max_traces' => 2]);
    traceRule(['pattern' => 'invoices.*']);

    foreach ([1, 2, 3] as $order) {
        $this->get("/orders/{$order}")->assertOk();
    }
    $this->get('/invoices/1')->assertOk();

    $traces = requestTraces();

    expect(array_column($traces, 'message'))->toBe(['GET /orders/1', 'GET /orders/2', 'GET /invoices/1'])
        ->and($traces[0]['body'])->toMatchArray(['rule_id' => $rule, 'rule' => '/orders/*'])
        ->and(DB::table('spyglass_trace_rules')->where('id', $rule)->value('traces_count'))->toBe(2);
});

it('keeps the trace of a rule only for its user and scope, read once the request ends', function () {
    Spyglass::resolveScopeUsing(fn (array $context) => $context['tenant'] ?? null);
    config()->set('spyglass.context', ['tenant']);
    Route::get('/cart', function () {
        Context::add('tenant', request()->query('tenant'));

        return 'ok';
    });
    traceRule(['pattern' => '/cart', 'user_id' => '7', 'scope' => 'acme']);

    $this->actingAs(new GenericUser(['id' => 8]))->get('/cart?tenant=acme')->assertOk();
    $this->actingAs(new GenericUser(['id' => 7]))->get('/cart?tenant=other')->assertOk();
    $this->actingAs(new GenericUser(['id' => 7]))->get('/cart?tenant=acme')->assertOk();

    expect(requestTraces())->toHaveCount(1)
        ->and(requestTraces()[0])->toMatchArray(['user_id' => '7', 'scope' => 'acme']);
});

it('stops tracing once a rule expires or is deleted', function () {
    Date::setTestNow('2026-03-01 12:00:00');
    Route::get('/orders', fn () => 'ok');
    Route::get('/invoices', fn () => 'ok');
    traceRule(['pattern' => '/orders', 'minutes' => 5]);
    $invoices = traceRule(['pattern' => '/invoices']);

    $this->get('/orders')->assertOk();
    $this->postJson("/spyglass/api/request-traces/rules/{$invoices}/delete")->assertNoContent();
    $this->get('/invoices')->assertOk();
    Date::setTestNow('2026-03-01 12:05:01');
    $this->get('/orders')->assertOk();

    expect(array_column(requestTraces(), 'message'))->toBe(['GET /orders']);
});

it('traces with the new pattern of an edited rule', function () {
    Route::get('/orders', fn () => 'ok');
    Route::get('/invoices', fn () => 'ok');
    $rule = traceRule(['pattern' => '/orders']);

    $this->get('/orders')->assertOk();
    $this->postJson("/spyglass/api/request-traces/rules/{$rule}", ['pattern' => '/invoices'])->assertNoContent();
    $this->get('/orders')->assertOk();
    $this->get('/invoices')->assertOk();

    expect(array_column(requestTraces(), 'message'))->toBe(['GET /orders', 'GET /invoices']);
});

it('reads no trace rules with rules off, and still traces the requests traceWhen chooses', function () {
    Route::get('/orders', fn () => 'ok');
    Route::get('/invoices', fn () => 'ok');
    traceRule(['pattern' => '/orders']);
    config()->set(moduleKey('request-traces').'.rules', false);
    Spyglass::traceWhen(fn ($request) => $request->is('invoices'));
    $read = [];
    Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$read) {
        $read[] = $event->key;
    });

    $this->get('/orders')->assertOk();
    $this->get('/invoices')->assertOk();

    expect(array_column(requestTraces(), 'message'))->toBe(['GET /invoices'])
        ->and($read)->not->toContain('spyglass:trace-rules');
});

it('keeps only the traces keepTraceWhen accepts', function () {
    Spyglass::traceWhen(fn () => true);
    Spyglass::keepTraceWhen(fn ($request, $response) => $response->getStatusCode() >= 500);
    Route::get('/ok', fn () => 'ok');
    Route::get('/broken', fn () => abort(503));

    $this->get('/ok')->assertOk();
    $this->get('/broken')->assertStatus(503);

    expect(array_column(requestTraces(), 'tag'))->toBe(['503']);
});

it('keeps at most per_minute traces a minute and max_events events a trace', function () {
    config()->set(moduleKey('request-traces').'.per_minute', 2);
    config()->set(moduleKey('request-traces').'.max_events', 2);
    Date::setTestNow('2026-03-01 12:00:00');
    Spyglass::traceWhen(fn () => true);
    Route::get('/queries', fn () => collect(range(1, 5))->each(fn ($i) => DB::table('spyglass_test_entries')->where('name', (string) $i)->get()) ? 'ok' : '');

    foreach (range(1, 3) as $i) {
        $this->get('/queries')->assertOk();
    }

    expect(requestTraces())->toHaveCount(2)
        ->and(requestTraces()[0]['body'])->toMatchArray(['events' => 2, 'dropped' => 3]);

    Date::setTestNow('2026-03-01 12:01:00');
    $this->get('/queries')->assertOk();

    expect(requestTraces())->toHaveCount(3);
});

it('never traces the dashboard itself', function () {
    traceRule(['pattern' => '/*']);

    $this->getJson('/spyglass/api')->assertOk();

    expect(requestTraces())->toBe([]);
});

it('records outgoing HTTP calls, mails and queued jobs, without headers or bodies', function () {
    config()->set('mail.default', 'array');
    Http::fake(['api.example.com/*' => Http::response('{"secret":"body"}', 503)]);
    Spyglass::traceWhen(fn () => true);
    Route::get('/checkout', function () {
        Http::withHeaders(['X-Secret' => 'header'])->get('https://api.example.com/charges', ['key' => 'sk_live']);
        Mail::raw('Thanks', fn ($message) => $message->to('a@example.com')->cc('b@example.com')->subject('Your order'));
        dispatch(new TestJob('mail'))->onQueue('emails');

        return 'ok';
    });

    $this->get('/checkout')->assertOk();

    $events = requestTraces()[0]['body']['timeline'];

    expect(traceEvents('http'))->toHaveCount(1)
        ->and(traceEvents('http')[0])->toMatchArray(['text' => 'GET api.example.com/charges?key=*** 503', 'status' => 503])
        ->and(traceEvents('mail')[0])->toMatchArray(['text' => 'Your order', 'recipients' => ['a@example.com', 'b@example.com']])
        ->and(traceEvents('job')[0])->toMatchArray(['text' => TestJob::class.' on database:emails'])
        ->and(json_encode($events))->not->toContain('secret')->not->toContain('sk_live')->not->toContain('Thanks');
});

it('cuts long and binary bindings', function () {
    Spyglass::traceWhen(fn () => true);
    // Dispatched: PostgreSQL rejects binary text, as a `bytea` column would take it.
    Route::get('/blob', fn () => event(new QueryExecuted('select ?, ?, ?', [str_repeat('a', 300), "\xff\xfe\x00", 3], 1.0, DB::connection())) ?? 'ok');

    $this->get('/blob')->assertOk();

    expect(traceEvents('query')[0]['bindings'])->toBe([str_repeat('a', 256), '<binary 3 bytes>', 3]);
});

it('masks the request headers, and stores the body only when asked, masked at any depth', function () {
    Spyglass::traceWhen(fn () => true);
    Route::post('/profile', fn () => 'ok');
    $post = fn () => $this->withHeaders(['Authorization' => 'Bearer abc', 'X-Trace' => 'visible'])
        ->post('/profile', ['name' => 'Ada', 'Password' => 'hunter2', 'nested' => ['token' => 't', 'list' => [['SECRET' => 's']]], 'avatar' => UploadedFile::fake()->create('me.png', 3, 'image/png')]);

    $post()->assertOk();
    config()->set(moduleKey('request-traces').'.capture_body', true);
    $post()->assertOk();

    [$without, $with] = requestTraces();

    expect($without['body']['headers'])->toMatchArray(['authorization' => '***', 'x-trace' => 'visible'])
        ->and($without['body']['body'])->toBeNull()
        ->and($with['body']['body'])->toBe([
            'name' => 'Ada',
            'Password' => '***',
            'nested' => ['token' => '***', 'list' => [['SECRET' => '***']]],
            'avatar' => ['name' => 'me.png', 'type' => 'image/png', 'size' => 3072],
        ]);
});

it('cuts a body longer than 16 KB', function () {
    config()->set(moduleKey('request-traces').'.capture_body', true);
    Spyglass::traceWhen(fn () => true);
    Route::post('/import', fn () => 'ok');

    $this->postJson('/import', ['rows' => str_repeat('x', 20000)])->assertOk();

    expect(requestTraces()[0]['body']['body'])->toBeString()->toHaveLength(16384);
});

it('masks the default headers and body keys when the module entry leaves the lists out', function () {
    config()->set(moduleKey('request-traces'), ['enabled' => true, 'capture_body' => true]);
    Spyglass::traceWhen(fn () => true);
    Route::post('/login', fn () => 'ok');

    $this->withHeaders(['Authorization' => 'Bearer abc'])->post('/login', ['email' => 'a@b.c', 'password' => 'hunter2'])->assertOk();

    expect(requestTraces()[0]['body']['headers']['authorization'])->toBe('***')
        ->and(requestTraces()[0]['body']['body'])->toBe(['email' => 'a@b.c', 'password' => '***']);
});

it('prunes request traces after a day when the module entry leaves the retention out', function () {
    config()->set(moduleKey('request-traces'), ['enabled' => true]);
    Date::setTestNow('2026-03-03 12:00:00');
    foreach (['2026-03-01 11:00:00', '2026-03-03 11:00:00'] as $at) {
        DB::table(Sources::ENTRIES)->insert(['kind' => 'request-traces', 'fingerprint' => sha1('x'), 'message' => 'GET /', 'recorded_at' => $at, 'source_type' => 'request']);
    }

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(DB::table(Sources::ENTRIES)->where('kind', 'request-traces')->pluck('recorded_at')->map(fn ($at) => substr($at, 0, 19))->all())->toBe(['2026-03-03 11:00:00']);
});
