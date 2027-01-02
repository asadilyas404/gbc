<?php

namespace App\Jobs\Middleware;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SyncOrdersWithoutOverlapping
{
    private $key;
    private $expiresAfter;

    public function __construct(string $key, int $expiresAfter)
    {
        $this->key = $key;
        $this->expiresAfter = $expiresAfter;
    }

    public function handle($job, $next): void
    {
        $lock = Cache::lock($this->key, $this->expiresAfter);

        if (!$lock->get()) {
            Log::warning('SyncOrdersJob skipped because another execution is active', [
                'lock_key' => $this->key,
                'expires_after' => $this->expiresAfter,
            ]);

            // The active execution owns the pending records. Deleting this
            // duplicate avoids queue-attempt exhaustion and is observable in
            // the log; the next scheduled tick will enqueue another job.
            return;
        }

        try {
            $next($job);
        } finally {
            $lock->release();
        }
    }
}
