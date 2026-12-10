<?php

namespace Tests\Feature;

use App\Enums\EventStatus;
use App\Models\DeliveryAttempt;
use App\Models\GameEvent;
use App\Services\Webhook\WebhookDispatcher;
use App\Services\Webhook\WebhookSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test_secret_example';

    private const URL = 'https://client.example.com/hooks/42';

    /** @var int[] delays the dispatcher asked to wait for */
    private array $delays = [];

    protected function setUp(): void
    {
        parent::setUp();

        // No real sleeping in tests; delays are recorded instead.
        config([
            'webhook.secret' => self::SECRET,
            'webhook.timeout' => 5,
            'webhook.max_attempts' => 4,
            'webhook.backoff' => [1, 5, 25],
        ]);

        $this->delays = [];
    }

    public function test_delivers_on_first_success_and_sends_correct_headers(): void
    {
        $event = GameEvent::factory()->create(['target_url' => self::URL]);
        $body = json_encode($event->payload, JSON_UNESCAPED_SLASHES);

        Http::fake(fn () => Http::response(['ok' => true], 200));

        $result = $this->dispatcher()->deliver($event);

        $this->assertSame(EventStatus::Delivered, $result->status);
        $this->assertNotNull($result->delivered_at);
        $this->assertNull($result->last_error);

        Http::assertSent(function ($request) use ($body) {
            $timestamp = $request->header('X-Webhook-Timestamp')[0];
            $signature = $request->header('X-Webhook-Signature')[0];
            $expectedSignature = (new WebhookSigner(self::SECRET))->sign((int) $timestamp, $body);

            return $request->url() === self::URL
                && $request->body() === $body
                && str_starts_with($signature, 'sha256=')
                && $signature === $expectedSignature
                && abs(time() - (int) $timestamp) < 5;
        });

        $this->assertSame(1, DeliveryAttempt::where('game_event_id', $event->id)->count());
        $this->assertDatabaseHas('delivery_attempts', [
            'game_event_id' => $event->id,
            'attempt_number' => 1,
            'response_status' => 200,
            'success' => true,
        ]);
    }

    public function test_retries_server_errors_until_success(): void
    {
        $event = GameEvent::factory()->create(['target_url' => self::URL]);

        Http::fake([
            self::URL => Http::sequence()
                ->push(['error' => 'unavailable'], 503)
                ->push(['error' => 'unavailable'], 503)
                ->push(['ok' => true], 200),
        ]);

        $result = $this->dispatcher()->deliver($event);

        $this->assertSame(EventStatus::Delivered, $result->status);
        $this->assertSame(3, DeliveryAttempt::where('game_event_id', $event->id)->count());
        $this->assertSame(
            [false, false, true],
            DeliveryAttempt::where('game_event_id', $event->id)->orderBy('attempt_number')->pluck('success')->all()
        );

        // 503s carry no Retry-After, so each retry waits only the fixed breather.
        $this->assertSame([1, 1], $this->delays);
    }

    public function test_retries_timeouts_then_gives_up_as_failed(): void
    {
        $event = GameEvent::factory()->create(['target_url' => self::URL]);

        Http::fake(function () {
            throw new ConnectionException('cURL error 28: operation timed out');
        });

        $result = $this->dispatcher()->deliver($event);

        $this->assertSame(EventStatus::Failed, $result->status);
        $this->assertSame('connection error: cURL error 28: operation timed out', $result->last_error);

        // Every attempt timed out and was recorded as such; a timeout
        // carries no Retry-After, so only the fixed breather was waited.
        $this->assertSame(4, DeliveryAttempt::where('game_event_id', $event->id)->count());
        $this->assertSame(
            [null, null, null, null],
            DeliveryAttempt::where('game_event_id', $event->id)->orderBy('attempt_number')->pluck('response_status')->all()
        );
        $this->assertSame([1, 1, 1], $this->delays);
    }

    public function test_does_not_retry_permanent_client_errors(): void
    {
        $event = GameEvent::factory()->create(['target_url' => self::URL]);

        Http::fake(fn () => Http::response(['error' => 'not found'], 404));

        $result = $this->dispatcher()->deliver($event);

        $this->assertSame(EventStatus::Failed, $result->status);
        $this->assertSame('HTTP 404', $result->last_error);
        $this->assertSame(1, DeliveryAttempt::where('game_event_id', $event->id)->count());
        $this->assertSame([], $this->delays);
        Http::assertSentCount(1);
    }

    public function test_marks_failed_after_exhausting_retries_on_503(): void
    {
        $event = GameEvent::factory()->create(['target_url' => self::URL]);

        Http::fake(fn () => Http::response(['error' => 'unavailable'], 503));

        $result = $this->dispatcher()->deliver($event);

        $this->assertSame(EventStatus::Failed, $result->status);
        $this->assertSame('HTTP 503', $result->last_error);
        $this->assertSame(4, DeliveryAttempt::where('game_event_id', $event->id)->count());
    }

    public function test_retries_rate_limits_and_honours_retry_after(): void
    {
        $event = GameEvent::factory()->create(['target_url' => self::URL]);

        Http::fake([
            self::URL => Http::sequence()
                ->push(['error' => 'slow down'], 429, ['Retry-After' => '30'])
                ->push(['ok' => true], 200),
        ]);

        $result = $this->dispatcher()->deliver($event);

        $this->assertSame(EventStatus::Delivered, $result->status);
        $this->assertSame(2, DeliveryAttempt::where('game_event_id', $event->id)->count());
        $this->assertSame(
            [429, 200],
            DeliveryAttempt::where('game_event_id', $event->id)->orderBy('attempt_number')->pluck('response_status')->all()
        );

        // Retry-After (30s) replaces the default 1-second breather.
        $this->assertSame([30], $this->delays);
    }

    private function dispatcher(): WebhookDispatcher
    {
        return new WebhookDispatcher(
            new WebhookSigner(self::SECRET),
            function (int $seconds): void {
                $this->delays[] = $seconds;
            },
        );
    }
}
