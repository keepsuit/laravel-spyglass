<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Tests\Fixtures\HooksModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithHooksModule;

uses(WithHooksModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
});

it('serves the routes of a module under its name, CSRF on unsafe methods only', function () {
    $csrf = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken';
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn (Route $route) => str_starts_with((string) $route->getName(), 'spyglass.api.'));

    foreach ($routes as $route) {
        expect(in_array($csrf, $route->gatherMiddleware(), true))->toBe($route->methods() !== ['GET', 'HEAD'], (string) $route->getName());
    }

    expect($routes->map(fn (Route $route) => $route->getName())->all())->toContain('spyglass.api.hooks.ping', 'spyglass.api.health');

    $this->enableModule($this->app, HealthModule::class);

    $this->getJson('/spyglass/api/hooks')->assertOk()->assertJson(['title' => 'Hooks']);
    $this->getJson('/spyglass/api/health')->assertOk();
});

it('names only the root route of a module after the module, leaving its other unnamed routes without a name', function () {
    $names = collect(app('router')->getRoutes()->getRoutes())->map(fn (Route $route) => $route->getName())->filter();

    expect(route('spyglass.api.hooks', absolute: false))->toBe('/spyglass/api/hooks')
        ->and($names->duplicates()->all())->toBe([])
        ->and($names->all())->not->toContain('spyglass.api.hooks.')
        ->and(app('router')->getRoutes()->match(request()->create('/spyglass/api/hooks/details'))->getName())->toBeNull();

    $this->getJson('/spyglass/api/hooks/details')->assertOk()->assertJson(['title' => 'Hook details']);
});

it('boots with a disabled module whose class is not installed', function () {
    $app = $this->bootApplication(['spyglass.modules' => ['Vendor\\Dev\\DebugModule' => ['enabled' => false]]]);

    expect($app['router']->has('spyglass.api.hooks'))->toBeTrue();
});

it('answers 404 on the routes of a disabled module', function () {
    config(['spyglass.modules.'.HooksModule::class.'.enabled' => false]);

    $this->getJson('/spyglass/api/hooks')->assertNotFound();
    $this->postJson('/spyglass/api/hooks/ping')->assertNotFound();
});

it('adds the metrics and the group of each enabled module to the overview', function () {
    $widgets = $this->getJson('/spyglass/api/overview')->assertOk()->json('widgets');

    expect(array_column($widgets, 'key'))->toBe(['hooks_count', 'hooks']);

    config(['spyglass.modules.'.HooksModule::class.'.enabled' => false]);

    expect($this->getJson('/spyglass/api/overview')->json('widgets'))->toBe([]);
});

it('keys the status of each enabled module by its name, leaving out those without one', function () {
    $status = $this->getJson('/spyglass/api/overview?format=agent')->assertOk()->json('modules');

    expect($status)->toBe(['hooks' => ['summary' => '3 hooks', 'count' => 3, 'has_more' => false, 'items' => []]]);
});
