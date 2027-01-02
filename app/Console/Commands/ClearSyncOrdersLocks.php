<?php

namespace App\Console\Commands;

use App\Jobs\SyncOrdersJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ClearSyncOrdersLocks extends Command
{
    protected $signature = 'sync:orders-locks
                            {--force : Clear only the order-sync scheduler and queue overlap locks}';

    protected $description = 'Inspect or clear the targeted order synchronization locks';

    public function handle(): int
    {
        $schedulerKey = SyncOrdersJob::schedulerLockKey();
        $queueKey = SyncOrdersJob::overlapLockKey();

        $cache = Cache::store();
        $this->line('Effective queue connection: ' . (string) config('queue.default'));
        $this->line('Effective cache store: ' . (string) config('cache.default'));
        $this->line('Database queue retry_after: ' . (string) config('queue.connections.database.retry_after'));
        $this->line('Scheduler lock: ' . $schedulerKey);
        $this->line('Queue lock: ' . $queueKey);
        $this->line('Scheduler lock present: ' . ($cache->has($schedulerKey) ? 'yes' : 'no'));
        $this->line('Queue lock present: ' . ($cache->has($queueKey) ? 'yes' : 'no'));

        if (!$this->option('force')) {
            $this->comment('No locks were changed. Re-run with --force only after confirming no sync worker is running.');
            return self::SUCCESS;
        }

        Cache::store()->forget($schedulerKey);
        Cache::lock($queueKey, 0)->forceRelease();

        $this->info('Targeted order synchronization locks cleared. No queue jobs or application cache entries were deleted.');

        return self::SUCCESS;
    }
}
