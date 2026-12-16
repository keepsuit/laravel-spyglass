<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Tests\Fixtures\DeferredModuleServiceProvider;
use Keepsuit\Spyglass\Tests\Fixtures\NamedModule;
use Keepsuit\Spyglass\Tests\Fixtures\NotesModule;
use Keepsuit\Spyglass\Tests\Fixtures\NotesServiceProvider;
use Keepsuit\Spyglass\Tests\Fixtures\TestModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithNotesModule;

uses(WithNotesModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
});

afterEach(function () {
    NamedModule::$name = null;
});

it('enables a registered module with its defaults, after the modules already in the config', function () {
    expect(config('spyglass.modules'))->toBe([
        TestModule::class => ['enabled' => true, 'retention' => ['entries' => 7]],
        NotesModule::class => ['enabled' => true, 'retention' => ['entries' => 30], 'tags' => ['deploy', 'rollback']],
    ]);
});

it('lets the application config override the defaults of a registered module', function () {
    $app = $this->bootApplication(['spyglass.modules' => [
        NotesModule::class => ['retention' => ['entries' => 3]],
        TestModule::class => ['enabled' => true],
    ]]);

    expect($app['config']->get('spyglass.modules'))->toBe([
        NotesModule::class => ['enabled' => true, 'retention' => ['entries' => 3], 'tags' => ['deploy', 'rollback']],
        TestModule::class => ['enabled' => true],
    ]);

    $app = $this->bootApplication(['spyglass.modules' => [NotesModule::class => ['enabled' => false]]]);

    expect($app['config']->get('spyglass.modules.'.NotesModule::class))->toBe(['enabled' => false, 'retention' => ['entries' => 30], 'tags' => ['deploy', 'rollback']]);
});

it('merges the options of a registered module key by key, but takes a list from the application whole', function (array $options, array $expected) {
    $app = $this->bootApplication(['spyglass.modules' => [NotesModule::class => $options]]);

    expect($app['config']->get('spyglass.modules.'.NotesModule::class))->toBe($expected);
})->with([
    'a shorter list' => [['tags' => ['incident']], ['enabled' => true, 'retention' => ['entries' => 30], 'tags' => ['incident']]],
    'an empty list' => [['tags' => []], ['enabled' => true, 'retention' => ['entries' => 30], 'tags' => []]],
    'a new nested key' => [['retention' => ['archived' => 90]], ['enabled' => true, 'retention' => ['entries' => 30, 'archived' => 90], 'tags' => ['deploy', 'rollback']]],
    'a scalar over a list' => [['tags' => null], ['enabled' => true, 'retention' => ['entries' => 30], 'tags' => null]],
]);

it('has the defaults in the config for the providers booting before Spyglass', function () {
    expect(NotesServiceProvider::$retentionAtBoot)->toBe(30);
});

it('keeps the package modules of a config that was not published, registered before Spyglass', function () {
    $app = $this->bootApplication(['spyglass' => []]);

    expect(array_keys($app['config']->get('spyglass.modules')))->toBe([...array_keys((require __DIR__.'/../config/spyglass.php')['modules']), NotesModule::class])
        ->and($app['config']->get('spyglass.path'))->toBe('spyglass');
});

it('registers the same config again from a cached config', function () {
    $cached = config('spyglass.modules');

    expect($this->bootApplication(['spyglass.modules' => $cached])['config']->get('spyglass.modules'))->toBe($cached);
});

it('rejects a module whose name cannot be its kind or is taken', function (string $name) {
    NamedModule::$name = $name;

    $this->bootApplication([]);
})->with([
    'over 16 characters' => 'seventeen-chars-x',
    'with a trailing newline' => "sixteen-chars-xx\n",
    'with the kind suffix separator' => 'notes:events',
    'with a slash' => 'notes/events',
    'with a comma' => 'notes,events',
    'with capitals' => 'Notes',
    'outside ASCII' => 'téléchargements',
    'starting with a digit' => '2fa',
    'empty' => '',
    'reserved for the heartbeats' => 'heartbeat',
    'reserved for the overview' => 'overview',
    'reserved for the module list' => 'modules',
    'reserved for the monitoring endpoints' => 'monitoring',
    'reserved for the database health checks' => 'database',
    'reserved for the cache health checks' => 'cache',
    'reserved for the package health checks' => 'package',
    'taken by a registered module' => 'notes',
    'taken by a configured module' => 'test',
    'taken by a package module left out of the config' => 'health',
])->throws(InvalidArgumentException::class);

it('accepts a name of lowercase letters, digits, dashes and underscores, up to 16 characters', function (string $name) {
    NamedModule::$name = $name;

    expect($this->bootApplication([])['config']->get('spyglass.modules.'.NamedModule::class))->toBe(['enabled' => true]);
})->with(['sixteen-chars-xx', 'http_failures', 'audit2']);

it('warns about a module registered once Spyglass has booted, such as from a deferred provider, without breaking the application', function () {
    $this->app->register(DeferredModuleServiceProvider::class);

    expect(config('spyglass.modules.'.NamedModule::class))->toBe(['enabled' => true])
        ->and(array_map(fn ($event) => $event->level, $this->spyglassErrors))->toBe(['warning'])
        ->and($this->spyglassErrors[0]->message)->toContain(NamedModule::class, 'register()');

    $this->spyglassErrors = [];
});

function storeNote(string $message, string $recordedAt, string $kind = 'notes'): void
{
    DB::table('spyglass_entries')->insert(['kind' => $kind, 'fingerprint' => sha1($message), 'recorded_at' => $recordedAt, 'message' => $message]);
}

arch('the notes module uses the public API only')
    ->expect([NotesModule::class, NotesServiceProvider::class])
    ->toOnlyUse(['Carbon', 'Illuminate\Database', 'Illuminate\Foundation\Http\Middleware', 'Illuminate\Http\Request', 'Illuminate\Support', Module::class, Widget::class, Summary::class, Spyglass::class, NotesModule::class]);

it('records its entries through the buffer, from an action that checks the CSRF token', function () {
    // CSRF is not verified while running unit tests.
    $this->app['env'] = 'local';

    $this->postJson('/spyglass/api/notes', ['text' => 'Deployed'])->assertStatus(419);

    $this->withSession(['_token' => 'token'])
        ->postJson('/spyglass/api/notes', ['text' => 'Deployed'], ['X-CSRF-TOKEN' => 'token'])
        ->assertOk();

    expect(DB::table('spyglass_entries')->where('kind', 'notes')->pluck('message')->all())->toBe(['Deployed']);
});

it('exempts from the CSRF check a route without the framework CSRF middleware', function () {
    $this->app['env'] = 'local';

    $this->postJson('/spyglass/api/notes/inbox')->assertOk()->assertJson(['received' => true]);
});

it('serves its page under the api path of its name', function () {
    storeNote('Deployed', now('UTC')->toDateTimeString());

    $this->getJson('/spyglass/api/notes')->assertOk()->assertJson([
        'title' => 'Notes',
        'widgets' => [['key' => 'notes_count', 'value' => 1]],
    ]);

    expect(collect($this->getJson('/spyglass/api')->json('modules'))->pluck('key')->all())->toContain('notes');
});

it('appears in the overview and in spyglass:status', function () {
    storeNote('Deployed', now('UTC')->subHour()->toDateTimeString());
    storeNote('Rolled back', now('UTC')->subDays(2)->toDateTimeString());

    expect(collect($this->getJson('/spyglass/api/overview')->json('widgets'))->firstWhere('key', 'notes_count'))->toMatchArray(['value' => 2]);

    Artisan::call('spyglass:status', ['--json' => true]);

    expect(json_decode(Artisan::output(), true)['modules']['notes'])->toBe(['summary' => '1 notes', 'count' => 1, 'has_more' => false, 'items' => []]);
});

it('is pruned by spyglass:prune with its retention, leaving the entries of other kinds', function () {
    storeNote('Recent', now('UTC')->subDays(29)->toDateTimeString());
    storeNote('Old', now('UTC')->subDays(31)->toDateTimeString());
    storeNote('Old log', now('UTC')->subDays(31)->toDateTimeString(), kind: 'logs');

    $this->artisan('spyglass:prune')->expectsOutputToContain('spyglass_entries (notes)')->assertSuccessful();

    expect(DB::table('spyglass_entries')->orderBy('message')->pluck('message')->all())->toBe(['Old log', 'Recent']);
});

it('answers 404 on its routes once the application disables it', function () {
    config(['spyglass.modules.'.NotesModule::class.'.enabled' => false]);

    $this->getJson('/spyglass/api/notes')->assertNotFound();
    $this->postJson('/spyglass/api/notes', ['text' => 'Deployed'])->assertNotFound();
});

it('rejects a series line keyed like its x key, which would overwrite it', function () {
    Widget::series('hits', 'Hits', 'hour', [['key' => 'hour', 'label' => 'Hour']], []);
})->throws(InvalidArgumentException::class, 'Series [hits] has a line keyed [hour], its x key.');
