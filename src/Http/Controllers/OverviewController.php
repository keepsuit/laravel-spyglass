<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;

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

        foreach ($this->spyglass->modules() as $module) {
            $overview = $module->overview();
            array_push($metrics, ...$overview['metrics'] ?? []);

            if (isset($overview['group'])) {
                $groups[] = $overview['group'];
            }
        }

        return Widget::page('Overview', [...$metrics, ...$groups]);
    }
}
