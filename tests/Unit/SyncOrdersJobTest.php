<?php

namespace Tests\Unit;

use App\Jobs\SyncOrdersJob;
use PHPUnit\Framework\TestCase;

class SyncOrdersJobTest extends TestCase
{
    public function test_order_sync_job_is_pinned_to_the_database_queue(): void
    {
        $job = new SyncOrdersJob();

        $this->assertSame('database', $job->connection);
        $this->assertSame('default', $job->queue);
    }

    public function test_scheduler_lock_key_is_stable_and_targeted(): void
    {
        $key = SyncOrdersJob::schedulerLockKey();

        $this->assertSame('framework/schedule-' . sha1(SyncOrdersJob::class), $key);
    }
}
