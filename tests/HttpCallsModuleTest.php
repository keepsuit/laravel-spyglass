<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\WithHttpCallsModule;

uses(WithHttpCallsModule::class);

/**
 * @return list<array<string, mixed>>
 */
function failedCalls(): array
{
    return DB::table(Sources::ENTRIES)->where('kind', 'http-calls')->orderBy('id')->get()
        ->map(fn ($row) => ['body' => json_decode($row->body, true)] + (array) $row)
        ->all();
}

it('records a failed call for a response at or above the threshold, and nothing below it', function () {
    Http::fake([
        'api.stripe.com/v1/charges*' => Http::response('{"secret":"body"}', 503, ['X-Secret' => 'header']),
        'api.stripe.com/v1/ok' => Http::response('ok'),
    ]);

    Http::get('https://api.stripe.com/v1/charges', ['key' => 'sk_live', 'limit' => 3]);
    Http::get('https://api.stripe.com/v1/ok');
    Spyglass::flush();

    $calls = failedCalls();

    expect($calls)->toHaveCount(1)
        ->and($calls[0])->toMatchArray([
            'signature' => sha1('GET|api.stripe.com|503'),
            'level' => '503',
            'message' => 'GET api.stripe.com/v1/charges?key=***&limit=***',
        ])
        ->and($calls[0]['body'])->toMatchArray([
            'method' => 'GET',
            'host' => 'api.stripe.com',
            'path' => '/v1/charges',
            'query' => 'key=***&limit=***',
            'status' => 503,
        ])
        ->and($calls[0]['body'])->toHaveKey('duration_ms');
});

it('records client errors once the threshold includes them', function () {
    Http::fake(['*' => Http::response('', 404)]);

    Http::get('https://api.example.com/missing');
    Spyglass::flush();

    expect(failedCalls())->toBe([]);

    config()->set(moduleKey('http-calls').'.min_status', 400);
    Http::get('https://api.example.com/missing');
    Spyglass::flush();

    expect(array_column(failedCalls(), 'level'))->toBe(['404']);
});

it('records a connection failure, with the time the handler spent on it', function () {
    // Guzzle 7 passes the cURL timing in the handler context; Guzzle 8 has none.
    Http::fake(['*' => fn (Request $request) => Create::rejectionFor(new class('cURL error 28: timed out for https://api.example.com/v1?token=secret', $request->toPsrRequest()) extends ConnectException
    {
        public function getHandlerContext(): array
        {
            return ['total_time' => 1.5];
        }
    })]);

    expect(fn () => Http::post('https://api.example.com/v1?token=secret'))->toThrow(ConnectionException::class);
    Spyglass::flush();

    $calls = failedCalls();

    expect($calls)->toHaveCount(1)
        ->and($calls[0])->toMatchArray([
            'signature' => sha1('POST|api.example.com|connection'),
            'level' => 'connection',
            'message' => 'POST api.example.com/v1?token=***',
        ])
        ->and($calls[0]['body'])->toMatchArray(['status' => 'connection', 'duration_ms' => 1500]);
});

it('records every failed attempt of a retried call, within the throttle', function () {
    Http::fake(['*' => Http::response('', 503)]);

    expect(fn () => Http::retry(3, throw: true)->get('https://api.example.com/v1'))->toThrow(RequestException::class);
    Spyglass::flush();

    expect(failedCalls())->toHaveCount(1)
        ->and((int) app(Sources::class)->of('http-calls', sha1('GET|api.example.com|503'))[0]->count)->toBe(3);
});

it('groups failed calls by method, host and status, keeping the path on each', function () {
    Http::fake(['*' => fn (Request $request) => Http::response('', str_ends_with($request->url(), '/orders/3') ? 502 : (str_ends_with($request->url(), '/default-port') ? 500 : 503))]);

    Http::get('https://api.example.com/orders/1');
    $this->travel(61)->seconds();
    Http::get('https://api.example.com/orders/2');
    Http::get('https://api.example.com/orders/3');
    Http::get('http://10.0.0.5:8080/health');
    Http::get('https://api.example.com:443/default-port');
    Spyglass::flush();

    expect(array_map(fn ($call) => [$call['signature'], $call['body']['path']], failedCalls()))->toBe([
        [sha1('GET|api.example.com|503'), '/orders/1'],
        [sha1('GET|api.example.com|503'), '/orders/2'],
        [sha1('GET|api.example.com|502'), '/orders/3'],
        [sha1('GET|10.0.0.5:8080|503'), '/health'],
        [sha1('GET|api.example.com|500'), '/default-port'],
    ]);
});

it('stores only the allowlisted query values', function () {
    config()->set(moduleKey('http-calls').'.query_allowlist', ['page', 'items']);
    Http::fake(['*' => Http::response('', 500)]);

    Http::get('https://api.example.com/v1?page=2&token=secret&items%5B0%5D=a');
    Spyglass::flush();

    expect(failedCalls()[0]['message'])->toBe('GET api.example.com/v1?page=2&token=***&items%5B0%5D=a');
});

it('stores one entry a minute per call group, scope and source, and counts every failed call', function () {
    config()->set('spyglass.context', ['tenant_id']);
    Spyglass::resolveScopeUsing(fn (array $context) => $context['tenant_id'] ?? null);
    Http::fake(['*' => Http::response('', 503)]);

    foreach (['acme', 'acme', 'other'] as $tenant) {
        Context::add('tenant_id', $tenant);
        Http::get('https://api.example.com/v1');
    }
    Route::get('/checkout', fn () => Http::get('https://api.example.com/v1'));
    $this->get('/checkout');
    Spyglass::flush();

    expect(array_map(fn ($call) => [$call['scope'], $call['source_type']], failedCalls()))->toBe([['acme', 'command'], ['other', 'command'], ['other', 'request']])
        ->and(collect(app(Sources::class)->of('http-calls', sha1('GET|api.example.com|503')))->map(fn ($source) => [$source->source_type, (int) $source->count])->all())
        ->toBe([['command', 3], ['request', 1]]);
});

it('stores at most 100 entries per lifecycle, and past them counts only the call groups already seen', function () {
    Http::fake(['*' => Http::response('', 503)]);

    foreach (range(0, 100) as $i) {
        Http::get("https://host{$i}.example.com/v1");
    }
    Http::get('https://host0.example.com/v1');
    Spyglass::flush();

    expect(failedCalls())->toHaveCount(100)
        ->and((int) app(Sources::class)->of('http-calls', sha1('GET|host0.example.com|503'))[0]->count)->toBe(2)
        ->and(app(Sources::class)->of('http-calls', sha1('GET|host100.example.com|503')))->toBe([]);

    Event::dispatch('Laravel\Octane\Events\RequestReceived');
    Http::get('https://next.example.com/v1');
    Spyglass::flush();

    expect(failedCalls())->toHaveCount(101);
});

it('never stores a body or a header of the call', function () {
    Http::fake(['*' => Http::response('{"card":"4242"}', 500, ['Set-Cookie' => 'session=response-secret'])]);

    Http::withHeaders(['Authorization' => 'Bearer header-secret'])->withBasicAuth('user', 'auth-secret')
        ->post('https://user:url-secret@api.example.com/v1', ['password' => 'body-secret']);
    Spyglass::flush();

    $stored = json_encode([DB::table(Sources::ENTRIES)->get(), DB::table(Sources::GROUPS)->get()]);

    expect(failedCalls())->toHaveCount(1)
        ->and($stored)->not->toContain('secret')->not->toContain('4242')->not->toContain('user:');
});

it('does not record the calls Spyglass makes itself', function () {
    Http::fake(['*' => Http::response('', 503)]);

    Spyglass::ignore(fn () => Http::get('https://hooks.slack.com/services/x'));
    Spyglass::flush();

    expect(failedCalls())->toBe([]);
});

it('stops recording when the module is disabled', function () {
    // Other packages, such as Ray, listen too.
    $listeners = fn (Application $app) => array_map(fn (string $event) => count($app['events']->getRawListeners()[$event] ?? []), [ResponseReceived::class, ConnectionFailed::class]);

    $enabled = $listeners($this->bootApplication([]));
    $disabled = $listeners($this->bootApplication([moduleKey('http-calls').'.enabled' => false]));

    expect(array_map(fn (int $on, int $off) => $on - $off, $enabled, $disabled))->toBe([1, 1]);
});
