<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Composer\InstalledVersions;
use Generator;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\SafeMessage;
use Keepsuit\Spyglass\Support\Text;
use PDO;
use Throwable;
use UnexpectedValueException;

/**
 * Run on demand: nothing is stored or cached.
 *
 * @internal
 *
 * @phpstan-type Status 'ok'|'warning'|'error'|'info'
 * @phpstan-type CheckResult array{key: string, label: string, status: Status, value: mixed, message: ?string, unit: ?string}
 */
class HealthQueries
{
    /** Connect timeout, in seconds, of the services the checks connect to. */
    protected const int TIMEOUT = 2;

    /** Seconds after which the remaining checks are skipped, so several unreachable services still give an answer. */
    protected const int BUDGET = 8;

    protected const string CONNECTION = 'spyglass-health';

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Database and cache values are latencies in milliseconds.
     *
     * @return list<CheckResult>
     */
    public function checks(): array
    {
        return $this->spyglass->ignore(function () {
            $checks = $this->info();
            $deadline = hrtime(true) + static::BUDGET * 1_000_000_000;
            $databaseFailed = false;
            $storageAnswers = false;
            $storageAvailable = $this->spyglass->storageAvailable();
            $keys = array_fill_keys(array_column($checks, 'key'), true);

            // Connect and read timeouts of phpredis and mysqlnd connections opened from here on.
            $ini = [];
            foreach (['default_socket_timeout', 'mysqlnd.net_read_timeout'] as $option) {
                $ini[$option] = ini_set($option, (string) static::TIMEOUT);
            }

            try {
                foreach ($this->checksToRun($storageAnswers, $databaseFailed, $deadline) as $key => [$check, $usesDatabase]) {
                    // A module named like a built-in prefix could repeat a key, which the metrics endpoint rejects.
                    if (isset($keys[$key])) {
                        continue;
                    }

                    $keys[$key] = true;
                    $check = match (true) {
                        hrtime(true) > $deadline => $this->check($key, $check->label, 'warning', message: 'Skipped: time budget exhausted.'),
                        // It would reach the database through a connection without the timeouts above.
                        $usesDatabase && $databaseFailed => $this->check($key, $check->label, 'warning', message: 'Skipped: a database check failed.'),
                        default => $this->run($key, $check),
                    };

                    if (str_starts_with($key, 'database:')) {
                        $databaseFailed = $databaseFailed || $check['status'] === 'error';
                        $storageAnswers = $storageAnswers || ($check['status'] === 'ok' && $this->isStorage(substr($key, 9)));
                    }

                    $storageAnswers = $storageAnswers && ! $databaseFailed && hrtime(true) <= $deadline;
                    $checks[] = $check;
                }
            } finally {
                $this->spyglass->setStorageAvailable($storageAvailable);

                foreach (array_filter($ini, fn ($value) => $value !== false) as $option => $value) {
                    ini_set($option, $value);
                }
            }

            return $checks;
        });
    }

    /**
     * @return list<CheckResult>
     */
    protected function info(): array
    {
        $debug = (bool) config('app.debug');
        $exposed = $debug && app()->isProduction();

        $checks = [
            $this->check('environment', 'Environment', 'info', app()->environment()),
            $this->check('debug', 'Debug mode', $exposed ? 'error' : ($debug ? 'info' : 'ok'), $debug, $exposed ? 'APP_DEBUG is enabled in production.' : null),
            $this->check('php', 'PHP', 'info', PHP_VERSION),
            $this->check('laravel', 'Laravel', 'info', app()->version()),
        ];

        if (filled($version = HealthModule::config('app_version'))) {
            $checks[] = $this->check('version', 'Application version', 'info', (string) $version);
        }

        // Two labels can name the same package: one check per package.
        foreach (array_unique((array) (HealthModule::config('packages') ?? [])) as $label => $package) {
            if (InstalledVersions::isInstalled($package)) {
                $version = (string) InstalledVersions::getPrettyVersion($package);
                $reference = InstalledVersions::getReference($package);

                // A branch name says nothing of the code deployed: its commit does.
                if (str_starts_with($version, 'dev-') && $reference !== null && $reference !== '') {
                    $version .= ' ('.substr($reference, 0, 7).')';
                }

                $checks[] = $this->check("package:{$package}", (string) $label, 'info', $version);
            }
        }

        return $checks;
    }

    /**
     * Each check with whether it uses an application database connection. The modules get their checks once
     * `$storageAnswers` is final, so they can read the Spyglass tables only when the storage answered.
     * `$databaseFailed` is read by reference as the generator resumes, after the database checks ran.
     *
     * @return Generator<string, array{Check, bool}>
     */
    protected function checksToRun(bool &$storageAnswers, bool &$databaseFailed, int $deadline): Generator
    {
        $storageChecked = false;

        foreach ($this->connections() as $name) {
            $storageChecked = $storageChecked || $this->isStorage($name);

            yield "database:{$name}" => [new Check("database:{$name}", "Database {$name}", fn () => $this->database($name), 'ms'), false];
        }

        foreach ($this->cacheStores() as $name) {
            yield "cache:{$name}" => [new Check("cache:{$name}", "Cache {$name}", fn () => $this->cache($name), 'ms'), config("cache.stores.{$name}.driver") === 'database'];
        }

        // The modules read the Spyglass tables even when the checks leave its connection out: connect to it, unlisted.
        if (! $storageChecked && ! $databaseFailed && hrtime(true) <= $deadline) {
            try {
                $this->database($this->spyglass->connectionName());
                $storageAnswers = hrtime(true) <= $deadline;
            } catch (Throwable) {
                $storageAnswers = false;
            }
        }

        // The storage connection has no read timeout, and no time budget: it must have just answered.
        $this->spyglass->setStorageAvailable($storageAnswers);

        if (Advisories::enabled()) {
            yield 'advisories' => [new Check('advisories', 'Security advisories', fn () => app(Advisories::class)->check()), false];
        }

        [$checks, $failures] = app(Modules::class)->healthChecks();

        foreach ($checks as $key => $check) {
            yield $key => [$check, false];
        }

        foreach ($failures as $name => $e) {
            yield $name => [new Check($name, Str::headline($name), fn () => throw $e), false];
        }
    }

    /**
     * @return list<string>
     */
    protected function connections(): array
    {
        $names = HealthModule::config('connections')
            ?? [config('database.default'), $this->spyglass->connectionName()];

        // The storage connection is a copy of an application connection: the same server is checked once.
        $unique = [];

        foreach ($names as $name) {
            $unique[$this->server($name)] ??= $name;
        }

        return array_values($unique);
    }

    protected function isStorage(string $connection): bool
    {
        return $this->server($connection) === $this->server($this->spyglass->connectionName());
    }

    protected function server(string $connection): string
    {
        $config = config("database.connections.{$connection}");
        $config = is_string($config) ? ['url' => $config] : $config;

        if (is_array($config)) {
            // The storage connection adds a connect timeout to its copy.
            $config['options'] = array_diff_key($config['options'] ?? [], [PDO::ATTR_TIMEOUT => true]);
        }

        return (string) json_encode($config ?? $connection);
    }

    /**
     * @return list<string>
     */
    protected function cacheStores(): array
    {
        $names = HealthModule::config('cache_stores')
            ?? [config('cache.default'), $this->spyglass->cacheStore()];

        return array_values(array_unique($names));
    }

    protected function database(string $name): Result
    {
        $config = config("database.connections.{$name}") ?? throw new InvalidArgumentException("Database connection [{$name}] is not configured.");
        // `connectUsing()` does not read the `url` of a connection, unlike `DB::connection()`.
        $config = (new ConfigurationUrlParser)->parseConfiguration($config);

        try {
            $start = hrtime(true);
            // A connection of its own gets the connect timeout, which pdo_pgsql needs: it ignores the socket timeout.
            // ponytail: Laravel retries a connect that fails as a lost connection, so MySQL can take twice the timeout.
            DB::connectUsing(static::CONNECTION, array_replace($config, [
                'options' => array_replace($config['options'] ?? [], [PDO::ATTR_TIMEOUT => static::TIMEOUT]),
            ]));
            DB::connection(static::CONNECTION)->getPdo()->query('select 1');

            return Result::ok($this->elapsed($start));
        } finally {
            DB::purge(static::CONNECTION);
        }
    }

    protected function cache(string $name): Result
    {
        if (config("cache.stores.{$name}.driver") === 'null') {
            return Result::info(message: 'The null driver stores nothing.');
        }

        $cache = Cache::store($name);
        $key = 'spyglass:health:'.Str::random(16);

        $start = hrtime(true);
        // ponytail: Laravel retries a Redis write that loses the connection, so Redis can take twice the timeout.
        $cache->put($key, $key, 10);
        $read = $cache->get($key);
        $elapsed = $this->elapsed($start);
        $cache->forget($key);

        return $read === $key ? Result::ok($elapsed) : Result::error($elapsed, 'The value written could not be read back.');
    }

    /**
     * @return CheckResult
     */
    protected function run(string $key, Check $check): array
    {
        try {
            $result = $this->result(($check->check)());

            return $this->check($key, $check->label, $result->status, $result->value, $result->message, $check->unit);
        } catch (Throwable $e) {
            return $this->check($key, $check->label, 'error', message: Text::clip($e::class.': '.SafeMessage::of($e), 1024));
        }
    }

    /**
     * A module's closure is checked whatever its declared type: the `[status, value, message]` array of 0.4 must not read
     * as healthy.
     */
    protected function result(mixed $result): Result
    {
        return $result instanceof Result ? $result : throw new UnexpectedValueException('A health check must return a '.Result::class.'.');
    }

    /**
     * @param  Status  $status
     * @return CheckResult
     */
    protected function check(string $key, string $label, string $status, mixed $value = null, ?string $message = null, ?string $unit = null): array
    {
        return compact('key', 'label', 'status', 'value', 'message', 'unit');
    }

    protected function elapsed(int $start): float
    {
        return round((hrtime(true) - $start) / 1_000_000, 1);
    }
}
