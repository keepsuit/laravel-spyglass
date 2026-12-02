<?php

namespace Keepsuit\Spyglass\Agent;

/**
 * Compact Markdown of a `Reports` array: scalars as `key: value` bullets, lists of rows as one bullet per row,
 * nested objects as sub-sections. Stored text stays on one line: no tables, which pipes and newlines would break.
 *
 * @internal
 */
final class Markdown
{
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

        foreach ($data as $key => $value) {
            if (! is_array($value) || $value === [] || (array_is_list($value) && ! is_array($value[0]))) {
                $lines[] = "- {$key}: ".self::value($value);
            } elseif (array_is_list($value)) {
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
            return self::value($row);
        }

        return implode(' · ', array_map(fn ($key, $value) => "{$key}: ".self::value($value), array_keys($row), $row));
    }

    protected static function value(mixed $value): string
    {
        return match (true) {
            $value === null => '-',
            $value === [] => 'none',
            is_bool($value) => $value ? 'yes' : 'no',
            is_array($value) && array_is_list($value) && array_filter($value, 'is_array') === [] => implode(', ', array_map(self::value(...), $value)),
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            // `u`: without it `\R` matches the 0x85 byte inside multibyte characters.
            default => preg_replace('/\s*\R\s*/u', ' ⏎ ', trim((string) $value)) ?? trim((string) $value),
        };
    }
}
