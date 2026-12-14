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

    $own = DB::table('spyglass_test_entries')->orderBy('id')->get();
    $shared = DB::table('spyglass_entries')->where('kind', 'contract')->orderBy('id')->get();
    $counter = DB::table('spyglass_test_counters')->first();

    expect($own->pluck('name')->all())->toBe(['first', 'failed-second'])
        ->and(Date::parse($own[0]->created_at, 'UTC')->toIso8601ZuluString())->toBe('2026-03-01T12:00:00Z')
        ->and($shared->pluck('message')->all())->toBe(['first', 'failed-second'])
        ->and(Date::parse($shared[0]->recorded_at, 'UTC')->toIso8601ZuluString('millisecond'))->toBe('2026-03-01T12:00:00.000Z')
        ->and(json_decode($shared[0]->context, true))->toBe(['tenant' => 'acme'])
        ->and([$counter->label, (int) $counter->count, (int) $counter->peak, (int) $counter->low])->toBe(['failed-second', 2, 13, 5])
        ->and(DB::table('spyglass_buckets')->orderBy('kind')->get(['kind', 'bucket', 'tag', 'subject', 'count', 'sum', 'max'])
            ->map(fn (object $row) => [$row->kind, substr($row->bucket, 0, 19), $row->tag, $row->subject, (int) $row->count, (int) $row->sum, (int) $row->max])->all())->toBe([
                ['contract', '2026-03-01 12:00:00', 'production', 'shop', 1, 5, 5],
                ['contract:failed', '2026-03-01 12:00:00', 'production', 'shop', 1, 13, 13],
            ]);
});

it('serves its page with every widget and every option', function () {
    recordContract('first');

    expect(collect($this->getJson('/spyglass/api')->json('modules'))->firstWhere('key', 'contract'))->toBe(['key' => 'contract', 'label' => 'API contract']);

    $retry = ['key' => 'retry', 'label' => 'Retry', 'url' => 'contract/{name}/retry', 'fields' => [['key' => 'reason', 'label' => 'Reason', 'type' => 'text']]];

    $this->getJson('/spyglass/api/contract')->assertOk()->assertJson([
        'title' => 'Contract',
        'filters' => [['key' => 'range', 'label' => 'Range', 'value' => '24h', 'options' => [['value' => '24h', 'label' => '24 hours']]]],
        'widgets' => [
            ['type' => 'metric', 'key' => 'contract_count', 'label' => 'Entries', 'value' => 1, 'filters' => ['range'], 'link' => 'contract', 'tone' => 'info', 'detail' => ['label' => 'Failed', 'value' => 0]],
            [
                'type' => 'table',
                'key' => 'entries',
                'label' => 'Entries',
                'columns' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'code', 'sortable' => true, 'width' => 40],
                    ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'tones' => ['failed' => 'error']],
                    ['key' => 'created_at', 'label' => 'Recorded', 'type' => 'datetime'],
                ],
                'rows' => [['name' => 'first', 'status' => 'ok', 'created_at' => '2026-03-01T12:00:00.000Z', 'scope' => null]],
                'pagination' => ['page' => 1, 'per_page' => 10, 'has_more' => false, 'total' => null],
                'link' => 'contract/{name}',
                'actions' => [$retry],
                'filters' => ['range'],
                'more' => 'contract',
                'empty' => 'No entries.',
                'expand' => [['key' => 'scope', 'label' => 'Scope', 'type' => 'text']],
                'note' => 'Newest last.',
                'toolbar' => [['key' => 'clear', 'label' => 'Clear', 'url' => 'contract/clear']],
            ],
            [
                'type' => 'group',
                'key' => 'chart',
                'label' => 'Chart',
                'more' => 'contract',
                'width' => 'half',
                'widgets' => [[
                    'type' => 'series',
                    'key' => 'per_day',
                    'label' => 'Per day',
                    'x' => 'day',
                    'lines' => [['key' => 'count', 'label' => 'Entries', 'tone' => 'info']],
                    'points' => [['day' => '2026-03-01T00:00:00.000Z', 'count' => 1]],
                    'filters' => ['range'],
                    'style' => 'bars',
                    'note' => 'Entries per day.',
                    'width' => 'half',
                    'step' => 86400,
                ]],
            ],
            [
                'type' => 'details',
                'key' => 'about',
                'label' => 'About',
                'items' => [
                    ['key' => 'docs', 'label' => 'Docs', 'type' => 'link', 'value' => ['label' => 'Docs', 'url' => 'https://example.com', 'title' => 'Read the docs']],
                    ['key' => 'exceptions', 'label' => 'Exceptions', 'type' => 'boolean', 'value' => false],
                ],
                'actions' => [$retry],
                'note' => 'Read only.',
                'prompt' => 'contract?format=agent-markdown',
            ],
        ],
    ]);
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
        ->expectsOutputToContain('spyglass_buckets (contract, contract:failed)')
        ->expectsOutputToContain('nothing to archive')
        ->assertSuccessful();

    expect(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['recent'])
        ->and(DB::table('spyglass_entries')->where('kind', 'contract')->pluck('message')->all())->toBe(['recent'])
        ->and(DB::table('spyglass_buckets')->pluck('bucket')->map(fn (string $bucket) => substr($bucket, 0, 19))->all())->toBe(['2026-04-01 12:00:00']);
});
