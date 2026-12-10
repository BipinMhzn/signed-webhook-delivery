# Signed webhook delivery

The outbound half of a webhook system: when a player finishes a game, this app
POSTs the result to the client's system as signed JSON — with retries, an
escalating per-attempt timeout, Retry-After-aware pacing, duplicate
protection and a full delivery log. Built in PHP on
Laravel, as the smallest version that works.

## Requirements

- PHP 8.1 or newer (developed on 8.5)
- Composer
- PostgreSQL (any database Laravel supports works; the test suite runs on
  in-memory SQLite)

## Setup

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

Then set the signing secret and the receiving system's base URL in `.env`:

```sh
WEBHOOK_SECRET=<shared secret>
WEBHOOK_BASE_URL=<base URL of the receiving system>
```

The other webhook variables are optional and have working defaults (see
`config/webhook.php`); override them in `.env` only if needed:

| Variable | Meaning | Default |
| --- | --- | --- |
| `WEBHOOK_BASE_URL` | Client hooks base | `https://example.com/hooks` |
| `WEBHOOK_TIMEOUT` | Seconds to wait for the client's answer on the first attempt | 5 |
| `WEBHOOK_MAX_ATTEMPTS` | Total delivery attempts per event | 5 |
| `WEBHOOK_BACKOFF` | Timeout growth per retry, in seconds: retry *n* waits base + value * n*-1 | `1,5,10` (→ 5s, 6s, 10s, 15s, 15s) |

The database connection is PostgreSQL, and `.env.example` ships with local
defaults — adjust them in `.env` if your Postgres setup differs:

| Variable | Meaning | Default |
| --- | --- | --- |
| `DB_CONNECTION` | Database driver | `pgsql` |
| `DB_HOST` | Database host | `127.0.0.1` |
| `DB_PORT` | Database port | `5432` |
| `DB_DATABASE` | Database name | `signed_webhook_delivery` |
| `DB_USERNAME` | Database user | `root` |
| `DB_PASSWORD` | Database password | *(empty)* |

## Usage

```sh
php artisan webhook:send-events
```

Interactive: pick a test endpoint (hook / fail / slow / flaky), enter your
test endpoint ID and how many events to send. The command generates fake
`game.completed` events and delivers each one immediately:

- **hook** — normal endpoint, answers 200; events deliver on the first attempt
- **fail** — always 503; events retry, then are marked failed
- **slow** — answers after 10s; the first three attempts (5s, 6s and 10s
  timeouts) miss the ~10.4s answer, the fourth waits 15s and delivers
  (unless the endpoint's rate limit adds a 429 detour)
- **flaky** — 503 twice, then 200; events deliver on the third attempt

## How it works

```
webhook:send-events
   └── GameEvent::firstOrCreate(...)            persisted, unique event_id
        └── GameCompleted event dispatched       domain event
             └── DispatchGameWebhook listener
                  └── WebhookDispatcher::deliver  signed POST + retries
                       └── delivery_attempts row per attempt
```

**Signing.** Each attempt is signed with HMAC-SHA256 over
`<timestamp>.<body>` and sent with `X-Webhook-Timestamp` and
`X-Webhook-Signature: sha256=<hex digest>`. The body is encoded once and sent
byte-for-byte, so the signature always matches what is on the wire. A fresh
timestamp is used per attempt, so a retried request still sits inside the
receiver's 5-minute window. The signer has a known-answer unit test against
the published signature vector.

**Retry policy.** Timeouts, connection errors and 5xx are transient: retry.
429 means "not now": retry, honouring `Retry-After` (capped at 60s). Every
other 4xx (401, 404, 422...) means the request itself is wrong: fail
immediately, an identical retry cannot succeed. Up to 5 attempts. Each retry
waits longer for the client's answer (5s → 6s → 10s → 15s → 15s), so a slow
but working client can still be reached. Between attempts there is a 1-second
pause, or the client's `Retry-After` when it sent one (all configurable).

**No duplicates.** Every event carries a unique `event_id` in its payload, so
the client ignores any copy it already received — which matters, because
delivery is at-least-once: when an attempt times out we cannot know whether
the client processed it, so we re-send. On our side `firstOrCreate` guarantees
no duplicate row is ever written and `wasRecentlyCreated` guards the dispatch.

**Delivery log.** Every attempt is recorded in `delivery_attempts` with its
HTTP status (or the connection error), the reason for failure and how long
it took. The event's final status (`pending` / `delivered` / `failed`) and
`last_error` live on the event itself.

## Where the data lives and why

Two PostgreSQL tables (via Eloquent models with UUID keys):

| Table | Purpose | Key columns |
| --- | --- | --- |
| `game_events` | One row per game result to deliver | `event_id` (unique), `event_type`, `payload` (json), `target_url`, `status`, `delivered_at`, `last_error` |
| `delivery_attempts` | One row per attempt, the delivery log | `game_event_id`, `attempt_number`, `response_status`, `success`, `error`, `duration_ms` |

A database rather than files because retries and deduplication need
transactional writes and queries ("does this event_id exist?", "which
attempts belong to this event?"), and because the delivery log is the
deliverable the client can audit. The foreign key uses `restrictOnDelete`:
the delivery log is an audit trail, so an event cannot be deleted while its
attempts exist.

## How I tested

**Automated (20 tests, `php artisan test`):**

- Unit: the signer reproduces the exact published signature vector, and
  changes with timestamp, body or secret.
- Feature: the dispatcher's retry behaviour against a fake HTTP client —
  pause lengths (observed via an injectable sleeper, no real sleeping),
  Retry-After replacing the default 1-second breather, timeout
  classification, no-retry on 404, exhausted budget, correct headers and
  byte-identical body on every attempt.
- Unit: the timeout schedule — the base timeout grows by the backoff value
  pacing each retry, reuses the last value beyond the schedule, and stays at
  the base with an empty backoff config.
- Feature: the interactive command flows — scenario choice, validated ID
  and count, URL building, and that a duplicate event ID dispatches nothing.

**End-to-end against the real test endpoint:** 30 events across the four
scenarios, verified in the delivery log (93 attempts in total):

| Scenario | Events | Outcome |
| --- | --- | --- |
| hook | 10 | delivered on the first attempt |
| flaky | 5 | delivered on the third attempt |
| fail | 5 | failed after 5 attempts, recorded as `HTTP 503` |
| slow | 10 | delivered in 4–5 attempts, after the 5s and 6s timeouts and any rate-limit 429s |

Every request arrived signature-valid.

## What isn't done, and what I'd do next

- **Queue the delivery.** Delivery is synchronous to keep the retry loop
  visible and testable; in production the dispatcher would run as a queued
  job with Laravel's `backoff`/`tries`, so a slow client never blocks the
  trigger.
- **Inbound trigger.** The task asks us to generate the events ourselves, so
  the trigger is an artisan command. In production a `GameCompleted` domain
  event fired by the game engine would drive the same listener; an inbound
  API would add auth, validation and rate limiting that this exercise did
  not need.
- **Stuck-event sweeper.** A scheduled task to re-drive `pending` events
  after crashes, and alerting on the `failed` count.
- **Per-client rate limiting.** The command paces itself (1s between
  events); a real deployment would use a shared rate limiter per client URL
  and respect the 60-requests/minute contract across workers.
- **Secret rotation.** One shared secret from config; supporting two
  overlapping secrets during rotation is a natural next step.

Out of scope per the task: a user interface, client management, scaling.
`AI_NOTES.md` documents how AI tools were used along the way.
