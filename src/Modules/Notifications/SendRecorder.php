<?php

namespace Keepsuit\Spyglass\Modules\Notifications;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Spyglass as SpyglassInstance;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Records every mail and notification send: never a body, a header, an attachment or the route of an anonymous
 * notifiable, and the mail addresses masked unless configured otherwise.
 *
 * @internal
 */
class SendRecorder
{
    /**
     * The mail of the notification being sent on the `mail` channel, recorded with the notification instead of on
     * its own. Taken from `MessageSending`: a transport that throws fires no `MessageSent`.
     *
     * @var array{mailer: ?string, email: ?Email}|null
     */
    private ?array $mail = null;

    private bool $notifyingByMail = false;

    public function __construct(public readonly EntryCap $cap = new EntryCap) {}

    public function restart(): void
    {
        $this->cap->restart();
        $this->notifyingByMail = false;
        $this->mail = null;
    }

    public function messageSending(MessageSending $event): void
    {
        if ($this->notifyingByMail) {
            $this->mail = ['mailer' => self::mailer($event->data), 'email' => $event->message];
        }
    }

    public function messageSent(MessageSent $event): void
    {
        // ponytail: on Laravel 12 a `NotificationSending` listener that cancels a mail notification fires no end event,
        // so the next plain mailable is taken for its mail and lost; cleared here, at most one is. Telling them apart
        // needs the call stack.
        if ($this->notifyingByMail) {
            $this->notifyingByMail = false;

            return;
        }

        $email = $event->sent->getOriginalMessage();
        $email = $email instanceof Email ? $email : null;
        $class = $event->data['__laravel_mailable'] ?? null;

        $this->record(new Send(is_string($class) ? $class : null, 'mail', 'sent', null, self::addresses($email)), $email?->getSubject(), self::mailer($event->data));
    }

    public function notificationSending(NotificationSending $event): void
    {
        if ($event->channel === 'mail') {
            $this->notifyingByMail = true;
            $this->mail = null;
        }
    }

    public function notificationSent(NotificationSent $event): void
    {
        $this->notification($event, 'sent');
    }

    public function notificationFailed(NotificationFailed $event): void
    {
        $exception = $event->data['exception'] ?? null;

        $this->notification($event, 'failed', $exception instanceof Throwable ? $exception : null);
    }

    public function notificationSkipped(NotificationSkipped $event): void
    {
        $this->notification($event, 'skipped');
    }

    /**
     * @param  'sent'|'failed'|'skipped'  $outcome
     */
    protected function notification(NotificationSent|NotificationFailed|NotificationSkipped $event, string $outcome, ?Throwable $exception = null): void
    {
        $email = $mailer = null;

        if ($event->channel === 'mail') {
            ['email' => $email, 'mailer' => $mailer] = $this->mail ?? ['email' => null, 'mailer' => null];
            $this->notifyingByMail = false;
            $this->mail = null;
        }

        $this->record(new Send($event->notification::class, (string) $event->channel, $outcome, $event->notifiable, self::addresses($email)), $email?->getSubject(), $mailer, $exception);
    }

    protected function record(Send $send, ?string $subject, ?string $mailer, ?Throwable $exception = null): void
    {
        if (Spyglass::isIgnoring()) {
            return;
        }

        // Guarded: the filter, the cache and the context resolver run application code, which can send in turn.
        $pending = Spyglass::ignore(function () use ($send, $subject, $mailer, $exception) {
            try {
                if (! app(SpyglassInstance::class)->shouldRecordSend($send)) {
                    return null;
                }

                $source = app(Sources::class)->current($exception);
                $subject = $subject === null ? null : Text::clip($subject, 1000);

                return [
                    'source' => $source,
                    'stored' => $this->cap->take(),
                    'message' => $subject ?? $send->class ?? 'mail',
                    'body' => [
                        'class' => $send->class,
                        'channel' => $send->channel,
                        'subject' => $subject,
                        'recipients' => array_map(self::recipient(...), $send->recipients),
                        'notifiable' => self::notifiable($send->notifiable),
                        'mailer' => $mailer,
                        'exception' => $exception === null ? null : ['class' => $exception::class, 'fingerprint' => ExceptionFingerprint::for($exception)],
                    ],
                ];
            } catch (Throwable $e) {
                Spyglass::report('Spyglass failed to record a mail or notification send', $e);

                return null;
            }
        });

        if ($pending === null) {
            return;
        }

        $now = Date::now()->utc();
        $key = [
            'kind' => NotificationsModule::KIND,
            // A string, so keys of the same bucket merge in the buffer.
            'bucket' => $now->setTimestamp(intdiv($now->getTimestamp(), Buckets::HOUR) * Buckets::HOUR)->toDateTimeString(),
            'tag' => $send->outcome,
            'subject' => Text::clip($send->class ?? '', 255),
        ];

        // Counted even past the cap: the unscoped row is the total of every scope.
        Spyglass::upsert(Buckets::TABLE, [...$key, 'scope' => ''], increment: ['count' => 1]);

        // Clipped first: a scope that clips to '' would count in the total twice.
        if (($scope = Text::clip($pending['source']['scope'] ?? '', 191)) !== '') {
            Spyglass::upsert(Buckets::TABLE, [...$key, 'scope' => $scope], increment: ['count' => 1]);
        }

        if ($pending['stored']) {
            Spyglass::insert(NotificationsModule::ENTRIES, [
                'kind' => NotificationsModule::KIND,
                'fingerprint' => NotificationsModule::fingerprint($send->class),
                'tag' => $send->outcome,
                'message' => Text::clip($pending['message']),
                'body' => json_encode($pending['body'], NotificationsModule::JSON),
                'recorded_at' => Spyglass::stamp(Date::now()),
                ...Arr::except($pending['source'], ['route', 'name']),
            ]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    protected static function mailer(array $data): ?string
    {
        return is_string($data['mailer'] ?? null) ? $data['mailer'] : null;
    }

    /**
     * @return list<string>
     */
    protected static function addresses(?Email $email): array
    {
        return $email === null ? [] : array_values(array_map(fn (Address $address) => $address->getAddress(), [...$email->getTo(), ...$email->getCc(), ...$email->getBcc()]));
    }

    /**
     * Lowercase, so a search matches whatever case the application used; `m***@example.com` unless stored in full.
     */
    protected static function recipient(string $address): string
    {
        $address = Text::clip(strtolower($address), 255);

        if (NotificationsModule::config('recipients', 'masked') === 'full') {
            return $address;
        }

        $at = strrpos($address, '@');

        return $at === false ? '***' : mb_substr($address, 0, 1).'***'.substr($address, $at);
    }

    /**
     * A model as `Class#key`, another object as its class. Never the routes of an anonymous notifiable: webhook URLs,
     * phone numbers and tokens are secrets or personal data.
     */
    protected static function notifiable(?object $notifiable): ?string
    {
        return match (true) {
            $notifiable === null, $notifiable instanceof AnonymousNotifiable => null,
            $notifiable instanceof Model => Text::clip($notifiable::class.'#'.$notifiable->getKey(), 255),
            default => $notifiable::class,
        };
    }
}
