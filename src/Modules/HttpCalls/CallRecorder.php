<?php

namespace Keepsuit\Spyglass\Modules\HttpCalls;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Throwable;
use WeakMap;

/**
 * Records the failed calls of Laravel's HTTP client: never a body or a header, and the query string masked.
 *
 * @internal
 */
class CallRecorder
{
    /** @var WeakMap<object, string>|null the ref of each stored failed call, by its response or connection exception */
    protected static ?WeakMap $refs = null;

    public function __construct(public readonly EntryCap $cap = new EntryCap) {}

    /**
     * The ref of the stored failed call that `$e`, or one of its previous exceptions, was thrown for.
     */
    public static function ref(Throwable $e): ?string
    {
        for ($current = $e; $current !== null && static::$refs !== null; $current = $current->getPrevious()) {
            $key = $current instanceof RequestException ? $current->response : $current;

            if (isset(static::$refs[$key])) {
                return static::$refs[$key];
            }
        }

        return null;
    }

    public function responseReceived(ResponseReceived $event): void
    {
        $status = $event->response->status();

        if ($status >= (int) HttpCallsModule::config('min_status', 500)) {
            // An `on_stats` callback can replace the stats with whatever it returns.
            $stats = $event->response->transferStats;
            $seconds = $stats instanceof TransferStats ? $stats->getTransferTime() : null;
            $this->record($event, (string) $status, $seconds);
        }
    }

    public function connectionFailed(ConnectionFailed $event): void
    {
        // The exception's message embeds the whole URL, query included: only the handler's timing is read from it.
        // Guzzle 8 exceptions carry no handler context.
        $previous = $event->exception->getPrevious();
        $seconds = $previous instanceof ConnectException && method_exists($previous, 'getHandlerContext') ? ($previous->getHandlerContext()['total_time'] ?? null) : null;

        $this->record($event, 'connection', is_numeric($seconds) ? (float) $seconds : null);
    }

    protected function record(ResponseReceived|ConnectionFailed $event, string $status, ?float $seconds): void
    {
        if (Spyglass::isIgnoring()) {
            return;
        }

        // Guarded: the cache and the context resolver run application code, which can make calls in turn.
        $call = Spyglass::ignore(function () use ($event, $status, $seconds) {
            try {
                $uri = $event->request->toPsrRequest()->getUri();
                $method = strtoupper($event->request->method());
                // The port only when it is not the scheme's default, which PSR-7 leaves out.
                $host = Text::clip($uri->getHost().($uri->getPort() === null ? '' : ':'.$uri->getPort()), 255);
                $path = Text::clip($uri->getPath() === '' ? '/' : $uri->getPath());
                $query = Text::maskQuery($uri->getQuery(), (array) HttpCallsModule::config('query_allowlist', []));
                $fingerprint = HttpCallsModule::fingerprint($method, $host, $status);
                $source = app(Sources::class)->current();

                return [
                    'fingerprint' => $fingerprint,
                    'source' => $source,
                    'admitted' => $this->cap->admit('spyglass:http-call:', implode('|', [$fingerprint, $source['scope'], $source['source_type'], $source['name']])),
                    'message' => Text::clip("{$method} {$host}{$path}".($query === '' ? '' : "?{$query}")),
                    'body' => [
                        'method' => $method,
                        'host' => $host,
                        'path' => $path,
                        'query' => $query === '' ? null : $query,
                        'status' => is_numeric($status) ? (int) $status : $status,
                        'duration_ms' => $seconds === null ? null : (int) round($seconds * 1000),
                    ],
                ];
            } catch (Throwable $e) {
                Spyglass::report('Spyglass failed to record a failed HTTP call', $e);

                return null;
            }
        });

        if ($call === null || $call['admitted'] === null) {
            return;
        }

        // Counted even when throttled, so the sources of a call group are exact.
        app(Sources::class)->count('http-calls', $call['fingerprint'], $call['source']);

        if ($call['admitted']) {
            $ref = (string) Str::ulid();
            static::$refs ??= new WeakMap;
            static::$refs[$event instanceof ResponseReceived ? $event->response : $event->exception] = $ref;

            Spyglass::insert(HttpCallsModule::ENTRIES, [
                'kind' => 'http-calls',
                'fingerprint' => $call['fingerprint'],
                'tag' => $status,
                'message' => $call['message'],
                'body' => json_encode($call['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'recorded_at' => Spyglass::stamp(Date::now()),
                'ref' => $ref,
                ...Arr::except($call['source'], ['route', 'name']),
            ]);
        }
    }
}
