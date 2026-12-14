<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Tests\Fixtures\BrokenModule;
use Keepsuit\Spyglass\Tests\Fixtures\CheckedModule;
use Keepsuit\Spyglass\Tests\Fixtures\HooksModule;
use Keepsuit\Spyglass\Tests\Fixtures\TestModule;

beforeEach(function () {
    BrokenModule::$unbuildable = false;
    config()->set('spyglass.modules', [
        BrokenModule::class => ['enabled' => true],
        HooksModule::class => ['enabled' => true],
        TestModule::class => ['enabled' => true, 'retention' => ['entries' => 7]],
    ]);
});

afterEach(function () {
    BrokenModule::$unbuildable = false;
    BrokenModule::$disablesItself = false;
});

it('leaves out a module that fails a hook, or cannot be built, and returns its failure', function (bool $unbuildable, string $hook, array $arguments) {
    BrokenModule::$unbuildable = $unbuildable;

    $result = app(Modules::class)->{$hook}(...$arguments);
    $failures = $hook === 'prune' ? $result : $result[1];

    expect(array_keys($failures))->toBe(['broken'])
        ->and($failures['broken']->getMessage())->toStartWith($unbuildable ? 'Cannot build' : 'Broken');
})->with([
    'a hook' => false,
    'its constructor' => true,
])->with([
    'overview' => ['overview', []],
    'status' => ['status', [now()]],
    'conditions' => ['conditions', []],
    'families' => ['families', [fn ($family) => $family]],
    'health checks' => ['healthChecks', []],
    'prune' => ['prune', [fn () => null]],
]);

it('boots the other modules when one fails', function () {
    TestModule::$booted = false;

    app(Modules::class)->boot();

    expect(TestModule::$booted)->toBeTrue()
        ->and($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not boot the broken module: Broken boot');
    $this->spyglassErrors = [];
});

it('shows a module whose overview fails as unavailable', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);

    $widgets = $this->getJson('/spyglass/api/overview')->assertOk()->json('widgets');

    expect(array_column($widgets, 'key'))->toContain('hooks_count', 'hooks')
        ->and(collect($widgets)->firstWhere('key', 'broken_unavailable'))->toMatchArray(['type' => 'metric', 'label' => 'Broken module', 'value' => 'Unavailable', 'tone' => 'error'])
        ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the overview of the broken module');
    $this->spyglassErrors = [];
});

it('labels an unavailable module that disabled itself while its overview failed', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    BrokenModule::$disablesItself = true;

    $widgets = $this->getJson('/spyglass/api/overview')->assertOk()->json('widgets');

    expect(collect($widgets)->firstWhere('key', 'broken_unavailable'))->toMatchArray(['label' => 'Broken module']);
    $this->spyglassErrors = [];
});

it('labels a module in the menu by its label(), the headline of its name by default', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);

    $modules = $this->getJson('/spyglass/api')->assertOk()->json('modules');

    expect($modules)->toContain(['key' => 'broken', 'label' => 'Broken module'], ['key' => 'hooks', 'label' => 'Hooks']);
});

it('lists a module whose status fails as unreadable', function () {
    Artisan::call('spyglass:status', ['--json' => true]);
    $modules = json_decode(Artisan::output(), true)['modules'];

    expect($modules['broken'])->toBe(['summary' => 'could not be read: RuntimeException: Broken status'])
        ->and($modules['hooks']['summary'])->toBe('3 hooks')
        ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the status of the broken module');
    $this->spyglassErrors = [];
});

it('builds each module once', function () {
    BrokenModule::$built = 0;

    app(Modules::class)->overview();
    app(Modules::class)->status(now());

    expect(BrokenModule::$built)->toBe(1);
});

it('fails a module whose health checks are not Check instances or repeat a key', function () {
    config()->set('spyglass.modules', [CheckedModule::class => ['enabled' => true]]);
    CheckedModule::$checks = fn () => ['payments' => ['Payments', fn () => ['ok', null]]];

    expect(app(Modules::class)->healthChecks()[1]['checked']->getMessage())->toBe('Spyglass health checks of [checked] must be instances of '.Check::class.'.');

    CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::ok()), new Check('payments', 'Again', fn () => Result::ok())];

    expect(app(Modules::class)->healthChecks()[1]['checked']->getMessage())->toBe('Spyglass health check [checked:payments] is declared twice.');
});
