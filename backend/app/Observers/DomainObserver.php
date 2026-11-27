<?php

namespace App\Observers;

use App\Models\Domain;
use App\Models\MonitorTarget;
use App\Services\DomainCacheService;
use Illuminate\Support\Facades\Cache;

class DomainObserver
{
    public function __construct(private readonly DomainCacheService $cacheService)
    {
    }

    public function creating(Domain $domain): void
    {
        if (empty($domain->monitoring_started_at)) {
            $domain->monitoring_started_at = now();
        }

        if (empty($domain->monitor_target_id) && !empty($domain->url)) {
            $interval = $domain->getEffectiveCheckInterval();
            $useLambda = $domain->company && $domain->company->hasFeature('multi_region_monitoring');
            $target = MonitorTarget::findOrCreateForUrl($domain->url, $interval, (bool) $useLambda);
            $domain->monitor_target_id = $target->id;

            // Seed initial snapshot if target already has fresh telemetry
            if ($target->hasFreshResult() && ($domain->status === null || $domain->status === 'unknown')) {
                $domain->seedFromMonitorTarget($target);
            }
        }
    }

    public function created(Domain $domain): void
    {
        $domain->monitorTarget?->recomputeFromSubscribers();
    }

    public function updating(Domain $domain): void
    {
        if ($domain->isDirty('url') && !empty($domain->url)) {
            $interval = $domain->getEffectiveCheckInterval();
            $useLambda = $domain->company && $domain->company->hasFeature('multi_region_monitoring');
            $newTarget = MonitorTarget::findOrCreateForUrl($domain->url, $interval, (bool) $useLambda);

            if ($newTarget->id !== $domain->getOriginal('monitor_target_id')) {
                $domain->monitor_target_id = $newTarget->id;
                $domain->monitoring_started_at = now();
                $domain->failure_count = 0;
                $domain->consecutive_down_alert_count = 0;
            }
        }
    }

    public function updated(Domain $domain): void
    {
        $oldTargetId = $domain->getOriginal('monitor_target_id');
        if ($oldTargetId && $oldTargetId !== $domain->monitor_target_id) {
            MonitorTarget::find($oldTargetId)?->recomputeFromSubscribers();
        }

        if ($domain->wasChanged(['monitor_target_id', 'is_active', 'paused_reason', 'check_interval'])) {
            $domain->monitorTarget?->recomputeFromSubscribers();
        }
    }

    public function saved(Domain $domain): void
    {
        $this->flushCompanyCache($domain);
    }

    public function deleted(Domain $domain): void
    {
        if ($domain->monitor_target_id) {
            MonitorTarget::find($domain->monitor_target_id)?->recomputeFromSubscribers();
        }

        $this->flushCompanyCache($domain);
    }

    public function restored(Domain $domain): void
    {
        $this->flushCompanyCache($domain);
    }

    private function flushCompanyCache(Domain $domain): void
    {
        if ($domain->workspace_id) {
            $this->cacheService->forgetCompanyDomains((int) $domain->workspace_id);
            Cache::forget("workspace_{$domain->workspace_id}_dashboard_stats");
        }
        if ($domain->id) {
            Cache::forget("domain_{$domain->id}_30day_stats");
        }
    }
}
