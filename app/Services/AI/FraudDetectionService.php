<?php

namespace App\Services\AI;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * FraudDetectionService
 *
 * Wraps AI API calls for fraud detection.
 * Uses OpenAI GPT-4 for pattern analysis.
 *
 * Usage:
 *   $service = app(FraudDetectionService::class);
 *   $score = $service->analyzeWithAI($order); // returns 0-100
 */
class FraudDetectionService
{
    private string $apiKey;
    private string $model;

    public function __construct()
    {
        $this->apiKey = config('services.openai.key');
        $this->model  = config('services.openai.fraud_model', 'gpt-4o');
    }

    /**
     * Analyze order for fraud patterns using AI
     *
     * @param Order $order
     * @return float Risk score 0-100 (higher = more risky)
     */
    public function analyzeWithAI(Order $order): float
    {
        // Build context for AI analysis
        $orderContext = $this->buildOrderContext($order);

        $prompt = <<<PROMPT
        You are a fraud detection expert. Analyze the following order and return a fraud risk score from 0-100.
        0 = definitely legitimate, 100 = definitely fraudulent.

        Consider:
        - Order patterns (unusual items, quantities, prices)
        - User history (new account, previous chargebacks)
        - Shipping vs billing address mismatch
        - Payment method risk
        - Time and frequency of orders

        Return ONLY a JSON object: {"score": <number>, "reasons": ["reason1", "reason2"]}

        ORDER DATA:
        {$orderContext}
        PROMPT;

        $response = Http::withToken($this->apiKey)
            ->timeout(120)
            ->retry(2, 3000)  // Retry twice with 3 second delay
            ->post('https://api.openai.com/v1/chat/completions', [
                'model'       => $this->model,
                'messages'    => [
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.1,   // Low temperature for consistent scoring
                'max_tokens'  => 200,
            ]);

        if ($response->failed()) {
            Log::error('Fraud detection AI call failed', [
                'order_id' => $order->id,
                'status'   => $response->status(),
            ]);
            return 50.0; // Default to medium risk if AI unavailable
        }

        $result = json_decode(
            $response->json('choices.0.message.content'),
            true
        );

        return (float) ($result['score'] ?? 50.0);
    }

    /**
     * Check device fingerprint against known fraud devices
     */
    public function checkDeviceFingerprint(string $deviceId, int $userId): float
    {
        // Check if this device has been flagged before
        $fraudDevice = Cache::remember(
            "fraud_device_{$deviceId}",
            now()->addHour(),
            fn() => \DB::table('fraud_devices')
                ->where('device_fingerprint', $deviceId)
                ->where('flagged', true)
                ->exists()
        );

        if ($fraudDevice) {
            return 90.0; // Known fraud device
        }

        // Check if device used by multiple different users (account sharing red flag)
        $deviceUserCount = \DB::table('orders')
            ->where('device_fingerprint', $deviceId)
            ->distinct('user_id')
            ->count('user_id');

        if ($deviceUserCount > 3) {
            return 70.0; // Multiple users on same device — suspicious
        }

        return 10.0; // Device looks clean
    }

    /**
     * Cross-reference with external fraud database
     */
    public function checkFraudDatabase(array $identifiers): bool
    {
        // Example: Sift, Kount, or your own fraud DB
        $response = Http::withToken(config('services.fraud_db.key'))
            ->timeout(30)
            ->post(config('services.fraud_db.url') . '/check', $identifiers);

        return $response->json('is_fraud', false);
    }

    private function buildOrderContext(Order $order): string
    {
        return json_encode([
            'order_total'          => $order->total,
            'item_count'           => $order->items->count(),
            'items'                => $order->items->map(fn($i) => [
                'name'     => $i->product->name,
                'qty'      => $i->quantity,
                'price'    => $i->price,
            ]),
            'user_account_age_days' => $order->user->created_at->diffInDays(now()),
            'user_total_orders'     => $order->user->orders->count(),
            'billing_country'       => $order->paymentMethod->billing_country,
            'shipping_country'      => $order->shippingAddress->country,
            'same_address'          => $order->shippingAddress->same_as_billing,
            'payment_type'          => $order->paymentMethod->type,
            'order_time'            => $order->created_at->toIso8601String(),
        ], JSON_PRETTY_PRINT);
    }
}
