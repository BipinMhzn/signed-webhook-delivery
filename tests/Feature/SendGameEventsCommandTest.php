<?php

namespace Tests\Feature;

use App\Console\Commands\SendGameEventsCommand;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\DeliveryAttempt;
use App\Models\GameEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SendGameEventsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://example.com/hooks';

    private const TEST_ID = 'my-id';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webhook.secret' => 'test_secret_example',
            'webhook.backoff' => [0, 0, 0],
            'webhook.max_attempts' => 5,
            'webhook.base_url' => self::BASE_URL,
        ]);
    }

    public function test_asks_for_scenario_id_and_count_then_delivers_via_the_domain_event(): void
    {
        Http::fake([
            self::BASE_URL.'/'.self::TEST_ID => Http::sequence()
                ->push(['ok' => true], 200)
                ->push(['error' => 'unavailable'], 503)
                ->push(['ok' => true], 200),
        ]);

        $this->artisan('webhook:send-events')
            ->expectsChoice('Which test endpoint should receive the events?', 'hook', SendGameEventsCommand::SCENARIOS)
            ->expectsQuestion('What is your test endpoint ID?', self::TEST_ID)
            ->expectsQuestion('How many events should be sent?', '2')
            ->assertSuccessful();

        $events = GameEvent::all();
        $this->assertCount(2, $events);

        foreach ($events as $event) {
            // The model casts event_type to the EventType enum.
            $this->assertSame(EventType::GameCompleted, $event->event_type);
            $this->assertSame($event->event_id, $event->payload['event_id']);
            // The normal hook scenario has no suffix: .../hooks/<id>.
            $this->assertSame(self::BASE_URL.'/'.self::TEST_ID, $event->target_url);
        }

        // The flaky second event needed a retry; both ended up delivered.
        // UUID keys have no inherent ordering, so compare the attempt counts per event.
        $this->assertSame([EventStatus::Delivered, EventStatus::Delivered], $events->pluck('status')->all());
        $attemptCounts = $events->map(fn (GameEvent $event) => $event->deliveryAttempts()->count())->sort()->values()->all();
        $this->assertSame([1, 2], $attemptCounts);
    }

    public function test_marks_events_failed_when_client_always_errors(): void
    {
        Http::fake([
            self::BASE_URL.'/'.self::TEST_ID.'/fail' => Http::response(['error' => 'unavailable'], 503),
        ]);

        $this->artisan('webhook:send-events')
            ->expectsChoice('Which test endpoint should receive the events?', 'fail', SendGameEventsCommand::SCENARIOS)
            ->expectsQuestion('What is your test endpoint ID?', self::TEST_ID)
            ->expectsQuestion('How many events should be sent?', '1')
            ->assertSuccessful();

        $event = GameEvent::sole();
        $this->assertSame(EventStatus::Failed, $event->status);
        $this->assertSame('HTTP 503', $event->last_error);
        $this->assertSame(5, $event->deliveryAttempts()->count());
    }

    public function test_flaky_scenario_delivers_after_retries_on_scenario_url(): void
    {
        Http::fake([
            self::BASE_URL.'/'.self::TEST_ID.'/flaky' => Http::sequence()
                ->push(['error' => 'unavailable'], 503)
                ->push(['error' => 'unavailable'], 503)
                ->push(['ok' => true], 200),
        ]);

        $this->artisan('webhook:send-events')
            ->expectsChoice('Which test endpoint should receive the events?', 'flaky', SendGameEventsCommand::SCENARIOS)
            ->expectsQuestion('What is your test endpoint ID?', self::TEST_ID)
            ->expectsQuestion('How many events should be sent?', '1')
            ->assertSuccessful();

        $event = GameEvent::sole();
        $this->assertSame(EventStatus::Delivered, $event->status);
        $this->assertSame(self::BASE_URL.'/'.self::TEST_ID.'/flaky', $event->target_url);
        $this->assertSame(3, $event->deliveryAttempts()->count());
        Http::assertSent(fn ($request) => $request->url() === self::BASE_URL.'/'.self::TEST_ID.'/flaky');
    }

    public function test_duplicate_event_id_is_not_dispatched_again(): void
    {
        Http::fake();

        // An event with this ID was already generated and delivered.
        GameEvent::factory()->delivered()->create(['event_id' => 'evt_fixedid']);

        // Force the generator to produce the same ID again.
        Str::createRandomStringsUsing(fn () => 'fixedid');

        try {
            $this->artisan('webhook:send-events')
                ->expectsChoice('Which test endpoint should receive the events?', 'hook', SendGameEventsCommand::SCENARIOS)
                ->expectsQuestion('What is your test endpoint ID?', self::TEST_ID)
                ->expectsQuestion('How many events should be sent?', '1')
                ->assertSuccessful();
        } finally {
            Str::createRandomStringsNormally();
        }

        // No new event was written, nothing was dispatched or delivered.
        $this->assertSame(1, GameEvent::count());
        $this->assertSame(0, DeliveryAttempt::count());
        Http::assertNothingSent();
    }

    public function test_rejects_empty_test_id_and_invalid_event_counts_and_asks_again(): void
    {
        Http::fake([
            self::BASE_URL.'/'.self::TEST_ID => Http::response(['ok' => true], 200),
        ]);

        $this->artisan('webhook:send-events')
            ->expectsChoice('Which test endpoint should receive the events?', 'hook', SendGameEventsCommand::SCENARIOS)
            ->expectsQuestion('What is your test endpoint ID?', '')
            ->expectsQuestion('What is your test endpoint ID?', self::TEST_ID)
            ->expectsQuestion('How many events should be sent?', 'abc')
            ->expectsQuestion('How many events should be sent?', '-2')
            ->expectsQuestion('How many events should be sent?', '1.5')
            ->expectsQuestion('How many events should be sent?', '2')
            ->assertSuccessful();

        $this->assertCount(2, GameEvent::all());
        $this->assertSame(
            [EventStatus::Delivered, EventStatus::Delivered],
            GameEvent::all()->pluck('status')->all()
        );
    }
}
