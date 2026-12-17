<?php

use Illuminate\Foundation\Application;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Notifications\NotificationQueries;
use Keepsuit\Spyglass\Modules\Notifications\NotificationsModule;
use Keepsuit\Spyglass\Modules\Notifications\Send;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\ChatChannel;
use Keepsuit\Spyglass\Tests\Fixtures\Customer;
use Keepsuit\Spyglass\Tests\Fixtures\InvoicePaid;
use Keepsuit\Spyglass\Tests\Fixtures\OrderShipped;
use Keepsuit\Spyglass\Tests\Fixtures\WithNotificationsModule;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

uses(WithNotificationsModule::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    ChatChannel::$fails = false;
});

function customer(): Customer
{
    return (new Customer)->forceFill(['id' => 42, 'email' => 'Mario.Rossi@example.com']);
}

/**
 * The rows of the sends table of the dashboard page, for the query.
 *
 * @return list<array<string, mixed>>
 */
function sends(string $query = ''): array
{
    Spyglass::flush();

    return notificationsWidget(test()->getJson("/spyglass/api/notifications?{$query}")->assertOk()->json(), 'sends')['rows'];
}

/**
 * A widget of an API page, those of groups included.
 */
/**
 * The full class name behind a link cell that shows the short one.
 *
 * @param  array{label: string, title?: string}|null  $cell
 */
function fullName(?array $cell): ?string
{
    return $cell === null ? null : $cell['title'] ?? $cell['label'];
}

/**
 * The details page of a send, by field.
 *
 * @return array<string, mixed>
 */
function sendDetails(int $id): array
{
    return collect(notificationsWidget(test()->getJson("/spyglass/api/notifications/{$id}")->assertOk()->json(), 'send')['items'])->pluck('value', 'key')->all();
}

function notificationsWidget(array $page, string $key): array
{
    return collect($page['widgets'])->flatMap(fn (array $widget) => [$widget, ...($widget['widgets'] ?? [])])->firstWhere('key', $key)
        ?? throw new RuntimeException("No widget [{$key}].");
}

it('lists the module in the menu as Notifications', function () {
    expect($this->getJson('/spyglass/api')->assertOk()->json('modules'))->toContain(['key' => 'notifications', 'label' => 'Notifications']);
});

it('records a sent mailable with its subject and masked recipients, never its body', function () {
    Mail::to('mario.rossi@example.com')->cc('Anna@Example.com')->send(new OrderShipped);

    $rows = sends();

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'outcome' => 'sent',
            'class' => ['label' => 'OrderShipped', 'url' => null, 'title' => OrderShipped::class],
            'channel' => ['label' => 'mail', 'url' => null],
            'source_type' => 'command',
        ])
        ->and(sendDetails($rows[0]['id']))->toMatchArray(['subject' => 'Your order shipped', 'recipients' => 'm***@example.com, a***@example.com'])
        ->and(json_encode($rows))->not->toContain('Secret body')->not->toContain('mario.rossi');
});

it('records a notification once per channel, the mail one with its subject and recipients', function () {
    customer()->notify(new InvoicePaid);

    $rows = sends();

    expect(array_map(fn (array $row) => [$row['outcome'], $row['class'], $row['channel'], $row['subject'], $row['recipients'], $row['notifiable']], array_map(fn (array $row) => sendDetails($row['id']), $rows)))->toBe([
        ['sent', InvoicePaid::class, ChatChannel::class, null, null, Customer::class.'#42'],
        ['sent', InvoicePaid::class, 'mail', 'Invoice paid', 'm***@example.com', Customer::class.'#42'],
    ]);
});

it('records a notification whose toMail returns a mailable once', function () {
    $notification = new class extends InvoicePaid
    {
        public function toMail(object $notifiable): MailMessage|Mailable
        {
            return (new OrderShipped)->to('anna@example.com');
        }
    };

    customer()->notify(new $notification(['mail']));

    expect(array_map(fn (array $row) => [$row['class'], $row['subject'], $row['recipients']], array_map(fn (array $row) => sendDetails($row['id']), sends())))->toBe([[$notification::class, 'Your order shipped', 'a***@example.com']]);
});

it('records a skipped notification', function () {
    customer()->notify(new InvoicePaid(send: false));

    expect(array_map(fn (array $row) => [$row['outcome'], fullName($row['channel'])], sends()))->toBe([['skipped', ChatChannel::class], ['skipped', 'mail']]);
})->skip(! class_exists(NotificationSkipped::class), 'Laravel 12 fires no event for a skipped notification.');

it('records a failed notification, linked to its exception group', function () {
    ChatChannel::$fails = true;

    expect(fn () => customer()->notify(new InvoicePaid([ChatChannel::class])))->toThrow(RuntimeException::class, 'Chat is down');

    $rows = sends();

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['outcome' => 'failed'])
        ->and(fullName($rows[0]['channel']))->toBe(ChatChannel::class);

    $details = sendDetails($rows[0]['id']);

    expect($details['exception'])->toBe(['label' => RuntimeException::class, 'url' => null]);

    config()->set(moduleKey('exceptions').'.enabled', true);
    $details = sendDetails($rows[0]['id']);

    expect($details['exception']['url'])->toMatch('/^exceptions\/[0-9a-f]{40}$/');
});

it('never stores the route of an anonymous notifiable on another channel', function () {
    Notification::route(ChatChannel::class, 'https://hooks.example.com/secret-token')->route('mail', 'ops@example.com')->notify(new InvoicePaid);

    $rows = sends();

    expect(array_map(fn (array $row) => [$row['channel'], $row['recipients'], $row['notifiable']], array_map(fn (array $row) => sendDetails($row['id']), $rows)))->toBe([
        [ChatChannel::class, null, null],
        ['mail', 'o***@example.com', null],
    ])->and(json_encode($rows))->not->toContain('secret-token');
});

it('filters the sends by outcome, class, channel, scope and range', function () {
    Date::setTestNow('2026-03-02 12:00:30');
    config()->set('spyglass.context', ['tenant_id']);
    Spyglass::resolveScopeUsing(fn (array $context) => $context['tenant_id'] ?? null);

    Mail::to('anna@example.com')->send(new OrderShipped);
    Context::add('tenant_id', 'acme');
    customer()->notify(new InvoicePaid);
    ChatChannel::$fails = true;
    expect(fn () => customer()->notify(new InvoicePaid([ChatChannel::class])))->toThrow(RuntimeException::class);
    Context::forget('tenant_id');

    $sent = fn (string $query) => array_map(fn (array $row) => [$row['outcome'], fullName($row['channel'])], sends($query));

    expect($sent('outcome=failed'))->toBe([['failed', ChatChannel::class]])
        ->and($sent('class='.urlencode(OrderShipped::class)))->toBe([['sent', 'mail']])
        ->and($sent('channel=mail&outcome=sent'))->toBe([['sent', 'mail'], ['sent', 'mail']])
        ->and($sent('channel='.urlencode(ChatChannel::class)))->toBe([['failed', ChatChannel::class], ['sent', ChatChannel::class]])
        ->and($sent('channel=mai'))->toBe([])
        ->and($sent('scope=acme'))->toHaveCount(3)
        ->and($sent('scope=0'))->toBe([]);

    $page = $this->getJson('/spyglass/api/notifications')->assertOk()->json();

    expect(collect($page['filters'])->pluck('key')->all())->toBe(['range', 'outcome', 'class', 'channel', 'scope'])
        ->and(notificationsWidget($page, 'sends')['link'])->toBe('notifications/{id}')
        ->and(notificationsWidget($page, 'classes')['rows'])->toBe([
            ['class' => ['label' => 'InvoicePaid', 'url' => 'notifications?class='.urlencode(InvoicePaid::class), 'title' => InvoicePaid::class], 'sent' => 2, 'failed' => 1, 'skipped' => 0, 'total' => 3],
            ['class' => ['label' => 'OrderShipped', 'url' => 'notifications?class='.urlencode(OrderShipped::class), 'title' => OrderShipped::class], 'sent' => 1, 'failed' => 0, 'skipped' => 0, 'total' => 1],
        ])
        ->and(array_sum(array_column(notificationsWidget($page, 'counted')['points'], 'sent')))->toBe(3);

    $scoped = $this->getJson('/spyglass/api/notifications?scope=acme')->assertOk()->json();
    $failed = $this->getJson('/spyglass/api/notifications?outcome=failed')->assertOk()->json();

    expect(array_column(notificationsWidget($scoped, 'classes')['rows'], 'total'))->toBe([3])
        ->and(notificationsWidget($failed, 'classes')['rows'])->toBe([['class' => ['label' => 'InvoicePaid', 'url' => 'notifications?outcome=failed&class='.urlencode(InvoicePaid::class), 'title' => InvoicePaid::class], 'sent' => 0, 'failed' => 1, 'skipped' => 0, 'total' => 1]])
        ->and(array_sum(array_column(notificationsWidget($failed, 'counted')['points'], 'sent')))->toBe(0);

    $this->getJson('/spyglass/api/notifications?outcome=bounced')->assertUnprocessable()->assertJsonValidationErrors('outcome');

    $this->travel(2)->days();

    expect($sent('range=24h'))->toBe([])
        ->and($sent('range=7d'))->toHaveCount(4);
});

it('stores full addresses and searches a recipient only when configured', function () {
    Mail::to('Mario.Rossi@example.com')->send(new OrderShipped);
    Mail::to('anna@example.com')->send(new OrderShipped);

    expect(sends('recipient=anna@example.com'))->toHaveCount(2)
        ->and(sends()[0])->not->toHaveKey('recipients');

    config()->set(moduleKey('notifications').'.recipients', 'full');
    Mail::to('Mario.Rossi@example.com')->send(new OrderShipped);

    expect(array_column(sends('recipient=MARIO.ROSSI@example.com'), 'recipients'))->toBe(['mario.rossi@example.com'])
        ->and(collect($this->getJson('/spyglass/api/notifications')->json('filters'))->pluck('key')->all())->toContain('recipient');
});

it('records only the sends that recordSendWhen accepts, neither stored nor counted otherwise', function () {
    $seen = [];
    Spyglass::recordSendWhen(function (Send $send) use (&$seen) {
        $seen[] = [$send->class, $send->channel, $send->outcome, $send->recipients];

        return $send->channel === 'mail';
    });

    customer()->notify(new InvoicePaid);
    Spyglass::flush();
    $page = $this->getJson('/spyglass/api/notifications')->assertOk()->json();
    Spyglass::recordSendWhen(null);

    expect($seen)->toBe([
        [InvoicePaid::class, 'mail', 'sent', ['Mario.Rossi@example.com']],
        [InvoicePaid::class, ChatChannel::class, 'sent', []],
    ])
        ->and(array_map(fullName(...), array_column(sends(), 'channel')))->toBe(['mail'])
        ->and(array_column(notificationsWidget($page, 'classes')['rows'], 'total'))->toBe([1]);
});

it('stores at most 100 sends per job or minute and counts the others', function () {
    Date::setTestNow('2026-03-02 12:00:30');

    foreach (range(1, 102) as $i) {
        Mail::to("user{$i}@example.com")->send(new OrderShipped);
    }

    Spyglass::flush();
    $page = $this->getJson('/spyglass/api/notifications')->assertOk()->json();

    expect(notificationsWidget($page, 'classes')['rows'][0]['total'])->toBe(102)
        ->and(app(NotificationQueries::class)->sends(perPage: 100, page: 2)->items())->toHaveCount(0);

    $this->travel(1)->minute();
    Mail::to('late@example.com')->send(new OrderShipped);

    expect(sendDetails(sends()[0]['id'])['recipients'])->toBe('l***@example.com');
});

it('reports the sends to agents and the console, never their recipients', function () {
    config()->set(moduleKey('notifications').'.recipients', 'full');
    Mail::to('anna@example.com')->send(new OrderShipped);
    customer()->notify(new InvoicePaid);
    Spyglass::flush();

    $report = $this->getJson('/spyglass/api/notifications?format=agent&channel=mail')->assertOk()->json();
    $id = $report['items'][0]['id'];

    Artisan::call('spyglass:notifications', ['--json' => true]);
    $list = Artisan::output();
    Artisan::call('spyglass:notifications', ['id' => (string) $id, '--json' => true]);
    $send = Artisan::output();
    $markdown = $this->get("/spyglass/api/notifications/{$id}?format=agent-markdown")->assertOk()->getContent();

    expect(array_column($report['items'], 'class'))->toBe([InvoicePaid::class, OrderShipped::class])
        ->and($report['items'][0])->toMatchArray(['outcome' => 'sent', 'channel' => 'mail', 'subject' => 'Invoice paid'])->not->toHaveKey('notifiable')
        ->and(array_column(json_decode($list, true)['items'], 'channel'))->toBe([ChatChannel::class, 'mail', 'mail'])
        ->and(json_decode($send, true))->toMatchArray(['id' => $id, 'subject' => 'Invoice paid'])
        ->and(Artisan::call('spyglass:notifications', ['--outcome' => 'skipped', '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true)['items'])->toBe([])
        ->and(Artisan::call('spyglass:notifications', ['--class' => OrderShipped::class, '--json' => true]))->toBe(0)
        ->and(array_column(json_decode(Artisan::output(), true)['items'], 'subject'))->toBe(['Your order shipped'])
        ->and(Artisan::call('spyglass:notifications', ['id' => '999']))->toBe(1)
        ->and(Artisan::output())->toBe("Error: No mail or notification send [999].\n");

    foreach ([json_encode($report), $list, $send, $markdown] as $output) {
        expect($output)->not->toContain('anna@')->not->toContain('mario.rossi@')->not->toContain('recipients')->not->toContain('Customer#42');
    }
});

it('prunes the sends and their counts past the retention, and no other kind', function () {
    $this->travelTo(now()->subDays(8));
    Mail::to('old@example.com')->send(new OrderShipped);
    DB::table(Sources::ENTRIES)->insert(['kind' => 'logs', 'fingerprint' => sha1('x'), 'tag' => 'error', 'message' => 'Old log', 'recorded_at' => Spyglass::stamp(now())]);
    Spyglass::flush();
    $this->travelBack();
    Mail::to('new@example.com')->send(new OrderShipped);
    Spyglass::flush();

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(array_map(fn (array $row) => sendDetails($row['id'])['recipients'], sends()))->toBe(['n***@example.com'])
        ->and(DB::table(Buckets::TABLE)->where('kind', 'notifications')->count())->toBe(1)
        ->and(DB::table(Sources::ENTRIES)->where('kind', 'logs')->count())->toBe(1);
});

it('records nothing while the module is disabled, the default', function () {
    // Other packages, such as Ray, listen too.
    $listeners = fn (Application $app) => array_map(fn (string $event) => count($app['events']->getRawListeners()[$event] ?? []), [MessageSent::class, NotificationSent::class]);

    $enabled = $listeners($this->bootApplication([]));
    $disabled = $listeners($this->bootApplication([moduleKey('notifications').'.enabled' => false]));

    expect(array_map(fn (int $on, int $off) => $on - $off, $enabled, $disabled))->toBe([1, 1])
        ->and((require __DIR__.'/../config/spyglass.php')['modules'][NotificationsModule::class]['enabled'])->toBeFalse();

    $this->getJson('/spyglass/api/notifications')->assertOk();
    config()->set(moduleKey('notifications').'.enabled', false);
    $this->getJson('/spyglass/api/notifications')->assertNotFound();
    expect(Artisan::call('spyglass:notifications'))->toBe(1);
});

it('records a mail notification whose transport fails with its subject and recipients', function () {
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Connection refused');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });
    config()->set('mail.mailers.failing', ['transport' => 'failing']);

    expect(fn () => customer()->notify(new InvoicePaid(['mail'], mailer: 'failing')))->toThrow(TransportException::class);

    $rows = sends();

    expect(array_map(fn (array $row) => [$row['outcome'], $row['subject'], $row['recipients']], array_map(fn (array $row) => sendDetails($row['id']), $rows)))->toBe([['failed', 'Invoice paid', 'm***@example.com']]);

    $details = sendDetails($rows[0]['id']);

    expect($details['mailer'])->toBe('failing');
});

it('records a mailable sent from a queued job with the job as its source', function () {
    Mail::to('anna@example.com')->queue(new OrderShipped);
    $uuid = json_decode(DB::table('jobs')->value('payload'), true)['uuid'];
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0]);

    $rows = sends();
    $details = sendDetails($rows[0]['id']);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['outcome' => 'sent', 'class' => ['label' => 'OrderShipped', 'url' => null, 'title' => OrderShipped::class], 'source_type' => 'job', 'source' => OrderShipped::class])
        ->and($details)->toMatchArray(['recipients' => 'a***@example.com', 'source_id' => $uuid]);
});

it('loses at most one mailable after a NotificationSending listener cancels a mail notification', function () {
    Event::listen(NotificationSending::class, fn (NotificationSending $event) => $event->channel === 'mail' ? false : null);

    customer()->notify(new InvoicePaid(['mail']));
    Mail::to('anna@example.com')->send(new OrderShipped);
    Mail::to('bruno@example.com')->send(new OrderShipped);

    // Laravel 13 signals the skip, so the first one is kept too.
    expect(array_map(fn (array $row) => sendDetails($row['id'])['recipients'], sends()))->toContain('b***@example.com');
});
