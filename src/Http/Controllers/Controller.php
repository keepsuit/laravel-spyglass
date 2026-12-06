<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Markdown;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Spyglass;

/**
 * @internal
 *
 * @phpstan-import-type Filter from Widget
 */
abstract class Controller
{
    /** Ranges of the charts of hourly entries, in hours. */
    protected const array HOURS = ['24h' => 24, '7d' => 168];

    protected const int HOUR = 3600;

    /** Rows listed on the overview. */
    protected const int LISTED = 5;

    /** Counted on the first page of the overview: the count reads `100+` past it. */
    protected const int COUNTED = 100;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * @return Filter
     */
    protected function rangeFilter(string $range): array
    {
        return Widget::filter('range', 'Range', $range, ['24h' => 'Last 24 hours', '7d' => 'Last 7 days']);
    }

    /**
     * The non-empty filters of the request, as strings. `'0'` is a valid value.
     *
     * @template TFilter of string
     *
     * @param  array<TFilter, string>  $rules  extra rules by filter
     * @return array<TFilter, string>
     */
    protected function filters(Request $request, array $rules): array
    {
        $validated = $request->validate(array_map(fn (string $rule) => ['sometimes', 'nullable', 'string', ...array_filter([$rule])], $rules));

        return array_filter(array_intersect_key($validated, $rules), fn ($value) => $value !== null && $value !== '');
    }

    /**
     * With `?format=agent`, the `Reports` array of the page instead of its widgets; with `agent-markdown`, its
     * Markdown. Null without either, for the widgets. Without the console commands of `actions` and `next`: here
     * they would run against the reader's own copy of the application, not this site.
     *
     * @param  Closure(Reports): (array<string, mixed>|null)  $build  null when not found
     * @return array<string, mixed>|Response|null
     */
    protected function agent(Request $request, string $title, Closure $build): array|Response|null
    {
        $format = $request->validate(['format' => ['sometimes', 'nullable', 'in:agent,agent-markdown']])['format'] ?? null;

        if ($format === null) {
            return null;
        }

        $report = $build(app(Reports::class));

        abort_if($report === null, 404);

        $report = self::withoutCommands($report);

        return $format === 'agent' ? $report : response(Markdown::render($title, $report), 200, ['Content-Type' => 'text/markdown; charset=utf-8']);
    }

    /**
     * @param  array<array-key, mixed>  $report
     * @return array<array-key, mixed>
     */
    protected static function withoutCommands(array $report): array
    {
        return array_map(fn ($value) => is_array($value) ? self::withoutCommands($value) : $value, array_diff_key($report, ['actions' => true, 'next' => true]));
    }

    /**
     * The `--since` of the agent commands, from the query.
     */
    protected function since(Request $request): CarbonInterface
    {
        return $this->option('since', fn () => Reports::since($this->filters($request, ['since' => ''])['since'] ?? '24h'));
    }

    protected function scope(Request $request): ?string
    {
        return $this->filters($request, ['scope' => ''])['scope'] ?? null;
    }

    protected function limit(Request $request, int $default = Reports::LIMIT): int
    {
        return $this->option('limit', fn () => Reports::limit($this->filters($request, ['limit' => ''])['limit'] ?? $default));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $parse
     * @return T
     */
    protected function option(string $key, Closure $parse): mixed
    {
        try {
            return $parse();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$key => $e->getMessage()]);
        }
    }

    protected function page(Request $request): int
    {
        // Bounded: the offset computed from a huge page overflows.
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);

        return $request->integer('page', 1);
    }

    /**
     * The column of `$table` the request sorts by, among `$columns`, as `[column, descending]`.
     *
     * @param  list<string>  $columns
     * @return array{string, bool}|null
     */
    protected function sort(Request $request, string $table, array $columns): ?array
    {
        $sort = $request->query('sort');

        if (! is_string($sort) || ! preg_match('/^(\w+):(-?)(\w+)$/', $sort, $match) || $match[1] !== $table || ! in_array($match[3], $columns, true)) {
            return null;
        }

        return [$match[3], $match[2] === '-'];
    }

    /**
     * Rows as arrays, with the label of their scope as `scope_label`.
     *
     * @param  iterable<object|array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    protected function rows(iterable $rows): array
    {
        return $this->spyglass->withScopeLabels($rows);
    }

    /**
     * Known values offered by a free text filter, scopes with their label.
     *
     * @param  iterable<string>  $values
     * @return array<string, string>
     */
    protected function suggestions(iterable $values, bool $scopes = false): array
    {
        $values = array_values(array_unique([...$values]));

        if ($values === []) {
            return [];
        }

        return $scopes ? $this->spyglass->scopeLabels($values) : array_combine($values, $values);
    }

    /**
     * Where an exception group or a log message came from.
     *
     * @param  array<int, object>  $sources
     * @return array<string, mixed>
     */
    protected function sources(array $sources): array
    {
        return Widget::table('sources', 'Sources', [
            Widget::field('source_type', 'Type'),
            Widget::field('source', 'Source'),
            Widget::field('count', 'Count', 'number'),
            Widget::field('last_seen_at', 'Last seen at', 'datetime'),
        ], $this->rows($sources));
    }

    /**
     * A job by its short class name, the full one on hover.
     *
     * @return array{label: string, url: ?string, title?: string}|null
     */
    protected function jobLink(?string $job, ?string $url = null): ?array
    {
        $short = $job !== null && preg_match(ScheduleModule::CLASS_NAME, $job) ? class_basename($job) : $job;

        return Widget::link($short, $url, $short === $job ? null : $job);
    }

    /**
     * The exception class, linked to its group while the exceptions module is enabled.
     *
     * @return array{label: string, url: ?string}|null
     */
    protected function exceptionLink(?string $class, ?string $fingerprint): ?array
    {
        return Widget::link($class, $fingerprint === null || ! $this->spyglass->enabled('exceptions') ? null : "exceptions/{$fingerprint}");
    }
}
