<?php

use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Sources;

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

/**
 * A Packagist advisory of `acme/shop`, as the API returns it.
 *
 * @return array<string, mixed>
 */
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
 * Install 600 more packages, `zzz/p001` to `zzz/p600`, sorted after every other.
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
        ->and($events(['enabled' => true, 'advisories' => ['enabled' => true]])[0]->expression)->toBe('0 0 * * *')
        ->and($events(['enabled' => true, 'advisories' => ['enabled' => false]]))->toBeEmpty()
        ->and($events(['enabled' => true]))->toBeEmpty()
        ->and($events(['enabled' => false, 'advisories' => ['enabled' => true]]))->toBeEmpty();
});

/**
 * @return array<string, mixed>|null
 */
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

        $this->artisan('spyglass:health')->expectsOutputToContain('# Health')->expectsOutputToContain('PKSA-aaaa')->assertSuccessful();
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
