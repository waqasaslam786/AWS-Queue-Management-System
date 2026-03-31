# Advanced Laravel Queue Architecture Prototype
## AI Job Processing with Redis + AWS SQS Hybrid

This prototype demonstrates a real-world e-commerce order processing system
with AI fraud detection, image processing, and automated notifications.

### Architecture
- Redis + Horizon → Fast jobs (< 1 min)
- AWS SQS → Heavy AI/long jobs (4-5 min)
- Dead Letter Queue → Failed job handling
- Laravel Scheduler → Cron job management

### Files
- `config/queue.php` - Queue connections config
- `config/horizon.php` - Horizon supervisor config
- `app/Jobs/` - All job classes
- `app/Services/` - Business logic services
- `app/Console/Kernel.php` - Cron scheduler
- `routes/api.php` - API endpoints to trigger jobs
