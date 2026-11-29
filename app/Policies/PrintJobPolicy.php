<?php

namespace App\Policies;

use App\Models\PrintJob;
use App\Models\User;

class PrintJobPolicy
{
    private function sameTenant(User $user, PrintJob $job): bool
    {
        return (int) $user->tenant_id === (int) $job->tenant_id;
    }

    public function view(User $user, PrintJob $job): bool
    {
        return $this->sameTenant($user, $job) && ($user->hasPermission('print.view') || $user->hasPermission('printing.view'));
    }

    public function approve(User $user, PrintJob $job): bool
    {
        return $this->sameTenant($user, $job) && ($user->hasPermission('print.approve') || $user->hasPermission('print.job.approve'));
    }

    public function production(User $user, PrintJob $job): bool
    {
        return $this->sameTenant($user, $job) && $user->hasPermission('print.production');
    }

    public function complete(User $user, PrintJob $job): bool
    {
        return $this->sameTenant($user, $job) && $user->hasPermission('print.complete');
    }

    public function cancel(User $user, PrintJob $job): bool
    {
        return $this->sameTenant($user, $job) && $user->hasPermission('print.cancel');
    }

    public function overridePrice(User $user, PrintJob $job): bool
    {
        return $this->sameTenant($user, $job) && $user->hasPermission('print.override_price');
    }
}
