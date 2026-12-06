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
