<?php

namespace App\Console\Commands;

use App\Services\PlatformBillingService;
use Illuminate\Console\Command;

class BillPerpetualPlanServicesCommand extends Command
{
    protected $signature = 'platform:bill-perpetual-services';

    protected $description = 'Issue annual hosting and maintenance invoices for paid perpetual licenses';

    public function handle(PlatformBillingService $billing): int
    {
        $count = $billing->billDuePerpetualServices();
        $this->info("Created {$count} hosting and maintenance invoice(s).");

        return self::SUCCESS;
    }
}
