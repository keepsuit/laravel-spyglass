<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Gate;
use Keepsuit\Spyglass\Tests\Fixtures\HooksModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithHooksModule;

uses(WithHooksModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
});

it('serves the routes of a module under its name, behind CSRF', function () {
    $csrf = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken';
    $router = app('router');

    expect($router->has('spyglass.api.hooks'))->toBeTrue()
        ->and($router->getRoutes()->getByName('spyglass.api.hooks.ping')->gatherMiddleware())->toContain($csrf);

    $this->getJson('/spyglass/api/hooks')->assertOk()->assertJson(['title' => 'Hooks']);
    $this->postJson('/spyglass/api/hooks/ping')->assertOk()->assertJson(['pong' => true]);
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
