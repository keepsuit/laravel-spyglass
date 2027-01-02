<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\AlertRow;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Alerts\DigestNotification;
use Keepsuit\Spyglass\Alerts\Severity;
use Keepsuit\Spyglass\Http\Controllers\HealthController;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Support\Text;

/**
 * Not on the overview: its checks can take seconds when a service is down, and the overview refreshes every minute.
 *
 * @internal
 *
 * @phpstan-import-type Recovery from AlertRow
 * @phpstan-import-type DigestRow from DigestNotification
 */
class HealthModule extends Module
{
    /** Of the advisories, highest first. */
    protected const array SEVERITIES = ['critical', 'high', 'medium', 'low'];

    public static function name(): string
    {
        return 'health';
    }

    public function routes(): void
    {
        Route::get('/', [HealthController::class, 'index']);
    }

    public function status(CarbonInterface $since): Summary
    {
        $all = app(HealthQueries::class)->checks();
        $checks = array_values(array_filter($all, fn (array $check) => in_array($check['status'], ['warning', 'error'], true)));
        $summary = Summary::of('failing checks', count($checks), array_map(fn (array $check) => array_intersect_key($check, array_flip(['key', 'label', 'status', 'value', 'message'])), $checks));

        if (! Advisories::enabled()) {
            return $summary;
        }

        $advisories = app(Advisories::class)->forDisplay($all);

        return new Summary($summary->summary, $summary->count, items: $summary->items, details: ['advisories' => $advisories === null ? Advisories::UNREADABLE : [
            'count' => count($advisories),
            'items' => array_map(self::reportItem(...), array_slice($advisories, 0, Summary::LISTED)),
        ]]);
    }

    /**
     * @param  array{package: string, installed_version: string, advisory_id: string, cve: ?string, title: string, affected_versions: string, severity: ?string, link: ?string, first_seen_at: string}  $advisory
     * @return array<string, mixed>
     */
    public static function reportItem(array $advisory): array
    {
        return [
            'package' => $advisory['package'],
            'installed_version' => $advisory['installed_version'],
            'advisory_id' => $advisory['advisory_id'],
            'cve' => $advisory['cve'],
            'title' => $advisory['title'],
            'affected_versions' => $advisory['affected_versions'],
            'severity' => $advisory['severity'],
            'link' => $advisory['link'],
            'first_seen_at' => Text::iso($advisory['first_seen_at']),
        ];
    }

    public function metrics(): array
    {
        $samples = [];

        foreach (app(SharedChecks::class)->checks() as $check) {
            foreach (['ok', 'info', 'warning', 'error'] as $status) {
                $samples[] = [['check' => $check['key'], 'status' => $status], $check['status'] === $status ? 1 : 0];
            }
        }

        return [new Family('health_check_status', 'Status of each health check, 1 for the current one.', $samples)];
    }

    public function alerts(): array
    {
        return [
            new Condition('error', $this->checksInError(...), grace: 1),
            ...(Advisories::enabled() ? [new Condition('advisories', $this->advisories(...), severity: Severity::Digest, digestRows: $this->advisoryRows(...))] : []),
        ];
    }

    /**
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function advisories(array $fingerprints): array
    {
        $results = array_fill_keys($fingerprints, false);

        foreach (app(Advisories::class)->all() as $advisory) {
            $results[$advisory['fingerprint']] = new Alert(
                subject: "Security advisory for {$advisory['package']}: {$advisory['title']}",
                resolved: "Advisory no longer applies to {$advisory['package']}: {$advisory['title']}",
                // The severity, last, is the only line that can be missing.
                lines: array_filter([
                    "Installed version: {$advisory['installed_version']}",
                    "Affected versions: {$advisory['affected_versions']}",
                    $advisory['severity'] === null ? null : "Severity: {$advisory['severity']}",
                ]),
                path: 'health',
                group: Arr::only($advisory, ['package', 'installed_version', 'affected_versions', 'severity', 'last_seen_at']),
            );
        }

        return $results;
    }

    /**
     * One digest row per package.
     *
     * @param  list<array{group: array<string, mixed>, since: ?string, muted: bool}>  $open
     * @param  list<non-empty-list<Recovery>>  $resolved  of one advisory each
     * @return array{list<DigestRow>, list<DigestRow>}
     */
    protected function advisoryRows(array $open, array $resolved): array
    {
        // One item per recovery: the highest severity is read over all of them.
        $recoveries = [];

        foreach ($resolved as $advisory => $own) {
            foreach ($own as $recovery) {
                $recoveries[] = [...$recovery, 'advisory' => $advisory];
            }
        }

        return [
            $this->packageRows($open, function (string $package, Collection $advisories) {
                $groups = $advisories->pluck('group');
                $fixed = Advisories::fixedVersion($groups->all());
                $new = $advisories->filter(fn (array $advisory) => $advisory['since'] !== null && Date::parse($advisory['since'], 'UTC')->gte(Date::now()->subDay()))->count();
                $muted = $advisories->where('muted', true)->count();

                return ["{$package} {$groups->sortByDesc('last_seen_at')->value('installed_version')}: ".self::countAdvisories($advisories->count()), [
                    $fixed === null ? null : "fixed in {$fixed}",
                    $new === 0 ? null : "{$new} new",
                    match ($muted) {
                        0 => null,
                        $advisories->count() => 'muted',
                        default => "{$muted} muted",
                    },
                ]];
            }),
            $this->packageRows($recoveries, function (string $package, Collection $recoveries) {
                $advisories = $recoveries->unique('advisory')->count();
                $failures = $recoveries->whereNotNull('since')
                    ->map(fn (array $recovery) => Date::parse($recovery['since'], 'UTC')->diffInSeconds(Date::parse($recovery['ok_since'], 'UTC')));

                $longest = $failures->max();

                return ["{$package}: ".self::countAdvisories($advisories).' no longer '.($advisories === 1 ? 'applies' : 'apply'), [
                    $longest === null ? null : 'failed for '.($failures->count() > 1 ? 'up to ' : '').Text::interval($longest),
                ]];
            }),
        ];
    }

    /**
     * Most severe first, then by name.
     *
     * @template TItem of array<mixed>
     *
     * @param  list<TItem>  $items  each with the `group` of an advisory
     * @param  Closure(string $package, Collection<int, TItem> $items): array{string, list<?string>}  $describe  the title and the details after the severity
     * @return list<DigestRow>
     */
    protected function packageRows(array $items, Closure $describe): array
    {
        return array_values((new Collection($items))
            ->groupBy('group.package')
            ->map(function (Collection $items, string $package) use ($describe) {
                $rank = (int) $items->min(function (array $item) {
                    $rank = array_search(data_get($item, 'group.severity'), self::SEVERITIES, true);

                    return $rank === false ? count(self::SEVERITIES) : $rank;
                });
                [$title, $details] = $describe($package, $items);

                return [
                    'rank' => $rank,
                    'package' => $package,
                    'title' => $title,
                    'note' => implode(' · ', array_filter([self::SEVERITIES[$rank] ?? 'unknown severity', ...$details])),
                ];
            })
            ->sortBy([['rank', 'asc'], ['package', 'asc']])
            ->map(fn (array $row) => ['title' => $row['title'], 'note' => $row['note'], 'path' => 'health'])
            ->all());
    }

    protected static function countAdvisories(int $count): string
    {
        return $count.($count === 1 ? ' security advisory' : ' security advisories');
    }

    /**
     * A warning, such as a skipped check, is unknown.
     *
     * @return array<string, Alert|false>
     */
    protected function checksInError(): array
    {
        $results = [];

        foreach (app(HealthQueries::class)->checks() as $check) {
            if ($check['status'] !== 'warning') {
                $results[$check['key']] = $check['status'] === 'error' ? new Alert(
                    subject: "Health check in error: {$check['label']}",
                    resolved: "Health check recovered: {$check['label']}",
                    message: $check['message'],
                    path: 'health',
                ) : false;
            }
        }

        return $results;
    }
}
