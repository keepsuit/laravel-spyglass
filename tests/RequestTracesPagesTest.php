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

it('lists the request traces with their summary, and the trace rules with a form to add one', function () {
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
            'rule' => 'Spyglass::traceWhen()',
        ])
        ->and($traces['link'])->toBe('request-traces/{uuid}')
        ->and(pageWidget($page, 'rules')['rows'][0])->toMatchArray([
            'id' => $rule,
            'pattern' => 'orders.*',
            'scope_label' => 'acme',
            'traces' => '0 of 5',
            'status' => 'active',
        ])
        ->and(pageWidget($page, 'rules')['actions'][0]['url'])->toBe('request-traces/rules/{id}/delete')
        ->and(pageWidget($page, 'new_rule'))->toMatchArray(['type' => 'form', 'url' => 'request-traces/rules']);
});

it('shows a request trace with its timeline and the entries recorded during it', function () {
    Spyglass::traceWhen(fn () => true);
    Route::get('/checkout', function () {
        DB::table('spyglass_test_entries')->where('id', 5)->get();
        logger()->warning('Low stock');

        throw new RuntimeException('Out of stock');
    });

    $this->get('/checkout')->assertServerError();

    $uuid = DB::table(Sources::ENTRIES)->where('kind', 'request-trace')->value('source_id');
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

    $uuid = DB::table(Sources::ENTRIES)->where('kind', 'request-trace')->value('source_id');
    $page = $this->getJson('/spyglass/api/exceptions/'.exceptionGroupsTable()->first()->fingerprint)->assertOk()->json();

    expect(pageWidget($page, 'occurrences')['rows'][0]['request_trace'])->toBe(['label' => 'View request trace', 'url' => "request-traces/{$uuid}"]);
});

it('validates a new trace rule', function () {
    $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '', 'minutes' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pattern', 'minutes']);
    $this->postJson('/spyglass/api/request-traces/rules/999/delete')->assertNotFound();
});

it('reads the summary of a trace only from the start of its body, not from its headers', function () {
    Spyglass::traceWhen(fn () => true);
    Route::get('/plain', fn () => 'ok');

    Route::get('/ruled', fn () => 'ok');
    $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/rul"ed'])->assertCreated();
    $this->postJson('/spyglass/api/request-traces/rules', ['pattern' => '/ruled'])->assertCreated();

    $this->withHeaders(['Rule' => 'forged', 'Rule-Id' => '99', 'Events' => '1000'])->get('/plain')->assertOk();
    Spyglass::traceWhen(null);
    $this->get('/ruled')->assertOk();

    $rows = pageWidget($this->getJson('/spyglass/api/request-traces')->json(), 'traces')['rows'];

    expect(array_column($rows, 'rule'))->toBe(['/ruled', 'Spyglass::traceWhen()'])
        ->and($rows[1]['events'])->toBe(0);
});
