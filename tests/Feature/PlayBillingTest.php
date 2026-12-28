<?php

namespace Tests\Feature;

use App\Services\PlayBilling;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class PlayBillingTest extends TestCase
{
    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        // Windows PHP builds ship without a default openssl.cnf; point at the bundled one if present.
        $cnf = getenv('OPENSSL_CONF') ?: (is_file($f = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf') ? $f : null);
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($cnf ? ['config' => $cnf] : []);
        $pk = openssl_pkey_new($opts);
        openssl_pkey_export($pk, $pem, null, $opts);
        $this->keyFile = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($this->keyFile, json_encode(['client_email' => 'svc@x.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['services.google_play.key_path' => $this->keyFile, 'services.google_play.product_id' => 'kharcha_pro']);
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        parent::tearDown();
    }

    private function fakeSub(array $sub, int $status = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
            'androidpublisher.googleapis.com/*' => Http::response($sub, $status),
        ]);
    }

    public function test_active_subscription_is_pro_and_request_is_signed(): void
    {
        $this->fakeSub(['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE', 'lineItems' => [['productId' => 'kharcha_pro']]]);

        $this->assertTrue(app(PlayBilling::class)->isActivePro('tok-a'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth2') && count(explode('.', $r['assertion'])) === 3);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/applications/com.iukhan.kharcha/purchases/subscriptionsv2/tokens/tok-a')
            && $r->hasHeader('Authorization', 'Bearer at'));
    }

    public function test_expired_or_other_product_or_unknown_token_is_not_pro(): void
    {
        $this->fakeSub(['subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED', 'lineItems' => [['productId' => 'kharcha_pro']]]);
        $this->assertFalse(app(PlayBilling::class)->isActivePro('tok-b'));

        $this->fakeSub(['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE', 'lineItems' => [['productId' => 'other']]]);
        $this->assertFalse(app(PlayBilling::class)->isActivePro('tok-c'));

        $this->fakeSub([], 410);
        $this->assertFalse(app(PlayBilling::class)->isActivePro('tok-d'));
    }

    public function test_google_outage_throws_and_is_not_remembered_as_not_pro(): void
    {
        $active = ['subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE', 'lineItems' => [['productId' => 'kharcha_pro']]];
        $calls = 0;
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
            'androidpublisher.googleapis.com/*' => function () use (&$calls, $active) {
                return match (++$calls) {
                    1 => throw new ConnectionException('timed out'),
                    2 => Http::response([], 500),
                    default => Http::response($active),
                };
            },
        ]);

        foreach ([1, 2] as $_) {
            try {
                app(PlayBilling::class)->isActivePro('tok-e');
                $this->fail('Expected the check to throw.');
            } catch (RuntimeException $e) {
                $this->assertSame('Play subscription check failed.', $e->getMessage());
            }
        }
        $this->assertTrue(app(PlayBilling::class)->isActivePro('tok-e'));
    }

    public function test_cancelled_subscription_stays_pro_until_it_expires(): void
    {
        $sub = fn (string $expiry) => ['subscriptionState' => 'SUBSCRIPTION_STATE_CANCELED', 'testPurchase' => [],
            'lineItems' => [['productId' => 'kharcha_pro', 'expiryTime' => $expiry]]];

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
            '*/tokens/paid-up' => Http::response($sub(now()->addMinutes(10)->toIso8601ZuluString())),
            '*/tokens/over' => Http::response($sub('2026-12-22T09:00:00.123Z')),
        ]);

        $play = app(PlayBilling::class);
        $this->assertTrue($play->isActivePro('paid-up'));
        $this->assertSame(['active' => false, 'state' => 'CANCELED', 'expires_at' => '2026-12-22T09:00:00Z', 'test' => true], $play->status('over'));

        // The remembered answer doesn't outlive the subscription.
        $this->travel(11)->minutes();
        $this->assertFalse($play->isActivePro('paid-up'));
    }

    public function test_not_active_is_asked_again_so_a_late_payment_counts(): void
    {
        $sub = fn (string $state) => ['subscriptionState' => "SUBSCRIPTION_STATE_$state", 'lineItems' => [['productId' => 'kharcha_pro']]];
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'at']),
            'androidpublisher.googleapis.com/*' => Http::sequence()->push($sub('PENDING'))->push($sub('ACTIVE')),
        ]);

        $this->assertFalse(app(PlayBilling::class)->isActivePro('tok-f'));
        $this->assertTrue(app(PlayBilling::class)->isActivePro('tok-f'));
        $this->assertTrue(app(PlayBilling::class)->isActivePro('tok-f')); // remembered: the sequence is empty now
    }

    public function test_subscription_endpoint_explains_or_says_google_is_down(): void
    {
        $this->fakeSub(['subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED',
            'lineItems' => [['productId' => 'kharcha_pro', 'expiryTime' => '2026-12-22T09:00:00Z']]]);
        $this->postJson('/api/v2/subscription', ['purchase_token' => 'tok-g'])
            ->assertOk()->assertExactJson(['active' => false, 'state' => 'EXPIRED', 'expires_at' => '2026-12-22T09:00:00Z', 'test' => false]);
        $this->postJson('/api/v2/subscription', [])->assertStatus(422);

        config(['services.google_play.key_path' => '']);
        $this->postJson('/api/v2/subscription', ['purchase_token' => 'tok-h'])->assertStatus(503);
    }
}
