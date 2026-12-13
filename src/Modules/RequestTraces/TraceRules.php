<?php

namespace Keepsuit\Spyglass\Modules\RequestTraces;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Facades\Spyglass;
use Throwable;

/**
 * Trace rules: stored in their table, the active ones mirrored in the cache until the next one expires, so a request
 * costs one cache read. Call it while Spyglass ignores: the cache and the queries must not be traced.
 *
 * @internal
 *
 * @phpstan-type Rule array{id: int, pattern: string, user_id: ?string, scope: ?string}
 */
final class TraceRules
{
    public const string TABLE = 'spyglass_trace_rules';

    private const string CACHE_KEY = 'spyglass:trace-rules';

    /**
     * The active rules whose pattern matches the route name, the path or the route URI. A pattern starting with `/`
     * is a path or a URI, any other a route name; `*` matches any part.
     *
     * @return list<Rule>
     */
    public function matching(Request $request, Route $route): array
    {
        $subjects = array_filter([$route->getName(), '/'.ltrim($request->path(), '/'), '/'.ltrim($route->uri(), '/')]);

        return array_values(array_filter($this->active(), fn (array $rule) => array_filter($subjects, fn (string $subject) => Str::is($rule['pattern'], $subject)) !== []));
    }

    /**
     * @return list<Rule>
     */
    public function active(): array
    {
        try {
            $rules = Spyglass::cache()->get(self::CACHE_KEY);
        } catch (Throwable $e) {
            Spyglass::report('Spyglass failed to read the trace rules from the cache', $e);

            return [];
        }

        if (is_array($rules)) {
            /** @var list<Rule> $rules */
            return $rules;
        }

        try {
            $rows = Spyglass::connection()->table(self::TABLE)
                ->where('expires_at', '>', Spyglass::stamp(Date::now()))
                ->whereColumn('traces_count', '<', 'max_traces')
                ->orderBy('id')
                ->limit(100)
                ->get(['id', 'pattern', 'user_id', 'scope', 'expires_at']);
        } catch (Throwable $e) {
            Spyglass::report('Spyglass failed to read the trace rules', $e);
            // A minute without rules, not a failing query on every request.
            $this->cache([], 60);

            return [];
        }

        $rules = array_values($rows->map(fn (object $row) => [
            'id' => (int) $row->id,
            'pattern' => (string) $row->pattern,
            'user_id' => $row->user_id === null ? null : (string) $row->user_id,
            'scope' => $row->scope === null ? null : (string) $row->scope,
        ])->all());

        $next = $rows->min('expires_at');
        $this->cache($rules, $next === null ? null : max(1, (int) ceil(Date::now()->diffInSeconds(Date::parse((string) $next, 'UTC')))));

        return $rules;
    }

    /**
     * @param  array{pattern: string, user_id: ?string, scope: ?string, expires_at: string, max_traces: int}  $rule
     */
    public function create(array $rule): int
    {
        $id = (int) Spyglass::connection()->table(self::TABLE)->insertGetId([...$rule, 'traces_count' => 0, 'created_at' => Spyglass::stamp(Date::now())]);
        $this->forget();

        return $id;
    }

    /**
     * @param  array{pattern: string, user_id: ?string, scope: ?string, expires_at?: string, max_traces?: int}  $values
     */
    public function update(int $id, array $values): bool
    {
        $query = Spyglass::connection()->table(self::TABLE)->where('id', $id);

        // Not the updated row count: MySQL leaves out the rows whose values did not change.
        if (! $query->exists()) {
            return false;
        }

        $query->update($values);
        $this->forget();

        return true;
    }

    public function delete(int $id): bool
    {
        $deleted = Spyglass::connection()->table(self::TABLE)->where('id', $id)->delete() > 0;
        $this->forget();

        return $deleted;
    }

    /**
     * Count a request trace kept for the rule, false once it expired or has kept its maximum.
     */
    public function take(int $id): bool
    {
        $taken = Spyglass::connection()->table(self::TABLE)
            ->where('id', $id)
            ->whereColumn('traces_count', '<', 'max_traces')
            ->where('expires_at', '>', Spyglass::stamp(Date::now()))
            ->increment('traces_count') > 0;

        if (! $taken) {
            $this->forget();
        }

        return $taken;
    }

    /**
     * Whether another request trace fits within this minute's limit, across processes through the cache.
     */
    public function admit(int $perMinute): bool
    {
        $key = 'spyglass:request-traces:'.intdiv(Date::now()->getTimestamp(), 60);
        $cache = Spyglass::cache();
        $cache->add($key, 0, 120);

        return (int) $cache->increment($key) <= $perMinute;
    }

    public function forget(): void
    {
        try {
            Spyglass::cache()->forget(self::CACHE_KEY);
        } catch (Throwable $e) {
            Spyglass::report('Spyglass failed to clear the trace rules from the cache', $e);
        }
    }

    /**
     * @param  list<Rule>  $rules
     */
    private function cache(array $rules, ?int $seconds): void
    {
        try {
            Spyglass::cache()->put(self::CACHE_KEY, $rules, $seconds);
        } catch (Throwable $e) {
            Spyglass::report('Spyglass failed to cache the trace rules', $e);
        }
    }
}
