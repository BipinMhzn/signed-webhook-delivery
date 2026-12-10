<?php

namespace App\Services\Webhook;

use App\Enums\EventStatus;
use App\Models\GameEvent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

readonly class WebhookDispatcher
{
    public function __construct(
        private WebhookSigner $signer,
        /** Pauses between attempts; injectable so tests can observe delays. */
        private ?\Closure $sleeper = null,
    ) {}

    /**
     * Deliver a game event to its target URL, retrying until the client
     * answers 2xx, the failure is not retryable, or the attempt budget
     * is exhausted. Each retry waits longer for the client's answer:
     * the base timeout grows by the backoff value pacing that attempt,
     * so a slow-but-working client can still be delivered to. The
     * pause between attempts is the client's Retry-After when it sent
     * one, otherwise a fixed one-second breather.
     *
     * Every attempt is recorded in the delivery log
     * (delivery_attempts), whatever the outcome.
     *
     * @throws \JsonException
     */
    public function deliver(GameEvent $event): GameEvent
    {
        $body = json_encode($event->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $maxAttempts = (int) config('webhook.max_attempts');
        $backoff = config('webhook.backoff');
        $baseTimeout = (int) config('webhook.timeout');

        $lastError = null;
        $lastStatus = null;
        $retryAfterSeconds = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if ($attempt > 1) {
                $this->wait(is_null($retryAfterSeconds) ? 1 : $retryAfterSeconds);
            }

            $timeout = $this->timeoutForAttempt($attempt, $baseTimeout, $backoff);

            $startedAt = hrtime(true);
            [$response, $error, $retryAfterSeconds] = $this->send($event->target_url, $body, $timeout);
            $durationMs = (int) round((hrtime(true) - $startedAt) / 1e6);

            $status = $response?->status();
            $success = $response !== null && $response->successful();
            $lastStatus = $status;
            $lastError = $error ?? ($success ? null : "HTTP {$status}");

            $event->deliveryAttempts()->create([
                'attempt_number' => $attempt,
                'response_status' => $status,
                'success' => $success,
                'error' => $lastError,
                'duration_ms' => $durationMs,
            ]);

            if ($success) {
                $event->status = EventStatus::Delivered;
                $event->delivered_at = now();
                $event->last_error = null;
                $event->save();

                return $event;
            }

            if (! $this->shouldRetry($response, $error)) {
                break;
            }
        }

        $event->status = EventStatus::Failed;
        $event->last_error = $lastError ?? 'delivery attempts exhausted';
        $event->save();

        Log::warning('Webhook delivery failed', [
            'event_id' => $event->event_id,
            'target_url' => $event->target_url,
            'status' => $lastStatus,
            'error' => $event->last_error,
        ]);

        return $event;
    }

    /**
     * POST the signed payload, giving up on the client after $timeout
     * seconds. Returns the response, an error message when the request
     * never got a response (timeout, connection error), and the delay
     * the client asked for via Retry-After when it answered 429
     * (capped at 60 seconds).
     *
     * @return array{0: ?Response, 1: ?string, 2: ?int}
     */
    private function send(string $url, string $body, int $timeout): array
    {
        $timestamp = time();

        try {
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'X-Webhook-Timestamp' => (string) $timestamp,
                    'X-Webhook-Signature' => $this->signer->sign($timestamp, $body),
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($url);

            $retryAfterSeconds = null;
            if ($response->status() === 429) {
                $retryAfter = (int) $response->header('Retry-After');

                if ($retryAfter > 0) {
                    $retryAfterSeconds = min($retryAfter, 60);
                }
            }

            return [$response, null, $retryAfterSeconds];
        } catch (ConnectionException $e) {
            return [null, 'connection error: '.$e->getMessage(), null];
        }
    }

    /**
     * Which failures deserve another attempt:
     *
     * - Timeouts / connection errors and 5xx (incl. 503): transient
     *   server trouble, worth trying again after a delay.
     * - 429 (rate limited): retry — the client is only asking us to
     *   slow down, and Retry-After stretches the next delay.
     * - Every other 4xx (401, 403, 404, 422...): our request or
     *   credentials are wrong; an identical retry cannot succeed.
     */
    private function shouldRetry(?Response $response, ?string $error): bool
    {
        if ($response === null) {
            return $error !== null; // timeout / connection error
        }

        return $response->status() >= 500 || $response->status() === 429;
    }

    /**
     * Timeout for the given attempt: the base timeout on the first
     * try, then grown by the same backoff value that paces that
     * retry. Public so the schedule can be unit-tested.
     */
    public function timeoutForAttempt(int $attempt, int $baseTimeout, array $backoff): int
    {
        if ($attempt === 1 || $backoff === []) {
            return $baseTimeout;
        }

        return $baseTimeout + ($backoff[$attempt - 2]
            ?? $backoff[array_key_last($backoff)]);
    }

    private function wait(int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }

        sleep($seconds);
    }
}
