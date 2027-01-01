<?php

namespace Lens\Laravel\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\NotificationSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Route;
use Lens\Message;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/** Mails and notifications in the timeline. */
final class MailTest extends TestCase
{
    private const ORDER = 'Lens\Laravel\Tests\OrderShipped';
    private const PAID  = 'Lens\Laravel\Tests\InvoicePaid';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'mail.from' => ['address' => 'shop@example.com', 'name' => 'Shop'], 'logging.default' => 'null', 'queue.default' => 'sync']);
    }

    private function page(callable $page, int $status = 200): array
    {
        Route::get('/page', static function () use ($page): string {
            $page();

            return 'ok';
        });
        $this->get('/page')->assertStatus($status);

        return $this->messages();
    }

    /** @return list<string> the steps of a message */
    private static function steps(array $message): array
    {
        return array_map(static fn (array $step): string => $step['type'] . ': ' . ($step['text'] ?? ''), $message['timeline'] ?? []);
    }

    /** @return list<TestReceiver> */
    private static function receivers(int $n): array
    {
        return array_map(static fn (int $i): TestReceiver => new TestReceiver("user{$i}@example.com"), range(1, $n));
    }

    public function test_a_mail_is_one_step_with_its_class_and_how_many_get_it(): void
    {
        Event::listen(MessageSending::class, static function (): void {
            usleep(20_000);
        });
        [$m] = $this->page(static function (): void {
            Mail::to(['jane@example.com', 'joe@example.com'])->cc('boss@example.com')->bcc('archive@example.com')->send(new OrderShipped);
            Mail::to('jane@example.com')->send(new OrderShipped);
        });
        self::assertSame(['mail: ' . self::ORDER . ' to 4 receivers', 'mail: ' . self::ORDER . ' to 1 receiver'], self::steps($m));
        self::assertGreaterThanOrEqual(20, $m['timeline'][0]['ms']);
        self::assertLessThanOrEqual($m['timeline'][1]['at'], $m['timeline'][0]['at'] + 20, '"at" is when it began.');
        self::assertCount(2, Mail::mailer('array')->getSymfonyTransport()->messages());
        self::assertDoesNotMatchRegularExpression('/Jane|example\.com|dear|secret\.txt|email/', json_encode($m));
    }

    public function test_a_mail_without_a_class_does_not_send_its_subject(): void
    {
        [$m] = $this->page(static fn () => Mail::raw('dear Jane', static fn ($mail) => $mail->to('jane@example.com')->subject('Hi Jane Doe')));
        self::assertSame(['mail: a mail without a class to 1 receiver'], self::steps($m));
        self::assertDoesNotMatchRegularExpression('/Jane|Doe|example\.com/i', json_encode($m));
    }

    public function test_the_mailer_that_writes_to_the_log_gives_no_mail_away(): void
    {
        config(['mail.default' => 'log']);
        [$m] = $this->page(static function (): void {
            Mail::to('jane@example.com')->send(new OrderShipped);
            Log::debug('MIME-Version: 1.0 is what the application itself writes');
        });
        self::assertSame(['mail: ' . self::ORDER . ' to 1 receiver', 'log: debug: MIME-Version: 1.0 is what the application itself writes'], self::steps($m));
    }

    public function test_a_queued_mail_belongs_to_its_job(): void
    {
        [$job, $request] = $this->page(static fn () => Mail::to('jane@example.com')->queue(new OrderShipped));
        self::assertSame(self::ORDER, $job['name']);
        self::assertSame(['mail: ' . self::ORDER . ' to 1 receiver'], self::steps($job));
        self::assertSame(['job: ' . self::ORDER], self::steps($request));
    }

    public function test_a_mail_that_is_not_sent_is_no_step(): void
    {
        Event::listen(MessageSending::class, static fn (MessageSending $event): ?bool => str_contains((string) $event->message->getSubject(), 'stop') ? false : null);
        Mail::extend('broken', static fn () => new BrokenTransport);
        config(['mail.mailers.broken' => ['transport' => 'broken']]);
        [$m] = $this->page(static function (): void {
            Mail::raw('a', static fn ($mail) => $mail->to('jane@example.com')->subject('stop'));
            Mail::mailer('broken')->to('jane@example.com')->send(new OrderShipped);
        }, 500);
        self::assertSame(['error: '], self::steps($m));
        self::assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_a_notification_is_one_step_for_each_channel(): void
    {
        [$m] = $this->page(static function (): void {
            Notifications::send(self::receivers(700), new InvoicePaid(['mail', TestChannel::class]));
            self::receivers(1)[0]->notify(new InvoicePaid([TestChannel::class]));
            Mail::to('jane@example.com')->send(new OrderShipped);
        });
        self::assertSame([
            'notification: ' . self::PAID . ' via mail to 700 receivers',
            'notification: ' . self::PAID . ' via Lens\Laravel\Tests\TestChannel to 701 receivers',
            'mail: ' . self::ORDER . ' to 1 receiver',
        ], self::steps($m));
        self::assertGreaterThan(701 * 0.05, $m['timeline'][1]['ms'], 'The time of all of them.');
        self::assertArrayNotHasKey('details_dropped', $m);
        self::assertStringNotContainsString('example.com', json_encode($m));
    }

    public function test_the_steps_of_its_receivers_do_not_push_a_notification_out(): void
    {
        [$m] = $this->page(static function (): void {
            Log::info('before');
            Notifications::send(self::receivers(600), new InvoicePaid(['mail', TestChannel::class], queries: true));
            Log::info('after');
        });
        $steps = self::steps($m);
        self::assertCount(Message::MAX_STEPS, $steps);
        self::assertSame([
            'notification: ' . self::PAID . ' via mail to 600 receivers',
            'notification: ' . self::PAID . ' via Lens\Laravel\Tests\TestChannel to 600 receivers',
            'query: ',
        ], array_slice($steps, 0, 3));
        self::assertSame(['query: ', 'log: info: after'], array_slice($steps, -2));
        self::assertTrue($m['details_dropped'], 'Steps are missing.');
        self::assertSame(600, $m['queries'][0]['n']);
    }

    public function test_long_log_lines_do_not_push_a_notification_out(): void
    {
        [$m] = $this->page(static function (): void {
            self::receivers(1)[0]->notify(new InvoicePaid(['mail']));
            for ($i = 0; $i < 100; $i++) {
                Log::info(str_repeat('word ', 190));
            }
        });
        self::assertSame('notification: ' . self::PAID . ' via mail to 1 receiver', self::steps($m)[0]);
        self::assertTrue($m['details_dropped'], 'There is a limit to how much text is masked.');
    }

    public function test_a_notification_stands_where_it_began(): void
    {
        [$m] = $this->page(static function (): void {
            Log::info('before');
            self::receivers(1)[0]->notify(new InvoicePaid([TestChannel::class], queries: true));
            Log::info('between');
            self::receivers(1)[0]->notify(new InvoicePaid(['mail']));
            self::receivers(1)[0]->notify(new InvoicePaid([TestChannel::class]));
        });
        self::assertSame([
            'log: info: before',
            'notification: ' . self::PAID . ' via Lens\Laravel\Tests\TestChannel to 2 receivers',
            'query: ',
            'log: info: between',
            'notification: ' . self::PAID . ' via mail to 1 receiver',
        ], self::steps($m));
        self::assertArrayNotHasKey('details_dropped', $m);
    }

    public function test_there_is_a_limit_to_different_notifications(): void
    {
        [$m] = $this->page(static function (): void {
            for ($i = 0; $i < 120; $i++) {
                Notifications::extend("channel{$i}", static fn (): TestChannel => new TestChannel);
                self::receivers(1)[0]->notify(new InvoicePaid(["channel{$i}"]));
            }
            self::receivers(1)[0]->notify(new InvoicePaid(['channel0']));
        });
        $steps = self::steps($m);
        self::assertCount(50, $steps);
        self::assertSame('notification: ' . self::PAID . ' via channel0 to 2 receivers', $steps[0]);
        self::assertTrue($m['details_dropped']);
    }

    public function test_a_channel_can_be_an_enum(): void
    {
        if (version_compare($this->app->version(), '13', '<')) {
            self::markTestSkipped('Laravel takes an enum since 13.');
        }
        foreach (['sms', 'Pager'] as $name) {
            Notifications::extend($name, static fn (): TestChannel => new TestChannel);
        }
        [$m] = $this->page(static fn () => self::receivers(1)[0]->notify(new InvoicePaid([BackedChannel::Text, PlainChannel::Pager])));
        self::assertSame(['notification: ' . self::PAID . ' via sms to 1 receiver', 'notification: ' . self::PAID . ' via Pager to 1 receiver'], self::steps($m));
    }

    public function test_a_notification_with_a_mail_of_its_own_class_is_one_step(): void
    {
        [$m] = $this->page(static fn () => Notifications::send(self::receivers(2), new InvoicePaid(['mail'], new OrderShipped)));
        self::assertSame(['notification: ' . self::PAID . ' via mail to 2 receivers'], self::steps($m));
        self::assertCount(2, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_a_notification_that_fails_says_so(): void
    {
        [$m] = $this->page(static fn () => Notifications::send(self::receivers(1), new InvoicePaid([TestChannel::class], throws: true)), 500);
        // Laravel 11 does not tell that it failed. The error beside it does.
        $how = property_exists(NotificationSender::class, 'failedEventWasDispatched') ? 'failed' : 'not sent';
        self::assertSame(['notification: ' . self::PAID . " via Lens\\Laravel\\Tests\\TestChannel to 1 receiver ({$how})", 'error: '], self::steps($m));
    }

    public function test_a_channel_can_fail_for_some_and_go_on_and_a_listener_can_stop_others(): void
    {
        Event::listen(NotificationSending::class, static fn (NotificationSending $event): ?bool => $event->notifiable->email === 'user2@example.com' ? false : null);
        [$m] = $this->page(static fn () => Notifications::send(self::receivers(5), new InvoicePaid([TestChannel::class], tells: true)));
        self::assertSame(['notification: ' . self::PAID . ' via Lens\Laravel\Tests\TestChannel to 5 receivers (1 failed, 1 not sent)'], self::steps($m));
    }

    public function test_a_queued_notification_belongs_to_its_job(): void
    {
        [$job, $request] = $this->page(static fn () => self::receivers(1)[0]->notify(new QueuedInvoicePaid([TestChannel::class])));
        self::assertSame(['notification: Lens\Laravel\Tests\QueuedInvoicePaid via Lens\Laravel\Tests\TestChannel to 1 receiver'], self::steps($job));
        self::assertSame(['job: Lens\Laravel\Tests\QueuedInvoicePaid'], self::steps($request));
    }
}

class OrderShipped extends Mailable
{
    public function build(): self
    {
        return $this->subject('Order of Jane Doe')->html('dear Jane')->attachData('x', 'secret.txt');
    }
}

final class BrokenTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        throw new RuntimeException('no connection');
    }

    public function __toString(): string
    {
        return 'broken';
    }
}

final class TestReceiver
{
    use Notifiable;

    public function __construct(public string $email) {}

    public function getKey(): string
    {
        return $this->email;
    }
}

class InvoicePaid extends Notification
{
    public function __construct(private array $channels, private ?Mailable $mail = null, public bool $throws = false, public bool $tells = false, public bool $queries = false) {}

    public function via(): array
    {
        return $this->channels;
    }

    public function toMail(TestReceiver $receiver): MailMessage|Mailable
    {
        return $this->mail === null ? (new MailMessage)->subject('Invoice of Jane') : (clone $this->mail)->to($receiver->email);
    }
}

final class QueuedInvoicePaid extends InvoicePaid implements ShouldQueue
{
    use Queueable;
}

enum BackedChannel: string
{
    case Text = 'sms';
}

enum PlainChannel
{
    case Pager;
}

final class TestChannel
{
    public function send(TestReceiver $receiver, InvoicePaid $notification): void
    {
        usleep(50);
        if ($notification->queries) {
            DB::table('users')->count();
        }
        if ($notification->throws) {
            throw new RuntimeException('no connection');
        }
        if ($notification->tells && $receiver->email === 'user1@example.com') {
            event(new NotificationFailed($receiver, $notification, self::class));
        }
    }
}
