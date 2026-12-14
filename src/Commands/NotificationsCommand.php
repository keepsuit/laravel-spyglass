<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Modules\Notifications\NotificationsModule;

class NotificationsCommand extends ReportCommand
{
    protected $signature = 'spyglass:notifications {id? : Show this send} {--since=24h} {--outcome= : sent, failed or skipped} {--class=} {--channel=} {--scope=} {--limit=20} {--json}';

    protected $description = 'List the mail and notification sends recorded by Spyglass, newest first, or show one, without their recipients';

    protected ?string $module = 'notifications';

    protected string $title = 'Mail and notification sends';

    protected function build(Reports $reports): array
    {
        if (($id = $this->argument('id')) !== null) {
            $this->title = 'Mail or notification send';

            return (ctype_digit($id) ? $reports->notification((int) $id) : null) ?? throw new InvalidArgumentException("No mail or notification send [{$id}].");
        }

        $outcome = $this->text($this->option('outcome'));

        if ($outcome !== null && ! isset(NotificationsModule::OUTCOMES[$outcome])) {
            throw new InvalidArgumentException('--outcome must be sent, failed or skipped.');
        }

        return $reports->notifications(
            $this->since($this->option('since')),
            $outcome,
            $this->text($this->option('class')),
            $this->text($this->option('channel')),
            $this->text($this->option('scope')),
            $this->limit($this->option('limit')),
        );
    }
}
