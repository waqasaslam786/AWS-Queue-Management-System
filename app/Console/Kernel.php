<?php

namespace App\Console;

use App\Jobs\GenerateAIProductDescriptions;
use App\Jobs\GenerateDailyReportJob;
use App\Jobs\CleanExpiredSessionsJob;
use App\Jobs\SyncInventoryFromWarehouseJob;
use App\Jobs\ProcessPendingRefundsJob;
use App\Jobs\SendAbandonedCartEmailsJob;
use App\Jobs\RetrainFraudModelJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * KEY PRINCIPLE:
     * - Cron defines WHEN to run
     * - Jobs define WHAT to run (and on which queue/connection)
     * - Never put heavy logic directly in cron — dispatch jobs instead
     */
    protected function schedule(Schedule $schedule): void
    {
        // ============================================================
        // FAST JOBS — Redis queue, run frequently
        // ============================================================

        // Clean expired sessions every hour
        $schedule->job(new CleanExpiredSessionsJob(), 'redis', 'default')
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground();

        // Send abandoned cart recovery emails every 30 minutes
        $schedule->job(new SendAbandonedCartEmailsJob(), 'redis', 'emails')
            ->everyThirtyMinutes()
            ->withoutOverlapping()
            ->between('8:00', '22:00');  // Only during business hours

        // ============================================================
        // MEDIUM JOBS — SQS standard queue
        // ============================================================

        // Sync inventory from warehouse API every 15 minutes
        $schedule->job(new SyncInventoryFromWarehouseJob(), 'sqs', 'laravel-default')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)     // Prevent overlap for 30 minutes
            ->runInBackground();

        // Process pending refunds every 10 minutes
        $schedule->job(new ProcessPendingRefundsJob(), 'sqs', 'laravel-default')
            ->everyTenMinutes()
            ->withoutOverlapping()
            ->runInBackground();

        // ============================================================
        // HEAVY AI JOBS — SQS heavy queue
        // ============================================================

        // Generate AI descriptions for new products (batches of 50)
        $schedule->call(function () {
            $productIds = \App\Models\Product::whereNull('ai_generated_at')
                ->orWhere('ai_generated_at', '<', now()->subDays(30)) // Regenerate monthly
                ->limit(50)
                ->pluck('id')
                ->toArray();

            if (!empty($productIds)) {
                GenerateAIProductDescriptions::dispatch(
                    productIds: $productIds,
                    tone:       'professional',
                    language:   'en',
                );
            }
        })
        ->dailyAt('02:00')   // Run at 2 AM when traffic is low
        ->withoutOverlapping(120)
        ->runInBackground()
        ->name('generate-ai-product-descriptions')
        ->description('Generate AI descriptions for products missing or outdated content');

        // Generate daily business report at midnight
        $schedule->job(new GenerateDailyReportJob(), 'sqs-heavy', 'laravel-ai-heavy')
            ->dailyAt('00:30')
            ->withoutOverlapping(60)
            ->runInBackground()
            ->emailOutputOnFailure(config('mail.admin_address'));

        // Retrain fraud detection model weekly (very heavy — Sunday 3AM)
        $schedule->job(new RetrainFraudModelJob(), 'sqs-heavy', 'laravel-ai-heavy')
            ->weekly()
            ->sundays()
            ->at('03:00')
            ->withoutOverlapping(300)  // Lock for 5 hours
            ->runInBackground();

        // ============================================================
        // MONITORING & MAINTENANCE
        // ============================================================

        // Snapshot Horizon metrics every 5 minutes
        $schedule->command('horizon:snapshot')
            ->everyFiveMinutes();

        // Clean up old failed jobs weekly
        $schedule->command('queue:prune-failed --hours=168')  // Keep 1 week
            ->weekly();

        // Prune batch job records
        $schedule->command('queue:prune-batches --hours=48 --unfinished=72')
            ->daily();
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
