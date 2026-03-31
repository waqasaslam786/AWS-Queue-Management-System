<?php

// config/horizon.php
// Drop this into your Laravel config/ folder

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain & Path
    |--------------------------------------------------------------------------
    */
    'domain' => env('HORIZON_DOMAIN'),
    'path'   => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    */
    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    */
    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    */
    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds (alerts in seconds)
    |--------------------------------------------------------------------------
    */
    'waits' => [
        'redis:notifications' => 30,   // Alert if notifications wait > 30s
        'redis:default'       => 60,   // Alert if default queue waits > 60s
        'sqs:default'         => 120,  // Alert if SQS waits > 2 min
        'sqs-heavy:ai-jobs'   => 300,  // Alert if AI jobs wait > 5 min
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming — how long to keep job history
    |--------------------------------------------------------------------------
    */
    'trim' => [
        'recent'        => 60,    // minutes
        'pending'       => 60,
        'completed'     => 60,
        'recent_failed' => 10080, // 1 week
        'failed'        => 10080,
        'monitored'     => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs — don't show these in dashboard
    |--------------------------------------------------------------------------
    */
    'silenced' => [
        // App\Jobs\HealthCheckJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics — snapshot interval
    |--------------------------------------------------------------------------
    */
    'metrics' => [
        'trim_snapshots' => [
            'job'   => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Queue Configuration
    |--------------------------------------------------------------------------
    */
    'fast_terminate' => true,
    'memory_limit'   => 512, // MB

    /*
    |--------------------------------------------------------------------------
    | Queue Environments & Supervisors
    |
    | This is the MOST IMPORTANT part — defines how many workers per queue
    |--------------------------------------------------------------------------
    */
    'environments' => [

        // ===================================================
        // PRODUCTION ENVIRONMENT
        // ===================================================
        'production' => [

            // ---------------------------------------------------
            // Supervisor 1: NOTIFICATIONS (highest priority)
            // Fast Redis jobs — user-facing, must process instantly
            // ---------------------------------------------------
            'supervisor-notifications' => [
                'connection'      => 'redis',
                'queue'           => ['notifications', 'emails', 'sms'],
                'balance'         => 'auto',
                'autoScalingStrategy' => 'time',
                'minProcesses'    => 3,   // Always keep 3 workers ready
                'maxProcesses'    => 20,  // Scale up to 20 during peak
                'balanceMaxShift' => 2,   // Add 2 workers per balance cycle
                'balanceCooldown' => 2,   // Rebalance every 2 seconds
                'tries'           => 3,
                'timeout'         => 60,
                'sleep'           => 3,
                'memory'          => 128,
            ],

            // ---------------------------------------------------
            // Supervisor 2: REDIS DEFAULT
            // General fast jobs — orders, payments, cache, webhooks
            // ---------------------------------------------------
            'supervisor-redis-default' => [
                'connection'      => 'redis',
                'queue'           => ['orders', 'payments', 'webhooks', 'default'],
                'balance'         => 'auto',
                'autoScalingStrategy' => 'time',
                'minProcesses'    => 2,
                'maxProcesses'    => 15,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
                'tries'           => 3,
                'timeout'         => 90,
                'sleep'           => 3,
                'memory'          => 256,
            ],

            // ---------------------------------------------------
            // Supervisor 3: SQS STANDARD
            // Medium jobs on SQS — report generation, bulk emails
            // ---------------------------------------------------
            'supervisor-sqs-standard' => [
                'connection'      => 'sqs',
                'queue'           => ['laravel-default', 'laravel-reports'],
                'balance'         => 'auto',
                'autoScalingStrategy' => 'size',  // Scale based on queue size
                'minProcesses'    => 2,
                'maxProcesses'    => 15,
                'balanceMaxShift' => 2,
                'balanceCooldown' => 5,
                'tries'           => 3,
                'timeout'         => 300,  // 5 minutes max
                'sleep'           => 5,
                'memory'          => 512,
            ],

            // ---------------------------------------------------
            // Supervisor 4: SQS HEAVY AI JOBS
            // Long-running AI processing, data pipelines
            // CRITICAL: timeout must match SQS VisibilityTimeout
            // ---------------------------------------------------
            'supervisor-sqs-ai' => [
                'connection'      => 'sqs-heavy',
                'queue'           => ['laravel-ai-heavy', 'laravel-ai-standard'],
                'balance'         => 'auto',
                'autoScalingStrategy' => 'size',
                'minProcesses'    => 2,
                'maxProcesses'    => 20,  // Scale up for your 200+ jobs scenario
                'balanceMaxShift' => 3,
                'balanceCooldown' => 10,
                'tries'           => 2,   // Only retry AI jobs twice (expensive)
                'timeout'         => 600, // 10 minutes — MUST match SQS VisibilityTimeout
                'sleep'           => 10,
                'memory'          => 1024, // AI jobs need more memory
            ],

        ],

        // ===================================================
        // LOCAL / STAGING ENVIRONMENT
        // ===================================================
        'local' => [
            'supervisor-local' => [
                'connection'   => 'redis',
                'queue'        => ['notifications', 'emails', 'orders', 'default'],
                'balance'      => 'simple',
                'minProcesses' => 1,
                'maxProcesses' => 5,
                'tries'        => 3,
                'timeout'      => 60,
            ],
        ],

    ],

];
