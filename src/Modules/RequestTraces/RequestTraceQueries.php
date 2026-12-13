<?php

namespace Keepsuit\Spyglass\Modules\RequestTraces;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Spyglass;
use stdClass;

/**
 * Read side of the request traces module. Every query is bounded. Datetimes are UTC strings, as stored.
 *
 * @internal
 */
class RequestTraceQueries
{
    /** Characters of the body the list reads: its summary comes first. */
    protected const int HEAD = 2048;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Request traces, newest first, with the start of their body as `head`, read by `row()`. The timeline is never read.
     *
     * @return Paginator<int, object>
     */
    public function traces(?CarbonInterface $from = null, ?string $scope = null, int $perPage = 25, int $page = 1): Paginator
    {
        return $this->spyglass->connection()->table(RequestTracesModule::ENTRIES)
            ->select(['id', 'source_id as uuid', 'message as request', 'source as route', 'level as status', 'recorded_at', 'user_id', 'scope'])
            ->selectRaw('substr(body, 1, '.self::HEAD.') as head')
            ->where('kind', 'request-trace')
            ->when($from, fn (Builder $query, CarbonInterface $from) => $query->where('recorded_at', '>=', Spyglass::stamp($from)))
            ->when($scope !== null, fn (Builder $query) => $query->where('scope', $scope))
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->simplePaginate(max(1, min($perPage, 100)), page: $page);
    }

    /**
     * A request trace with its whole body decoded.
     *
     * @return array<string, mixed>|null
     */
    public function trace(string $uuid): ?array
    {
        $row = $this->spyglass->connection()->table(RequestTracesModule::ENTRIES)
            ->select(['id', 'source_id as uuid', 'message as request', 'source as route', 'route as route_name', 'level as status', 'recorded_at', 'user_id', 'scope', 'context', 'body'])
            ->where('source_type', 'request')
            ->where('source_id', $uuid)
            ->where('kind', 'request-trace')
            ->first();

        if ($row === null) {
            return null;
        }

        $body = json_decode((string) $row->body, true);

        return [...array_diff_key((array) $row, ['body' => true]), ...(is_array($body) ? $body : [])];
    }

    /**
     * The other entries recorded during the traced request: occurrences, log entries, failed calls.
     *
     * @return list<stdClass>
     */
    public function entries(string $uuid, int $limit = 100): array
    {
        return array_values($this->spyglass->connection()->table(RequestTracesModule::ENTRIES)
            ->select(['id', 'kind', 'signature', 'level', 'message', 'recorded_at'])
            ->where('source_type', 'request')
            ->where('source_id', $uuid)
            ->where('kind', '!=', 'request-trace')
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all());
    }

    /**
     * Those of `$uuids` that have a request trace.
     *
     * @param  list<string>  $uuids
     * @return list<string>
     */
    public function traced(array $uuids): array
    {
        return $uuids === [] ? [] : array_values($this->spyglass->connection()->table(RequestTracesModule::ENTRIES)
            ->where('source_type', 'request')
            ->whereIn('source_id', array_slice(array_values(array_unique($uuids)), 0, 100))
            ->where('kind', 'request-trace')
            ->pluck('source_id')
            ->map(fn ($uuid) => (string) $uuid)
            ->all());
    }

    /**
     * The trace rules, newest first, with their `status`: active, expired or full.
     *
     * @return list<array<string, mixed>>
     */
    public function rules(int $limit = 100, ?int $id = null): array
    {
        return array_values($this->spyglass->connection()->table(TraceRules::TABLE)
            ->when($id !== null, fn (Builder $query) => $query->where('id', $id))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (object $rule) => [
                ...(array) $rule,
                'status' => match (true) {
                    Date::parse((string) $rule->expires_at, 'UTC')->lte(Date::now()) => 'expired',
                    (int) $rule->traces_count >= (int) $rule->max_traces => 'full',
                    default => 'active',
                },
            ])
            ->all());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function rule(int $id): ?array
    {
        return $this->rules(1, $id)[0] ?? null;
    }

    /**
     * A request trace of `traces()` with the summary at the start of its body, read without decoding the rest:
     * `duration_ms`, `events`, `dropped`, `rule_id` and `rule`.
     *
     * @return array<string, mixed>
     */
    public static function row(object $trace): array
    {
        // Anchored, keys in the order `TraceRecorder` writes them: headers and body can hold the same keys.
        $found = preg_match('/^\{"duration_ms":(\d+),"events":(\d+),"dropped":(\d+),"rule_id":(\d+|null),"rule":("(?:[^"\\\\]|\\\\.)*"|null)/', (string) data_get($trace, 'head'), $match);
        $rule = $found ? json_decode($match[5]) : null;

        return [
            ...array_diff_key((array) $trace, ['head' => true]),
            'duration_ms' => $found ? (int) $match[1] : null,
            'events' => $found ? (int) $match[2] : null,
            'dropped' => $found ? (int) $match[3] : null,
            'rule_id' => $found && $match[4] !== 'null' ? (int) $match[4] : null,
            'rule' => is_string($rule) ? $rule : null,
        ];
    }
}
