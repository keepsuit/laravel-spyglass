<?php

namespace Workbench\App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTracesModule;
use RuntimeException;

class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Before Spyglass boots its modules.
        config(['spyglass.modules.'.RequestTracesModule::class.'.enabled' => true]);
    }

    public function boot(): void
    {
        Gate::define('viewSpyglass', fn ($user = null) => true);

        config(['spyglass.context' => ['tenant_id']]);

        Spyglass::resolveScopeUsing(fn (array $context) => isset($context['tenant_id']) ? "tenant:{$context['tenant_id']}" : null);
        Spyglass::resolveScopeLabelsUsing(fn (array $scopes) => array_combine($scopes, array_map(
            fn (string $scope) => ucfirst(substr($scope, strlen('tenant:'))).' store',
            $scopes,
        )));

        Spyglass::traceWhen(fn (Request $request) => $request->boolean('trace'));

        // Requests to trace: `?tenant=acme` sets the scope, `?fail=1` throws, `?trace=1` goes through traceWhen().
        Route::middleware('web')->get('/demo/orders/{order}', function (Request $request, string $order) {
            if ($request->filled('tenant')) {
                Context::add('tenant_id', $request->query('tenant'));
            }

            DB::select('select ? as id', [$order]);
            Log::info("Order {$order} viewed");

            if ($request->boolean('fail')) {
                throw new RuntimeException("Order {$order} is out of stock");
            }

            return "Order {$order}";
        })->name('demo.orders.show');
    }
}
