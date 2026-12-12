<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Spyglass;

/**
 * @internal
 */
class HealthController extends Controller
{
    public function __construct(Spyglass $spyglass, protected HealthQueries $queries)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        if (($report = $this->agent($request, 'Health', fn (Reports $reports) => $reports->health())) !== null) {
            return $report;
        }

        $checks = $this->queries->checks();

        return Widget::page('Health', [
            Widget::table('checks', 'Checks', [
                Widget::field('label', 'Check'),
                Widget::field('status', 'Status', 'status', ['ok' => 'ok', 'info' => 'info', 'warning' => 'warning', 'error' => 'error']),
                Widget::field('value', 'Value'),
                Widget::field('message', 'Message'),
            ], array_map(fn (array $check) => [
                ...$check,
                'value' => $check['unit'] !== null && (is_int($check['value']) || is_float($check['value'])) ? "{$check['value']} {$check['unit']}" : $check['value'],
            ], $checks)),
            ...(Advisories::enabled() ? [$this->advisories(app(Advisories::class)->forDisplay($checks))] : []),
        ]);
    }

    /**
     * @param  ?list<array<string, mixed>>  $advisories  null when they cannot be read
     * @return array<string, mixed>
     */
    protected function advisories(?array $advisories): array
    {
        return Widget::table('advisories', 'Security advisories', [
            Widget::field('package', 'Package', 'code'),
            Widget::field('installed_version', 'Installed', 'code'),
            Widget::field('title', 'Advisory', width: 27),
            Widget::field('affected_versions', 'Affected', 'lines'),
            Widget::field('severity', 'Severity', 'tag', ['low' => 'info', 'medium' => 'warning', 'high' => 'error', 'critical' => 'error']),
            Widget::field('link', 'Link', 'link'),
            Widget::field('first_seen_at', 'First seen', 'datetime'),
        ], array_map(fn (array $advisory) => [
            ...$advisory,
            // One alternative a line: a version broken over lines is misread.
            'affected_versions' => preg_split('/\s*\|+\s*/', $advisory['affected_versions']),
            'link' => Widget::link($advisory['advisory_id'], $advisory['link']),
        ], $advisories ?? []), empty: $advisories === null
            ? 'The security advisories could not be read: see the Security advisories check.'
            : 'No known security advisory affects the installed packages.');
    }
}
