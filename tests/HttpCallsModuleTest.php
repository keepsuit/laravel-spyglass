<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Alerts\DigestNotification;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallsModule;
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

it('lists the module in the menu as HTTP calls', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);

    expect($this->getJson('/spyglass/api')->assertOk()->json('modules'))->toContain(['key' => 'http-calls', 'label' => 'HTTP calls']);
});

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
            'fingerprint' => sha1('GET|api.stripe.com|503'),
            'tag' => '503',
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

    expect(array_column(failedCalls(), 'tag'))->toBe(['404']);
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
            'fingerprint' => sha1('POST|api.example.com|connection'),
            'tag' => 'connection',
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

    expect(array_map(fn ($call) => [$call['fingerprint'], $call['body']['path']], failedCalls()))->toBe([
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

it('never throws into the application when recording fails', function () {
    Http::fake(['*' => Http::response('', 503)]);
    app()->bind(Sources::class, fn () => throw new RuntimeException('Sources broke'));

    expect(Http::get('https://api.example.com/v1')->status())->toBe(503)
        ->and($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass failed to record a failed HTTP call');
    $this->spyglassErrors = [];
});

it('never throws into the application when an on_stats callback replaces the transfer stats', function () {
    Http::fake(['*' => Http::response('', 503)]);

    expect(Http::withOptions(['on_stats' => fn () => true])->get('https://api.example.com/v1')->status())->toBe(503);
    Spyglass::flush();

    expect(failedCalls())->toHaveCount(1)
        ->and(failedCalls()[0]['body']['duration_ms'])->toBeNull();
});

it('stops recording when the module is disabled', function () {
    // Other packages, such as Ray, listen too.
    $listeners = fn (Application $app) => array_map(fn (string $event) => count($app['events']->getRawListeners()[$event] ?? []), [ResponseReceived::class, ConnectionFailed::class]);

    $enabled = $listeners($this->bootApplication([]));
    $disabled = $listeners($this->bootApplication([moduleKey('http-calls').'.enabled' => false]));

    expect(array_map(fn (int $on, int $off) => $on - $off, $enabled, $disabled))->toBe([1, 1]);
});

describe('dashboard and agents', function () {
    beforeEach(function () {
        Gate::define('viewSpyglass', fn ($user = null) => true);
        Date::setTestNow('2026-03-02 12:00:30');
        config()->set('spyglass.context', ['tenant_id']);
        Spyglass::resolveScopeUsing(fn (array $context) => $context['tenant_id'] ?? null);
        Http::fake([
            'api.stripe.com/*' => Http::response('', 503),
            'api.mailer.io/*' => Http::response('', 500),
        ]);

        Http::get('https://api.stripe.com/v1/charges?key=secret');
        Context::add('tenant_id', 'acme');
        Http::get('https://api.stripe.com/v1/refunds');
        Context::forget('tenant_id');
        $this->travel(1)->minute();
        Http::post('https://api.mailer.io/send');
        Spyglass::flush();
    });

    it('lists the failed calls, filtered by status, host, scope and range', function () {
        $page = $this->getJson('/spyglass/api/http-calls')->assertOk()->json();
        $rows = httpCallsWidget($page, 'calls')['rows'];
        $calls = fn (string $query) => array_column(httpCallsWidget($this->getJson("/spyglass/api/http-calls?{$query}")->assertOk()->json(), 'calls')['rows'], 'call');

        expect($page['title'])->toBe('HTTP calls')
            ->and(array_column($rows, 'call'))->toBe(['POST api.mailer.io/send', 'GET api.stripe.com/v1/refunds', 'GET api.stripe.com/v1/charges?key=***'])
            ->and($rows[0])->toMatchArray(['status' => '500', 'source_type' => 'command'])->toHaveKey('duration_ms')
            ->and(httpCallsWidget($page, 'calls')['link'])->toBe('http-calls/{id}')
            ->and(array_sum(array_column(httpCallsWidget($page, 'recorded')['points'], 'error')))->toBe(3)
            ->and(collect($page['filters'])->pluck('key')->all())->toBe(['range', 'status', 'host', 'scope'])
            ->and($calls('status=500'))->toBe(['POST api.mailer.io/send'])
            ->and($calls('host=API.STRIPE.COM'))->toBe(['GET api.stripe.com/v1/refunds', 'GET api.stripe.com/v1/charges?key=***'])
            ->and($calls('host=stripe.com'))->toBe([])
            ->and($calls('host=api_stripe.com'))->toBe([])
            ->and($calls('scope=acme'))->toBe(['GET api.stripe.com/v1/refunds'])
            ->and($calls('scope=0'))->toBe([]);

        $this->travel(2)->days();

        expect($calls('range=24h'))->toBe([])
            ->and($calls('range=7d'))->toHaveCount(3);

        $this->getJson('/spyglass/api/http-calls?status=abc')->assertUnprocessable()->assertJsonValidationErrors('status');
    });

    it('shows a failed call with the sources and the latest failed calls of its call group', function () {
        $id = DB::table(Sources::ENTRIES)->where('message', 'GET api.stripe.com/v1/charges?key=***')->value('id');

        $page = $this->getJson("/spyglass/api/http-calls/{$id}")->assertOk()->json();
        $details = collect(httpCallsWidget($page, 'call')['items'])->pluck('value', 'key')->all();

        expect($page['title'])->toBe('GET api.stripe.com 503')
            ->and($details)->toMatchArray(['method' => 'GET', 'host' => 'api.stripe.com', 'path' => '/v1/charges', 'query' => 'key=***', 'status' => '503'])
            ->and(httpCallsWidget($page, 'call')['prompt'])->toBe("http-calls/{$id}?format=agent-markdown")
            ->and(collect(httpCallsWidget($page, 'sources')['rows'])->map(fn ($row) => [$row['source_type'], $row['count']])->all())->toBe([['command', 2]])
            ->and(array_column(httpCallsWidget($page, 'calls')['rows'], 'call'))->toBe(['GET api.stripe.com/v1/refunds', 'GET api.stripe.com/v1/charges?key=***']);

        $markdown = $this->get("/spyglass/api/http-calls/{$id}?format=agent-markdown")->assertOk();

        expect($markdown->headers->get('Content-Type'))->toStartWith('text/markdown')
            ->and($markdown->getContent())->toStartWith("# Failed HTTP call\n")->toContain("- host: `api.stripe.com`\n")->toContain("## sources\n");

        $this->getJson('/spyglass/api/http-calls/999')->assertNotFound();
        $this->getJson('/spyglass/api/http-calls/999?format=agent')->assertNotFound();
    });

    it('reports the failed calls to agents', function () {
        $report = $this->getJson('/spyglass/api/http-calls?format=agent&status=503')->assertOk()->json();

        expect(array_column($report['items'], 'path'))->toBe(['/v1/refunds', '/v1/charges'])
            ->and($report['items'][1])->toMatchArray(['host' => 'api.stripe.com', 'query' => 'key=***', 'status' => '503', 'scope' => null]);

        Artisan::call('spyglass:http-calls', ['--json' => true]);
        $list = json_decode(Artisan::output(), true);
        Artisan::call('spyglass:http-calls', ['id' => (string) $report['items'][0]['id'], '--json' => true]);
        $call = json_decode(Artisan::output(), true);

        expect(array_column($list['items'], 'method'))->toBe(['POST', 'GET', 'GET'])
            ->and(Artisan::call('spyglass:http-calls', ['--host' => 'api.mailer.io', '--json' => true]))->toBe(0)
            ->and(array_column(json_decode(Artisan::output(), true)['items'], 'host'))->toBe(['api.mailer.io'])
            ->and($call)->toMatchArray(['path' => '/v1/refunds', 'scope' => 'acme'])
            ->and(array_column($call['sources'], 'count'))->toBe([2])
            ->and(array_column($call['calls'], 'path'))->toBe(['/v1/refunds', '/v1/charges'])
            ->and(Artisan::call('spyglass:http-calls', ['id' => '999']))->toBe(1)
            ->and(Artisan::output())->toBe("Error: No failed HTTP call [999].\n");
    });

    it('joins the overview and the status', function () {
        $page = $this->getJson('/spyglass/api/overview')->assertOk()->json();
        Artisan::call('spyglass:status', ['--json' => true]);
        $status = json_decode(Artisan::output(), true)['modules']['http-calls'];

        expect(collect($page['widgets'])->firstWhere('key', 'failed_http_calls'))->toMatchArray(['value' => 3, 'link' => 'http-calls'])
            ->and(httpCallsWidget($page, 'http-calls'))->toMatchArray(['more' => 'http-calls', 'width' => 'half'])
            ->and(array_column(httpCallsWidget($page, 'latest_http_calls')['rows'], 'call'))->toHaveCount(3)
            ->and(httpCallsWidget($page, 'latest_http_calls')['columns'][0]['tones'])->toBe(['500' => 'error', '503' => 'error'])
            ->and($status)->toMatchArray(['summary' => '3 failed HTTP calls', 'count' => 3, 'next' => 'spyglass:http-calls'])
            ->and($status['items'][0]['host'])->toBe('api.mailer.io');
    });

    it('leaves every surface when disabled', function () {
        config()->set(moduleKey('http-calls').'.enabled', false);

        $this->getJson('/spyglass/api/http-calls')->assertNotFound();
        $this->getJson('/spyglass/api/http-calls/1')->assertNotFound();

        expect($this->getJson('/spyglass/api')->json('modules.*.key'))->not->toContain('http-calls')
            ->and(collect($this->getJson('/spyglass/api/overview')->json('widgets'))->pluck('key')->all())->not->toContain('failed_http_calls', 'http-calls')
            ->and($this->getJson('/spyglass/api/overview?format=agent')->json('modules'))->not->toHaveKey('http-calls')
            ->and(Artisan::call('spyglass:http-calls'))->toBe(1)
            ->and(Artisan::output())->toBe("Error: The Spyglass http-calls module is disabled.\n");
    });
});

it('alerts per call group with failed calls in 3 distinct minutes within 15 minutes, and sends no recovery', function () {
    Notification::fake();
    Date::setTestNow('2026-03-01 12:00:00');
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    Http::fake(['*' => Http::response('', 503)]);
    $subjects = fn () => collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])
        ->flatMap(fn (array $notifications) => array_column($notifications[AlertNotification::class] ?? [], 'notification'))
        ->map(fn (AlertNotification $notification) => $notification->subject())
        ->all();
    $call = function () {
        Http::get('https://api.stripe.com/v1/charges');
        Spyglass::flush();
    };

    $call();
    $this->artisan('spyglass:monitor')->assertSuccessful();

    expect($subjects())->toBe([]);

    foreach ([1, 2] as $minute) {
        $this->travel(1)->minutes();
        $call();
    }
    $this->artisan('spyglass:monitor')->assertSuccessful();
    $this->travel(61)->minutes();

    // Settles over 5 minutes of runs reading it ok.
    foreach (range(0, 5) as $minute) {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $this->travel(1)->minutes();
    }

    expect($subjects())->toBe(['[Laravel] Failing HTTP calls: GET api.stripe.com 503'])
        ->and(DB::table('spyglass_alerts')->pluck('status')->all())->toBe(['cooldown']);
});

it('counts a burst of failed calls within a minute as one minute, never alerting on it', function () {
    Notification::fake();
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    Http::fake(['*' => Http::response('', 503)]);

    foreach (range(1, 20) as $attempt) {
        Http::get('https://api.stripe.com/v1/charges');
    }
    Spyglass::flush();
    $this->artisan('spyglass:monitor')->assertSuccessful();
    $this->artisan('spyglass:digest')->assertSuccessful();

    Notification::assertSentOnDemandTimes(AlertNotification::class, 0);
    Notification::assertSentOnDemand(DigestNotification::class, fn (DigestNotification $digest) => $digest->counts === ['GET api.stripe.com 503: failed in 1 minute']);
});

it('counts the failed calls of several sources in the same minute as one minute', function () {
    Notification::fake();
    Date::setTestNow('2026-03-01 12:02:30');
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    $call = fn (string $at, string $source) => DB::table(Sources::ENTRIES)->insert([
        'kind' => 'http-calls', 'fingerprint' => HttpCallsModule::fingerprint('GET', 'api.stripe.com', '503'), 'tag' => '503', 'message' => 'GET api.stripe.com/v1/charges',
        'recorded_at' => $at, 'source_type' => 'job', 'source' => $source,
    ]);

    $call('2026-03-01 12:01:05.000', 'App\Jobs\Charge');
    $call('2026-03-01 12:01:40.000', 'App\Jobs\Refund');
    $call('2026-03-01 12:02:10.000', 'App\Jobs\Charge');
    $this->artisan('spyglass:monitor')->assertSuccessful();

    Notification::assertSentOnDemandTimes(AlertNotification::class, 0);

    $this->travel(1)->minutes();
    $call(Date::now('UTC')->format('Y-m-d H:i:s.v'), 'App\Jobs\Refund');
    $this->artisan('spyglass:monitor')->assertSuccessful();

    Notification::assertSentOnDemandTimes(AlertNotification::class, 1);
});

it('alerts for a call group at its own threshold', function () {
    Notification::fake();
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    config()->set(moduleKey('http-calls').'.alerts.failing', ['threshold' => ['*' => 3, 'GET api.stripe.com *' => 1]]);
    Http::fake(['*' => Http::response('', 503)]);

    Http::get('https://api.stripe.com/v1/charges');
    Http::get('https://api.example.com/v1/orders');
    Spyglass::flush();
    $this->artisan('spyglass:monitor')->assertSuccessful();

    Notification::assertSentOnDemandTimes(AlertNotification::class, 1);
    Notification::assertSentOnDemand(AlertNotification::class, fn (AlertNotification $notification) => $notification->subject() === '[Laravel] Failing HTTP calls: GET api.stripe.com 503');
});

it('prunes the failed calls and their sources past the retention, and no other kind', function () {
    Http::fake(['*' => Http::response('', 503)]);
    $this->travelTo(now()->subDays(8));
    Http::get('https://old.example.com/v1');
    DB::table(Sources::ENTRIES)->insert(['kind' => 'logs', 'fingerprint' => sha1('x'), 'tag' => 'error', 'message' => 'Old log', 'recorded_at' => Spyglass::stamp(now())]);
    Spyglass::flush();
    $this->travelBack();
    Http::get('https://new.example.com/v1');
    Spyglass::flush();

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(array_column(failedCalls(), 'message'))->toBe(['GET new.example.com/v1'])
        ->and(DB::table(Sources::GROUPS)->where('kind', 'http-calls')->count())->toBe(1)
        ->and(DB::table(Sources::ENTRIES)->where('kind', 'logs')->count())->toBe(1);
});

/**
 * A widget of an API page, those of groups included.
 */
function httpCallsWidget(array $page, string $key): array
{
    return collect($page['widgets'])->flatMap(fn (array $widget) => [$widget, ...($widget['widgets'] ?? [])])->firstWhere('key', $key)
        ?? throw new RuntimeException("No widget [{$key}].");
}
