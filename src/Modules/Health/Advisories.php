<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\SafeMessage;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Throwable;
use UnexpectedValueException;

/**
 * Stored as `health` rows of `spyglass_groups`, which survive a cache flush. Only `refresh()` asks Packagist.
 *
 * @internal
 *
 * @phpstan-import-type CheckResult from HealthQueries
 *
 * @phpstan-type PackagistAdvisory array{advisoryId: string, title: string, affectedVersions: string, link?: ?string, cve?: ?string, severity?: ?string, reportedAt?: ?string}
 * @phpstan-type Advisory array{fingerprint: string, package: string, title: string, advisory_id: string, installed_version: string, affected_versions: string, link: ?string, cve: ?string, severity: ?string, reported_at: ?string, first_seen_at: string, last_seen_at: string}
 */
class Advisories
{
    public const string URL = 'https://packagist.org/api/security-advisories/';

    public const string UNREADABLE = 'could not be read: see the advisories check';

    /** Days after the last successful refresh before the check warns. */
    public const int STALE_AFTER = 2;

    protected const string KIND = 'health';

    protected const int TIMEOUT = 20;

    /** Package names per request: Packagist's PHP drops the form fields past `max_input_vars`, 1000 by default. */
    protected const int BATCH = 500;

    public function __construct(protected Spyglass $spyglass, protected Heartbeats $heartbeats) {}

    public static function enabled(): bool
    {
        // `Modules::enabled()` ignores the master switch, which must keep the package names off the network.
        return (bool) config('spyglass.enabled') && app(Modules::class)->isEnabled(HealthModule::name()) && (bool) HealthModule::config('advisories.enabled', false);
    }

    /**
     * Throws, storing nothing, when Packagist cannot be reached or answers any batch with something else. An advisory
     * whose affected versions cannot be read is discarded and logged, and a stored one is left as it is.
     *
     * @return list<Advisory>
     */
    public function refresh(): array
    {
        $installed = $this->installed();
        $answers = [];

        foreach (array_chunk(array_keys($installed), self::BATCH) as $names) {
            $response = $this->spyglass->ignore(fn () => Http::timeout(self::TIMEOUT)
                ->withUserAgent('laravel-spyglass')
                ->asForm()
                ->post(self::URL, ['packages' => $names])
                ->throw());

            // Only the packages of this batch: another batch answers for the others.
            $answers += array_intersect_key($this->payload($response->json()), array_flip($names));
        }

        $now = Spyglass::stamp(Date::now());
        $ignore = array_flip(array_map('strval', (array) HealthModule::config('advisories.ignore', [])));
        $rows = [];
        $unreadable = [];

        foreach ($answers as $package => $advisories) {
            foreach ($advisories as $advisory) {
                $id = $advisory['advisoryId'];
                $cve = $advisory['cve'] ?? null;

                if (! isset($installed[$package]) || isset($ignore[$id]) || ($cve !== null && isset($ignore[$cve]))) {
                    continue;
                }

                try {
                    if (! Semver::satisfies($installed[$package]['version'], $advisory['affectedVersions'])) {
                        continue;
                    }
                } catch (UnexpectedValueException) {
                    $unreadable[sha1($id.$package)][] = "{$id} ({$package}: {$advisory['affectedVersions']})";

                    continue;
                }

                // By fingerprint: an advisory listed twice would make the upsert touch one row twice, which PostgreSQL rejects.
                $rows[$fingerprint = sha1($id.$package)] = [
                    'kind' => self::KIND,
                    'fingerprint' => $fingerprint,
                    'source_type' => '',
                    'source_hash' => '',
                    'tag' => $package,
                    'message' => $advisory['title'],
                    'data' => json_encode([
                        'advisory_id' => $id,
                        'installed_version' => $installed[$package]['pretty'],
                        'affected_versions' => $advisory['affectedVersions'],
                        // Rendered as a link on the dashboard: only web addresses.
                        'link' => preg_match('#^https?://#i', $link = (string) ($advisory['link'] ?? '')) === 1 ? $link : null,
                        'cve' => $cve,
                        'severity' => $advisory['severity'] ?? null,
                        'reported_at' => $advisory['reportedAt'] ?? null,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                ];
            }
        }

        $this->spyglass->connection()->transaction(function () use ($rows, $unreadable) {
            $table = fn () => $this->spyglass->connection()->table(Sources::GROUPS);

            // A stored advisory whose constraint is unreadable now keeps its row as it was, even with a readable copy.
            if (($upserts = array_diff_key($rows, $unreadable)) !== []) {
                $table()->upsert(array_values($upserts), ['kind', 'fingerprint', 'source_type', 'source_hash'], ['tag', 'message', 'data', 'last_seen_at']);
            }

            $table()->where('kind', self::KIND)->whereNotIn('fingerprint', [...array_keys($rows), ...array_keys($unreadable)])->delete();
            $this->heartbeats->recordAdvisories();
        });

        if ($unreadable !== []) {
            Log::warning('Spyglass discarded security advisories with unreadable affected versions: '.implode(', ', array_merge(...array_values($unreadable))));
        }

        return $this->all();
    }

    /**
     * Never error: an advisory must not fail the health endpoint.
     */
    public function check(): Result
    {
        // The Spyglass connection has none of the timeouts of the health checks.
        if (! $this->spyglass->storageAvailable()) {
            return Result::warning(message: 'Skipped: the storage did not answer.');
        }

        try {
            $count = count($this->all());
            $age = $this->heartbeats->advisoriesAge();
        } catch (Throwable $e) {
            return Result::warning(message: Text::clip('Could not be read: '.$e::class.': '.SafeMessage::of($e), 1024));
        }

        $message = match (true) {
            $age === null => 'Never refreshed: run spyglass:advisories.',
            $age > self::STALE_AFTER * 86400 => 'Not refreshed for '.intdiv($age, 86400).' days.',
            default => null,
        };

        return $count === 0 && $message === null ? Result::ok($count) : Result::warning($count, $message);
    }

    /**
     * Null when they cannot be read. A storage that did not answer is never read: its connection has none of the
     * timeouts of the checks.
     *
     * @param  list<CheckResult>  $checks
     * @return list<Advisory>|null
     */
    public function forDisplay(array $checks): ?array
    {
        // The check's value, the number of advisories, is null exactly when it could not read them.
        if ((array_column($checks, 'value', 'key')['advisories'] ?? null) === null) {
            return null;
        }

        try {
            return $this->all();
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not read the security advisories', $e);

            return null;
        }
    }

    /**
     * @return list<Advisory>
     */
    public function all(): array
    {
        $rows = $this->spyglass->connection()->table(Sources::GROUPS)
            ->where('kind', self::KIND)
            ->orderBy('tag')
            ->orderBy('id')
            ->get(['fingerprint', 'tag', 'message', 'data', 'first_seen_at', 'last_seen_at'])
            ->all();

        return array_values(array_map(function (object $row) {
            $source = (array) json_decode((string) data_get($row, 'data'), true);

            return [
                'fingerprint' => (string) data_get($row, 'fingerprint'),
                'package' => (string) data_get($row, 'tag'),
                'title' => (string) data_get($row, 'message'),
                'advisory_id' => (string) ($source['advisory_id'] ?? ''),
                'installed_version' => (string) ($source['installed_version'] ?? ''),
                'affected_versions' => (string) ($source['affected_versions'] ?? ''),
                'link' => self::string($source['link'] ?? null),
                'cve' => self::string($source['cve'] ?? null),
                'severity' => self::string($source['severity'] ?? null),
                'reported_at' => self::string($source['reported_at'] ?? null),
                'first_seen_at' => (string) data_get($row, 'first_seen_at'),
                'last_seen_at' => (string) data_get($row, 'last_seen_at'),
            ];
        }, $rows));
    }

    /**
     * The first version none of the advisories affects, reached from the installed one through the exclusive upper bounds
     * of their ranges: Packagist splits them by minor version, so a single bound is often still affected. Every range
     * containing a version counts, else one without such a bound could be jumped over. Null when one of them has none, or
     * the advisories were refreshed against different installed versions.
     *
     * @param  array<array{installed_version: string, affected_versions: string}>  $advisories  of one package
     */
    public static function fixedVersion(array $advisories): ?string
    {
        $installed = array_unique(array_column($advisories, 'installed_version'));

        if (count($installed) !== 1) {
            return null;
        }

        $ranges = array_merge(...array_map(
            fn (array $advisory) => preg_split('/\s*\|\|?\s*/', trim($advisory['affected_versions'])) ?: [],
            array_values($advisories),
        ));
        $version = $installed[0];

        try {
            while (($matching = array_filter($ranges, fn (string $range) => Semver::satisfies($version, $range))) !== []) {
                $bounds = [];

                foreach ($matching as $range) {
                    // Without the stability flag, such as `@dev`, which is not part of the version.
                    if (! preg_match_all('/<(?![=>])\s*([^\s,@]+)/', $range, $found)) {
                        return null;
                    }

                    $bounds[] = Semver::sort($found[1])[0];
                }

                $version = Semver::rsort($bounds)[0];
            }
        } catch (UnexpectedValueException) {
            return null;
        }

        return $version === $installed[0] ? null : $version;
    }

    protected static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return array<string, array{pretty: string, version: string}> by name, `version` normalized
     */
    protected function installed(): array
    {
        $packages = [];

        foreach (InstalledVersions::getAllRawData() as $data) {
            foreach ($data['versions'] as $name => $package) {
                if ($name !== $data['root']['name'] && ! $package['dev_requirement'] && isset($package['version'], $package['pretty_version']) && ($package['type'] ?? null) !== 'metapackage') {
                    $packages[$name] ??= ['pretty' => $package['pretty_version'], 'version' => $package['version']];
                }
            }
        }

        ksort($packages);

        return $packages;
    }

    /**
     * @return array<string, list<PackagistAdvisory>>
     */
    protected function payload(mixed $json): array
    {
        $advisories = is_array($json) ? ($json['advisories'] ?? null) : null;

        if (! is_array($advisories)) {
            throw new UnexpectedValueException('Packagist answered without a list of security advisories.');
        }

        foreach ($advisories as $package => $list) {
            if (! is_string($package) || ! is_array($list) || ! array_is_list($list)) {
                throw new UnexpectedValueException('Packagist answered with an invalid list of security advisories.');
            }

            foreach ($list as $advisory) {
                if (! is_array($advisory) || ! is_string($advisory['advisoryId'] ?? null) || ! is_string($advisory['title'] ?? null) || ! is_string($advisory['affectedVersions'] ?? null)
                    || array_filter(array_intersect_key($advisory, array_flip(['link', 'cve', 'severity', 'reportedAt'])), fn ($value) => $value !== null && ! is_string($value)) !== []) {
                    throw new UnexpectedValueException('Packagist answered with an invalid security advisory.');
                }
            }
        }

        /** @var array<string, list<PackagistAdvisory>> $advisories */
        return $advisories;
    }
}
