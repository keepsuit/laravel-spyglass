<?php

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\WithRequestTracesModule;

uses(WithRequestTracesModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
});

/**
 * @return array<string, mixed>
 */
function pageWidget(array $page, string $key): array
{
    return collect($page['widgets'])->firstWhere('key', $key);
}

it('lists the request traces with their summary, and the trace rules with forms to add and edit one', function () {
    Date::setTestNow('2026-03-01 12:00:00');
    Route::get('/orders/{order}', fn () => DB::select('select 1') ? 'ok' : '')->name('orders.show');
    $rule = test()->postJson('/spyglass/api/request-traces/rules', ['pattern' => 'orders.*', 'scope' => 'acme', 'max_traces' => 5])->json('id');
    Spyglass::traceWhen(fn ($request) => $request->is('orders/2'));

    $this->get('/orders/1')->assertOk();
    $this->get('/orders/2')->assertOk();

    $page = $this->getJson('/spyglass/api/request-traces')->assertOk()->json();
    $traces = pageWidget($page, 'traces');

    expect($page['title'])->toBe('Request traces')
        ->and($traces['rows'])->toHaveCount(1)
        ->and($traces['rows'][0])->toMatchArray([
            'request' => 'GET /orders/2',
            'route' => 'GET /orders/{order}',
            'status' => '200',
            'events' => 1,
            'traced_by' => ['label' => 'Code', 'url' => null, 'title' => 'Spyglass::traceWhen()'],
        ])
        ->and($traces['link'])->toBe('request-traces/{uuid}')
        ->and(pageWidget($page, 'rules')['rows'][0])->toMatchArray([
            'id' => $rule,
            'pattern' => 'orders.*',
            'scope_label' => 'acme',
            'number' => "#{$rule}",
            'traces' => '0 of 5',
            'status' => 'active',
        ])
        ->and(pageWidget($page, 'rules')['rows'][0])->toMatchArray(['scope' => 'acme', 'max_traces' => 5])
        ->and(array_column(pageWidget($page, 'rules')['actions'], 'url', 'key'))->toBe(['edit' => 'request-traces/rules/{id}', 'delete' => 'request-traces/rules/{id}/delete'])
        ->and(array_column(pageWidget($page, 'rules')['actions'][0]['fields'], 'key'))->toBe(['pattern', 'user_id', 'scope', 'minutes', 'max_traces'])
        ->and(pageWidget($page, 'rules')['toolbar'][0])->toMatchArray(['key' => 'new', 'url' => 'request-traces/rules']);
});

it('shows a request trace with its timeline and the entries recorded during it', function () {
    Spyglass::traceWhen(fn () => true);
    Route::get('/checkout', function () {
        DB::table('spyglass_test_entries')->where('id', 5)->get();
        logger()->warning('Low stock');

        throw new RuntimeException('Out of stock');
    });

    $this->get('/checkout')->assertServerError();

    $uuid = DB::table(Sources::ENTRIES)->where('kind', 'request-traces')->value('source_id');
    $fingerprint = exceptionGroupsTable()->first()->fingerprint;
    $page = $this->getJson("/spyglass/api/request-traces/{$uuid}")->assertOk()->json();
    $timeline = pageWidget($page, 'timeline')['rows'];

    expect($page['title'])->toBe('GET /checkout')
        ->and(collect(pageWidget($page, 'trace')['items'])->firstWhere('key', 'status')['value'])->toBe('500')
        ->and(array_column($timeline, 'type'))->toBe(['Query', 'Log', 'Exception'])
        ->and($timeline[0]['detail'])->toBe(['connection' => DB::getDefaultConnection(), 'bindings' => [5]])
        ->and($timeline[2]['text'])->toBe(['label' => 'RuntimeException: Out of stock', 'url' => "exceptions/{$fingerprint}"])
        ->and(array_column(pageWidget($page, 'entries')['rows'], 'entry'))->toContain(
            ['label' => 'Low stock', 'url' => 'logs/'.logEntriesTable()->value('id')],
            ['label' => 'Out of stock', 'url' => "exceptions/{$fingerprint}"],
        );

    $this->getJson('/spyglass/api/request-traces/'.str_repeat('0', 8).'-0000-0000-0000-000000000000')->assertNotFound();
});

it('links an occurrence to the request trace it was recorded in', function () {
    Route::get('/traced', fn () => throw new RuntimeException('Traced'));
    Spyglass::traceWhen(fn ($request) => $request->is('traced'));

    $this->get('/traced')->assertServerError();

    $uuid = DB::table(Sources::ENTRIES)->where('kind', 'request-traces')->value('source_id');
    $page = $this->getJson('/spyglass/api/exceptions/'.exceptionGroupsTable()->first()->fingerprint)->assertOk()->json();

    expect(pageWidget($page, 'occurrences')['rows'][0]['request_trace'])->toBe(['label' => 'View request trace', 'url' => "request-traces/{$uuid}"]);
});

it('validates a new trace rule', function () {
    $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '', 'minutes' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pattern', 'minutes']);
    $this->postJson('/spyglass/api/request-traces/rules/999/delete')->assertNotFound();
});

it('edits a trace rule, keeping its count', function () {
    Date::setTestNow('2026-03-01 12:00:00');
    Route::get('/orders', fn () => 'ok');
    $rule = $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/orders', 'user_id' => '7', 'minutes' => 5, 'max_traces' => 2])->json('id');
    DB::table('spyglass_trace_rules')->where('id', $rule)->update(['traces_count' => 2]);

    $this->postJson("/spyglass/api/request-traces/rules/{$rule}", ['pattern' => '/orders/*', 'scope' => 'acme', 'minutes' => 30, 'max_traces' => 3])->assertNoContent();
    $edited = DB::table('spyglass_trace_rules')->find($rule);

    expect($edited)->toMatchObject(['pattern' => '/orders/*', 'user_id' => null, 'scope' => 'acme'])
        ->and((int) $edited->max_traces)->toBe(3)
        ->and((int) $edited->traces_count)->toBe(2)
        ->and(Date::parse($edited->expires_at)->toDateTimeString())->toBe('2026-03-01 12:30:00');

    $this->postJson("/spyglass/api/request-traces/rules/{$rule}", ['pattern' => '/orders'])->assertNoContent();
    $kept = DB::table('spyglass_trace_rules')->find($rule);

    expect($kept)->toMatchObject(['pattern' => '/orders', 'scope' => null])
        ->and((int) $kept->max_traces)->toBe(3)
        ->and(Date::parse($kept->expires_at)->toDateTimeString())->toBe('2026-03-01 12:30:00');

    $this->postJson("/spyglass/api/request-traces/rules/{$rule}", ['pattern' => '', 'max_traces' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pattern', 'max_traces']);
    $this->postJson('/spyglass/api/request-traces/rules/999', ['pattern' => '/x'])->assertNotFound();
});

it('leaves the trace rules out with rules off', function () {
    config()->set(moduleKey('request-traces').'.rules', false);

    $page = $this->getJson('/spyglass/api/request-traces')->assertOk()->json();

    expect(array_column($page['widgets'], 'key'))->toBe(['traces'])
        ->and(pageWidget($page, 'traces')['empty'])->toContain('traceWhen')
        ->and($this->getJson('/spyglass/api/request-traces?format=agent')->assertOk()->json())->not->toHaveKey('rules');

    $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/x'])->assertNotFound()->assertJson(['message' => 'Trace rules are off.']);
    $this->postJson('/spyglass/api/request-traces/rules/1', ['pattern' => '/x'])->assertNotFound();
    $this->postJson('/spyglass/api/request-traces/rules/1/delete')->assertNotFound();
});

it('reads the summary of a trace only from the start of its body, not from its headers', function () {
    Spyglass::traceWhen(fn () => true);
    Route::get('/plain', fn () => 'ok');

    Route::get('/ruled', fn () => 'ok');
    $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/rul"ed'])->assertCreated();
    $ruled = $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/ruled'])->assertCreated()->json('id');

    $this->withHeaders(['Rule' => 'forged', 'Rule-Id' => '99', 'Events' => '1000'])->get('/plain')->assertOk();
    Spyglass::traceWhen(null);
    $this->get('/ruled')->assertOk();

    $rows = pageWidget($this->getJson('/spyglass/api/request-traces')->json(), 'traces')['rows'];

    expect(array_column(array_column($rows, 'traced_by'), 'label'))->toBe(["#{$ruled}", 'Code'])
        ->and($rows[0]['traced_by']['title'])->toBe('/ruled')
        ->and($rows[1]['events'])->toBe(0);
});
