<?php

namespace Keepsuit\Spyglass\Status;

use Keepsuit\Spyglass\Support\Text;

/**
 * What a module reports as needing attention since a given time, for `spyglass:status`: a line such as
 * `3 failed deploys`, the count, the first items and the console command that lists the rest.
 *
 * @experimental
 */
final readonly class Summary
{
    public const int LISTED = 5;

    /** Items read to count them: the count reads `100+` past it. */
    public const int COUNTED = 100;

    /** @var list<array<string, mixed>> */
    public array $items;

    /**
     * @param  array<array-key, array<string, mixed>>  $items  flat arrays, only the first 5 are kept
     * @param  array<string, mixed>  $details  other fields of the module's section, after the items
     */
    public function __construct(
        public string $summary,
        public int $count,
        public bool $hasMore = false,
        array $items = [],
        public ?string $next = null,
        public array $details = [],
    ) {
        $this->items = array_slice(array_values($items), 0, self::LISTED);
    }

    /**
     * A summary that reads `{count} {label}`, or `{count}+ {label}` when there are more than counted.
     *
     * @param  array<array-key, array<string, mixed>>  $items
     */
    public static function of(string $label, int $count, array $items = [], bool $hasMore = false, ?string $next = null): self
    {
        return new self(Text::count($count, $hasMore)." {$label}", $count, $hasMore, $items, $next);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary,
            'count' => $this->count,
            'has_more' => $this->hasMore,
            'items' => $this->items,
            ...$this->next === null ? [] : ['next' => $this->next],
            ...$this->details,
        ];
    }
}
