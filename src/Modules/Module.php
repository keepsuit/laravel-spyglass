<?php

namespace Keepsuit\Spyglass\Modules;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Status\Summary;

/**
 * One area of the dashboard. Extend it to add a custom module.
 *
 * @experimental
 */
abstract class Module
{
    /**
     * Key of the module in URLs, in the API and as the kind of its entries: renaming the class must not change it.
     * Plural, at most 16 characters.
     */
    abstract public static function name(): string;

    /**
     * Display text of the module, the headline of its name by default.
     */
    public static function label(): string
    {
        return Str::headline(static::name());
    }

    /**
     * An option from the module's entry in `spyglass.modules`.
     */
    public static function config(string $key, mixed $default = null): mixed
    {
        return config('spyglass.modules.'.static::class.'.'.$key, $default);
    }

    /**
     * Register event listeners. Called only when the module is enabled.
     */
    public function boot(): void {}

    /**
     * Register the API routes of the module with the `Route` facade, relative to `api/{name}` and named under
     * `spyglass.api.{name}.`. Called whether or not the module is enabled: its routes answer 404 while it is disabled.
     * Requests with unsafe methods check the CSRF token, unless the route is registered `withoutMiddleware()` the
     * framework's CSRF middleware.
     */
    public function routes(): void {}

    /**
     * What needs attention, on the overview: `metrics` join the metric row, `group` the cards.
     *
     * @return array{metrics?: list<array<string, mixed>>, group?: array<string, mixed>}
     */
    public function overview(): array
    {
        return [];
    }

    /**
     * What needs attention since `$since`, for `spyglass:status`. Null to stay out of it.
     */
    public function status(CarbonInterface $since): ?Summary
    {
        return null;
    }

    /**
     * Alert conditions evaluated by `spyglass:monitor`, each turned on or off by the `alerts.{name}` option of the
     * module.
     *
     * @return list<Condition>
     */
    public function alerts(): array
    {
        return [];
    }

    /**
     * Read on every scrape: keep them cheap, as a fatal error such as a timeout cannot be caught. Start the names with
     * the module's: one already exposed is left out. Label values come from a small bounded set, never ids, URLs or
     * user input.
     *
     * @return list<Family>
     */
    public function metrics(): array
    {
        return [];
    }

    /**
     * Keyed `{name}:{key}`. Called on every run of the checks, after the database and cache ones.
     *
     * @return list<Check>
     */
    public function healthChecks(): array
    {
        return [];
    }

    /**
     * Tables pruned by `spyglass:prune`: rows whose `column`, in UTC, is older than `retention.{key}` days are deleted,
     * only those of `kind` in a shared table.
     *
     * @return array<string, array{column: string, retention: string, kind?: string|list<string>}>
     */
    public function prunable(): array
    {
        return [];
    }

    /**
     * Cleanup that retention cannot express, run by `spyglass:prune`.
     *
     * @return array<string, int|string> outcome by table: a count of deleted rows, or its own text
     */
    public function prune(): array
    {
        return [];
    }
}
