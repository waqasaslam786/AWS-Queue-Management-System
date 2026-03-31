<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\AI\FraudDetectionService;
use App\Services\AI\BehaviorAnalysisService;
use App\Notifications\FraudAlertNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * ProcessOrderFraudCheck — HEAVY AI JOB (SQS)
 *
 * Runs multi-layer AI fraud detection on an order:
 * 1. OpenAI GPT analysis of order patterns
 * 2. Behavioral analysis of user history
 * 3. Device fingerprint checking
 * 4. Cross-reference with fraud database
 *
 * Expected duration: 3-7 minutes
 * Queue: sqs-heavy → laravel-ai-heavy
 * Dispatched from: SendOrderConfirmation job
 *
 * IMPORTANT: SQS VisibilityTimeout must be > timeout (600s set in AWS console)
 */
class ProcessOrderFraudCheck extends BaseJob
{
    public int   $tries      = 2;     // Only retry once — AI calls are expensive
    public int   $timeout    = 600;   // 10 min max — must match SQS VisibilityTimeout
    public array $backoff    = [60];  // Wait 60s before retry

    public function __construct(
        public readonly int $orderId,
    ) {
        // Route to heavy SQS queue for long-running AI processing
        $this->onConnection('sqs-heavy')->onQueue('laravel-ai-heavy');
    }

    public function handle(
        FraudDetectionService  $fraudService,
        BehaviorAnalysisService $behaviorService,
    ): void {
        $start = microtime(true);
        $this->logStart(['order_id' => $this->orderId]);

        $order = Order::with([
            'user',
            'user.orders',           // Full order history
            'user.devices',          // Known devices
            'items',
            'paymentMethod',
            'shippingAddress',
        ])->findOrFail($this->orderId);

        // --- Step 1: AI Pattern Analysis (1-2 minutes) ---
        // Sends order data to OpenAI/Claude API for pattern recognition
        $aiRiskScore = $fraudService->analyzeWithAI($order);

        // --- Step 2: Behavioral Analysis (1-2 minutes) ---
        // Compares this order against user's historical behavior
        $behaviorScore = $behaviorService->analyze(
            user: $order->user,
            currentOrder: $order,
        );

        // --- Step 3: Device Fingerprint Check (30 seconds) ---
        $deviceRisk = $fraudService->checkDeviceFingerprint(
            deviceId: $order->device_fingerprint,
            userId:   $order->user_id,
        );

        // --- Step 4: Cross-reference Fraud Database (30 seconds) ---
        $fraudDbHit = $fraudService->checkFraudDatabase([
            'email'   => $order->user->email,
            'ip'      => $order->ip_address,
            'card'    => $order->paymentMethod->last_four,
            'address' => $order->shippingAddress->full_address,
        ]);

        // --- Calculate composite fraud score (0-100) ---
        $compositeScore = $this->calculateCompositeScore(
            ai:       $aiRiskScore,
            behavior: $behaviorScore,
            device:   $deviceRisk,
            fraudDb:  $fraudDbHit ? 100 : 0,
        );

        // --- Update order with fraud assessment ---
        DB::transaction(function () use ($order, $compositeScore, $aiRiskScore, $behaviorScore) {
            $order->update([
                'fraud_score'      => $compositeScore,
                'fraud_checked_at' => now(),
                'fraud_details'    => [
                    'ai_score'       => $aiRiskScore,
                    'behavior_score' => $behaviorScore,
                    'status'         => $this->getFraudStatus($compositeScore),
                ],
            ]);

            // Auto-hold high risk orders
            if ($compositeScore >= 75) {
                $order->update(['status' => 'held_for_review']);

                // Alert fraud team via Slack/email
                Notification::route('slack', config('services.slack.fraud_webhook'))
                    ->notify(new FraudAlertNotification($order, $compositeScore));
            }

            // Auto-reject very high risk orders
            if ($compositeScore >= 90) {
                $order->update(['status' => 'auto_rejected']);
                RefundOrderJob::dispatch($order->id)->onConnection('sqs');
            }
        });

        $this->logComplete($start, [
            'order_id'        => $this->orderId,
            'fraud_score'     => $compositeScore,
            'action_taken'    => $this->getFraudStatus($compositeScore),
        ]);
    }

    private function calculateCompositeScore(
        float $ai,
        float $behavior,
        float $device,
        float $fraudDb,
    ): float {
        // Weighted scoring — fraud DB hit is most critical
        return round(
            ($ai * 0.30) +
            ($behavior * 0.25) +
            ($device * 0.20) +
            ($fraudDb * 0.25)
        );
    }

    private function getFraudStatus(float $score): string
    {
        return match (true) {
            $score < 30  => 'low_risk',
            $score < 60  => 'medium_risk',
            $score < 75  => 'high_risk',
            $score < 90  => 'held_for_review',
            default      => 'auto_rejected',
        };
    }
}
