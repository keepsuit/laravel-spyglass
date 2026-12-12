<?php

namespace Keepsuit\Spyglass\Modules\HttpCalls;

use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\Sources;

/**
 * @internal
 */
class HttpCallsModule extends Module
{
    public const string ENTRIES = Sources::ENTRIES;

    public static function name(): string
    {
        return 'http-calls';
    }

    public function boot(): void
    {
        $recorder = new CallRecorder;

        Event::listen(ResponseReceived::class, $recorder->responseReceived(...));
        Event::listen(ConnectionFailed::class, $recorder->connectionFailed(...));
        EntryCap::onLifecycle($recorder->cap->restart(...));
    }

    /**
     * The key of a call group: its method, host and status (`connection` for a connection failure).
     */
    public static function signature(string $method, string $host, string $status): string
    {
        return sha1("{$method}|{$host}|{$status}");
    }
}
