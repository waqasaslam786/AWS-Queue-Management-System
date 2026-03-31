<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderConfirmedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * SendOrderConfirmation — FAST JOB (Redis)
 *
 * Sends order confirmation email + SMS to customer.
 * Expected duration: 2-5 seconds
 * Queue: redis → notifications
 * Dispatched from: OrderController::store()
 */
class SendOrderConfirmation extends BaseJob
{
    public int $tries   = 3;
    public int $timeout = 30;

    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
    ) {
        // Route to fast Redis notifications queue
        $this->onConnection('redis')->onQueue('notifications');
    }

    public function handle(): void
    {
        $start = microtime(true);
        $this->logStart(['order_id' => $this->orderId]);

        $order = Order::with(['items', 'shippingAddress'])->findOrFail($this->orderId);
        $user  = User::findOrFail($this->userId);

        // Send email notification
        $user->notify(new OrderConfirmedNotification($order));

        // Trigger next jobs in the pipeline
        // These run independently — no waiting for each other
        ProcessOrderFraudCheck::dispatch($this->orderId);
        UpdateInventoryJob::dispatch($this->orderId);

        $this->logComplete($start, ['order_id' => $this->orderId]);
    }
}
