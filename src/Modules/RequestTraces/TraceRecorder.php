<?php

namespace Keepsuit\Spyglass\Modules\RequestTraces;

use Carbon\CarbonInterface;
use GuzzleHttp\TransferStats;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallsModule;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;
use Keepsuit\Spyglass\Support\JobName;
use Keepsuit\Spyglass\Support\SafeMessage;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Records the trace events of a candidate request, then keeps or discards its request trace once it terminates.
 *
 * @internal
 *
 * @phpstan-import-type Rule from TraceRules
 */
final class TraceRecorder
{
    /** Uuid of the candidate request: null while the current request is not one. */
    private ?string $uuid = null;

    private ?Request $request = null;

    private ?Response $response = null;

    /** @var list<Rule> rules whose pattern matched, checked for user and scope at the end */
    private array $rules = [];

    /** Chosen by `Spyglass::traceWhen()`. */
    private bool $forced = false;

    private float $start = 0;

    private ?CarbonInterface $startedAt = null;

    /** @var list<array<string, mixed>> */
    private array $events = [];

    private int $dropped = 0;

    public function __construct(private readonly TraceRules $traceRules = new TraceRules) {}

    public function routeMatched(RouteMatched $event): void
    {
        // Routed again, as by `Route::dispatch()`: still the same request.
        if ($event->request === $this->request) {
            return;
        }

        $this->reset();

        // A rule matching everything must not spend its traces on the dashboard's own polling.
        if (str_starts_with((string) $event->route->getName(), 'spyglass.')) {
            return;
        }

        [$rules, $forced] = Spyglass::ignore(function () use ($event) {
            try {
                return [RequestTracesModule::rules() ? $this->traceRules->matching($event->request, $event->route) : [], Spyglass::shouldTrace($event->request)];
            } catch (Throwable $e) {
                Spyglass::report('Spyglass failed to choose the requests to trace', $e);

                return [[], false];
            }
        });

        if ($rules === [] && ! $forced) {
            return;
        }

        $this->uuid = (string) Str::uuid();
        $this->request = $event->request;
        $this->rules = $rules;
        $this->forced = $forced;
        $this->start = microtime(true);
        $this->startedAt = Date::now();
        app(Sources::class)->traceRequest($this->uuid);
    }

    public function queryExecuted(QueryExecuted $event): void
    {
        // The dedicated connection of the Spyglass tables. On SQLite Spyglass shares the application's: its own
        // queries run while it ignores.
        if ($this->uuid === null || $event->connectionName === 'spyglass') {
            return;
        }

        $this->record('query', $event->sql, $event->time, [
            'connection' => $event->connectionName,
            'bindings' => $this->bindings($event),
        ]);
    }

    /**
     * Log messages at every level, and the exceptions Laravel logs once reported.
     */
    public function messageLogged(MessageLogged $event): void
    {
        if ($this->uuid === null) {
            return;
        }

        $exception = $event->context['exception'] ?? null;

        if (! $exception instanceof Throwable) {
            $this->record('log', $event->message, null, ['level' => $event->level]);

            return;
        }

        $fingerprint = Spyglass::ignore(function () use ($exception) {
            try {
                return ExceptionFingerprint::for($exception);
            } catch (Throwable $e) {
                Spyglass::report('Spyglass failed to fingerprint an exception of a request trace', $e);

                return null;
            }
        });

        $this->record('exception', $exception::class.': '.SafeMessage::of($exception), null, ['fingerprint' => $fingerprint]);
    }

    public function responseReceived(ResponseReceived $event): void
    {
        $stats = $event->response->transferStats;
        $this->call($event->request, (string) $event->response->status(), $stats instanceof TransferStats ? $stats->getTransferTime() : null);
    }

    public function connectionFailed(ConnectionFailed $event): void
    {
        $this->call($event->request, 'connection', null);
    }

    public function messageSent(MessageSent $event): void
    {
        if ($this->uuid === null || ! ($message = $event->sent->getOriginalMessage()) instanceof Email) {
            return;
        }

        $recipients = array_map(fn (Address $address) => $address->getAddress(), [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()]);

        $this->record('mail', (string) $message->getSubject(), null, ['recipients' => $recipients]);
    }

    public function jobQueued(JobQueued $event): void
    {
        if ($this->uuid === null) {
            return;
        }

        $this->record('job', JobName::from($event->payload()).' on '.$event->connectionName.':'.($event->queue ?? 'default'), null);
    }

    public function requestHandled(RequestHandled $event): void
    {
        if ($this->uuid !== null && $event->request === $this->request) {
            $this->response = $event->response;
        }
    }

    /**
     * Keep or discard the request trace of the request that ends, and stop recording.
     */
    public function terminate(): void
    {
        if ($this->uuid === null) {
            return;
        }

        try {
            $row = Spyglass::ignore(function () {
                try {
                    return $this->keep();
                } catch (Throwable $e) {
                    Spyglass::report('Spyglass failed to keep a request trace', $e);

                    return null;
                }
            });

            if ($row !== null) {
                Spyglass::insert(RequestTracesModule::ENTRIES, $row);
            }
        } finally {
            $this->reset();
        }
    }

    public function reset(): void
    {
        if ($this->uuid !== null) {
            app(Sources::class)->traceRequest(null);
        }

        $this->uuid = $this->request = $this->response = $this->startedAt = null;
        $this->rules = $this->events = [];
        $this->forced = false;
        $this->dropped = 0;
    }

    private function call(HttpRequest $request, string $status, ?float $seconds): void
    {
        if ($this->uuid === null) {
            return;
        }

        try {
            $uri = $request->toPsrRequest()->getUri();
            $query = Text::maskQuery($uri->getQuery(), (array) HttpCallsModule::config('query_allowlist', []));
            $host = $uri->getHost().($uri->getPort() === null ? '' : ':'.$uri->getPort());
        } catch (Throwable $e) {
            Spyglass::report('Spyglass failed to trace an HTTP call', $e);

            return;
        }

        $this->record('http', strtoupper($request->method()).' '.$host.($uri->getPath() === '' ? '/' : $uri->getPath()).($query === '' ? '' : "?{$query}").' '.$status, $seconds === null ? null : $seconds * 1000, [
            'status' => is_numeric($status) ? (int) $status : $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function record(string $type, string $text, ?float $durationMs, array $extra = []): void
    {
        if (Spyglass::isIgnoring()) {
            return;
        }

        if (count($this->events) >= (int) RequestTracesModule::config('max_events', 500)) {
            $this->dropped++;

            return;
        }

        $this->events[] = [
            // When it started: events are reported once they end.
            'at' => round(max(0, (microtime(true) - $this->start) * 1000 - ($durationMs ?? 0)), 1),
            'type' => $type,
            'text' => Text::clip($text, 2000),
            'duration_ms' => $durationMs === null ? null : round($durationMs, 1),
            ...$extra,
        ];
    }

    /**
     * Bindings as given, strings cut at 256 characters and binary values replaced with their size.
     *
     * @return list<mixed>
     */
    private function bindings(QueryExecuted $event): array
    {
        $bindings = array_slice(array_values($event->connection->prepareBindings($event->bindings)), 0, 100);

        return array_map(fn (mixed $value) => match (true) {
            ! is_string($value) => is_scalar($value) || $value === null ? $value : get_debug_type($value),
            ! mb_check_encoding($value, 'UTF-8') => '<binary '.strlen($value).' bytes>',
            default => Text::clip($value, 256),
        }, $bindings);
    }

    /**
     * The row of the request trace, or null to discard it.
     *
     * @return array<string, mixed>|null
     */
    private function keep(): ?array
    {
        $request = $this->request;
        $response = $this->response;

        if ($request === null || $response === null) {
            return null;
        }

        $userId = $this->userId();
        $scope = Spyglass::captureContext()['scope'];
        $rule = Arr::first($this->rules, fn (array $rule) => ($rule['user_id'] === null || $rule['user_id'] === $userId) && ($rule['scope'] === null || $rule['scope'] === $scope));

        if (($rule === null && ! $this->forced) || ! Spyglass::shouldKeepTrace($request, $response)) {
            return null;
        }

        // Before the rule's count: under load the minute's limit discards often, a full rule only until its cache is cleared.
        if (! $this->traceRules->admit((int) RequestTracesModule::config('per_minute', 10))) {
            return null;
        }

        if ($rule !== null && ! $this->traceRules->take($rule['id'])) {
            if (! $this->forced) {
                return null;
            }

            $rule = null;
        }

        $source = app(Sources::class)->current();
        $body = [
            // First, holding integers: the list reads them from the start of the body.
            'duration_ms' => (int) round((microtime(true) - $this->start) * 1000),
            'events' => count($this->events),
            'dropped' => $this->dropped,
            'rule_id' => $rule['id'] ?? null,
            'rule' => $rule['pattern'] ?? null,
            'headers' => $this->headers($request),
            'body' => RequestTracesModule::config('capture_body', false) ? $this->body($request) : null,
            'timeline' => $this->events,
        ];

        return [
            'kind' => 'request-traces',
            'fingerprint' => sha1($source['name']),
            'tag' => (string) $response->getStatusCode(),
            'message' => Text::clip($request->getMethod().' /'.ltrim($request->path(), '/')),
            'body' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'recorded_at' => Spyglass::stamp($this->startedAt ?? Date::now()),
            'user_id' => $userId,
            ...Arr::except($source, 'name'),
        ];
    }

    private function userId(): ?string
    {
        try {
            $id = Auth::id();

            return $id === null ? null : Text::clip((string) $id, 191);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $masked = array_map(strtolower(...), (array) RequestTracesModule::config('mask_headers'));
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[$name] = in_array(strtolower($name), $masked, true) ? '***' : Text::clip(implode(', ', array_map(strval(...), $values)), 1000);
        }

        return $headers;
    }

    /**
     * The masked body, cut as text past 16 KB.
     */
    private function body(Request $request): mixed
    {
        $input = $request->isJson() ? $request->json()->all() : $request->request->all();
        $body = $this->mask(array_replace_recursive($input, $request->files->all()), array_map(strtolower(...), (array) RequestTracesModule::config('mask_keys')));
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return strlen($json) > 16384 ? Text::clip(mb_strcut($json, 0, 16384, 'UTF-8'), 16384) : $body;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string>  $keys  lowercase
     * @return array<array-key, mixed>
     */
    private function mask(array $values, array $keys): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                is_string($key) && in_array(strtolower($key), $keys, true) => '***',
                $value instanceof UploadedFile => ['name' => $value->getClientOriginalName(), 'type' => $value->getClientMimeType(), 'size' => $value->getSize()],
                is_array($value) => $this->mask($value, $keys),
                is_scalar($value) || $value === null => $value,
                default => get_debug_type($value),
            };
        }

        return $values;
    }
}
