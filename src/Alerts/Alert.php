<?php

namespace Keepsuit\Spyglass\Alerts;

use DateTimeInterface;

/**
 * What a `Condition` reports for a failing key. Spyglass keeps only the first line of `subject`, `resolved` and each of
 * the first 10 `lines`, clipped to 200 characters: alerts end up in mailboxes and chats, never a trace. A blank subject
 * becomes `{module}.{condition}: {key}`. A `path` or `prompt` with whitespace or over 2,048 characters is dropped.
 *
 * @experimental
 */
final readonly class Alert
{
    /**
     * @param  string  $subject  while failing
     * @param  string  $resolved  the subject of the recovery
     * @param  list<string>  $lines  details of the failure, left out of the recovery
     * @param  ?string  $path  the dashboard page, relative to the dashboard; null for the dashboard itself
     * @param  ?string  $prompt  its Markdown report, relative to the dashboard API
     * @param  ?string  $episode  changes when the failure is a new one although the key never read ok in between
     * @param  ?DateTimeInterface  $activeAt  the last time the failure showed, when known: no reminder without a new one
     */
    public function __construct(
        public string $subject,
        public string $resolved,
        public array $lines = [],
        public ?string $path = null,
        public ?string $prompt = null,
        public ?string $episode = null,
        public ?DateTimeInterface $activeAt = null,
    ) {}
}
