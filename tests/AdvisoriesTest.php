<?php

use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Alerts\DigestNotification;
use Keepsuit\Spyglass\Alerts\Mutes;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\CheckedModule;

beforeEach(function () {
    $this->enableModule($this->app, HealthModule::class);
    config()->set(moduleKey('health').'.advisories.enabled', true);
    Http::preventStrayRequests();
    // One fake whose answer each test swaps: a second `Http::fake()` would come after the first.
    Http::fake([Advisories::URL => fn (Request $request) => ($this->packagist)($request)]);

    $this->installed = InstalledVersions::getRawData();
    $package = fn (string $version, string $type = 'library', bool $dev = false) => ['pretty_version' => $version, 'version' => $version.'.0', 'reference' => null, 'type' => $type, 'install_path' => __DIR__, 'aliases' => [], 'dev_requirement' => $dev];
    InstalledVersions::reload([...$this->installed, 'versions' => [
        ...$this->installed['versions'],
        'acme/shop' => $package('2.1.0'),
        'acme/tools' => $package('1.0.0', dev: true),
        'acme/bundle' => $package('1.0.0', 'metapackage'),
        'acme/replaced' => ['replaced' => ['1.0.0'], 'dev_requirement' => false],
    ]]);
});

afterEach(fn () => InstalledVersions::reload($this->installed));

function packagistAdvisory(string $id, string $affected = '>=2.0.0,<2.2.0', array $attributes = []): array
{
    return [
        'advisoryId' => $id,
        'packageName' => 'acme/shop',
        'remoteId' => "acme/shop/{$id}.yaml",
        'title' => "Title of {$id}",
        'link' => "https://github.com/acme/shop/security/advisories/{$id}",
        'cve' => "CVE-2026-{$id}",
        'affectedVersions' => $affected,
        'source' => 'FriendsOfPHP/security-advisories',
        'reportedAt' => '2026-11-04 11:26:51',
        'composerRepository' => 'https://packagist.org',
        'severity' => 'high',
        'sources' => [],
        ...$attributes,
    ];
}

function fakePackagist(array ...$advisories): void
{
    test()->packagist = fn () => Http::response(['advisories' => ['acme/shop' => $advisories]]);
}

it('stores and lists the advisories that affect the installed version', function () {
    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb', '>=1.0.0,<2.0.0'));

    $this->artisan('spyglass:advisories')->expectsOutputToContain('Title of PKSA-aaaa')->assertSuccessful();

    expect(app(Advisories::class)->all())->toHaveCount(1)
        ->and(app(Advisories::class)->all()[0])->toMatchArray([
            'package' => 'acme/shop',
            'installed_version' => '2.1.0',
            'advisory_id' => 'PKSA-aaaa',
            'title' => 'Title of PKSA-aaaa',
            'affected_versions' => '>=2.0.0,<2.2.0',
            'link' => 'https://github.com/acme/shop/security/advisories/PKSA-aaaa',
            'cve' => 'CVE-2026-PKSA-aaaa',
            'severity' => 'high',
            'reported_at' => '2026-11-04 11:26:51',
        ]);
});

it('does not store an advisory whose id or CVE is ignored', function () {
    config()->set(moduleKey('health').'.advisories.ignore', ['PKSA-aaaa', 'CVE-2026-PKSA-bbbb']);
    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb'), packagistAdvisory('PKSA-cccc'));

    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(array_column(app(Advisories::class)->all(), 'advisory_id'))->toBe(['PKSA-cccc']);
});

it('sends the installed package names in the body, without dev requirements, metapackages or the root package', function () {
    fakePackagist();

    $this->artisan('spyglass:advisories')->assertSuccessful();

    Http::assertSent(function (Request $request) {
        $packages = $request->data()['packages'];

        return $request->method() === 'POST'
            && $request->url() === Advisories::URL
            && ! str_contains($request->url(), 'acme')
            && in_array('acme/shop', $packages, true)
            && in_array('composer/semver', $packages, true)
            && array_intersect(['acme/tools', 'acme/bundle', 'acme/replaced', 'pestphp/pest', 'keepsuit/laravel-spyglass'], $packages) === [];
    });
});

it('keeps the first seen date of an advisory still reported and deletes one no longer reported', function () {
    $this->freezeSecond();
    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb'));
    $this->artisan('spyglass:advisories')->assertSuccessful();
    $first = app(Advisories::class)->all()[0];

    $this->travel(1)->days();
    fakePackagist(packagistAdvisory('PKSA-aaaa', attributes: ['title' => 'Renamed']));
    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(app(Advisories::class)->all())->toHaveCount(1)
        ->and(app(Advisories::class)->all()[0])->toMatchArray([
            'advisory_id' => 'PKSA-aaaa',
            'title' => 'Renamed',
            'first_seen_at' => $first['first_seen_at'],
        ])
        ->and(app(Advisories::class)->all()[0]['last_seen_at'])->not->toBe($first['last_seen_at']);
});

it('keeps the stored advisories and the last refresh when Packagist fails', function (Closure $response) {
    fakePackagist(packagistAdvisory('PKSA-aaaa'));
    $this->artisan('spyglass:advisories')->assertSuccessful();
    $this->travel(1)->days();

    $this->packagist = $response;

    $this->artisan('spyglass:advisories')->assertFailed();

    expect(array_column(app(Advisories::class)->all(), 'advisory_id'))->toBe(['PKSA-aaaa'])
        ->and(app(Heartbeats::class)->advisoriesAge())->toBeGreaterThanOrEqual(86400)
        ->and($this->spyglassErrors)->toHaveCount(1);
    $this->spyglassErrors = [];
})->with([
    'connection error' => [fn () => throw new ConnectionException('Connection refused')],
    'server error' => [fn () => Http::response('', 500)],
    'invalid JSON' => [fn () => Http::response('<html>', 200)],
    'invalid advisory' => [fn () => Http::response(['advisories' => ['acme/shop' => [['advisoryId' => 'PKSA-x']]]])],
]);

it('discards an advisory with an unreadable affected versions, logs it once and still refreshes', function () {
    Log::spy();
    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bad1', 'not a constraint'), packagistAdvisory('PKSA-bad2', '>=1.0.0 <<< 2'));

    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(array_column(app(Advisories::class)->all(), 'advisory_id'))->toBe(['PKSA-aaaa'])
        ->and(app(Heartbeats::class)->advisoriesAge())->not->toBeNull()
        ->and($this->spyglassErrors)->toBe([]);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'PKSA-bad1')
        && str_contains($message, 'acme/shop')
        && str_contains($message, 'not a constraint')
        && str_contains($message, 'PKSA-bad2')
        && str_contains($message, '>=1.0.0 <<< 2')
        && ! str_contains($message, 'PKSA-aaaa'));
});

it('logs nothing when every affected versions is readable', function () {
    Log::spy();
    fakePackagist(packagistAdvisory('PKSA-aaaa'));

    $this->artisan('spyglass:advisories')->assertSuccessful();

    Log::shouldNotHaveReceived('warning');
});

it('leaves a stored advisory untouched when its affected versions is no longer readable', function () {
    $this->freezeSecond();
    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb'), packagistAdvisory('PKSA-cccc'));
    $this->artisan('spyglass:advisories')->assertSuccessful();
    $stored = collect(app(Advisories::class)->all())->keyBy('advisory_id');

    $this->travel(1)->days();
    Log::spy();
    fakePackagist(
        packagistAdvisory('PKSA-aaaa', 'not a constraint', ['title' => 'Renamed']),
        packagistAdvisory('PKSA-bbbb', attributes: ['title' => 'Renamed']),
    );
    $this->artisan('spyglass:advisories')->assertSuccessful();
    $after = collect(app(Advisories::class)->all())->keyBy('advisory_id');

    expect($after->keys()->all())->toBe(['PKSA-aaaa', 'PKSA-bbbb'])
        ->and($after['PKSA-aaaa'])->toBe($stored['PKSA-aaaa'])
        ->and($after['PKSA-bbbb']['title'])->toBe('Renamed')
        ->and($after['PKSA-bbbb']['last_seen_at'])->not->toBe($stored['PKSA-bbbb']['last_seen_at']);
});

it('leaves a stored advisory untouched when a copy of it is unreadable, and logs every unreadable copy', function () {
    $this->freezeSecond();
    fakePackagist(packagistAdvisory('PKSA-aaaa'));
    $this->artisan('spyglass:advisories')->assertSuccessful();
    $stored = app(Advisories::class)->all();

    $this->travel(1)->days();
    Log::spy();
    fakePackagist(
        packagistAdvisory('PKSA-aaaa', 'not a constraint'),
        packagistAdvisory('PKSA-aaaa', attributes: ['title' => 'Renamed']),
        packagistAdvisory('PKSA-aaaa', 'nor this one'),
    );
    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(app(Advisories::class)->all())->toBe($stored);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'not a constraint') && str_contains($message, 'nor this one'));
});

/**
 * Sorted after every other.
 */
function installManyPackages(): void
{
    $data = InstalledVersions::getRawData();
    $package = ['pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__, 'aliases' => [], 'dev_requirement' => false];

    InstalledVersions::reload([...$data, 'versions' => [
        ...$data['versions'],
        ...array_fill_keys(array_map(fn (int $i) => sprintf('zzz/p%03d', $i), range(1, 600)), $package),
    ]]);
}

it('sends the package names in batches of at most 500 and merges the answers', function () {
    installManyPackages();
    $this->packagist = fn (Request $request) => Http::response(['advisories' => array_map(
        fn (string $package) => [packagistAdvisory('PKSA-'.basename($package), '>=1.0.0,<2.2.0')],
        array_flip(array_intersect($request->data()['packages'], ['acme/shop', 'zzz/p600'])),
    )]);

    $this->artisan('spyglass:advisories')->assertSuccessful();

    $batches = array_map(fn (array $sent) => $sent[0]->data()['packages'], Http::recorded()->all());

    expect($batches)->toHaveCount(2)
        ->and(max(array_map('count', $batches)))->toBeLessThanOrEqual(500)
        ->and(array_merge(...$batches))->toContain('acme/shop', 'zzz/p001', 'zzz/p600')
        ->and(array_merge(...$batches))->toHaveCount(count(array_unique(array_merge(...$batches))))
        ->and(array_column(app(Advisories::class)->all(), 'package'))->toBe(['acme/shop', 'zzz/p600']);
});

it('takes each package from the batch that asked for it', function () {
    installManyPackages();
    $this->packagist = fn (Request $request) => Http::response(['advisories' => in_array('zzz/p600', $request->data()['packages'], true)
        ? ['zzz/p600' => [packagistAdvisory('PKSA-p600', '>=1.0.0,<2.2.0')]]
        : ['zzz/p600' => []],
    ]);

    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(array_column(app(Advisories::class)->all(), 'package'))->toBe(['zzz/p600']);
});

it('keeps the stored advisories when a later batch fails', function () {
    fakePackagist(packagistAdvisory('PKSA-aaaa'));
    $this->artisan('spyglass:advisories')->assertSuccessful();
    $this->travel(1)->days();

    installManyPackages();
    $requests = 0;
    $this->packagist = function () use (&$requests) {
        return ++$requests === 1 ? Http::response(['advisories' => ['acme/shop' => []]]) : Http::response('', 500);
    };

    $this->artisan('spyglass:advisories')->assertFailed();

    expect($requests)->toBe(2)
        ->and(array_column(app(Advisories::class)->all(), 'advisory_id'))->toBe(['PKSA-aaaa'])
        ->and(app(Heartbeats::class)->advisoriesAge())->toBeGreaterThanOrEqual(86400)
        ->and($this->spyglassErrors)->toHaveCount(1);
    $this->spyglassErrors = [];
});

it('sends nothing and fails while the option is off', function () {
    config()->set(moduleKey('health').'.advisories.enabled', false);

    $this->artisan('spyglass:advisories')->assertFailed();

    Http::assertNothingSent();
});

it('sends nothing, fails and has no check while Spyglass is disabled', function () {
    config()->set('spyglass.enabled', false);

    $this->artisan('spyglass:advisories')->assertFailed();

    Http::assertNothingSent();
    expect(advisoriesCheck())->toBeNull();
});

it('is scheduled daily only while the health module and the option are on', function () {
    $events = fn (array $config) => array_values(array_filter(
        $this->bootApplication(['spyglass.modules' => [HealthModule::class => $config]])->make(Schedule::class)->events(),
        fn (Event $event) => str_contains($event->command ?? '', 'spyglass:advisories'),
    ));

    expect($events(['enabled' => true, 'advisories' => ['enabled' => true]]))->toHaveCount(1)
        ->and($events(['enabled' => true, 'advisories' => ['enabled' => true]])[0])->expression->toBe('0 0 * * *')->onOneServer->toBeFalse()->runInBackground->toBeTrue()
        ->and($events(['enabled' => true, 'advisories' => ['enabled' => false]]))->toBeEmpty()
        ->and($events(['enabled' => true]))->toBeEmpty()
        ->and($events(['enabled' => false, 'advisories' => ['enabled' => true]]))->toBeEmpty();
});

function advisoriesCheck(): ?array
{
    return collect(app(HealthQueries::class)->checks())->keyBy('key')->get('advisories');
}

it('checks the stored advisories and when they were last refreshed, never in error', function () {
    $this->freezeSecond();

    expect(advisoriesCheck())->toMatchArray(['label' => 'Security advisories', 'status' => 'warning', 'value' => 0, 'message' => 'Never refreshed: run spyglass:advisories.']);

    fakePackagist();
    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(advisoriesCheck())->toMatchArray(['status' => 'ok', 'value' => 0, 'message' => null]);

    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb'));
    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(advisoriesCheck())->toMatchArray(['status' => 'warning', 'value' => 2, 'message' => null]);

    $this->travel(2)->days();

    expect(advisoriesCheck())->toMatchArray(['status' => 'warning', 'value' => 2, 'message' => null]);

    $this->travel(1)->days();

    expect(advisoriesCheck())->toMatchArray(['status' => 'warning', 'value' => 2, 'message' => 'Not refreshed for 3 days.']);
});

it('has no check while the option is off', function () {
    config()->set(moduleKey('health').'.advisories.enabled', false);

    expect(advisoriesCheck())->toBeNull();
});

it('reports a storage it cannot read as a warning, not an error', function () {
    $this->dropTable(Sources::GROUPS);

    expect(advisoriesCheck())->toMatchArray(['status' => 'warning', 'value' => null])
        ->and(advisoriesCheck()['message'])->toStartWith('Could not be read: ');
});

it('stores an advisory listed twice once', function () {
    fakePackagist(packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-aaaa'));

    $this->artisan('spyglass:advisories')->assertSuccessful();

    expect(app(Advisories::class)->all())->toHaveCount(1);
});

it('skips the check, as a warning, while the storage does not answer', function () {
    failDatabaseCheck();

    expect(advisoriesCheck())->toMatchArray(['status' => 'warning', 'value' => null, 'message' => 'Skipped: the storage did not answer.']);
});

it('reads the advisories with the storage left out of the checked connections', function () {
    fakePackagist(packagistAdvisory('PKSA-aaaa'));
    $this->artisan('spyglass:advisories')->assertSuccessful();
    config()->set(moduleKey('health').'.connections', []);

    expect(advisoriesCheck())->toMatchArray(['status' => 'warning', 'value' => 1]);
});

/**
 * A database check that fails: the storage is then not read.
 */
function failDatabaseCheck(): void
{
    config()->set([
        'database.connections.down' => ['driver' => 'sqlite', 'database' => '/nonexistent/spyglass.sqlite', 'prefix' => ''],
        moduleKey('health').'.connections' => ['down'],
    ]);
}

describe('health page', function () {
    beforeEach(fn () => Gate::define('viewSpyglass', fn ($user = null) => true));

    it('lists the advisories below the checks', function () {
        Date::setTestNow('2026-03-01 12:00:00');
        fakePackagist(packagistAdvisory('PKSA-aaaa', '<1.0.0|>=2.0.0,<2.2.0', ['link' => 'javascript:alert(1)']));
        $this->artisan('spyglass:advisories')->assertSuccessful();

        $widgets = $this->getJson('/spyglass/api/health')->assertOk()->json('widgets');

        expect(array_column($widgets, 'key'))->toBe(['checks', 'advisories'])
            ->and($widgets[1]['label'])->toBe('Security advisories')
            ->and($widgets[1]['rows'])->toBe([[
                'package' => 'acme/shop',
                'installed_version' => '2.1.0',
                'title' => 'Title of PKSA-aaaa',
                'affected_versions' => ['<1.0.0', '>=2.0.0,<2.2.0'],
                'severity' => 'high',
                'link' => ['label' => 'PKSA-aaaa', 'url' => null],
                'first_seen_at' => '2026-03-01T12:00:00.000Z',
            ]]);
    });

    it('says when no advisory affects the installed packages', function () {
        $widgets = $this->getJson('/spyglass/api/health')->assertOk()->json('widgets');

        expect($widgets[1])->toMatchArray(['key' => 'advisories', 'rows' => []])
            ->and($widgets[1]['empty'])->toBeString();
    });

    it('has no advisories section while the option is off', function () {
        config()->set(moduleKey('health').'.advisories.enabled', false);

        expect(array_column($this->getJson('/spyglass/api/health')->assertOk()->json('widgets'), 'key'))->toBe(['checks']);
    });
});

describe('agents', function () {
    beforeEach(function () {
        Gate::define('viewSpyglass', fn ($user = null) => true);
        Date::setTestNow('2026-03-01 12:00:00');
        fakePackagist(packagistAdvisory('PKSA-aaaa'));
        $this->artisan('spyglass:advisories')->assertSuccessful();
    });

    $item = [
        'package' => 'acme/shop',
        'installed_version' => '2.1.0',
        'advisory_id' => 'PKSA-aaaa',
        'cve' => 'CVE-2026-PKSA-aaaa',
        'title' => 'Title of PKSA-aaaa',
        'affected_versions' => '>=2.0.0,<2.2.0',
        'severity' => 'high',
        'link' => 'https://github.com/acme/shop/security/advisories/PKSA-aaaa',
        'first_seen_at' => '2026-03-01T12:00:00Z',
    ];

    it('lists the advisories in the status of the health module', function () use ($item) {
        Artisan::call('spyglass:status', ['--json' => true]);
        $health = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['modules']['health'];

        expect($health['advisories'])->toBe(['count' => 1, 'items' => [$item]])
            ->and(collect($health['items'])->firstWhere('key', 'advisories'))->toMatchArray(['status' => 'warning', 'value' => 1]);
    });

    it('reports the checks and the stored advisories with spyglass:health, without asking Packagist', function () use ($item) {
        $sent = count(Http::recorded());

        Artisan::call('spyglass:health', ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($report['advisories'])->toBe([$item])
            ->and(collect($report['checks'])->firstWhere('key', 'advisories'))->toMatchArray(['status' => 'warning', 'value' => 1])
            ->and(count(Http::recorded()))->toBe($sent);

        expect(Artisan::call('spyglass:health'))->toBe(0)
            ->and(Artisan::output())->toContain('# Health', 'PKSA-aaaa');
    });

    it('leaves the advisories out of spyglass:health while the option is off', function () {
        config()->set(moduleKey('health').'.advisories.enabled', false);
        Artisan::call('spyglass:health', ['--json' => true]);

        expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->not->toHaveKey('advisories');
    });

    it('leaves the advisories out of the status while the option is off', function () {
        config()->set(moduleKey('health').'.advisories.enabled', false);
        Artisan::call('spyglass:status', ['--json' => true]);

        expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['modules']['health'])->not->toHaveKey('advisories');
    });

    it('reports the checks and the advisories of the health page', function () use ($item) {
        $report = $this->getJson('/spyglass/api/health?format=agent')->assertOk()->json();

        expect($report['advisories'])->toBe([$item])
            ->and(collect($report['checks'])->firstWhere('key', 'advisories'))->toMatchArray(['label' => 'Security advisories', 'status' => 'warning', 'value' => 1])
            ->and($this->get('/spyglass/api/health?format=agent-markdown')->assertOk()->getContent())->toContain('# Health')->toContain('PKSA-aaaa');
    });
});

describe('storage failing', function () {
    beforeEach(fn () => Gate::define('viewSpyglass', fn ($user = null) => true));

    $failures = [
        // The database checks answer, the advisories cannot be read.
        'unreadable table' => [fn () => test()->dropTable(Sources::GROUPS)],
        // A database check failed: the storage is not read.
        'storage not checked' => [fn () => failDatabaseCheck()],
    ];

    it('shows the checks and the advisories as unreadable on the health page', function (Closure $fail) {
        $fail();
        app(Spyglass::class)->connection()->enableQueryLog();

        $widgets = $this->getJson('/spyglass/api/health')->assertOk()->json('widgets');

        expect(array_column($widgets, 'key'))->toBe(['checks', 'advisories'])
            ->and(collect($widgets[0]['rows'])->firstWhere('label', 'Security advisories')['status'])->toBe('warning')
            ->and($widgets[1]['rows'])->toBe([])
            ->and($widgets[1]['empty'])->toBe('The security advisories could not be read: see the Security advisories check.')
            ->and(collect(app(Spyglass::class)->connection()->getQueryLog())->filter(fn (array $query) => str_contains($query['query'], Sources::GROUPS))->count())
            ->toBe(0);
    })->with($failures);

    it('reports the checks and the advisories as unreadable to agents', function (Closure $fail) {
        $fail();

        $report = $this->getJson('/spyglass/api/health?format=agent')->assertOk()->json();

        expect($report['advisories'])->toBe('could not be read: see the advisories check')
            ->and(collect($report['checks'])->firstWhere('key', 'advisories')['status'])->toBe('warning');
    })->with($failures);

    it('reports the advisories as unreadable with spyglass:health', function (Closure $fail) {
        $fail();

        Artisan::call('spyglass:health', ['--json' => true]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($report['advisories'])->toBe('could not be read: see the advisories check')
            ->and(collect($report['checks'])->firstWhere('key', 'advisories')['status'])->toBe('warning');
    })->with($failures);

    it('keeps the health status and shows the advisories as unreadable', function (Closure $fail) {
        $fail();

        Artisan::call('spyglass:status', ['--json' => true]);
        $health = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['modules']['health'];

        expect($health['summary'])->toEndWith('failing checks')
            ->and(collect($health['items'])->firstWhere('key', 'advisories')['status'])->toBe('warning')
            ->and($health['advisories'])->toBe('could not be read: see the advisories check');
    })->with($failures);
});

/**
 * Refresh them from Packagist, then run the monitor.
 *
 * @param  array<string, list<array<string, mixed>>>  $advisories  by package
 */
function trackAdvisories(array $advisories): void
{
    test()->packagist = fn () => Http::response(['advisories' => $advisories]);
    test()->artisan('spyglass:advisories')->assertSuccessful();
    monitor();
}

/**
 * @param  array<string, string>  $versions  by package
 */
function installVersions(array $versions): void
{
    $data = InstalledVersions::getRawData();

    foreach ($versions as $name => $version) {
        $data['versions'][$name] = ['pretty_version' => $version, 'version' => $version.'.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__, 'aliases' => [], 'dev_requirement' => false];
    }

    InstalledVersions::reload($data);
}

/**
 * An alert of another condition, open from the second run of the monitor.
 */
function failPaymentsCheck(): void
{
    config()->set(moduleKey('health').'.alerts.error', true);
    config()->set(moduleKey('health').'.connections', []);
    config()->set(moduleKey('health').'.cache_stores', []);
    config()->set('spyglass.modules.'.CheckedModule::class, ['enabled' => true]);
    CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::error())];
}

function digest(): DigestNotification
{
    Notification::fake();
    test()->artisan('spyglass:digest')->assertSuccessful();

    return sentDigest();
}

describe('digest', function () {
    beforeEach(function () {
        Date::setTestNow('2026-03-01 12:00:00');
        Notification::fake();
        config()->set('app.name', 'Shop');
        config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
        config()->set(moduleKey('health').'.alerts.error', false);
    });

    it('lists the advisories of a package in one open row, with their number, the installed version and the highest severity', function () {
        trackAdvisories(['acme/shop' => [
            packagistAdvisory('PKSA-aaaa', '<=4.0.5', ['severity' => 'low']),
            packagistAdvisory('PKSA-bbbb', '<=4.0.5', ['severity' => 'critical']),
            packagistAdvisory('PKSA-cccc', '<=4.0.5', ['severity' => 'medium']),
        ]]);

        $digest = digest();

        expect($digest->open)->toBe([['title' => 'acme/shop 2.1.0: 3 security advisories', 'note' => 'critical · 3 new', 'path' => 'health']])
            ->and($digest->subject())->toBe('[Shop] Spyglass daily digest: 1 open, 0 resolved');
    });

    it('lists the packages after the other alerts, by severity and then by name', function () {
        failPaymentsCheck();
        $severities = ['acme/a' => 'low', 'acme/b' => 'unheard', 'acme/c' => 'critical', 'acme/d' => null, 'acme/e' => 'medium', 'acme/f' => 'high', 'acme/g' => 'critical'];
        installVersions(array_fill_keys(array_keys($severities), '2.1.0'));

        trackAdvisories(array_map(fn (?string $severity) => [packagistAdvisory('PKSA-aaaa', '<=4.0.5', ['severity' => $severity])], $severities));
        $this->travel(1)->minutes();
        monitor();

        expect(array_map(fn (array $row) => $row['title'].' | '.$row['note'], digest()->open))->toBe([
            'Health check in error: Payments | since Mar 1, 12:00 UTC',
            'acme/c 2.1.0: 1 security advisory | critical · 1 new',
            'acme/g 2.1.0: 1 security advisory | critical · 1 new',
            'acme/f 2.1.0: 1 security advisory | high · 1 new',
            'acme/e 2.1.0: 1 security advisory | medium · 1 new',
            'acme/a 2.1.0: 1 security advisory | low · 1 new',
            'acme/b 2.1.0: 1 security advisory | unknown severity · 1 new',
            'acme/d 2.1.0: 1 security advisory | unknown severity · 1 new',
        ]);
    });

    it('shows the first version that no advisory of the package affects', function (string $installed, array $affected, ?string $fixed) {
        installVersions(['acme/shop' => $installed]);

        trackAdvisories(['acme/shop' => array_map(fn (int $i) => packagistAdvisory("PKSA-{$i}", $affected[$i]), array_keys($affected))]);

        expect(digest()->open[0]['note'])->toBe(implode(' · ', array_filter(['high', $fixed === null ? null : "fixed in {$fixed}", count($affected).' new'])));
    })->with([
        'ranges split by minor version' => ['7.1.3', ['>=7.1.0,<7.2.0|>=7.2.0,<7.4.27'], '7.4.27'],
        'bound of one in a range of another' => ['2.1.0', ['>=2.0.0,<2.2.0', '>=2.0.0,<2.1.5|>=2.2.0,<2.3.0'], '2.3.0'],
        'later major version' => ['2.1.0', ['>=2.0.0,<3.0.1'], '3.0.1'],
        'no exclusive upper bound' => ['2.1.0', ['>=2.0.0,<2.2.0', '<=4.0.5'], null],
        'no exclusive upper bound further on' => ['2.1.0', ['>=2.0.0,<2.2.0', '>=2.0.0,<2.1.5|>=2.2.0'], null],
        'no exclusive upper bound, after a higher one' => ['2.1.0', ['>=2.0.0,<5.0.0', '<=4.0.5'], null],
        'no exclusive upper bound, before a higher one' => ['2.1.0', ['<=4.0.5', '>=2.0.0,<5.0.0'], null],
        'two exclusive upper bounds in a range' => ['2.1.0', ['>=2.0.0,<4.0.0,<3.0.0'], '3.0.0'],
        'stability flag on the bound' => ['2.1.0', ['>=2.0.0,<3.0.0@dev'], '3.0.0'],
    ]);

    it('shows the most recently refreshed installed version, and no fixed one, when they differ within a package', function () {
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb')]]);
        $this->travel(1)->hours();
        installVersions(['acme/shop' => '2.1.5']);

        // The unreadable one keeps what it stored, with the earlier version.
        Log::spy();
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa', 'not a constraint'), packagistAdvisory('PKSA-bbbb')]]);

        expect(digest()->open)->toBe([['title' => 'acme/shop 2.1.5: 2 security advisories', 'note' => 'high · 2 new', 'path' => 'health']]);
    });

    it('counts the advisories opened in the last 24 hours as new', function () {
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa')]]);
        $this->travel(2)->days();
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb')]]);

        expect(digest()->open[0]['note'])->toBe('high · fixed in 2.2.0 · 1 new');

        $this->travel(25)->hours();

        expect(digest()->open[0]['note'])->toBe('high · fixed in 2.2.0');
    });

    it('says how many advisories of a package are muted, counting them in the rest of the row', function () {
        trackAdvisories(['acme/shop' => [
            packagistAdvisory('PKSA-aaaa', '>=2.0.0,<2.3.0', ['severity' => 'critical']),
            packagistAdvisory('PKSA-bbbb', attributes: ['severity' => 'low']),
        ]]);
        $mute = fn (string $id) => app(Mutes::class)->mute('health.advisories', sha1($id.'acme/shop'), null, $id);

        $mute('PKSA-aaaa');

        expect(digest()->open)->toBe([['title' => 'acme/shop 2.1.0: 2 security advisories', 'note' => 'critical · fixed in 2.3.0 · 2 new · 1 muted', 'path' => 'health']]);

        $mute('PKSA-bbbb');

        expect(digest()->open[0]['note'])->toBe('critical · fixed in 2.3.0 · 2 new · muted');
    });

    it('lists the resolved advisories of a package in one row, with the longest failure, then forgets them', function () {
        $advisory = fn (string $id, string $severity) => packagistAdvisory($id, attributes: ['severity' => $severity]);
        trackAdvisories(['acme/shop' => [$advisory('PKSA-aaaa', 'high'), $advisory('PKSA-cccc', 'low')]]);
        $this->travel(12)->days();
        trackAdvisories(['acme/shop' => [$advisory('PKSA-aaaa', 'high'), $advisory('PKSA-bbbb', 'critical'), $advisory('PKSA-cccc', 'low')]]);
        trackAdvisories(['acme/shop' => [$advisory('PKSA-cccc', 'low')]]);
        monitorEveryMinute(6);

        $digest = digest();

        expect($digest->resolved)->toBe([['title' => 'acme/shop: 2 security advisories no longer apply', 'note' => 'critical · failed for up to ~12d', 'path' => 'health']])
            ->and(array_column($digest->open, 'title'))->toBe(['acme/shop 2.1.0: 1 security advisory'])
            ->and($digest->subject())->toBe('[Shop] Spyglass daily digest: 1 open, 1 resolved')
            ->and(digest()->resolved)->toBe([]);
    });

    it('counts an advisory once, whatever the times it recovered', function () {
        $fail = function (int $minutes) {
            trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa')]]);
            $this->travel($minutes)->minutes();
            trackAdvisories(['acme/shop' => []]);
            monitorEveryMinute(6);
        };

        $fail(3);

        expect(digest()->resolved)->toBe([['title' => 'acme/shop: 1 security advisory no longer applies', 'note' => 'high · failed for ~3m', 'path' => 'health']]);

        $fail(4);
        $fail(2);

        expect(digest()->resolved)->toBe([['title' => 'acme/shop: 1 security advisory no longer applies', 'note' => 'high · failed for up to ~4m', 'path' => 'health']]);
    });

    it('shows and sorts a resolved package by the highest severity of all its recoveries', function () {
        installVersions(['acme/other' => '2.1.0']);
        $fail = function (?string $severity) {
            trackAdvisories([
                'acme/shop' => [packagistAdvisory('PKSA-aaaa', attributes: ['severity' => $severity])],
                'acme/other' => [packagistAdvisory('PKSA-bbbb')],
            ]);
            trackAdvisories([]);
            monitorEveryMinute(6);
        };

        $fail('low');
        $fail('critical');
        $fail(null);

        expect(array_map(fn (array $row) => $row['title'].' | '.Str::before($row['note'], ' · '), digest()->resolved))->toBe([
            'acme/shop: 1 security advisory no longer applies | critical',
            'acme/other: 1 security advisory no longer applies | high',
        ]);
    });

    it('lists the alerts one by one, and reports why, when the rows of their packages cannot be built', function () {
        failPaymentsCheck();
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb')]]);
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa')]]);
        monitorEveryMinute(6);
        // As another version of Spyglass could have stored it.
        $row = DB::table('spyglass_alerts')->where('key', sha1('PKSA-aaaaacme/shop'))->first();
        $alert = json_decode($row->alert, true);
        unset($alert['group']['affected_versions']);
        DB::table('spyglass_alerts')->where('id', $row->id)->update(['alert' => json_encode($alert)]);

        $digest = digest();

        expect(array_column($digest->open, 'title'))->toBe(['Health check in error: Payments', 'Security advisory for acme/shop: Title of PKSA-aaaa'])
            ->and(array_column($digest->resolved, 'title'))->toBe(['Advisory no longer applies to acme/shop: Title of PKSA-bbbb'])
            ->and(DB::table('spyglass_alerts')->where('key', sha1('PKSA-bbbbacme/shop'))->exists())->toBeFalse()
            ->and(array_column($this->spyglassErrors, 'message'))->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not group the health.advisories alerts for the digest');

        $this->spyglassErrors = [];
    });

    it('keeps its own row for a recovery stored without its package', function () {
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb')]]);
        trackAdvisories(['acme/shop' => []]);
        monitorEveryMinute(6);
        $row = DB::table('spyglass_alerts')->where('key', sha1('PKSA-aaaaacme/shop'))->first();
        $alert = json_decode($row->alert, true);
        unset($alert['group'], $alert['recovered'][0]['group']);
        DB::table('spyglass_alerts')->where('id', $row->id)->update(['alert' => json_encode($alert)]);

        expect(array_column(digest()->resolved, 'title'))->toBe([
            'Advisory no longer applies to acme/shop: Title of PKSA-aaaa',
            'acme/shop: 1 security advisory no longer applies',
        ])->and(DB::table('spyglass_alerts')->count())->toBe(0);
    });

    it('mails the same rows, notes and order in the HTML and the text version', function () {
        installVersions(['acme/other' => '2.1.0']);
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa')], 'acme/other' => [packagistAdvisory('PKSA-bbbb', attributes: ['severity' => 'low'])]]);
        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-cccc')], 'acme/other' => [packagistAdvisory('PKSA-bbbb', attributes: ['severity' => 'low'])]]);
        monitorEveryMinute(6);

        $mail = digest()->toMail(new AnonymousNotifiable);
        $rows = [
            'acme/shop 2.1.0: 1 security advisory', 'high · fixed in 2.2.0 · 1 new',
            'acme/other 2.1.0: 1 security advisory', 'low · fixed in 2.2.0 · 1 new',
            'acme/shop: 1 security advisory no longer applies', 'high · failed for ',
        ];
        $inOrder = '/'.implode('.*', array_map(fn (string $text) => preg_quote($text, '/'), $rows)).'/s';

        expect((string) $mail->render())->toMatch($inOrder)->toContain('2 open, 1 resolved', 'Open alerts (2)', 'Resolved since the last digest (1)')
            ->and(view($mail->view[1], $mail->viewData)->render())->toMatch($inOrder)->toContain('2 open, 1 resolved');
    });

    it('still sends one notification per advisory once their severity is immediate', function () {
        config()->set(moduleKey('health').'.alerts.advisories', ['severity' => 'immediate']);

        trackAdvisories(['acme/shop' => [packagistAdvisory('PKSA-aaaa'), packagistAdvisory('PKSA-bbbb')]]);

        Notification::assertSentOnDemandTimes(AlertNotification::class, 2);
    });
});
