<?php

// config/queue.php
// Drop this into your Laravel config/ folder

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection
    |--------------------------------------------------------------------------
    | Redis for fast jobs, SQS for heavy AI jobs
    */
    'default' => env('QUEUE_CONNECTION', 'redis'),

    'connections' => [

        // -------------------------------------------------------
        // SYNC (for local dev / testing only)
        // -------------------------------------------------------
        'sync' => [
            'driver' => 'sync',
        ],

        // -------------------------------------------------------
        // REDIS — Fast, short-lived jobs (< 1 minute)
        // Used for: notifications, emails, cache warming, webhooks
        // -------------------------------------------------------
        'redis' => [
            'driver'      => 'redis',
            'connection'  => 'default',
            'queue'       => env('REDIS_QUEUE', 'default'),
            'retry_after' => 90,    // Seconds before job is retried
            'block_for'   => null,
        ],

        // -------------------------------------------------------
        // AWS SQS — Heavy, long-running jobs (1-10 minutes)
        // Used for: AI processing, report generation, bulk operations
        // -------------------------------------------------------
        'sqs' => [
            'driver'  => 'sqs',
            'key'     => env('AWS_ACCESS_KEY_ID'),
            'secret'  => env('AWS_SECRET_ACCESS_KEY'),
            'prefix'  => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue'   => env('SQS_QUEUE', 'laravel-default'),
            'suffix'  => env('SQS_SUFFIX'),
            'region'  => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        // -------------------------------------------------------
        // AWS SQS HEAVY — For very long AI jobs (5-15 minutes)
        // Has higher VisibilityTimeout to avoid double-processing
        // -------------------------------------------------------
        'sqs-heavy' => [
            'driver'  => 'sqs',
            'key'     => env('AWS_ACCESS_KEY_ID'),
            'secret'  => env('AWS_SECRET_ACCESS_KEY'),
            'prefix'  => env('SQS_PREFIX'),
            'queue'   => env('SQS_HEAVY_QUEUE', 'laravel-ai-heavy'),
            'suffix'  => env('SQS_SUFFIX'),
            'region'  => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs — stored in DB for inspection
    |--------------------------------------------------------------------------
    */
    'failed' => [
        'driver'   => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table'    => 'failed_jobs',
    ],

];
