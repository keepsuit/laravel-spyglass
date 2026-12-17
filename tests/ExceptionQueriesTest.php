<?php

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithExceptionsModule;

uses(WithExceptionsModule::class);

function exceptionQueries(): ExceptionQueries
{
    return app(ExceptionQueries::class);
}

beforeEach(function () {
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:00:00'], ['tenant:acme', 'tenant:acme']);
    seedExceptionGroup(str_repeat('b', 40), ['tag' => LogicException::class, 'resolved_at' => '2026-03-02 10:00:00'], ['tenant:other']);
    seedExceptionGroup(str_repeat('c', 40), ['last_seen_at' => '2026-03-01 11:00:00'], ['tenant:acme', 'tenant:other']);
});

it('lists groups last seen first, with filters', function (array $filters, array $expected) {
    expect(collect(exceptionQueries()->groups($filters)->items())->pluck('fingerprint')->map(fn ($f) => $f[0])->all())->toBe($expected);
})->with([
    'all' => [[], ['a', 'c', 'b']],
    'unresolved' => [['status' => 'unresolved'], ['a', 'c']],
    'resolved' => [['status' => 'resolved'], ['b']],
    'class' => [['class' => LogicException::class], ['b']],
    'scope' => [['scope' => 'tenant:other'], ['c', 'b']],
    'combined' => [['scope' => 'tenant:other', 'status' => 'unresolved'], ['c']],
    // Falsy, still a filter.
    'scope "0"' => [['scope' => '0'], []],
    'class "0"' => [['class' => '0'], []],
]);

it('paginates groups', function () {
    $first = exceptionQueries()->groups(perPage: 2);
    $second = exceptionQueries()->groups(perPage: 2, page: 2);

    expect($first->hasMorePages())->toBeTrue()
        ->and($first->items())->toHaveCount(2)
        ->and($second->items())->toHaveCount(1)
        ->and($second->hasMorePages())->toBeFalse();
});

it('shows a group with its occurrences, newest first', function () {
    DB::table(ExceptionsModule::OCCURRENCES)->where('fingerprint', str_repeat('a', 40))->limit(1)->update(['recorded_at' => '2026-03-01 12:00:00', 'message' => 'Newest']);

    expect(exceptionQueries()->group(str_repeat('a', 40))->class)->toBe(RuntimeException::class)
        ->and(exceptionQueries()->group(str_repeat('z', 40)))->toBeNull()
        ->and(collect(exceptionQueries()->occurrences(str_repeat('a', 40))->items())->pluck('message')->all())->toBe(['Newest', 'Boom'])
        ->and(exceptionQueries()->occurrences(str_repeat('a', 40), perPage: 1)->items())->toHaveCount(1);
});

it('resolves and reopens a group', function () {
    $this->travelTo('2026-03-05 08:00:00');

    expect(exceptionQueries()->resolve(str_repeat('a', 40)))->toBeTrue()
        ->and(exceptionQueries()->resolve(str_repeat('a', 40)))->toBeFalse()
        ->and(substr(exceptionQueries()->group(str_repeat('a', 40))->resolved_at, 0, 19))->toBe('2026-03-05 08:00:00')
        ->and(exceptionQueries()->unresolve(str_repeat('a', 40)))->toBeTrue()
        ->and(exceptionQueries()->unresolve(str_repeat('a', 40)))->toBeFalse()
        ->and(exceptionQueries()->group(str_repeat('a', 40))->resolved_at)->toBeNull();
});

it('bounds every query', function () {
    Spyglass::connection()->enableQueryLog();

    exceptionQueries()->groups(['scope' => 'tenant:acme'], perPage: 1000);
    exceptionQueries()->group(str_repeat('a', 40), 'tenant:acme');
    exceptionQueries()->occurrences(str_repeat('a', 40), perPage: -1, scope: 'tenant:acme');

    $log = collect(Spyglass::connection()->getQueryLog())->pluck('query');

    // The scope is joined as an aggregate over its occurrences, so it never cuts the groups it considers. The other
    // queries are the latest message of each group, the group and its totals in the scope.
    expect($log->every(fn (string $sql) => str_contains($sql, 'limit') || str_contains($sql, 'count(*)')))->toBeTrue()
        ->and($log[0])->toContain('join')->toContain('limit 101')
        ->and($log->filter(fn (string $sql) => str_contains($sql, 'count(*)') && ! str_contains($sql, 'join')))->toHaveCount(1);
});

describe('in a scope', function () {
    beforeEach(function () {
        $this->fingerprint = sha1('shared');
        // The same exception in two tenants: the group holds the totals across them.
        seedExceptionGroup($this->fingerprint, ['message' => 'In beta', 'count' => 9, 'first_seen_at' => '2026-03-01 09:00:00', 'last_seen_at' => '2026-03-01 13:00:00']);
        $occurrence = fn (string $scope, string $at, string $message) => DB::table(ExceptionsModule::OCCURRENCES)->insert([
            'kind' => 'exceptions', 'fingerprint' => $this->fingerprint, 'recorded_at' => $at, 'message' => $message, 'body' => '[]', 'scope' => $scope,
        ]);
        $occurrence('alpha', '2026-03-01 09:00:00', 'Older in alpha');
        $occurrence('alpha', '2026-03-01 10:00:00', 'In alpha');
        $occurrence('beta', '2026-03-01 12:00:00', 'In beta');
        $occurrence('beta', '2026-03-01 13:00:00', 'In beta');
    });

    it('lists the totals and the latest message of the scope', function () {
        $group = collect(exceptionQueries()->groups(['scope' => 'alpha'])->items())->firstWhere('fingerprint', $this->fingerprint);
        $all = collect(exceptionQueries()->groups()->items())->firstWhere('fingerprint', $this->fingerprint);

        expect(toSeconds($group))->toMatchArray(['count' => 2, 'message' => 'In alpha', 'first_seen_at' => '2026-03-01 09:00:00', 'last_seen_at' => '2026-03-01 10:00:00', 'resolved_at' => null])
            ->and(array_keys((array) $group))->toBe(array_keys((array) $all))
            ->and(toSeconds($all))->toMatchArray(['count' => 9, 'message' => 'In beta', 'last_seen_at' => '2026-03-01 13:00:00']);
    });

    it('shows the group and its occurrences in the scope', function () {
        expect(toSeconds(exceptionQueries()->group($this->fingerprint, 'alpha')))->toMatchArray(['count' => 2, 'message' => 'In alpha', 'last_seen_at' => '2026-03-01 10:00:00'])
            ->and(collect(exceptionQueries()->occurrences($this->fingerprint, scope: 'alpha')->items())->pluck('message')->all())->toBe(['In alpha', 'Older in alpha'])
            ->and(exceptionQueries()->group($this->fingerprint)->count)->toBe(9)
            ->and(exceptionQueries()->occurrences($this->fingerprint)->items())->toHaveCount(4)
            ->and(toSeconds(exceptionQueries()->group($this->fingerprint, 'gamma')))->toMatchArray(['count' => 0, 'message' => null, 'last_seen_at' => null]);
    });

    it('sorts by the totals of the scope', function () {
        // Fewer in total, more in alpha, and seen there later.
        seedExceptionGroup(sha1('other'), ['count' => 1, 'last_seen_at' => '2026-03-01 11:00:00'], ['alpha', 'alpha', 'alpha']);
        DB::table(ExceptionsModule::OCCURRENCES)->where('fingerprint', sha1('other'))->update(['recorded_at' => '2026-03-01 11:00:00']);
        $order = fn (?array $sort) => collect(exceptionQueries()->groups(['scope' => 'alpha'], sort: $sort)->items())->pluck('fingerprint')->all();

        expect($order(['count', true]))->toBe([sha1('other'), $this->fingerprint])
            ->and($order(['count', false]))->toBe([$this->fingerprint, sha1('other')])
            ->and($order(null))->toBe([sha1('other'), $this->fingerprint])
            ->and($order(['last_seen_at', false]))->toBe([$this->fingerprint, sha1('other')]);
    });

    it('derives the interval and ongoing from the occurrences of the scope', function () {
        Date::setTestNow('2026-03-01 11:30:00');

        expect(exceptionQueries()->group($this->fingerprint, 'alpha'))->toMatchObject(['interval' => 3600, 'ongoing' => true])
            ->and(collect(exceptionQueries()->groups(['scope' => 'alpha'])->items())->firstWhere('fingerprint', $this->fingerprint))->toMatchObject(['interval' => 3600, 'ongoing' => true])
            ->and(exceptionQueries()->group($this->fingerprint))->toMatchObject(['interval' => 1800, 'ongoing' => true])
            ->and(exceptionQueries()->group($this->fingerprint, 'gamma'))->toMatchObject(['interval' => null, 'ongoing' => false]);

        Date::setTestNow('2026-03-01 12:00:01');

        expect(exceptionQueries()->group($this->fingerprint, 'alpha')->ongoing)->toBeFalse();
    });

    it('counts the active minutes of the last hour in the scope', function () {
        Date::setTestNow('2026-03-01 13:30:30');
        DB::table(ExceptionsModule::OCCURRENCES)->insert(['kind' => 'exceptions', 'fingerprint' => $this->fingerprint, 'recorded_at' => '2026-03-01 13:10:00', 'message' => 'x', 'body' => '[]', 'scope' => 'alpha']);

        expect(exceptionQueries()->activeMinutes([$this->fingerprint], 'alpha'))->toBe([$this->fingerprint => 1])
            ->and(exceptionQueries()->activeMinutes([$this->fingerprint], 'beta'))->toBe([$this->fingerprint => 1])
            ->and(exceptionQueries()->activeMinutes([$this->fingerprint]))->toBe([$this->fingerprint => 2]);
    });

    it('keeps the status of the group, reopened by another scope', function () {
        DB::table(ExceptionsModule::GROUPS)->where('fingerprint', $this->fingerprint)->update(['resolved_at' => '2026-03-01 11:00:00']);

        expect(exceptionQueries()->group($this->fingerprint, 'alpha')->resolved_at)->toBeNull()
            ->and(collect(exceptionQueries()->groups(['scope' => 'alpha', 'status' => 'unresolved'])->items())->pluck('fingerprint'))->toContain($this->fingerprint)
            ->and(collect(exceptionQueries()->groups(['scope' => 'alpha', 'status' => 'resolved'])->items())->pluck('fingerprint'))->not->toContain($this->fingerprint);
    });
});

it('suggests classes and scopes, bounded and in order', function () {
    seedExceptionGroup(sha1('suggest-logic'), ['tag' => LogicException::class], ['tenant:b', 'tenant:a']);
    seedExceptionGroup(sha1('suggest-domain'), ['tag' => DomainException::class], ['tenant:a']);
    Spyglass::connection()->enableQueryLog();

    $classes = exceptionQueries()->classes(1000);
    $scopes = exceptionQueries()->scopes(1000);

    expect($classes)->toContain(DomainException::class, LogicException::class)->toBe(collect($classes)->unique()->sort()->values()->all())
        ->and($scopes)->toContain('tenant:a', 'tenant:b')->toBe(collect($scopes)->unique()->sort()->values()->all())
        ->and(collect(Spyglass::connection()->getQueryLog())->pluck('query')->every(fn (string $sql) => str_contains($sql, 'limit 100')))->toBeTrue();
});

describe('ongoing', function () {
    $ongoing = function (array $group, string $now): object {
        Date::setTestNow($now);
        seedExceptionGroup(sha1('interval'), $group);

        return exceptionQueries()->group(sha1('interval'));
    };

    it('averages the interval between occurrences', function () use ($ongoing) {
        $group = $ongoing(['count' => 4, 'first_seen_at' => '2026-03-01 00:00:00', 'last_seen_at' => '2026-03-04 00:00:00'], '2026-03-04 00:00:00');

        expect($group->interval)->toBe(86400.0);
    });

    it('keeps a sub-second interval', function () use ($ongoing) {
        $group = $ongoing(['count' => 4, 'first_seen_at' => '2026-03-01 10:00:00.000', 'last_seen_at' => '2026-03-01 10:00:01.000'], '2026-03-01 10:00:01');

        expect($group->interval)->toBe(0.333);
    });

    it('is ongoing within twice the interval, at least 5 minutes', function (array $group, string $now, bool $expected) use ($ongoing) {
        expect($ongoing($group, $now)->ongoing)->toBe($expected);
    })->with([
        'daily, 48h after' => [['count' => 4, 'first_seen_at' => '2026-03-01 00:00:00', 'last_seen_at' => '2026-03-04 00:00:00'], '2026-03-06 00:00:00', true],
        'daily, past 48h' => [['count' => 4, 'first_seen_at' => '2026-03-01 00:00:00', 'last_seen_at' => '2026-03-04 00:00:00'], '2026-03-06 00:00:01', false],
        'every few seconds, 5m after' => [['count' => 100, 'first_seen_at' => '2026-03-01 10:00:00', 'last_seen_at' => '2026-03-01 10:05:00'], '2026-03-01 10:10:00', true],
        'every few seconds, past 5m' => [['count' => 100, 'first_seen_at' => '2026-03-01 10:00:00', 'last_seen_at' => '2026-03-01 10:05:00'], '2026-03-01 10:10:01', false],
        'once, 5m after' => [['count' => 1, 'first_seen_at' => '2026-03-01 10:00:00', 'last_seen_at' => '2026-03-01 10:00:00'], '2026-03-01 10:05:00', true],
        'once, past 5m' => [['count' => 1, 'first_seen_at' => '2026-03-01 10:00:00', 'last_seen_at' => '2026-03-01 10:00:00'], '2026-03-01 10:05:01', false],
        'resolved after the last' => [['count' => 1, 'last_seen_at' => '2026-03-01 10:00:00', 'resolved_at' => '2026-03-01 10:01:00'], '2026-03-01 10:02:00', false],
        'reopened by a newer one' => [['count' => 2, 'last_seen_at' => '2026-03-01 10:02:00', 'resolved_at' => '2026-03-01 10:01:00'], '2026-03-01 10:03:00', true],
    ]);

    it('has no interval with a single occurrence', function () use ($ongoing) {
        expect($ongoing(['count' => 1], '2026-03-01 10:00:00')->interval)->toBeNull();
    });
});

describe('active minutes', function () {
    beforeEach(function () {
        Date::setTestNow('2026-03-01 12:00:30');
        $this->occur = fn (string $fingerprint, string $at) => DB::table(ExceptionsModule::OCCURRENCES)->insert([
            'kind' => 'exceptions', 'fingerprint' => $fingerprint, 'recorded_at' => $at, 'message' => 'x', 'body' => '[]',
        ]);
    });

    it('counts the distinct clock minutes of the last 60 with an occurrence', function () {
        // 62 consecutive minutes, from 10:59 to 12:00: the last 60 start at 11:01.
        foreach (range(0, 61) as $minute) {
            ($this->occur)(sha1('loop'), Date::parse('2026-03-01 10:59:10')->addMinutes($minute)->format('Y-m-d H:i:s.v'));
        }
        ($this->occur)(sha1('burst'), '2026-03-01 11:30:05');
        ($this->occur)(sha1('burst'), '2026-03-01 11:30:55');
        ($this->occur)(sha1('burst'), '2026-03-01 11:31:00');

        expect(exceptionQueries()->activeMinutes([sha1('loop'), sha1('burst'), str_repeat('a', 40), sha1('unknown')]))
            ->toBe([sha1('loop') => 60, sha1('burst') => 2, str_repeat('a', 40) => 0, sha1('unknown') => 0]);
    });

    it('bounds the window by the clock minutes, however the time is stored', function () {
        // Without milliseconds at the start of the window; from the next minute, by a server with a skewed clock.
        ($this->occur)(sha1('start'), '2026-03-01 11:01:00');
        ($this->occur)(sha1('end'), '2026-03-01 12:00:59.999');
        ($this->occur)(sha1('skew'), '2026-03-01 12:01:00');
        ($this->occur)(sha1('skew'), '2026-03-01 12:01:00.000');

        expect(exceptionQueries()->activeMinutes([sha1('start'), sha1('end'), sha1('skew')]))->toBe([sha1('start') => 1, sha1('end') => 1, sha1('skew') => 0]);
    });

    it('matches a fingerprint given in another case', function () {
        ($this->occur)(sha1('case'), '2026-03-01 12:00:00.000');

        expect(exceptionQueries()->activeMinutes([strtoupper(sha1('case'))]))->toBe([strtoupper(sha1('case')) => 1]);
    });

    it('reads nothing without fingerprints', function () {
        Spyglass::connection()->enableQueryLog();

        expect(exceptionQueries()->activeMinutes([]))->toBe([])
            ->and(Spyglass::connection()->getQueryLog())->toBe([]);
    });
});
