<?php

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Tests\Fixtures\ContractModule;
use Keepsuit\Spyglass\Tests\Fixtures\TestModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithContractModule;

uses(WithContractModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    // It prunes the table the contract module reads.
    config()->set('spyglass.modules.'.TestModule::class.'.enabled', false);
    Date::setTestNow('2026-03-01 12:00:00');
});

function recordContract(string ...$names): void
{
    foreach ($names as $name) {
        Event::dispatch(ContractModule::EVENT, [$name]);
    }

    Spyglass::flush();
}

it('records through the buffer with insert, upsert and the captured context', function () {
    recordContract('first', 'failed-second');

    expect(DB::table('spyglass_test_entries')->orderBy('id')->get(['name', 'created_at'])->map(fn ($row) => (array) $row)->all())->toBe([
        ['name' => 'first', 'created_at' => '2026-03-01 12:00:00'],
        ['name' => 'failed-second', 'created_at' => '2026-03-01 12:00:00'],
    ])
        ->and(DB::table('spyglass_entries')->where('kind', 'contract')->orderBy('id')->get(['message', 'recorded_at', 'context'])->map(fn ($row) => (array) $row)->all())->toBe([
            ['message' => 'first', 'recorded_at' => '2026-03-01 12:00:00.000', 'context' => '{"tenant":"acme"}'],
            ['message' => 'failed-second', 'recorded_at' => '2026-03-01 12:00:00.000', 'context' => '{"tenant":"acme"}'],
        ])
        ->and((array) DB::table('spyglass_test_counters')->first())->toMatchArray(['name' => 'contract', 'label' => 'failed-second', 'count' => 2, 'peak' => 13, 'low' => 5]);
});

it('serves its page with every widget', function () {
    recordContract('first');

    $page = $this->getJson('/spyglass/api/contract')->assertOk()->json();

    expect($page['title'])->toBe('Contract')
        ->and(array_column($page['widgets'], 'type'))->toBe(['metric', 'table', 'group', 'details'])
        ->and($page['widgets'][1]['rows'])->toBe([['name' => 'first', 'status' => 'ok', 'created_at' => '2026-03-01T12:00:00.000Z', 'scope' => null]])
        ->and($page['widgets'][2]['widgets'][0]['points'])->toBe([['day' => '2026-03-01T00:00:00.000Z', 'count' => 1]])
        ->and($page['widgets'][3]['items'][0]['value'])->toBe(['label' => 'Docs', 'url' => 'https://example.com', 'title' => 'Read the docs'])
        ->and($page['filters'][0]['options'])->toBe([['value' => '24h', 'label' => '24 hours']]);
});

it('joins the overview and spyglass:status', function () {
    recordContract('first', 'failed-second');

    expect(collect($this->getJson('/spyglass/api/overview')->json('widgets'))->firstWhere('key', 'contract_total'))->toMatchArray(['value' => 2, 'link' => 'contract']);

    Artisan::call('spyglass:status', ['--json' => true]);

    expect(json_decode(Artisan::output(), true)['modules']['contract'])->toBe([
        'summary' => '1 failed contract entries',
        'count' => 1,
        'has_more' => false,
        'items' => [['name' => 'failed-second']],
        'next' => 'contract:list',
        'storage' => Spyglass::connectionName(),
    ]);
});

it('sends the alerts of its condition', function () {
    Notification::fake();
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    recordContract('failed-second');

    $this->artisan('spyglass:monitor')->assertSuccessful();

    $sent = Notification::sentNotifications()[AnonymousNotifiable::class];
    $notification = array_values($sent)[0][AlertNotification::class][0]['notification'];

    expect($notification->subject())->toContain('Contract failed: failed-second')
        ->and($notification->lines())->toBe(['Scope: -'])
        ->and($notification->url())->toBe('http://localhost/spyglass/contract');
});

it('exposes its metric families', function () {
    recordContract('first');

    $this->get('/spyglass/monitoring/metrics')->assertOk()
        ->assertSee("# HELP spyglass_contract_entries Entries of the contract module.\n# TYPE spyglass_contract_entries gauge\nspyglass_contract_entries{kind=\"all\"} 1\n", escape: false);
});

it('runs its health checks', function () {
    $this->enableModule($this->app, HealthModule::class);
    recordContract('first');

    Artisan::call('spyglass:health', ['--json' => true]);
    $checks = collect(json_decode(Artisan::output(), true)['checks'])->keyBy('key');

    expect($checks->only(['contract:ok', 'contract:info', 'contract:warning', 'contract:error', 'contract:entries'])->map(fn (array $check) => [$check['status'], $check['value'], $check['message']])->all())->toBe([
        'contract:ok' => ['ok', 12.5, null],
        'contract:info' => ['info', null, 'Nothing to check.'],
        'contract:warning' => ['warning', 3, 'Slow.'],
        'contract:error' => ['error', null, 'Down.'],
        'contract:entries' => ['ok', 1, null],
    ]);
});

it('is pruned by spyglass:prune with its retention and its own cleanup', function () {
    recordContract('old');
    Date::setTestNow('2026-04-01 12:00:00');
    recordContract('recent');

    $this->artisan('spyglass:prune')
        ->expectsOutputToContain('spyglass_entries (contract)')
        ->expectsOutputToContain('nothing to archive')
        ->assertSuccessful();

    expect(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['recent'])
        ->and(DB::table('spyglass_entries')->where('kind', 'contract')->pluck('message')->all())->toBe(['recent']);
});
