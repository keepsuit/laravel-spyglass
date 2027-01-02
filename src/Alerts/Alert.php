<?php

namespace Keepsuit\Spyglass\Alerts;

use Closure;
use DateTimeInterface;

/**
 * Spyglass keeps only the first line of `subject`, `resolved`, `message` and each of the first 10 `lines`, clipped to
 * 200 characters, so no trace reaches a mailbox or a chat. A blank subject becomes `{module}.{condition}: {key}`. A
 * `path` or `prompt` with whitespace or over 2,048 characters is dropped.
 *
 * @experimental
 */
final readonly class Alert
{
    /**
     * @param  string  $subject  while failing
     * @param  string  $resolved  the subject of the recovery, in the digest
     * @param  list<string>  $lines  details of the failure
     * @param  ?string  $path  the dashboard page, relative to the dashboard; null for the dashboard itself
     * @param  ?string  $prompt  its Markdown report, relative to the dashboard API
     * @param  ?string  $episode  changes when the failure is a new one although the key never read ok in between
     * @param  ?DateTimeInterface  $activeAt  the last time the failure showed, when known: no reminder without a new one
     * @param  ?Severity  $severity  for this key, in place of its condition's
     * @param  ?string  $message  the error's own words, such as an exception's, before the `$lines`
     */
    public function __construct(
        public string $subject,
        public string $resolved,
        public array $lines = [],
        public ?string $path = null,
        public ?string $prompt = null,
        public ?string $episode = null,
        public ?DateTimeInterface $activeAt = null,
        public ?Severity $severity = null,
        public ?string $message = null,
        /**
         * What the `$digestRows` of the condition build its rows from.
         *
         * @internal
         *
         * @var ?array<string, mixed>
         */
        public ?array $group = null,
    ) {}

    /**
     * Each of `$keys` is ok unless one of `$rows` reads it failing.
     *
     * @template TRow of object
     *
     * @param  list<string>  $keys
     * @param  iterable<TRow>  $rows
     * @param  string  $property  of the key, in the rows
     * @param  Closure(TRow $row, string $key): self  $alert
     * @return array<string, self|false>
     */
    public static function forKeys(array $keys, iterable $rows, string $property, Closure $alert): array
    {
        $results = array_fill_keys($keys, false);

        foreach ($rows as $row) {
            $key = (string) data_get($row, $property);
            $results[$key] = $alert($row, $key);
        }

        return $results;
    }
}
