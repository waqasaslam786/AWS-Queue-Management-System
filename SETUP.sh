# ============================================================
# .env — Add these to your Laravel .env file
# ============================================================

# Default queue — keep Redis for fast jobs
QUEUE_CONNECTION=redis

# Redis (your existing setup)
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
REDIS_QUEUE=default

# AWS Credentials
AWS_ACCESS_KEY_ID=your-access-key-id
AWS_SECRET_ACCESS_KEY=your-secret-access-key
AWS_DEFAULT_REGION=us-east-1

# SQS Queue URLs
SQS_PREFIX=https://sqs.us-east-1.amazonaws.com/YOUR_ACCOUNT_ID
SQS_QUEUE=laravel-default
SQS_HEAVY_QUEUE=laravel-ai-heavy

# AI Services
OPENAI_API_KEY=sk-...
CLAUDE_API_KEY=sk-ant-...

# Horizon
HORIZON_PREFIX=myapp_horizon:

# ============================================================
# AWS CLI — Run these once to create your SQS queues
# Replace YOUR_ACCOUNT_ID with your actual AWS account ID
# ============================================================

# 1. Create standard queue (for medium jobs)
aws sqs create-queue \
  --queue-name laravel-default \
  --attributes '{
    "VisibilityTimeout": "300",
    "MessageRetentionPeriod": "86400",
    "ReceiveMessageWaitTimeSeconds": "20"
  }'

# 2. Create heavy AI queue (for long-running AI jobs)
#    VisibilityTimeout MUST be > your longest job timeout (600s = 10 min)
aws sqs create-queue \
  --queue-name laravel-ai-heavy \
  --attributes '{
    "VisibilityTimeout": "720",
    "MessageRetentionPeriod": "86400",
    "ReceiveMessageWaitTimeSeconds": "20"
  }'

# 3. Create Dead Letter Queue (for permanently failed jobs)
aws sqs create-queue \
  --queue-name laravel-failed-dlq \
  --attributes '{
    "MessageRetentionPeriod": "1209600"
  }'

# 4. Get DLQ ARN (needed for step 5)
aws sqs get-queue-attributes \
  --queue-url https://sqs.us-east-1.amazonaws.com/YOUR_ACCOUNT_ID/laravel-failed-dlq \
  --attribute-names QueueArn

# 5. Attach DLQ to heavy queue (auto-move failed jobs after 2 attempts)
aws sqs set-queue-attributes \
  --queue-url https://sqs.us-east-1.amazonaws.com/YOUR_ACCOUNT_ID/laravel-ai-heavy \
  --attributes '{
    "RedrivePolicy": "{\"deadLetterTargetArn\":\"arn:aws:sqs:us-east-1:YOUR_ACCOUNT_ID:laravel-failed-dlq\",\"maxReceiveCount\":\"2\"}"
  }'

# ============================================================
# AWS IAM — Minimum permissions policy for your Laravel app
# Attach this to an IAM user or EC2 instance role
# ============================================================
# {
#   "Version": "2012-10-17",
#   "Statement": [
#     {
#       "Effect": "Allow",
#       "Action": [
#         "sqs:SendMessage",
#         "sqs:ReceiveMessage",
#         "sqs:DeleteMessage",
#         "sqs:GetQueueAttributes",
#         "sqs:GetQueueUrl",
#         "sqs:ChangeMessageVisibility"
#       ],
#       "Resource": [
#         "arn:aws:sqs:us-east-1:YOUR_ACCOUNT_ID:laravel-*"
#       ]
#     }
#   ]
# }

# ============================================================
# Supervisor config — /etc/supervisor/conf.d/horizon.conf
# This keeps Horizon running in production
# ============================================================

# [program:horizon]
# process_name=%(program_name)s
# command=php /var/www/html/artisan horizon
# autostart=true
# autorestart=true
# user=www-data
# redirect_stderr=true
# stdout_logfile=/var/www/html/storage/logs/horizon.log
# stopwaitsecs=3600

# ============================================================
# Deployment commands
# ============================================================

# Install dependencies
# composer require aws/aws-sdk-php laravel/horizon

# Publish Horizon config
# php artisan horizon:install

# Run migrations (for failed_jobs and job_batches tables)
# php artisan queue:failed-table
# php artisan queue:batches-table
# php artisan migrate

# Start Horizon
# php artisan horizon

# In production, use Supervisor to keep Horizon running:
# sudo supervisorctl reread
# sudo supervisorctl update
# sudo supervisorctl start horizon
