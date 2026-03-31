<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\AI\ContentGenerationService;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GenerateAIProductDescriptions — BATCH JOB (SQS)
 *
 * Generates AI descriptions for multiple products in parallel.
 * Uses Laravel's Job Batching to process 200+ products efficiently.
 *
 * Each product gets its own job — they run in PARALLEL across
 * multiple SQS workers, dramatically cutting total processing time.
 *
 * Example: 200 products × 30 sec each = 100 minutes sequentially
 *          200 products ÷ 20 workers  =   5 minutes in parallel  ✓
 *
 * Expected duration: 30-60 seconds per individual product job
 * Queue: sqs → laravel-default
 * Dispatched from: Admin panel or cron job
 */
class GenerateAIProductDescriptions extends BaseJob
{
    public int $tries   = 1;
    public int $timeout = 60;

    public function __construct(
        public readonly array $productIds,
        public readonly string $tone = 'professional', // professional|casual|luxury
        public readonly string $language = 'en',
    ) {
        $this->onConnection('sqs')->onQueue('laravel-default');
    }

    public function handle(ContentGenerationService $aiService): void
    {
        $start = microtime(true);
        $this->logStart([
            'product_count' => count($this->productIds),
            'tone'          => $this->tone,
        ]);

        // Split into individual jobs — each runs independently
        $jobs = collect($this->productIds)->map(fn ($productId) =>
            new GenerateSingleProductDescription(
                productId: $productId,
                tone:      $this->tone,
                language:  $this->language,
            )
        );

        // Dispatch as a BATCH — monitor progress, handle failures gracefully
        $batch = Bus::batch($jobs)
            ->name('AI Product Descriptions: ' . count($this->productIds) . ' products')
            ->allowFailures()  // Don't cancel entire batch if one product fails
            ->onQueue('laravel-default')
            ->onConnection('sqs')
            ->then(function (Batch $batch) {
                // All jobs completed successfully
                Log::info('Product description batch completed', [
                    'total'     => $batch->totalJobs,
                    'processed' => $batch->processedJobs(),
                    'failed'    => $batch->failedJobs,
                ]);
            })
            ->catch(function (Batch $batch, Throwable $e) {
                // Some jobs failed — but batch continues
                Log::warning('Some product description jobs failed', [
                    'batch_id' => $batch->id,
                    'failed'   => $batch->failedJobs,
                    'error'    => $e->getMessage(),
                ]);
            })
            ->finally(function (Batch $batch) {
                // Always runs — update progress tracking
                cache()->put("batch_{$batch->id}_complete", true, now()->addHour());
            })
            ->dispatch();

        $this->logComplete($start, ['batch_id' => $batch->id]);
    }
}


/**
 * GenerateSingleProductDescription
 *
 * Generates AI description for ONE product.
 * These run in parallel across multiple SQS workers.
 */
class GenerateSingleProductDescription extends BaseJob
{
    public int   $tries   = 2;
    public int   $timeout = 90;
    public array $backoff = [30];

    public function __construct(
        public readonly int    $productId,
        public readonly string $tone,
        public readonly string $language,
    ) {
        $this->onConnection('sqs')->onQueue('laravel-default');
    }

    public function handle(ContentGenerationService $aiService): void
    {
        $product = Product::with(['category', 'attributes', 'images'])
            ->findOrFail($this->productId);

        // Call AI API (OpenAI / Claude / Gemini)
        $description = $aiService->generateProductDescription(
            product:  $product,
            tone:     $this->tone,
            language: $this->language,
        );

        // Save generated description
        $product->update([
            'ai_description'    => $description['content'],
            'ai_seo_title'      => $description['seo_title'],
            'ai_meta_desc'      => $description['meta_description'],
            'ai_keywords'       => $description['keywords'],
            'ai_generated_at'   => now(),
        ]);
    }
}
