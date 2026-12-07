<?php

namespace Tests\Unit;

use App\Jobs\SubmitEtimsInvoiceJob;
use PHPUnit\Framework\TestCase;

class SubmitEtimsInvoiceJobTest extends TestCase
{
    /**
     * Regression: redeclaring a typed $afterCommit property conflicted with the
     * Queueable trait's definition and fataled when the class loaded.
     */
    public function test_job_loads_and_defers_dispatch_until_after_database_commit(): void
    {
        $job = new SubmitEtimsInvoiceJob(tenantId: 1, saleId: 2);

        $this->assertTrue($job->afterCommit);
        $this->assertSame('etims', $job->queue);
        $this->assertSame('etims:1:2', $job->uniqueId());
    }
}
