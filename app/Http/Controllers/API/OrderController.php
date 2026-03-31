<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\SendOrderConfirmation;
use App\Jobs\ProcessOrderFraudCheck;
use App\Jobs\GenerateAIProductDescriptions;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    /**
     * POST /api/orders
     *
     * Creates an order and triggers the full async processing pipeline:
     * 1. HTTP response returned immediately to user (< 200ms)
     * 2. Confirmation email sent async (Redis, ~3 sec)
     * 3. Fraud check runs in background (SQS, 3-7 min)
     * 4. Inventory updated async (Redis, ~5 sec)
     *
     * User never waits for steps 2-4.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'shipping_address_id'=> 'required|exists:addresses,id',
            'payment_method_id'  => 'required|exists:payment_methods,id',
        ]);

        // Create order synchronously (must complete before response)
        $order = DB::transaction(function () use ($request) {
            $order = Order::create([
                'user_id'            => auth()->id(),
                'status'             => 'pending',
                'shipping_address_id'=> $request->shipping_address_id,
                'payment_method_id'  => $request->payment_method_id,
                'ip_address'         => $request->ip(),
                'device_fingerprint' => $request->header('X-Device-Fingerprint'),
                'total'              => 0, // Calculated below
            ]);

            $total = 0;
            foreach ($request->items as $item) {
                $product = Product::findOrFail($item['product_id']);
                $order->items()->create([
                    'product_id' => $product->id,
                    'quantity'   => $item['quantity'],
                    'price'      => $product->price,
                ]);
                $total += $product->price * $item['quantity'];
            }

            $order->update(['total' => $total]);
            return $order;
        });

        // Dispatch async jobs — user doesn't wait for these
        SendOrderConfirmation::dispatch($order->id, auth()->id());
        // Note: SendOrderConfirmation also dispatches ProcessOrderFraudCheck internally

        // Return immediately — order is created, processing happens in background
        return response()->json([
            'success'  => true,
            'order_id' => $order->id,
            'status'   => 'Order placed successfully',
            'message'  => 'You will receive a confirmation email shortly.',
        ], 201);
    }

    /**
     * GET /api/orders/{id}/fraud-status
     *
     * Poll this endpoint to check fraud check progress.
     * (Frontend can poll every 30 sec until fraud_checked_at is set)
     */
    public function fraudStatus(int $orderId): JsonResponse
    {
        $order = Order::findOrFail($orderId);
        $this->authorize('view', $order);

        return response()->json([
            'fraud_checked'    => !is_null($order->fraud_checked_at),
            'fraud_score'      => $order->fraud_score,
            'status'           => $order->status,
            'checked_at'       => $order->fraud_checked_at,
        ]);
    }
}


class ProductController extends Controller
{
    /**
     * POST /api/admin/products/generate-descriptions
     *
     * Triggers bulk AI description generation for multiple products.
     * Uses Job Batching — 200 products run in parallel across SQS workers.
     */
    public function generateDescriptions(Request $request): JsonResponse
    {
        $request->validate([
            'product_ids' => 'required|array|min:1|max:500',
            'tone'        => 'in:professional,casual,luxury,technical',
            'language'    => 'string|size:2',
        ]);

        GenerateAIProductDescriptions::dispatch(
            productIds: $request->product_ids,
            tone:       $request->input('tone', 'professional'),
            language:   $request->input('language', 'en'),
        );

        return response()->json([
            'success' => true,
            'message' => count($request->product_ids) . ' products queued for AI description generation.',
            'note'    => 'Jobs are processing in parallel. Check product records in a few minutes.',
        ]);
    }

    /**
     * POST /api/admin/products/generate-descriptions/batch-status
     *
     * Check progress of a batch job
     */
    public function batchStatus(string $batchId): JsonResponse
    {
        $batch = Bus::findBatch($batchId);

        if (!$batch) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        return response()->json([
            'id'              => $batch->id,
            'name'            => $batch->name,
            'total_jobs'      => $batch->totalJobs,
            'processed_jobs'  => $batch->processedJobs(),
            'failed_jobs'     => $batch->failedJobs,
            'progress'        => $batch->progress(),
            'finished'        => $batch->finished(),
            'cancelled'       => $batch->cancelled(),
            'created_at'      => $batch->createdAt,
            'finished_at'     => $batch->finishedAt,
        ]);
    }
}
