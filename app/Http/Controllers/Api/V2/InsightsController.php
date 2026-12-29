<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Services\GeminiService;
use App\Services\PlayBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * AI spending summary for Kharcha Pro. The app sends category totals only (no item names,
 * notes or list names); they are passed to Gemini and never stored or logged.
 */
class InsightsController extends Controller
{
    public const PER_DAY = 20;

    public function __invoke(Request $request, GeminiService $gemini, PlayBilling $play)
    {
        $amount = ['numeric', 'min:0', 'max:1000000000000'];
        $data = $request->validate([
            'purchase_token' => ['nullable', 'string', 'max:1024'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'days_elapsed' => ['required', 'integer', 'between:1,31'],
            'days_total' => ['required', 'integer', 'between:28,31'],
            'total' => ['required', ...$amount],
            'previous_total' => ['required', ...$amount],
            'income' => ['required', ...$amount],
            'categories' => ['required', 'array', 'min:1', 'max:40'],
            'categories.*.name' => ['required', 'string', 'max:100'],
            'categories.*.total' => ['required', ...$amount],
            'categories.*.previous' => ['required', ...$amount],
            'categories.*.count' => ['required', 'integer', 'min:0'],
            'categories.*.budget' => ['nullable', ...$amount],
            'categories.*.subcategories' => ['nullable', 'array', 'max:20'],
            'categories.*.subcategories.*.name' => ['required', 'string', 'max:100'],
            'categories.*.subcategories.*.total' => ['required', ...$amount],
        ]);

        $token = $data['purchase_token'] ?? '';
        unset($data['purchase_token']);
        try {
            $pro = $token !== '' && $play->isActivePro($token);
        } catch (RuntimeException) {
            return $this->fail(503, 'error', 'Couldn’t confirm your Kharcha Pro subscription with Google right now. Try again in a minute.');
        }
        if (! $pro) {
            return $this->fail(402, 'paywall', 'AI summaries are part of Kharcha Pro.');
        }

        // Each call costs money, so cap it per subscription as well as per address.
        $key = 'insights:'.hash('sha256', $token);
        if (RateLimiter::tooManyAttempts($key, self::PER_DAY)) {
            return $this->fail(429, 'limit', 'You’ve reached today’s limit of '.self::PER_DAY.' summaries. Try again tomorrow.');
        }
        RateLimiter::hit($key, 86400);

        try {
            return response()->json($gemini->spendingInsights($data));
        } catch (Throwable $e) {
            report($e);

            return $this->fail(502, 'error', 'Couldn’t write your summary right now. Try again in a minute.');
        }
    }

    private function fail(int $status, string $code, string $message)
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
