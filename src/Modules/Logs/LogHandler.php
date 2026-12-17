<?php

namespace Keepsuit\Spyglass\Modules\Logs;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\SafeMessage;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Always lets the record bubble to the other handlers of the stack.
 *
 * @internal
 */
class LogHandler extends AbstractHandler
{
    protected EntryCap $cap;

    public function __construct(int|string|Level $level)
    {
        parent::__construct($level);

        $this->cap = new EntryCap;
    }

    public function startLifecycle(): void
    {
        $this->cap->restart();
    }

    public function handle(LogRecord $record): bool
    {
        // Spyglass logs its own failures while ignoring: they reach the other channels only.
        if (! $this->isHandling($record) || Spyglass::isIgnoring()) {
            return false;
        }

        $exception = $record->context['exception'] ?? null;

        // Laravel logs a reported exception right after the exceptions module recorded it.
        if ($exception instanceof Throwable && ExceptionsModule::recorded($exception)) {
            return false;
        }

        // Guarded: the cache, the context resolver and objects in the record context run application code that can log in turn.
        $result = Spyglass::ignore(function () use ($record, $exception) {
            try {
                $exception = $exception instanceof Throwable ? $exception : null;
                $source = app(Sources::class)->current($exception);

                // A message can embed the exception's, as Laravel's log of a reported exception does: a query error's carries the bindings.
                $message = Text::clip($exception !== null && $exception->getMessage() !== ''
                    ? str_replace($exception->getMessage(), SafeMessage::of($exception), $record->message)
                    : $record->message);
                $level = $record->level->toPsrLogLevel();
                $key = implode('|', [$level, $message, $source['scope'], $source['source_type'], $source['name']]);

                // Per source too: a frequent one must not hide the entries of a task or a job.
                $admitted = $this->cap->admit('spyglass:log:', $key);

                return [
                    'level' => $level,
                    'message' => $message,
                    'source' => $source,
                    'admitted' => $admitted,
                    'log_context' => ! $admitted || $record->context === [] ? null : Text::clip($this->encode($record->context)),
                ];
            } catch (Throwable $e) {
                Spyglass::report('Spyglass failed to record a log entry', $e);

                return null;
            }
        });

        if ($result === null || $result['admitted'] === null) {
            return false;
        }

        // Counted even when throttled, so the sources of a message are exact.
        app(Sources::class)->count('logs', LogsModule::fingerprint($result['level'], $result['message']), $result['source']);

        if ($result['admitted']) {
            Spyglass::insert(LogsModule::ENTRIES, [
                'kind' => 'logs',
                'fingerprint' => LogsModule::fingerprint($result['level'], $result['message']),
                'tag' => $result['level'],
                'message' => $result['message'],
                'body' => $result['log_context'],
                'recorded_at' => Spyglass::stamp(Date::now()),
                ...Arr::except($result['source'], ['route', 'name']),
            ]);
        }

        return false;
    }

    /**
     * @param  array<mixed>  $context
     */
    protected function encode(array $context): string
    {
        $context = array_map(fn (mixed $value) => $value instanceof Throwable
            ? $value::class.': '.SafeMessage::of($value).' at '.$value->getFile().':'.$value->getLine()
            : $value, $context);

        return (string) json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
