<?php

namespace Keepsuit\Spyglass\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The CSRF check of the `web` group, also when `spyglass.middleware` leaves it out. Reads pass through: the check
 * needs a session, which that configuration may not start.
 *
 * @internal
 */
class CheckCsrfToken
{
    public function __construct(protected Container $container) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Laravel 13 renamed it.
        $csrf = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken';

        // `withoutMiddleware()` removes the framework's check, and its subclasses, but not this one, which runs it.
        $excluded = array_filter($request->route()?->excludedMiddleware() ?? [], fn (mixed $middleware) => is_string($middleware) && is_a($csrf, $middleware, true));

        if ($request->isMethodSafe() || $excluded !== []) {
            return $next($request);
        }

        return $this->container->make($csrf)->handle($request, $next);
    }
}
