<?php

namespace App\Jobs;

use App\Models\Domain;
use App\Services\DomainHealthService;
use App\Services\PlanLimitService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunDomainHealthChecks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;
    public int $tries = 1;

    public function __construct(public Domain $domain, public bool $suppressStatusNotification = false)
    {
    }

    public function handle(DomainHealthService $service): void
    {
        $domain = $this->domain->fresh(['monitorTarget']);
        if (!$domain || !PlanLimitService::isDomainEligibleForMonitoring($domain)) {
            return;
        }

        $target = $domain->monitorTarget;

        // If the canonical MonitorTarget already has a fresh probe result,
        // seed this new subscriber from it instead of running a duplicate probe.
        if ($target && $target->hasFreshResult()) {
            $domain->seedFromMonitorTarget($target);
            $domain->save();
            return;
        }

        $service->runFullHealthCheck($domain, $this->suppressStatusNotification);
        $domain->refresh();

        if ($target) {
            $target->update([
                'status' => $domain->status ?? 'unknown',
                'last_response_time_ms' => $domain->last_response_time_ms,
                'last_response_status' => $domain->last_response_status,
                'last_checked_at' => $domain->last_checked_at,
                'ssl_issuer' => $domain->ssl_issuer,
                'ssl_valid_from' => $domain->ssl_valid_from,
                'ssl_valid_to' => $domain->ssl_valid_to,
                'ssl_days_remaining' => $domain->ssl_days_remaining,
                'ssl_last_checked_at' => $domain->ssl_last_checked_at,
                'domain_expires_at' => $domain->domain_expires_at,
                'domain_days_remaining' => $domain->domain_days_remaining,
                'domain_last_checked_at' => $domain->domain_last_checked_at,
            ]);
        }
    }
}
