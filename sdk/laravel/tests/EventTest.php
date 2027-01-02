<?php

namespace Lens\Laravel\Tests;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

/** The application's own events in the timeline. */
final class EventTest extends TestCase
{
    private function page(callable $page): array
    {
        config(['logging.default' => 'null', 'queue.default' => 'null']);
        Route::get('/page', static function () use ($page): string {
            $page();

            return 'ok';
        });
        $this->get('/page')->assertOk();

        return $this->message();
    }

    /** @return list<string> */
    private static function events(array $message): array
    {
        return array_column(array_filter($message['timeline'] ?? [], static fn (array $step): bool => $step['type'] === 'event'), 'text');
    }

    public function test_an_event_is_a_step_with_its_listeners_and_without_what_it_carries(): void
    {
        Event::listen(PasswordWasReset::class, TellJane::class);
        Event::listen(PasswordWasReset::class, [TellLater::class, 'send']);
        Event::listen(PasswordWasReset::class, static fn () => null);
        $m = $this->page(static function (): void {
            event(new PasswordWasReset('jane-secret'));
            event('order.paid', ['jane-secret']);
        });
        self::assertSame([
            PasswordWasReset::class . ' to ' . TellJane::class . '@handle, ' . TellLater::class . '@send (queued), Closure',
            'order.paid',
        ], self::events($m));
        self::assertStringNotContainsString('jane-secret', json_encode($m));
    }

    public function test_the_events_of_laravel_and_of_models_are_no_steps(): void
    {
        $m = $this->page(static function (): void {
            (new class extends Model {})->newFromBuilder(['id' => 1]);
            View::file(__FILE__)->getName();
            Log::info('it is logged');
        });
        self::assertSame(['info: it is logged'], array_column($m['timeline'], 'text'));
    }

    public function test_the_last_ones_are_kept_and_it_is_said(): void
    {
        $m = $this->page(static function (): void {
            for ($i = 0; $i < 130; $i++) {
                event("step{$i}");
            }
        });
        self::assertSame(array_map(static fn (int $i): string => "step{$i}", range(80, 129)), self::events($m));
        self::assertTrue($m['details_dropped']);
    }

    public function test_the_answers_of_the_listeners_stay_as_they_were(): void
    {
        Event::listen('price.asked', static fn (): int => 7);
        $first = $until = null;
        $this->page(static function () use (&$first, &$until): void {
            $first = event('price.asked')[0];
            $until = Event::until('price.asked');
        });
        self::assertSame([7, 7], [$first, $until]);
    }

    /** It is asked for every row that Eloquent reads. */
    public function test_it_takes_little_time_for_each_row(): void
    {
        $times = [];
        $this->page(static function () use (&$times): void {
            foreach (range(1, 5) as $ignored) {
                $start = hrtime(true);
                for ($i = 0; $i < 10_000; $i++) {
                    event('eloquent.retrieved: App\Models\Order');
                }
                $times[] = (hrtime(true) - $start) / 10_000 / 1000;
            }
        });
        self::assertLessThan(10, min($times), 'microseconds for each');
        if (getenv('LENS_SHOW_TIMES')) {
            fwrite(STDERR, sprintf("\n%.2f microseconds for each row\n", min($times)));
        }
    }
}

final class PasswordWasReset
{
    public function __construct(public readonly string $password) {}
}

final class TellJane
{
    public function handle(PasswordWasReset $event): void {}
}

final class TellLater implements ShouldQueue
{
    public function send(PasswordWasReset $event): void {}
}
