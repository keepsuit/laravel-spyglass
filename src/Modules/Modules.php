<?php

namespace Keepsuit\Spyglass\Modules;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Http\Middleware\CheckCsrfToken;
use Keepsuit\Spyglass\Http\Middleware\EnsureModuleEnabled;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Status\Summary;
use Throwable;

/**
 * The installed modules and their hooks. Each hook runs module by module: one that throws, or cannot be built, is left
 * out and returned among the failures by module name, so the caller decides what a failure means to it.
 *
 * @internal
 */
class Modules
{
    /** @var array<class-string<Module>, Module> */
    protected array $instances = [];

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * @param  class-string<Module>  $class
     * @param  array<string, mixed>  $defaults
     *
     * @see Spyglass::module()
     */
    public static function register(string $class, array $defaults = []): void
    {
        $name = $class::name();

        // The name is a URL segment and the kind of the module's entries in a 16-character column, where `:` starts
        // a suffix. The reserved names are the heartbeats' kind, the routes outside the modules and the prefixes of
        // the health module's own check keys, which a module's `{name}:{key}` checks would collide with.
        if (! preg_match('/^[a-z][a-z0-9_-]{0,15}\z/', $name) || in_array($name, ['heartbeat', 'overview', 'modules', 'monitoring', 'alerts', 'database', 'cache', 'package'], true)) {
            throw new InvalidArgumentException("Spyglass module [{$class}] cannot be named [{$name}]: use up to 16 lowercase letters, digits, `-` and `_`, starting with a letter, other than heartbeat, overview, modules, monitoring, alerts, database, cache and package.");
        }

        // Before Spyglass registers, on a config that was not published: merging the package config keeps an
        // existing `modules` list whole, so the list starts from the package's.
        if (! config()->has('spyglass.modules')) {
            config()->set('spyglass.modules', static::packageModules());
        }

        foreach (static::installed() as $other) {
            if ($other !== $class && $other::name() === $name) {
                throw new InvalidArgumentException("Spyglass modules [{$other}] and [{$class}] share the name [{$name}].");
            }
        }

        $key = 'spyglass.modules.'.$class;
        config()->set($key, static::mergeOptions(['enabled' => true, ...$defaults], config($key, [])));

        // Not thrown: a deferred provider is loaded whenever its service is first needed, during any command.
        if (app()->bound(Spyglass::BOOTED)) {
            Log::warning("Spyglass module [{$class}] was registered after Spyglass booted, so it has no routes or listeners: register it from the register() method of a service provider that is not deferred.");
        }
    }

    /**
     * The configured and the package module classes that are installed, enabled or not.
     *
     * @return list<class-string<Module>>
     */
    public static function installed(): array
    {
        return array_values(array_filter(
            array_unique([...array_keys(config('spyglass.modules', [])), ...array_keys(static::packageModules())]),
            fn (int|string $class) => is_string($class) && is_subclass_of($class, Module::class),
        ));
    }

    /**
     * Enabled module classes keyed by name, in config order. Read at call time: cached routes and long-running
     * processes outlive config changes.
     *
     * @return array<string, class-string<Module>>
     */
    public function enabled(): array
    {
        $classes = [];

        foreach (config('spyglass.modules', []) as $class => $options) {
            if (! ($options['enabled'] ?? false)) {
                continue;
            }

            $name = $class::name();

            if (isset($classes[$name])) {
                throw new InvalidArgumentException("Spyglass modules [{$classes[$name]}] and [{$class}] share the name [{$name}].");
            }

            $classes[$name] = $class;
        }

        return $classes;
    }

    public function isEnabled(string $name): bool
    {
        return isset($this->enabled()[$name]);
    }

    /**
     * Register the listeners of the enabled modules. A module that fails is reported and the others still boot.
     */
    public function boot(): void
    {
        foreach ($this->each(fn (Module $module) => $module->boot())[1] as $name => $e) {
            $this->spyglass->report("Spyglass could not boot the {$name} module", $e);
        }
    }

    /**
     * Register the routes of every installed module, enabled or not, inside the `spyglass.api.` route group: routes
     * are registered once, and may be cached, while the middleware reads the config at request time. Not isolated: a
     * failing declaration fails on every request and in `route:cache`, so it is found before a deploy instead of
     * caching a module without routes.
     */
    public function routes(): void
    {
        foreach (static::installed() as $class) {
            $name = $class::name();
            $group = "spyglass.api.{$name}.";
            $root = trim(Route::getLastGroupPrefix(), '/')."/{$name}";

            Route::prefix($name)
                ->name("{$name}.")
                ->middleware([EnsureModuleEnabled::class.':'.$name, CheckCsrfToken::class])
                ->group(fn () => $this->instance($class)->routes());

            // A route without a name of its own takes the group's, trailing dot included: only the first
            // read at the module root keeps one, so no two routes share it.
            $named = false;

            foreach (Route::getRoutes()->getRoutes() as $route) {
                if ($route->getName() === $group) {
                    $action = $route->getAction();
                    unset($action['as']);
                    $isRoot = ! $named && $route->uri() === $root && in_array('GET', $route->methods(), true);
                    $route->setAction($isRoot ? ['as' => "spyglass.api.{$name}"] + $action : $action);
                    $named = $named || $isRoot;
                }
            }
        }

        // Names were indexed as each route was added, before the renames above.
        Route::getRoutes()->refreshNameLookups();
    }

    /**
     * The overview of each enabled module, by name.
     *
     * @return array{array<string, array{metrics?: list<array<string, mixed>>, group?: array<string, mixed>}>, array<string, Throwable>}
     */
    public function overview(): array
    {
        return $this->each(fn (Module $module) => $module->overview());
    }

    /**
     * The status summary of each enabled module that has one, by name.
     *
     * @return array{array<string, Summary>, array<string, Throwable>}
     */
    public function status(CarbonInterface $since): array
    {
        [$summaries, $failures] = $this->each(function (Module $module, string $name) use ($since) {
            $summary = $module->status($since);

            return $summary === null ? null : $this->expect($summary, Summary::class, 'status summaries', $name);
        });

        return [array_filter($summaries), $failures];
    }

    /**
     * The alert conditions turned on by the `alerts` option of their module, with its overrides, by `{module}.{name}`.
     *
     * @return array{array<string, Condition>, array<string, Throwable>}
     */
    public function conditions(): array
    {
        [$byModule, $failures] = $this->each(function (Module $module, string $name) {
            $options = $module::config('alerts');
            $conditions = [];

            if ($options === false) {
                return [];
            }

            foreach ($module->alerts() as $condition) {
                $id = "{$name}.{$condition->name}";

                if (array_key_exists($id, $conditions)) {
                    throw new InvalidArgumentException("Spyglass alert condition [{$id}] is declared twice.");
                }

                $option = is_array($options) ? ($options[$condition->name] ?? $condition->enabledByDefault) : $condition->enabledByDefault;

                if (is_array($option) ? ($option['enabled'] ?? true) : $option) {
                    $conditions[$id] = is_array($option) ? $condition->configured($option) : $condition;
                }
            }

            return $conditions;
        });

        return [array_merge(...array_values($byModule)), $failures];
    }

    /**
     * The metric families of the enabled modules, each passed to `$render` by its exposed name `spyglass_{name}`. A
     * family whose name is already exposed, by a module or in `$reserved`, is left out, and so is one `$render` throws
     * on, whose name stays free. Failures of a single family are keyed `{module} {exposed name}`.
     *
     * @template T
     *
     * @param  Closure(Family): T  $render
     * @param  array<string, string>  $reserved  owner by exposed name
     * @return array{array<string, T>, array<string, Throwable>}
     */
    public function families(Closure $render, array $reserved = []): array
    {
        [$byModule, $failures] = $this->each(fn (Module $module) => $module->metrics());
        $rendered = [];
        $exposed = $reserved;

        foreach ($byModule as $name => $list) {
            foreach ($list as $family) {
                // Reported as the module's until the family is known to be one.
                $key = $name;

                try {
                    $family = $this->expect($family, Family::class, 'metric families', $name);
                    $exposedName = 'spyglass_'.$family->name;
                    $key = "{$name} {$exposedName}";

                    if (isset($exposed[$exposedName])) {
                        throw new InvalidArgumentException("Spyglass metric family [{$exposedName}] of [{$name}] is already exposed by [{$exposed[$exposedName]}].");
                    }

                    $rendered[$exposedName] = $render($family);
                    $exposed[$exposedName] = $name;
                } catch (Throwable $e) {
                    $failures[$key] = $e;
                }
            }
        }

        return [$rendered, $failures];
    }

    /**
     * The health checks of the enabled modules, by `{module}:{key}`.
     *
     * @return array{array<string, Check>, array<string, Throwable>}
     */
    public function healthChecks(): array
    {
        [$byModule, $failures] = $this->each(function (Module $module, string $name) {
            $checks = [];

            foreach ($module->healthChecks() as $check) {
                $check = $this->expect($check, Check::class, 'health checks', $name);
                $key = "{$name}:{$check->key}";

                if (isset($checks[$key])) {
                    throw new InvalidArgumentException("Spyglass health check [{$key}] is declared twice.");
                }

                $checks[$key] = $check;
            }

            return $checks;
        });

        return [array_merge(...array_values($byModule)), $failures];
    }

    /**
     * Prune the enabled modules: rows past the `retention.{key}` days of their module, then the module's own cleanup.
     * Each outcome goes to `$outcome` as it is reached, so a module that fails keeps those before its failure.
     *
     * @param  Closure(string $table, string $outcome): void  $outcome
     * @return array<string, Throwable>
     */
    public function prune(Closure $outcome): array
    {
        return $this->each(function (Module $module) use ($outcome) {
            foreach ($module->prunable() as $table => $rule) {
                $days = $module::config("retention.{$rule['retention']}");

                if (is_numeric($days)) {
                    $outcome(isset($rule['kind']) ? $table.' ('.implode(', ', (array) $rule['kind']).')' : $table, $this->deleteOlder($table, $rule['column'], (int) $days, $rule['kind'] ?? null).' deleted');
                }
            }

            foreach ($module->prune() as $table => $result) {
                $outcome($table, is_int($result) ? "{$result} deleted" : $result);
            }
        })[1];
    }

    /**
     * Checked at runtime: a custom module's docblock does not stop it returning anything.
     *
     * @template TObject of object
     *
     * @param  class-string<TObject>  $class
     * @return TObject
     */
    protected function expect(mixed $value, string $class, string $what, string $module): object
    {
        return $value instanceof $class
            ? $value
            : throw new InvalidArgumentException("Spyglass {$what} of [{$module}] must be instances of {$class}.");
    }

    /**
     * @template T
     *
     * @param  Closure(Module, string): T  $hook
     * @return array{array<string, T>, array<string, Throwable>}
     */
    protected function each(Closure $hook): array
    {
        $results = [];
        $failures = [];

        foreach ($this->enabled() as $name => $class) {
            try {
                $results[$name] = $hook($this->instance($class), $name);
            } catch (Throwable $e) {
                $failures[$name] = $e;
            }
        }

        return [$results, $failures];
    }

    /**
     * One instance per process, so the listeners registered at boot and the other hooks share its state.
     *
     * @param  class-string<Module>  $class
     */
    protected function instance(string $class): Module
    {
        return $this->instances[$class] ??= app($class);
    }

    /**
     * @param  string|list<string>|null  $kind
     */
    protected function deleteOlder(string $table, string $column, int $days, string|array|null $kind): int
    {
        $query = $this->spyglass->connection()->table($table)
            ->when($kind !== null, fn ($query) => $query->whereIn('kind', (array) $kind))
            ->where($column, '<', now('UTC')->subDays($days))
            ->limit(1000);

        // Short batches keep locks and the transaction log small on large tables.
        $deleted = 0;

        do {
            $deleted += $batch = $query->delete();
        } while ($batch === 1000);

        return $deleted;
    }

    /**
     * @return array<class-string<Module>, array<string, mixed>>
     */
    protected static function packageModules(): array
    {
        return (require __DIR__.'/../../config/spyglass.php')['modules'];
    }

    /**
     * Options over defaults, key by key. A list or a scalar replaces the default whole.
     *
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $options
     * @return array<array-key, mixed>
     */
    protected static function mergeOptions(array $defaults, array $options): array
    {
        foreach ($options as $key => $value) {
            $default = $defaults[$key] ?? null;
            $defaults[$key] = is_array($value) && ! array_is_list($value) && is_array($default) && ! array_is_list($default)
                ? static::mergeOptions($default, $value)
                : $value;
        }

        return $defaults;
    }
}
