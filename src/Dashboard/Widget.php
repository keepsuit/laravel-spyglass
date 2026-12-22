<?php

namespace Keepsuit\Spyglass\Dashboard;

use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * The few widget shapes the dashboard draws without code of its own for each module.
 *
 * Links and action URLs are relative to the API root, which mirrors the dashboard's own paths. In a table they
 * are templates: `{column}` is replaced with the row's value. Actions are POST requests. Datetimes are ISO 8601 UTC.
 * Each widget lists the page filters it responds to: the others do not change it.
 *
 * @experimental
 *
 * @phpstan-type Field array{key: string, label: string, type: string, tones?: array<string, string>, sortable?: true, width?: int}
 * @phpstan-type FormField array{key: string, label: string, type: string, placeholder?: string, value?: string|int|null}
 * @phpstan-type Action array{key: string, label: string, url: string, fields?: list<FormField>, menu?: string}
 * @phpstan-type Filter array{key: string, label: string, value: ?string, options: ?list<array{value: string, label: string}>, suggestions?: list<array{value: string, label: string}>}
 */
final class Widget
{
    /** Rows a module lists on the overview. */
    public const int LISTED = 5;

    /** Counted on the overview: the count reads `100+` past it. */
    public const int COUNTED = 100;

    /**
     * `page` selects the page of the paginated table.
     *
     * @param  list<array<string, mixed>>  $widgets
     * @param  list<Filter>  $filters
     * @return array<string, mixed>
     */
    public static function page(string $title, array $widgets, array $filters = []): array
    {
        return ['title' => $title, 'filters' => $filters, 'widgets' => $widgets];
    }

    /**
     * `$link` leads to the page with the details, `$tone` (ok, info, warning, error) flags the value. `$format`
     * `duration` reads the value as milliseconds. `$detail` is a smaller labelled value shown under it, in the same format.
     *
     * @param  list<string>  $filters
     * @param  array{label: string, value: int|float|null}|null  $detail
     * @return array<string, mixed>
     */
    public static function metric(
        string $key,
        string $label,
        int|float|string|null $value,
        array $filters = [],
        ?string $link = null,
        ?string $tone = null,
        ?string $format = null,
        ?array $detail = null,
    ): array {
        return [
            'type' => 'metric',
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'filters' => $filters,
            ...array_filter(compact('link', 'tone', 'format', 'detail'), fn ($option) => $option !== null),
        ];
    }

    /**
     * `$more` leads to the full list of a shortened table, `$empty` replaces the generic text of an empty one,
     * and `$width` `half` lets two tables share a row. `$expand` fields are shown under a row the user opens. `$note` says how to read the values.
     * `$actions` act on a row, `$toolbar` actions on the table: they are shown by its heading.
     *
     * @param  list<Field>  $columns
     * @param  list<Field>  $expand
     * @param  iterable<array<string, mixed>>  $rows
     * @param  Paginator<int, mixed>|null  $paginator
     * @param  list<Action>  $actions
     * @param  list<string>  $filters
     * @param  list<Action>  $toolbar
     * @return array<string, mixed>
     */
    public static function table(
        string $key,
        string $label,
        array $columns,
        iterable $rows,
        ?Paginator $paginator = null,
        ?string $link = null,
        array $actions = [],
        array $filters = [],
        ?string $more = null,
        ?string $empty = null,
        ?string $width = null,
        array $expand = [],
        ?string $note = null,
        array $toolbar = [],
    ): array {
        // Row values the templates and the action forms need, shown or not.
        preg_match_all('/\{(\w+)\}/', $link.implode(' ', array_column($actions, 'url')), $placeholders);
        $formKeys = array_column(array_merge(...array_map(fn (array $action) => $action['fields'] ?? [], $actions)), 'key');

        return [
            'type' => 'table',
            'key' => $key,
            'label' => $label,
            'columns' => $columns,
            'rows' => self::rows([...$columns, ...$expand], $rows, [...$placeholders[1], ...$formKeys]),
            'pagination' => $paginator === null ? null : [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'has_more' => $paginator->hasMorePages(),
                'total' => $paginator instanceof LengthAwarePaginator ? $paginator->total() : null,
            ],
            'link' => $link,
            'actions' => $actions,
            'filters' => $filters,
            ...array_filter(['more' => $more, 'empty' => $empty, 'width' => $width, 'expand' => $expand ?: null, 'note' => $note, 'toolbar' => $toolbar ?: null], fn ($option) => $option !== null),
        ];
    }

    /**
     * Points share the `$x` key, a datetime, and a key per line. A line can take the colour of a tone. `$style`
     * `bars` stacks the lines as bars, one per point. `$note` says how to read the values. With `$step`, in
     * seconds, points are counts in buckets of that size, every bucket present: the dashboard sums neighbours
     * into larger buckets to fit its width.
     *
     * @param  list<array{key: string, label: string, tone?: string}>  $lines
     * @param  iterable<array<string, mixed>>  $points
     * @param  list<string>  $filters
     * @return array<string, mixed>
     */
    public static function series(
        string $key,
        string $label,
        string $x,
        array $lines,
        iterable $points,
        array $filters = [],
        ?string $style = null,
        ?string $note = null,
        ?string $width = null,
        ?int $step = null,
    ): array {
        $columns = [self::field($x, $x, 'datetime')];

        foreach ($lines as $line) {
            if ($line['key'] === $x) {
                throw new InvalidArgumentException("Series [{$key}] has a line keyed [{$x}], its x key.");
            }

            $columns[] = self::field($line['key'], $line['label'], 'number');
        }

        return [
            'type' => 'series',
            'key' => $key,
            'label' => $label,
            'x' => $x,
            'lines' => $lines,
            'points' => self::rows($columns, $points),
            'filters' => $filters,
            ...array_filter(compact('style', 'note', 'width', 'step'), fn ($option) => $option !== null),
        ];
    }

    /**
     * Tables, series and details about one subject, drawn as a single card. `$more` leads to its page and
     * `$width` `half` lets two groups share a row.
     *
     * @param  list<array<string, mixed>>  $widgets
     * @return array<string, mixed>
     */
    public static function group(string $key, string $label, array $widgets, ?string $more = null, ?string $width = null): array
    {
        return ['type' => 'group', 'key' => $key, 'label' => $label, 'widgets' => $widgets, 'filters' => [], ...array_filter(compact('more', 'width'), fn ($option) => $option !== null)];
    }

    /**
     * `$note` says how to read the values. `$prompt` is the API path of the Markdown copied by the "Copy prompt" button.
     *
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $values
     * @param  list<Action>  $actions
     * @param  list<string>  $filters
     * @return array<string, mixed>
     */
    public static function details(string $key, string $label, array $fields, array $values, array $actions = [], ?string $note = null, array $filters = [], ?string $prompt = null): array
    {
        $values = self::rows($fields, [$values])[0];

        return [
            'type' => 'details',
            'key' => $key,
            'label' => $label,
            'items' => array_map(fn (array $field) => $field + ['value' => $values[$field['key']]], $fields),
            'actions' => $actions,
            'filters' => $filters,
            ...($note === null ? [] : ['note' => $note]),
            ...($prompt === null ? [] : ['prompt' => $prompt]),
        ];
    }

    /**
     * `$type` is one of text, code (an identifier, in monospace), number, boolean, datetime, duration (milliseconds), status, tag (a status without a dot), json, link
     * (`{label, url, title}`, url null when not linkable, an `http(s)` URL opened in a new tab) or runs (a list of `{status, started_at}`, oldest first). A status maps its values to the tones ok, info, warning and error; others are neutral.
     *
     * A `$sortable` column of a paginated table is sorted by the server, through the `sort` query value
     * `{table}:{column}` or `{table}:-{column}` for descending; other tables sort their rows in the browser.
     *
     * `$width` caps a text column at that many characters.
     *
     * @param  array<string, string>|null  $tones
     * @return Field
     */
    public static function field(string $key, string $label, string $type = 'text', ?array $tones = null, bool $sortable = false, ?int $width = null): array
    {
        $field = ['key' => $key, 'label' => $label, 'type' => $type];

        if ($tones !== null) {
            $field['tones'] = $tones;
        }

        if ($sortable) {
            $field['sortable'] = true;
        }

        if ($width !== null) {
            $field['width'] = $width;
        }

        return $field;
    }

    /**
     * Free text filters can suggest known values while still accepting any other.
     *
     * @param  array<string, string>|null  $options  value => label; null for free text
     * @param  array<string, string>|null  $suggestions  value => label, for free text
     * @return Filter
     */
    public static function filter(string $key, string $label, ?string $value, ?array $options = null, ?array $suggestions = null): array
    {
        $list = fn (array $items) => array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($items), $items);

        return [
            'key' => $key,
            'label' => $label,
            'value' => $value,
            'options' => $options === null ? null : $list($options),
            ...($suggestions === null ? [] : ['suggestions' => $list($suggestions)]),
        ];
    }

    /**
     * With `$fields`, the action first opens a form in a dialog, then posts the filled fields. Fields are of type text
     * or number, with an optional `placeholder`, and start with their `value`, or on a table row with the row's
     * value of their key. Actions with the same `$menu` share a dropdown with that label; they cannot have `$fields`.
     *
     * @param  list<FormField>|null  $fields
     * @return Action
     */
    public static function action(string $key, string $label, string $url, ?array $fields = null, ?string $menu = null): array
    {
        return ['key' => $key, 'label' => $label, 'url' => $url, ...($fields === null ? [] : ['fields' => $fields]), ...($menu === null ? [] : ['menu' => $menu])];
    }

    /**
     * A null `$url` shows the label without a link, `$title` shows on hover.
     *
     * @return array{label: string, url: ?string, title?: string}|null
     */
    public static function link(?string $label, ?string $url, ?string $title = null): ?array
    {
        return $label === null ? null : ['label' => $label, 'url' => $url, ...($title === null ? [] : ['title' => $title])];
    }

    /**
     * Only declared values leave the server: rows can hold payloads or context that no column shows.
     *
     * @param  list<Field>  $fields
     * @param  iterable<array<string, mixed>>  $rows
     * @param  list<string>  $keep  undeclared keys kept as they are
     * @return list<array<string, mixed>>
     */
    protected static function rows(array $fields, iterable $rows, array $keep = []): array
    {
        $types = array_column($fields, 'type', 'key');
        $result = [];

        foreach ($rows as $row) {
            $values = array_intersect_key($row, array_flip($keep));

            foreach ($types as $key => $type) {
                $values[$key] = self::value($row[$key] ?? null, $type);
            }

            $result[] = $values;
        }

        return $result;
    }

    protected static function value(mixed $value, string $type): mixed
    {
        return match (true) {
            $value === null => null,
            // Stored datetimes are UTC strings without a zone, which a browser would read as local time.
            $type === 'datetime' => ($value instanceof DateTimeInterface ? Date::instance($value) : Date::parse((string) $value, 'UTC'))->utc()->toIso8601ZuluString('millisecond'),
            // The log context is cut at a fixed length, so it may not decode: then it is shown as stored.
            $type === 'json' && is_string($value) => json_decode($value, true) ?? $value,
            $type === 'number' && is_numeric($value) => $value + 0,
            $type === 'duration' && is_numeric($value) => (int) $value,
            $type === 'boolean' => (bool) $value,
            $type === 'runs' && is_array($value) => array_map(fn (array $run) => ['status' => $run['status'], 'started_at' => self::value($run['started_at'], 'datetime')], $value),
            default => $value,
        };
    }
}
