<?php

namespace Tests\Unit;

use App\Services\Webhook\WebhookSigner;
use PHPUnit\Framework\TestCase;

class WebhookSignerTest extends TestCase
{
    /**
     * Known-answer test using the vector from the task brief: a
     * fixed secret, timestamp and 256-byte body must produce exactly
     * the published signature.
     */
    public function test_signs_the_reference_vector_from_the_brief(): void
    {
        $body = '{"event_id":"evt_7f3c2a91","event_type":"game.completed","occurred_at":"2026-11-02T10:15:42Z","game":{"id":"gm_4821","name":"Winter Spin the Wheel"},"player":{"id":"pl_93b1e0","opted_in":true},"result":{"score":1250,"won":true,"prize":"10% discount code"}}';

        $this->assertSame(256, strlen($body));

        $signer = new WebhookSigner('test_secret_example');

        $this->assertSame(
            'sha256=1a5c441f848fd37ef3032d3bfc66b2e5e5caff9820cbfb19b41ee3ad46acd390',
            $signer->sign(1793614542, $body)
        );
    }

    public function test_signature_changes_with_timestamp_or_body(): void
    {
        $signer = new WebhookSigner('test_secret_example');
        $body = '{"event_id":"evt_1"}';

        $baseline = $signer->sign(1793614542, $body);

        $this->assertNotSame($baseline, $signer->sign(1793614543, $body));
        $this->assertNotSame($baseline, $signer->sign(1793614542, '{"event_id":"evt_2"}'));
    }

    public function test_signature_changes_with_secret(): void
    {
        $body = '{"event_id":"evt_1"}';

        $this->assertNotSame(
            (new WebhookSigner('secret_a'))->sign(1793614542, $body),
            (new WebhookSigner('secret_b'))->sign(1793614542, $body)
        );
    }
}
