<?php

namespace App\Console\Commands;

use App\Services\InfrastructureService;
use Illuminate\Console\Command;

class RunHealthChecks extends Command
{
    protected $signature = 'health:check';

    protected $description = 'Run and record platform infrastructure health probes.';

    public function handle(InfrastructureService $infrastructure): int
    {
        $result = $infrastructure->runAllProbes(includeExternal: true);
        $this->info('BlePOS health status: '.$result['overall']);

        return $result['overall'] === 'unhealthy' ? self::FAILURE : self::SUCCESS;
    }
}
