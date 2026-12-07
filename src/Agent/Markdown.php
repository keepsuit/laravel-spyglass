<?php

namespace Keepsuit\Spyglass\Agent;

use Keepsuit\Spyglass\Support\Text;

/**
 * Compact Markdown of a `Reports` array. No tables, and stored text on one line: pipes and newlines would break them.
 * Strings go in inline code so pasted classes, paths and messages are not read as Markdown; prose, enums and dates stay plain.
 *
 * @internal
 */
final class Markdown
{
    /** Null means the queue driver cannot report it, which a row would otherwise drop as empty. */
    protected const UNAVAILABLE = ['oldest_pending_seconds', 'stuck'];

    protected const PLAIN = ['summary', 'label', 'description', 'detail', 'status', 'last_status', 'level', 'source_type', 'type', 'since', 'occurrences_sampling'];

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function render(string $title, array $data): string
    {
        return rtrim(self::section($data, $title, 1))."\n";
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    protected static function section(array $data, string $title, int $level): string
    {
        $lines = [str_repeat('#', min($level, 6))." {$title}", ''];
        $sections = [];

        $nested = array_filter($data, fn ($value) => is_array($value) && $value !== [] && (! array_is_list($value) || is_array($value[0])));

        foreach (self::fields(array_diff_key($data, $nested)) as $key => $value) {
            $lines[] = "- {$key}: {$value}";
        }

        foreach ($nested as $key => $value) {
            if (array_is_list($value)) {
                $sections[] = implode("\n", [str_repeat('#', min($level + 1, 6))." {$key}", '', ...array_map(fn ($row) => '- '.self::row($row), $value)])."\n";
            } else {
                $sections[] = self::section($value, (string) $key, $level + 1);
            }
        }

        return implode("\n", [...$lines, '', ...$sections]);
    }

    protected static function row(mixed $row): string
    {
        if (! is_array($row)) {
            return self::value($row, '');
        }

        // Rows repeat per item, so empty fields are dropped; headers keep them, there "none" is the answer.
        $fields = self::fields(array_filter($row, fn ($value, $key) => ($value !== null || in_array($key, self::UNAVAILABLE, true)) && $value !== [], ARRAY_FILTER_USE_BOTH));

        return implode(' · ', array_map(fn ($key, $value) => "{$key}: {$value}", array_keys($fields), $fields));
    }

    /**
     * Rendered values by key, the scope label folded into `scope`.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, string>
     */
    protected static function fields(array $data): array
    {
        $label = $data['scope_label'] ?? null;

        if (array_key_exists('scope', $data)) {
            unset($data['scope_label']);
        }

        $fields = [];

        foreach ($data as $key => $value) {
            $fields[$key] = self::value($value, (string) $key);
        }

        if (isset($data['scope']) && is_string($label) && $label !== $data['scope']) {
            $fields['scope'] .= ' ('.self::line($label).')';
        }

        return $fields;
    }

    protected static function value(mixed $value, string $key): string
    {
        return match (true) {
            $value === null && in_array($key, self::UNAVAILABLE, true) => 'unavailable',
            $value === null => '-',
            $value === [] => 'none',
            is_bool($value) => $value ? 'yes' : 'no',
            $key === 'interval' && (is_int($value) || is_float($value)) => Text::interval($value),
            $key === 'active_minutes' && is_int($value) => "{$value}/60",
            is_int($value) || is_float($value) => (string) $value,
            is_array($value) && array_is_list($value) && array_filter($value, 'is_array') === [] => implode(', ', array_map(fn ($item) => self::value($item, $key), $value)),
            is_array($value) => self::code((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
            in_array($key, self::PLAIN, true) || str_ends_with($key, '_at') => self::line((string) $value),
            default => self::code(self::line((string) $value)),
        };
    }

    protected static function line(string $value): string
    {
        // `u`: without it `\R` matches the 0x85 byte inside multibyte characters.
        return preg_replace('/\s*\R\s*/u', ' ⏎ ', trim($value)) ?? trim($value);
    }

    /** CommonMark inline code: a fence longer than any backtick run inside, padded when the value touches a backtick. */
    protected static function code(string $value): string
    {
        preg_match_all('/`+/', $value, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        $pad = str_starts_with($value, '`') || str_ends_with($value, '`') ? ' ' : '';

        return $fence.$pad.$value.$pad.$fence;
    }
}
