<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Alerts\AlertStatus;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Alerts\Mutes;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use stdClass;
use Throwable;

/**
 * Open alerts, keys cooling down after an alert, alerts resolved since the last digest and the muted keys: the page the
 * digest links to.
 *
 * @internal
 *
 * @phpstan-import-type StoredAlert from Monitor
 */
class AlertsController extends Controller
{
    public function __construct(Spyglass $spyglass, protected Mutes $mutes)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        $rows = $this->spyglass->connection()->table(Monitor::TABLE)
            ->orderBy('condition')
            ->orderBy('id')
            ->get();
        try {
            $mutes = $this->mutes->active();
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not read the muted alerts', $e);
            $mutes = new Collection;
        }

        $alert = fn (stdClass $row) => $this->alert($row, $mutes->has(Mutes::id($row->condition, $row->key_hash)));
        $open = $rows->where('status', AlertStatus::Failing->value)->map($alert)->values()->all();
        $conditions = app(Modules::class)->conditions()[0];
        $cooling = $rows->where('status', AlertStatus::Cooldown->value)->map(fn (stdClass $row) => [
            ...$alert($row),
            ...$this->cooldown($row, $conditions[$row->condition]->cooldown ?? null),
        ])->values()->all();
        $resolved = $rows->flatMap($this->recoveries(...))->values()->all();
        $muted = $mutes->map(fn (stdClass $mute) => (array) $mute)->values()->all();

        if (($report = $this->agent($request, 'Alerts', fn () => [
            'open' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['condition', 'key', 'key_hash', 'subject', 'severity', 'since', 'ok_since', 'muted'])), $open),
            'recently_alerted' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['condition', 'key', 'key_hash', 'subject', 'notified_at', 'cooldown_until', 'muted'])), $cooling),
            'resolved' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['condition', 'key', 'key_hash', 'resolved', 'since', 'ok_since'])), $resolved),
            'muted' => array_map(fn (array $mute) => array_intersect_key($mute, array_flip(['condition', 'key', 'key_hash', 'subject', 'until', 'created_at'])), $muted),
        ])) !== null) {
            return $report;
        }

        $mute = array_map(
            fn (string $duration, string $label) => Widget::action("mute-{$duration}", $label, "alerts/{condition}/{key_hash}/mute/{$duration}", menu: 'Mute'),
            ['24h', '7d', 'forever'],
            ['Mute for 24 hours', 'Mute for 7 days', 'Mute forever'],
        );

        return Widget::page('Alerts', [
            Widget::table('open', 'Open alerts', [
                Widget::field('link', 'Alert', 'link'),
                Widget::field('condition', 'Condition', 'code'),
                Widget::field('severity', 'Severity', 'tag', ['immediate' => 'error', 'digest' => 'info']),
                Widget::field('since', 'Failing since', 'datetime'),
                Widget::field('ok_since', 'Ok since', 'datetime'),
                Widget::field('muted', 'Muted', 'boolean'),
            ], $open, actions: $mute, empty: 'No open alerts.', note: 'An alert resolves once its key reads ok for '.Monitor::SETTLE.' minutes. A muted key is still evaluated and listed in the digest, never sent on a channel.'),
            Widget::table('recently_alerted', 'Recently alerted', [
                Widget::field('link', 'Alert', 'link'),
                Widget::field('condition', 'Condition', 'code'),
                Widget::field('notified_at', 'Last notified', 'datetime'),
                Widget::field('cooldown_until', 'Cooldown until', 'datetime'),
                Widget::field('muted', 'Muted', 'boolean'),
            ], $cooling, actions: $mute, empty: 'No key cooling down.', note: 'A key cooling down is not sent again until its cooldown expires; its failures meanwhile are counted in the digest.'),
            Widget::table('resolved', 'Resolved since the last digest', [
                Widget::field('resolved_link', 'Alert', 'link'),
                Widget::field('condition', 'Condition', 'code'),
                Widget::field('since', 'Failing since', 'datetime'),
                Widget::field('ok_since', 'Ok since', 'datetime'),
            ], $resolved, actions: $mute, empty: 'Nothing resolved since the last digest.'),
            Widget::table('muted', 'Muted keys', [
                Widget::field('subject', 'Alert', 'text'),
                Widget::field('condition', 'Condition', 'code'),
                Widget::field('created_at', 'Muted at', 'datetime'),
                Widget::field('until', 'Until', 'datetime'),
            ], $muted, actions: [Widget::action('unmute', 'Unmute', 'alerts/{condition}/{key_hash}/unmute')], empty: 'No muted keys.', note: 'A key without an end stays muted until unmuted.'),
        ]);
    }

    /**
     * Mutes a key of an open, cooling down or resolved alert, or changes how long a muted key stays muted.
     */
    public function mute(string $condition, string $hash, string $duration): Response
    {
        abort_unless(array_key_exists($duration, Mutes::DURATIONS), 404);

        $row = $this->spyglass->connection()->table(Monitor::TABLE)->where('condition', $condition)->where('key_hash', $hash)->first(['key', 'alert'])
            ?? $this->mutes->active()->get(Mutes::id($condition, $hash));

        abort_if($row === null, 404);

        $this->mutes->mute($condition, $row->key, Mutes::DURATIONS[$duration], $row->subject ?? json_decode($row->alert, true)['subject']);

        return response()->noContent();
    }

    public function unmute(string $condition, string $hash): Response
    {
        abort_unless($this->mutes->unmute($condition, $hash), 404);

        return response()->noContent();
    }

    /**
     * When a cooling down key was last notified, and until when it is not sent again.
     *
     * @return array{notified_at: ?string, cooldown_until: ?string}
     */
    protected function cooldown(stdClass $row, ?int $minutes): array
    {
        $notified = array_filter((array) json_decode($row->notified, true), is_string(...));
        $last = $notified === [] ? null : max($notified);

        return [
            'notified_at' => $last,
            'cooldown_until' => $last === null || $minutes === null ? null : Spyglass::stamp(Date::parse($last, 'UTC')->addMinutes($minutes)),
        ];
    }

    /**
     * The recoveries of a key the digest has yet to report, even while it fails again.
     *
     * @return list<array<string, mixed>>
     */
    protected function recoveries(stdClass $row): array
    {
        /** @var StoredAlert $alert */
        $alert = json_decode($row->alert, true);

        return array_map(fn (array $recovery) => [
            'condition' => $row->condition,
            'key' => $row->key,
            'key_hash' => $row->key_hash,
            'resolved' => $recovery['resolved'],
            'resolved_link' => Widget::link($recovery['resolved'], $recovery['path'] ?? ''),
            'since' => $recovery['since'],
            'ok_since' => $recovery['ok_since'],
        ], $alert['recovered'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    protected function alert(stdClass $row, bool $muted): array
    {
        /** @var StoredAlert $alert */
        $alert = json_decode($row->alert, true);

        return [
            'condition' => $row->condition,
            'key' => $row->key,
            'key_hash' => $row->key_hash,
            'subject' => $alert['subject'],
            'link' => Widget::link($alert['subject'], $alert['path'] ?? ''),
            'severity' => $alert['severity'] ?? 'immediate',
            'since' => $alert['since'] ?? null,
            'ok_since' => $alert['ok_since'] ?? null,
            'muted' => $muted,
        ];
    }
}
