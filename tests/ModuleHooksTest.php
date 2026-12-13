<?php

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTracesModule;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Tests\Fixtures\HooksModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithHooksModule;

uses(WithHooksModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
});

/**
 * The status of a request to an application booted with this `spyglass.middleware` and every module enabled.
 */
function hooksStatus(Application $app, string $method, string $uri): int
{
    $app[Spyglass::class]->auth(fn () => true);
    // Request code reads the global container.
    $previous = Container::getInstance();
    Container::setInstance($app);
    Facade::setFacadeApplication($app);
    Facade::clearResolvedInstances();

    try {
        return $app[Kernel::class]->handle(Request::create($uri, $method))->getStatusCode();
    } finally {
        Container::setInstance($previous);
        Facade::setFacadeApplication($previous);
        Facade::clearResolvedInstances();
    }
}

/**
 * @param  list<string>  $middleware
 */
function hooksApplication(array $middleware): Application
{
    return test()->bootApplication([
        'spyglass.middleware' => $middleware,
        'spyglass.modules' => (require __DIR__.'/../config/spyglass.php')['modules'],
        // Off by default: a disabled module answers 404 before the CSRF check.
        'spyglass.modules.'.RequestTracesModule::class.'.enabled' => true,
    ]);
}

it('serves the reads of a module without a session', function () {
    $app = hooksApplication([]);

    foreach ([['GET', 'hooks'], ['GET', 'hooks/both'], ['HEAD', 'hooks/both'], ['OPTIONS', 'hooks/anything'], ['GET', 'health']] as [$method, $path]) {
        expect(hooksStatus($app, $method, "/spyglass/api/{$path}"))->toBe(200, "{$method} {$path}");
    }
});

it('checks the CSRF token of every write before the route middleware, whatever the configured middleware', function () {
    $app = hooksApplication([StartSession::class]);
    // CSRF is not verified while running unit tests.
    $app['env'] = 'local';

    $writes = collect($app['router']->getRoutes()->getRoutes())
        ->filter(fn (Route $route) => str_starts_with($route->uri(), 'spyglass/api/') && in_array('POST', $route->methods(), true));

    expect($writes->map(fn (Route $route) => $route->uri())->all())->toContain('spyglass/api/hooks', 'spyglass/api/hooks/memoized', 'spyglass/api/exceptions/{fingerprint}/resolve', 'spyglass/api/queue/failed-jobs/{uuid}/retry');

    foreach ($writes as $route) {
        expect(hooksStatus($app, 'POST', '/'.preg_replace('/\{\w+\}/', 'x', $route->uri())))->toBe(419, $route->uri());
    }

    // A rejected token does not spend the quota of the route.
    expect(hooksStatus($app, 'POST', '/spyglass/api/hooks/limited'))->toBe(419);
});

it('checks the CSRF token after a session started by the route itself', function () {
    $app = hooksApplication([]);
    $app['env'] = 'local';

    expect(hooksStatus($app, 'POST', '/spyglass/api/hooks/session'))->toBe(419);
});

it('checks the CSRF token before the route throttle when the configured middleware has a priority', function () {
    $app = hooksApplication([StartSession::class, SubstituteBindings::class]);
    $app['env'] = 'local';

    expect(hooksStatus($app, 'POST', '/spyglass/api/hooks/limited'))->toBe(419)
        ->and(hooksStatus($app, 'POST', '/spyglass/api/hooks/limited'))->toBe(419);
});

it('checks the CSRF token before the route throttle when the application priority has no session', function () {
    $app = hooksApplication([StartSession::class]);
    $app['env'] = 'local';
    // Before Spyglass adds its own, as the application's `withMiddleware()` does.
    $app->resolving(Kernel::class, fn (HttpKernel $kernel) => $kernel->setMiddlewarePriority([ThrottleRequests::class]));

    expect(hooksStatus($app, 'POST', '/spyglass/api/hooks/limited'))->toBe(419)
        ->and(hooksStatus($app, 'POST', '/spyglass/api/hooks/limited'))->toBe(419);
});

it('checks the CSRF token after the session when the application priority puts the session last', function () {
    $app = hooksApplication([StartSession::class]);
    $app['env'] = 'local';
    $app->resolving(Kernel::class, fn (HttpKernel $kernel) => $kernel->setMiddlewarePriority([SubstituteBindings::class, StartSession::class]));

    expect(hooksStatus($app, 'POST', '/spyglass/api/hooks/ping'))->toBe(419);
});

it('names after the module only the first GET route at its root, leaving the other unnamed routes without a name', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes());
    $names = $routes->map(fn (Route $route) => $route->getName())->filter();
    $named = fn (string $uri) => $routes->filter(fn (Route $route) => $route->uri() === $uri)->mapWithKeys(fn (Route $route) => [implode('|', $route->methods()) => $route->getName()])->all();

    expect($names->duplicates()->all())->toBe([])
        ->and($names->all())->not->toContain('spyglass.api.hooks.')
        ->and($named('spyglass/api/hooks'))->toBe(['GET|HEAD' => 'spyglass.api.hooks', 'POST' => null])
        ->and($named('spyglass/api/hooks/nested'))->toBe(['GET|HEAD' => null])
        ->and($named('spyglass/api/hooks/details'))->toBe(['GET|HEAD' => null]);

    $this->getJson('/spyglass/api/hooks')->assertOk()->assertJson(['title' => 'Hooks']);
    $this->getJson('/spyglass/api/hooks/details')->assertOk()->assertJson(['title' => 'Hook details']);
});

it('serves the routes of a module from the route cache', function () {
    $router = app('router');
    $routes = $router->getRoutes();

    // What `route:cache` does with each route before writing them.
    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    $router->setCompiledRoutes($routes->compile());

    foreach (['hooks' => 'Hooks', 'hooks/details' => 'Hook details', 'hooks/nested' => 'Nested'] as $path => $title) {
        $this->getJson("/spyglass/api/{$path}")->assertOk()->assertJson(['title' => $title]);
    }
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
