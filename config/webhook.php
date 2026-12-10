<?php

// Grows the per-attempt timeout on retries (base + the value pacing
// that attempt). The pause between attempts is the client's
// Retry-After when it sends one, otherwise a fixed 1-second breather.
$backoff = array_map('intval', array_filter(explode(',', (string) env('WEBHOOK_BACKOFF', '1,5,10'))));

if ($backoff === []) {
    $backoff = [1, 5, 10];
}

return [

    /*
    |--------------------------------------------------------------------------
    | Webhook Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for outbound webhook delivery: signing secret, HTTP timeout
    | and the retry policy used by the WebhookDispatcher.
    |
    */

    'secret' => env('WEBHOOK_SECRET', 'test_secret_example'),

    // Target system base URL; events go to <base_url>/<endpoint-id>[/<scenario>]
    'base_url' => env('WEBHOOK_BASE_URL', 'https://example.com/hooks'),

    // The client must answer within this many seconds on the first
    // attempt. Each retry's timeout is the base grown by the backoff
    // value pacing that attempt (see WebhookDispatcher::timeoutForAttempt).
    'timeout' => (int) env('WEBHOOK_TIMEOUT', 5),

    // Total delivery attempts per event (1 initial try + 4 retries).
    'max_attempts' => (int) env('WEBHOOK_MAX_ATTEMPTS', 5),

    'backoff' => $backoff,

];
