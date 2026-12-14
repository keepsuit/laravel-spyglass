<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Tests\Fixtures\OrderShipped;
use Keepsuit\Spyglass\Tests\Fixtures\WithNotificationsAndRequestTracesModules;

uses(WithNotificationsAndRequestTracesModules::class);

it('lists the sends recorded during a traced request, linked to their page', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    Spyglass::traceWhen(fn ($request) => $request->is('checkout'));
    Route::get('/checkout', fn () => Mail::to('anna@example.com')->send(new OrderShipped) ? 'ok' : 'ok');

    $this->get('/checkout')->assertOk();
    Spyglass::flush();

    $uuid = $this->getJson('/spyglass/api/request-traces?format=agent')->assertOk()->json('items.0.uuid');
    $page = $this->getJson("/spyglass/api/request-traces/{$uuid}")->assertOk()->json();
    $entries = collect($page['widgets'])->firstWhere('key', 'entries')['rows'];
    $report = $this->getJson("/spyglass/api/request-traces/{$uuid}?format=agent")->assertOk()->json('entries');

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['kind'])->toBe('Send')
        ->and($entries[0]['entry']['label'])->toBe('Your order shipped')
        ->and($entries[0]['entry']['url'])->toMatch('/^notifications\/\d+$/')
        ->and($report[0])->toMatchArray(['kind' => 'notifications', 'level' => 'sent', 'message' => 'Your order shipped']);
});
