<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\WithRequestTracesModule;

uses(WithRequestTracesModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    config()->set('mail.default', 'array');
    config()->set('spyglass.context', ['tenant']);
    config()->set(moduleKey('request-traces').'.capture_body', true);
    Spyglass::resolveScopeUsing(fn (array $context) => $context['tenant'] ?? null);
    Spyglass::traceWhen(fn () => true);
    Route::post('/checkout/{tenant}', function (string $tenant) {
        Context::add('tenant', $tenant);
        DB::table('spyglass_test_entries')->where('name', 'card-4242')->get();
        Mail::raw('Thanks', fn ($message) => $message->to('ada@example.com')->subject('Your order'));

        throw new RuntimeException('Out of stock');
    });
});

function traceJson(array $parameters = []): array
{
    $exitCode = Artisan::call('spyglass:request-traces', [...$parameters, '--json' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0, $output);

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

it('lists the request traces of a scope with their summary', function () {
    $this->withHeaders(['X-Visible' => 'yes'])->post('/checkout/acme', ['card' => 'card-4242'])->assertServerError();
    $this->post('/checkout/other')->assertServerError();

    $report = traceJson(['--scope' => 'acme']);

    expect($report['items'])->toHaveCount(1)
        ->and($report['items'][0])->toMatchArray([
            'request' => 'POST /checkout/acme',
            'route' => 'POST /checkout/{tenant}',
            'status' => '500',
            'scope' => 'acme',
            'events' => 3,
            'traced_by' => 'code',
            'rule' => null,
        ])
        ->and($report['items'][0]['uuid'])->toBeString()
        ->and($report['has_more'])->toBeFalse();
});

it('lists the trace rules with the request traces', function () {
    Date::setTestNow('2026-03-01 12:00:00');
    $rule = $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/orders', 'scope' => 'acme', 'minutes' => 30])->json('id');

    expect(traceJson()['rules'])->toBe([[
        'id' => $rule,
        'pattern' => '/orders',
        'user_id' => null,
        'scope' => 'acme',
        'expires_at' => '2026-03-01T12:30:00Z',
        'traces_count' => 0,
        'max_traces' => 50,
        'status' => 'active',
    ]]);

    Spyglass::traceWhen(null);
    Route::get('/orders', function () {
        Context::add('tenant', 'acme');

        return 'ok';
    });
    $this->get('/orders')->assertOk();

    expect(traceJson()['items'][0])->toMatchArray(['traced_by' => "rule #{$rule}", 'rule' => '/orders']);
});

it('shows a request trace with its timeline and entries, without bindings, headers, body or mail recipients', function () {
    $this->withHeaders(['X-Visible' => 'yes'])->post('/checkout/acme', ['card' => 'card-4242'])->assertServerError();
    $uuid = DB::table(Sources::ENTRIES)->where('kind', 'request-traces')->value('source_id');

    $report = traceJson(['uuid' => $uuid]);

    expect($report)->toMatchArray(['uuid' => $uuid, 'request' => 'POST /checkout/acme', 'status' => '500'])
        ->and(array_column($report['timeline'], 'type'))->toBe(['query', 'mail', 'exception'])
        ->and($report['timeline'][1]['text'])->toBe('Your order')
        ->and($report['timeline'][2]['fingerprint'])->toBe(exceptionGroupsTable()->first()->fingerprint)
        ->and(array_column($report['entries'], 'kind'))->toContain('exceptions')
        ->and($report['omitted'])->toContain('bindings')
        ->and(json_encode($report))->not->toContain('card-4242')->not->toContain('X-Visible')->not->toContain('ada@example.com');
});

it('answers the agent format of the request traces pages, and offers a prompt on a trace', function () {
    $this->post('/checkout/acme')->assertServerError();
    $uuid = DB::table(Sources::ENTRIES)->where('kind', 'request-traces')->value('source_id');

    expect($this->getJson('/spyglass/api/request-traces?format=agent&scope=acme')->assertOk()->json('items.0.uuid'))->toBe($uuid)
        ->and($this->getJson("/spyglass/api/request-traces/{$uuid}?format=agent")->assertOk()->json('uuid'))->toBe($uuid)
        ->and($this->get("/spyglass/api/request-traces/{$uuid}?format=agent-markdown")->assertOk()->getContent())->toStartWith('# Request trace')
        ->and(collect($this->getJson("/spyglass/api/request-traces/{$uuid}")->json('widgets'))->firstWhere('key', 'trace')['prompt'])
        ->toBe("request-traces/{$uuid}?format=agent-markdown");

    $this->getJson('/spyglass/api/request-traces/'.str_repeat('0', 8).'-0000-0000-0000-000000000000?format=agent')->assertNotFound();
});

it('fails on an unknown request trace or with the module disabled', function () {
    expect(Artisan::call('spyglass:request-traces', ['uuid' => 'nope']))->toBe(1)
        ->and(Artisan::output())->toContain('No request trace [nope].');

    config()->set(moduleKey('request-traces').'.enabled', false);

    expect(Artisan::call('spyglass:request-traces'))->toBe(1)
        ->and(Artisan::output())->toContain('module is disabled');
});
