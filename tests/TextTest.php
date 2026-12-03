<?php

use Keepsuit\Spyglass\Support\Text;

it('clips text to a length that PostgreSQL accepts', function () {
    $anonymous = (new class extends RuntimeException {})::class;

    expect(Text::clip($anonymous))->not->toContain("\0")
        ->and(Text::clip("caf\xC3"))->toBe('caf?')
        ->and(Text::clip('èèè', 2))->toBe('èè');
});

it('rounds an interval in the unit of its size, without jumps between units', function (int|float $seconds, string $expected) {
    expect(Text::interval($seconds))->toBe($expected);
})->with([
    [0, '<1s'],
    [0.4, '<1s'],
    [1, '~1s'],
    [59, '~59s'],
    [60, '~1m'],
    [120, '~2m'],
    [3599, '~60m'],
    [3600, '~1h'],
    [5400, '~2h'],
    [86400, '~24h'],
    [172799, '~48h'],
    [172800, '~2d'],
]);
