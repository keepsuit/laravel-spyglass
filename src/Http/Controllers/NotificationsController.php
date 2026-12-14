<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Notifications\NotificationQueries;
use Keepsuit\Spyglass\Modules\Notifications\NotificationsModule;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\JobName;

/**
 * @internal
 */
class NotificationsController extends Controller
{
    public function __construct(Spyglass $spyglass, protected NotificationQueries $queries)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        $rules = ['outcome' => 'in:'.implode(',', array_keys(NotificationsModule::OUTCOMES)), 'class' => 'max:255', 'channel' => 'max:255', 'scope' => ''];

        $report = $this->agent($request, 'Mail and notification sends', function (Reports $reports) use ($request, $rules) {
            $filters = $this->filters($request, $rules);

            return $reports->notifications($this->since($request), $filters['outcome'] ?? null, $filters['class'] ?? null, $filters['channel'] ?? null, $filters['scope'] ?? null, $this->limit($request));
        });

        if ($report !== null) {
            return $report;
        }

        $full = NotificationsModule::config('recipients', 'masked') === 'full';
        $filters = $this->filters($request, ['range' => 'in:'.implode(',', array_keys(self::HOURS)), ...$rules, ...($full ? ['recipient' => 'max:255'] : [])]);
        $range = $filters['range'] ?? '24h';
        $from = Buckets::start(self::HOURS[$range], Buckets::HOUR);
        // The counts know only the outcome, the class and the scope of a send.
        $countFilters = array_filter(['outcome' => $filters['outcome'] ?? null, 'class' => $filters['class'] ?? null, 'scope' => $filters['scope'] ?? null], fn ($value) => $value !== null);
        $listFilters = array_filter(['channel' => $filters['channel'] ?? null, 'recipient' => $filters['recipient'] ?? null], fn ($value) => $value !== null);
        $sends = $this->queries->sends([...$countFilters, ...$listFilters, 'from' => $from], page: $this->page($request));
        $rows = array_map(fn (array $row) => [...$row, 'class' => JobName::link($row['class']), 'channel' => JobName::link($row['channel'])], array_map(NotificationsModule::row(...), $this->rows($sends->items())));
        $keys = array_keys(NotificationsModule::OUTCOMES);

        return Widget::page('Notifications', [
            Widget::series('counted', 'Sends per hour', 'bucket', array_map(fn (string $outcome) => ['key' => $outcome, 'label' => NotificationsModule::OUTCOMES[$outcome], 'tone' => NotificationsModule::TONES[$outcome]], $keys),
                Buckets::fill($this->queries->hourly($from, $countFilters), $from, Buckets::HOUR, $keys), ['range', 'outcome', 'class', 'scope'], style: 'bars', note: 'Every send, also those past the cap of the list.', step: Buckets::HOUR),
            Widget::table('classes', 'Most sent', [
                Widget::field('class', 'Class', 'link'),
                ...array_map(fn (string $outcome) => Widget::field($outcome, NotificationsModule::OUTCOMES[$outcome], 'number'), $keys),
                Widget::field('total', 'Total', 'number'),
            ], array_map(
                fn (array $row) => [...$row, 'class' => JobName::link($row['class'], 'notifications?'.http_build_query([...$filters, 'class' => $row['class']]))],
                $this->queries->classes($from, $countFilters),
            ), filters: ['range', 'outcome', 'class', 'scope'], empty: 'No sends in the range.'),
            Widget::table('sends', 'Sends', [
                Widget::field('recorded_at', 'At', 'datetime'),
                Widget::field('outcome', 'Outcome', 'tag', NotificationsModule::TONES),
                Widget::field('class', 'Class', 'link'),
                Widget::field('channel', 'Channel', 'link'),
                // Masked recipients tell too little to earn a column.
                ...($full ? [Widget::field('recipients', 'Recipients')] : []),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('scope_label', 'Scope'),
            ], $rows, $sends, link: 'notifications/{id}', filters: ['range', 'outcome', 'class', 'channel', ...($full ? ['recipient'] : []), 'scope'], note: NotificationsModule::NOTE),
        ], [
            $this->rangeFilter($range),
            Widget::filter('outcome', 'Outcome', $filters['outcome'] ?? null, NotificationsModule::OUTCOMES),
            Widget::filter('class', 'Class', $filters['class'] ?? null, suggestions: array_map(fn (string $class) => JobName::link($class)['label'] ?? $class, $this->suggestions($this->queries->classNames()))),
            Widget::filter('channel', 'Channel', $filters['channel'] ?? null),
            ...($full ? [Widget::filter('recipient', 'Recipient', $filters['recipient'] ?? null)] : []),
            Widget::filter('scope', 'Scope', $filters['scope'] ?? null, suggestions: $this->suggestions($this->queries->scopes(), scopes: true)),
        ]);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function show(Request $request, int $id): array|Response
    {
        $report = $this->agent($request, 'Mail or notification send', fn (Reports $reports) => $reports->notification($id));

        if ($report !== null) {
            return $report;
        }

        $send = $this->queries->send($id);

        abort_if($send === null, 404);

        $send = NotificationsModule::row($this->rows([$send])[0]);

        return Widget::page((string) $send['message'], [
            Widget::details('send', 'Send', [
                Widget::field('recorded_at', 'At', 'datetime'),
                Widget::field('outcome', 'Outcome', 'tag', NotificationsModule::TONES),
                Widget::field('class', 'Class', 'code'),
                Widget::field('channel', 'Channel', 'code'),
                Widget::field('subject', 'Subject'),
                Widget::field('recipients', 'Recipients'),
                Widget::field('notifiable', 'Notifiable', 'code'),
                Widget::field('mailer', 'Mailer', 'code'),
                Widget::field('exception', 'Exception', 'link'),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('source_id', 'Source id'),
                Widget::field('scope_label', 'Scope'),
                Widget::field('context', 'Context', 'json'),
            ], [...$send, 'exception' => $this->exceptionLink($send['exception'], $send['fingerprint'])], prompt: "notifications/{$id}?format=agent-markdown"),
        ]);
    }
}
