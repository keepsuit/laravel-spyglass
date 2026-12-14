<?php

namespace Keepsuit\Spyglass\Modules;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Status\Summary;

/**
 * One area of the dashboard with its own entries, configuration and retention. Extend it to add a custom module.
 *
 * @experimental
 */
abstract class Module
{
    /**
     * Key of the module in URLs, in the API and as the kind of its entries in the shared tables: renaming the class
     * must not change it. Plural, at most 16 characters.
     */
    abstract public static function name(): string;

    /**
     * Display text of the module in the menu and on the overview, the headline of its name by default.
     */
    public static function label(): string
    {
        return Str::headline(static::name());
    }

    /**
     * An option from this module's entry in `spyglass.modules`.
     */
    public static function config(string $key, mixed $default = null): mixed
    {
        return config('spyglass.modules.'.static::class.'.'.$key, $default);
    }

    /**
     * Register event listeners. Called at boot, only when the module is enabled.
     */
    public function boot(): void {}

    /**
     * Register the API routes of the module with the `Route` facade, relative to `api/{name}`. Called whether or not
     * the module is enabled: its routes answer 404 while it is disabled. Names go under `spyglass.api.{name}.`; the
     * first unnamed GET route at the module root is named `spyglass.api.{name}`, other unnamed routes stay unnamed.
     * Requests with unsafe methods check the CSRF token, unless the route is registered `withoutMiddleware()` the
     * framework's CSRF middleware.
     */
    public function routes(): void {}

    /**
     * What needs attention in the module, on the overview: its metrics join the metric row, its group the cards,
     * in the order of `spyglass.modules`.
     *
     * @return array{metrics?: list<array<string, mixed>>, group?: array<string, mixed>}
     */
    public function overview(): array
    {
        return [];
    }

    /**
     * What needs attention in the module since `$since`, for `spyglass:status`. Null to stay out of it.
     */
    public function status(CarbonInterface $since): ?Summary
    {
        return null;
    }

    /**
     * Alert conditions evaluated by `spyglass:monitor` while the module is enabled, each turned on or off by the
     * `alerts.{name}` option of the module.
     *
     * @return list<Condition>
     */
    public function alerts(): array
    {
        return [];
    }

    /**
     * Metric families of the metrics endpoint while the module is enabled, read on every scrape: keep them cheap, as a
     * fatal error such as a timeout cannot be caught. Each is exposed as `spyglass_{name}`: start the names with a name of
     * your own, ideally the module name. A name already exposed is left out. Label values come from a small bounded set,
     * never ids, URLs or user input, and two samples of a family cannot have the same labels.
     *
     * @return list<Family>
     */
    public function metrics(): array
    {
        return [];
    }

    /**
     * Health checks of the module, exposed as `{name}:{key}`. Called once per run of the checks, after the database and
     * cache checks; the checks run one by one within the time budget.
     *
     * @return list<Check>
     */
    public function healthChecks(): array
    {
        return [];
    }

    /**
     * Tables pruned by `spyglass:prune`: rows whose datetime column (stored in UTC) is older than
     * `retention.{key}` days of the module config are deleted, only those of `kind` (one or a list) in a shared table.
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
