<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;

/**
 * The custom module API as a module author uses it: every hook, every `Widget` method with every parameter by name,
 * and the other classes and facade methods with their required parameters by position and the optional ones by name.
 * A breaking change to the API fails `CustomModuleContractTest`.
 */
class ContractModule extends Module
{
    public const string EVENT = 'contract.recorded';

    public static function name(): string
    {
        return 'contract';
    }

    public static function label(): string
    {
        return 'API contract';
    }

    public function boot(): void
    {
        Event::listen(self::EVENT, function (string $name) {
            Spyglass::insert('spyglass_test_entries', ['name' => $name, 'created_at' => Spyglass::utc(Date::now())]);
            Spyglass::insert('spyglass_entries', [
                'kind' => 'contract',
                'fingerprint' => sha1($name),
                'recorded_at' => Spyglass::stamp(Date::now()),
                'message' => $name,
                ...Spyglass::captureContext(context: ['tenant' => 'acme']),
            ]);
            Spyglass::upsert('spyglass_test_counters', ['bucket' => 'all', 'name' => 'contract'], values: ['label' => $name], increment: ['count' => 1], max: ['peak' => strlen($name)], min: ['low' => strlen($name)]);
            Spyglass::upsert('spyglass_buckets', [
                'kind' => str_starts_with($name, 'failed') ? 'contract:failed' : 'contract',
                'bucket' => Spyglass::utc(Date::now('UTC')->startOfHour()),
                'scope' => '',
                'tag' => 'production',
                'subject' => 'shop',
            ], increment: ['count' => 1, 'sum' => strlen($name)], max: ['max' => strlen($name)]);
        });
    }

    public function routes(): void
    {
        Route::get('/', [self::class, 'index']);
    }

    /**
     * @return array<string, mixed>
     */
    public function index(): array
    {
        $fields = [
            Widget::field(key: 'name', label: 'Name', type: 'code', tones: null, sortable: true, width: 40),
            Widget::field(key: 'status', label: 'Status', type: 'status', tones: ['failed' => 'error'], sortable: false, width: null),
            Widget::field(key: 'created_at', label: 'Recorded', type: 'datetime'),
        ];
        $rows = Spyglass::ignore(fn () => self::entries()->orderBy('id')->simplePaginate(perPage: 10));
        $retry = Widget::action(key: 'retry', label: 'Retry', url: 'contract/{name}/retry', fields: [['key' => 'reason', 'label' => 'Reason', 'type' => 'text']]);
        $chart = Widget::series(
            key: 'per_day',
            label: 'Per day',
            x: 'day',
            lines: [['key' => 'count', 'label' => 'Entries', 'tone' => 'info']],
            points: [['day' => '2026-03-01 00:00:00', 'count' => count($rows->items())]],
            filters: ['range'],
            style: 'bars',
            note: 'Entries per day.',
            width: 'half',
            step: 86400,
        );

        return Widget::page(
            title: 'Contract',
            widgets: [
                Widget::metric(key: 'contract_count', label: 'Entries', value: count($rows->items()), filters: ['range'], link: 'contract', tone: 'info', format: null, detail: ['label' => 'Failed', 'value' => 0]),
                Widget::table(
                    key: 'entries',
                    label: 'Entries',
                    columns: $fields,
                    rows: array_map(fn (object $row) => [...(array) $row, 'status' => str_starts_with($row->name, 'failed') ? 'failed' : 'ok'], $rows->items()),
                    paginator: $rows,
                    link: 'contract/{name}',
                    actions: [$retry],
                    filters: ['range'],
                    more: 'contract',
                    empty: 'No entries.',
                    width: null,
                    expand: [Widget::field(key: 'scope', label: 'Scope')],
                    note: 'Newest last.',
                    toolbar: [Widget::action(key: 'clear', label: 'Clear', url: 'contract/clear', fields: null)],
                ),
                Widget::group(key: 'chart', label: 'Chart', widgets: [$chart], more: 'contract', width: 'half'),
                Widget::details(
                    key: 'about',
                    label: 'About',
                    fields: [Widget::field(key: 'docs', label: 'Docs', type: 'link'), Widget::field(key: 'exceptions', label: 'Exceptions', type: 'boolean')],
                    values: [
                        'docs' => Widget::link(label: 'Docs', url: 'https://example.com', title: 'Read the docs'),
                        'exceptions' => Spyglass::enabled('exceptions'),
                    ],
                    actions: [$retry],
                    note: 'Read only.',
                    filters: [],
                    prompt: 'contract?format=agent-markdown',
                ),
            ],
            filters: [Widget::filter(key: 'range', label: 'Range', value: '24h', options: ['24h' => '24 hours'], suggestions: null)],
        );
    }

    public function overview(): array
    {
        return [
            'metrics' => [Widget::metric(key: 'contract_total', label: 'Contract', value: self::entries()->count(), link: 'contract')],
            'group' => Widget::group(key: 'contract', label: 'Contract', widgets: [], more: 'contract', width: 'half'),
        ];
    }

    public function status(CarbonInterface $since): ?Summary
    {
        $failed = self::entries()->where('name', 'like', 'failed%')->where('created_at', '>=', Spyglass::utc($since))->orderBy('name')->pluck('name');
        $line = Summary::of('failed contract entries', $failed->count(), items: $failed->map(fn (string $name) => ['name' => $name])->all(), hasMore: false, next: 'contract:list');

        return new Summary($line->summary, $line->count, hasMore: $line->hasMore, items: $line->items, next: $line->next, details: ['storage' => Spyglass::connectionName()]);
    }

    public function alerts(): array
    {
        return [new Condition('failed', $this->failed(...), enabledByDefault: true, confirm: false)];
    }

    /**
     * @param  list<string>  $failing
     * @return array<string, Alert|false>
     */
    protected function failed(array $failing, CarbonInterface $since, int $limit): array
    {
        $rows = self::entries()->where('name', 'like', 'failed%')->where('created_at', '>=', Spyglass::utc($since))->limit($limit)->get();

        return Alert::forKeys($failing, $rows, 'name', fn (object $row, string $key) => new Alert(
            "Contract failed: {$key}",
            "Contract recovered: {$key}",
            lines: ['Scope: '.($row->scope ?? '-')],
            path: 'contract',
            prompt: 'contract?format=agent-markdown',
            episode: null,
            activeAt: Date::parse($row->created_at, 'UTC'),
        ));
    }

    public function metrics(): array
    {
        return [new Family('contract_entries', 'Entries of the contract module.', samples: [[['kind' => 'all'], self::entries()->count()]])];
    }

    public function healthChecks(): array
    {
        return [
            new Check('ok', 'Ok', fn () => Result::ok(value: 12.5, message: null), unit: 'ms'),
            new Check('info', 'Info', fn () => Result::info(message: 'Nothing to check.')),
            new Check('warning', 'Warning', fn () => Result::warning(value: 3, message: 'Slow.'), unit: 'pending'),
            new Check('error', 'Error', fn () => Result::error(value: null, message: 'Down.')),
            ...Spyglass::storageAvailable() ? [new Check('entries', 'Entries', fn () => Result::ok(value: self::entries()->count()))] : [],
        ];
    }

    public function prunable(): array
    {
        return [
            'spyglass_entries' => ['column' => 'recorded_at', 'retention' => 'entries', 'kind' => 'contract'],
            'spyglass_buckets' => ['column' => 'bucket', 'retention' => 'entries', 'kind' => ['contract', 'contract:failed']],
        ];
    }

    public function prune(): array
    {
        $before = Spyglass::utc(Date::now()->subDays((int) self::config('retention.entries', default: 30)));

        return ['spyglass_test_entries' => self::entries()->where('created_at', '<', $before)->delete(), 'contract_archive' => 'nothing to archive'];
    }

    protected static function entries(): Builder
    {
        return Spyglass::connection()->table('spyglass_test_entries');
    }
}
