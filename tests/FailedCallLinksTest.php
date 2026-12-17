<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\WithExceptionsAndHttpCallsModules;

uses(WithExceptionsAndHttpCallsModules::class);

function linkedWidget(array $page, string $key): array
{
    return collect($page['widgets'])->flatMap(fn (array $widget) => [$widget, ...($widget['widgets'] ?? [])])->firstWhere('key', $key)
        ?? throw new RuntimeException("No widget [{$key}].");
}

it('links an exception thrown for a stored failed call to the call, and back', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    Http::fake([
        'api.stripe.com/*' => Http::response('', 503),
        'api.mailer.io/*' => fn (Request $request) => Create::rejectionFor(new ConnectException('cURL error 28: timed out', $request->toPsrRequest())),
    ]);

    try {
        Http::get('https://api.stripe.com/v1/charges')->throw();
    } catch (RequestException $e) {
        // Wrapped by the application: the call is found through the previous exception.
        report(new LogicException('Charge failed', previous: $e));
    }

    try {
        Http::post('https://api.mailer.io/send');
    } catch (ConnectionException $e) {
        report($e);
    }

    report(new RuntimeException('Unrelated'));
    Spyglass::flush();

    $calls = DB::table(Sources::ENTRIES)->where('kind', 'http-calls')->get()->keyBy('tag')->map(fn (object $call) => (array) $call);
    $occurrences = DB::table(Sources::ENTRIES)->where('kind', 'exceptions')->pluck('ref', 'message');

    expect($calls->pluck('ref')->filter()->unique())->toHaveCount(2)
        ->and($occurrences->all())->toEqual([
            'Charge failed' => $calls['503']['ref'],
            'Unrelated' => null,
            'cURL error 28: timed out' => $calls['connection']['ref'],
        ]);

    $fingerprint = DB::table(Sources::ENTRIES)->where('message', 'Charge failed')->value('fingerprint');
    $rows = linkedWidget($this->getJson("/spyglass/api/exceptions/{$fingerprint}")->assertOk()->json(), 'occurrences')['rows'];
    $details = collect(linkedWidget($this->getJson("/spyglass/api/http-calls/{$calls['503']['id']}")->assertOk()->json(), 'call')['items'])->pluck('value', 'key');

    expect($rows[0]['failed_call'])->toBe(['label' => 'View failed call', 'url' => "http-calls/{$calls['503']['id']}"])
        ->and($details['exception'])->toBe(['label' => LogicException::class, 'url' => "exceptions/{$fingerprint}"]);
});
