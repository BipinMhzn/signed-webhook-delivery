<?php

namespace App\Console\Commands;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Events\GameCompleted;
use App\Models\GameEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

class SendGameEventsCommand extends Command
{
    /**
     * Generate fake game.completed events and deliver them as signed
     * webhooks to the configured client URL.
     *
     * @var string
     */
    protected $signature = 'webhook:send-events';

    /** @var string */
    protected $description = 'Generate fake game events and deliver them as signed webhooks';

    /**
     * The test endpoint suffixes the user can pick, with a plain
     * description of how each one behaves.
     *
     * @var array<string, string>
     */
    public const array SCENARIOS = [
        'hook' => 'Normal endpoint - answers 200 to a correctly signed request',
        'fail' => 'Always answers 503 - the event should be retried and marked failed',
        'slow' => 'Answers after 10 seconds - the sender must time out after 5',
        'flaky' => 'Answers 503 to the first 2 attempts, then 200 - proves retries work',
    ];

    /**
     * Seconds to wait between two events. Delivery is sequential and
     * blocks through the whole attempt cycle, so retry-heavy scenarios
     * (fail, slow, flaky) are naturally spaced far more than this;
     * the pause only smooths rapid back-to-back successes.
     */
    private const int SECONDS_BETWEEN_EVENTS = 1;

    public function handle(): int
    {
        $scenario = $this->choice(
            'Which test endpoint should receive the events?',
            self::SCENARIOS,
            'hook'
        );

        $userId = $this->askForUserId();
        $numberOfEvents = $this->askForNumberOfEvents();
        $targetUrl = $this->targetUrlForScenario($userId, $scenario);

        $this->info("Sending {$numberOfEvents} event(s) to {$targetUrl}");

        $eventResults = [];

        for ($eventNumber = 1; $eventNumber <= $numberOfEvents; $eventNumber++) {
            if ($eventNumber > 1) {
                $this->line('Waiting 1 second to respect the rate limit...');
                sleep(self::SECONDS_BETWEEN_EVENTS);
            }

            $eventId = 'evt_'.Str::random(8);

            $gameEvent = GameEvent::firstOrCreate(
                ['event_id' => $eventId],
                [
                    'event_type' => EventType::GameCompleted,
                    'payload' => $this->fakePayload($eventId),
                    'target_url' => $targetUrl,
                    'status' => EventStatus::Pending,
                ],
            );

            if (! $gameEvent->wasRecentlyCreated) {
                $this->warn("Skipped duplicate event ID {$gameEvent->event_id}");

                continue;
            }

            GameCompleted::dispatch($gameEvent);

            $gameEvent->refresh();
            $attemptsMade = $gameEvent->deliveryAttempts()->count();

            $eventResults[] = [
                $gameEvent->event_id,
                $gameEvent->status->value,
                (string) $attemptsMade,
                $gameEvent->last_error ?? '-',
            ];

            $this->line("{$gameEvent->event_id} -> {$gameEvent->status->value} ({$attemptsMade} attempt(s))");
        }

        $this->newLine();
        $this->table(['Event', 'Status', 'Attempts', 'Last error'], $eventResults);

        return self::SUCCESS;
    }

    /**
     * The client webhook URL. The normal hook scenario answers at the
     * plain ID URL (.../hooks/<id>); only the special scenarios
     * append their suffix, e.g. .../hooks/<id>/flaky.
     */
    private function targetUrlForScenario(string $userId, string $scenario): string
    {
        $baseUrl = Config::get('webhook.base_url');
        $hookUrl = "{$baseUrl}/{$userId}";

        if ($scenario === 'hook') {
            return $hookUrl;
        }

        return "{$hookUrl}/{$scenario}";
    }

    /**
     * Ask for the personal ID of the test endpoint and keep
     * asking until the user enters one.
     */
    private function askForUserId(): string
    {
        while (true) {
            $testId = trim((string) $this->ask('What is your test endpoint ID?'));

            if ($testId === '') {
                $this->error('Please enter the ID of your test endpoint.');

                continue;
            }

            return $testId;
        }
    }

    /**
     * Ask how many events to send and keep asking until the user
     * enters a positive whole number.
     */
    private function askForNumberOfEvents(): int
    {
        while (true) {
            $answer = (string) $this->ask('How many events should be sent?', '1');

            if (! ctype_digit($answer) || (int) $answer < 1) {
                $this->error('Please enter a whole number of 1 or more.');

                continue;
            }

            return (int) $answer;
        }
    }

    /**
     * A fake "game.completed" payload in the shape of a game.completed webhook.
     *
     * @param  string  $eventId  Unique event ID, also used by the client for deduplication.
     * @return array{event_id: string, event_type: string, occurred_at: string, game: array{id: string, name: string}, player: array{id: string, opted_in: bool}, result: array{score: int, won: bool, prize: string}}
     */
    private function fakePayload(string $eventId): array
    {
        $games = [
            'Winter Spin the Wheel',
            'Summer Scratch Card',
            'Golden Goal Quiz',
            'Lucky Advent Calendar',
        ];
        $prizes = [
            '10% discount code',
            'Free shipping voucher',
            '50 loyalty points',
            'Mystery gift box',
        ];

        $won = random_int(0, 1) === 1;

        return [
            'event_id' => $eventId,
            'event_type' => EventType::GameCompleted->value,
            'occurred_at' => now()->format('Y-m-d\TH:i:s\Z'),
            'game' => [
                'id' => 'gm_'.random_int(1000, 9999),
                'name' => $games[array_rand($games)],
            ],
            'player' => [
                'id' => 'pl_'.Str::random(6),
                'opted_in' => random_int(0, 1) === 1,
            ],
            'result' => [
                'score' => random_int(100, 2000),
                'won' => $won,
                'prize' => $won ? $prizes[array_rand($prizes)] : '',
            ],
        ];
    }
}
