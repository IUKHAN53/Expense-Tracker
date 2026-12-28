<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Verifies Kharcha Pro subscriptions with the Google Play Developer API,
 * using a service account key (JSON) that has access to the Play Console app.
 */
class PlayBilling
{
    private const ACTIVE = ['ACTIVE', 'IN_GRACE_PERIOD'];

    public function isConfigured(): bool
    {
        $path = (string) config('services.google_play.key_path');

        return $path !== '' && is_readable($path);
    }

    /**
     * True when the purchase token is a Pro subscription that is paid up right now.
     *
     * @throws RuntimeException when Google can't be asked.
     */
    public function isActivePro(string $purchaseToken): bool
    {
        return $this->isConfigured() && $this->status($purchaseToken)['active'];
    }

    /**
     * What Google says about a purchase token. Only "active" is remembered (30 minutes, or until it expires),
     * so a payment that has just gone through counts straight away.
     *
     * @return array{active: bool, state: ?string, expires_at: ?string, test: bool} state is null for an unknown token
     *
     * @throws RuntimeException when Google can't be asked.
     */
    public function status(string $purchaseToken): array
    {
        $cacheKey = 'play-status:'.hash('sha256', $purchaseToken);
        if ($known = Cache::get($cacheKey)) {
            return $known;
        }

        try {
            if (! $this->isConfigured()) {
                throw new RuntimeException('Google Play is not configured.');
            }
            $sub = $this->subscription($purchaseToken);
        } catch (Throwable $e) {
            Log::warning('Play subscription check failed', ['error' => $e->getMessage()]);

            throw new RuntimeException('Play subscription check failed.', 0, $e);
        }

        $item = collect($sub['lineItems'] ?? [])->firstWhere('productId', (string) config('services.google_play.product_id'));
        $state = $item ? str_replace('SUBSCRIPTION_STATE_', '', (string) ($sub['subscriptionState'] ?? '')) : null;
        $expires = isset($item['expiryTime']) ? Carbon::parse($item['expiryTime']) : null;

        $status = [
            // Cancelled means "won't renew": it's paid for, and stays on, until it expires.
            'active' => in_array($state, self::ACTIVE, true) || ($state === 'CANCELED' && $expires?->isFuture()),
            'state' => $state,
            'expires_at' => $expires?->toIso8601ZuluString(),
            'test' => isset($sub['testPurchase']),
        ];
        if ($status['active']) {
            $until = now()->addMinutes(30);
            Cache::put($cacheKey, $status, $expires?->isFuture() ? $until->min($expires) : $until);
        }

        return $status;
    }

    /** @return array<string,mixed> */
    private function subscription(string $purchaseToken): array
    {
        $package = (string) config('services.google_play.package');
        $url = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/'
            .rawurlencode($package).'/purchases/subscriptionsv2/tokens/'.rawurlencode($purchaseToken);

        $res = Http::timeout(15)->withToken($this->accessToken())->get($url);
        if ($res->status() === 404 || $res->status() === 400 || $res->status() === 410) {
            return []; // unknown / invalid token: not Pro
        }
        if ($res->failed()) {
            throw new RuntimeException('Play API error '.$res->status());
        }

        return (array) $res->json();
    }

    private function accessToken(): string
    {
        return Cache::remember('play-access-token', now()->addMinutes(50), function () {
            $key = json_decode((string) file_get_contents((string) config('services.google_play.key_path')), true);
            if (! is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
                throw new RuntimeException('Invalid Google service account key file.');
            }

            $now = time();
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode([
                'iss' => $key['client_email'],
                'scope' => 'https://www.googleapis.com/auth/androidpublisher',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]));
            if (! openssl_sign($unsigned, $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the Google token request.');
            }

            $res = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$b64($sig),
            ]);
            if ($res->failed() || ! $res->json('access_token')) {
                throw new RuntimeException('Google token exchange failed ('.$res->status().').');
            }

            return (string) $res->json('access_token');
        });
    }
}
