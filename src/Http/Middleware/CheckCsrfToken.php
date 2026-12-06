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
 */
class CheckCsrfToken
{
    public function __construct(protected Container $container) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        // Laravel 13 renamed it.
        $csrf = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken';

        return $this->container->make($csrf)->handle($request, $next);
    }
}
