<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BaseJob
 *
 * All jobs extend this — gives us centralized logging,
 * error handling, and retry logic in one place.
 */
abstract class BaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times to retry if job fails
     * Override in child class as needed
     */
    public int $tries = 3;

    /**
     * Max seconds a job can run before being killed
     * Override in child class for long-running jobs
     */
    public int $timeout = 90;

    /**
     * Seconds to wait between retries — exponential backoff
     * [10, 30, 60] = wait 10s, then 30s, then 60s
     */
    public array $backoff = [10, 30, 60];

    /**
     * Max exceptions before marking as failed
     */
    public int $maxExceptions = 3;

    /**
     * Called when job fails after all retries
     */
    public function failed(Throwable $exception): void
    {
        Log::error('Job failed permanently', [
            'job'       => static::class,
            'error'     => $exception->getMessage(),
            'trace'     => $exception->getTraceAsString(),
            'attempts'  => $this->attempts(),
        ]);

        // Optional: Send Slack/email alert for critical job failures
        // Notification::route('slack', config('services.slack.webhook'))
        //     ->notify(new JobFailedNotification(static::class, $exception));
    }

    /**
     * Log job start — useful for monitoring
     */
    protected function logStart(array $context = []): void
    {
        Log::info('Job started', array_merge([
            'job'      => static::class,
            'queue'    => $this->queue,
            'attempts' => $this->attempts(),
        ], $context));
    }

    /**
     * Log job completion with duration
     */
    protected function logComplete(float $startTime, array $context = []): void
    {
        Log::info('Job completed', array_merge([
            'job'          => static::class,
            'duration_ms'  => round((microtime(true) - $startTime) * 1000),
        ], $context));
    }
}
