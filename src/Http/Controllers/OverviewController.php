<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Modules;

/**
 * The home page: what needs attention in each enabled module.
 *
 * @internal
 */
class OverviewController extends Controller
{
    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        if (($report = $this->agent($request, 'Spyglass status', fn (Reports $reports) => $reports->status($this->since($request)))) !== null) {
            return $report;
        }

        $metrics = [];
        $groups = [];

        $modules = app(Modules::class);
        // Read before the hooks run: a hook can disable its module, which then still needs its label.
        $classes = $modules->enabled();
        [$overviews, $failures] = $modules->overview();

        foreach ($overviews as $overview) {
            array_push($metrics, ...$overview['metrics'] ?? []);

            if (isset($overview['group'])) {
                $groups[] = $overview['group'];
            }
        }

        // Shown, not left out: a missing card would read as nothing needing attention.
        foreach ($failures as $name => $e) {
            $this->spyglass->report("Spyglass could not read the overview of the {$name} module", $e);
            $metrics[] = Widget::metric("{$name}_unavailable", $classes[$name]::label(), 'Unavailable', tone: 'error');
        }

        return Widget::page('Overview', [...$metrics, ...$groups]);
    }
}
