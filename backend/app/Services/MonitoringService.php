<?php

namespace App\Services;

use App\Jobs\ProcessExternalUptimeResultJob;
use App\Models\Domain;
use App\Models\DomainStatusEvent;
use App\Models\MonitoringRegion;
use App\Models\MonitorTarget;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MonitoringService
{
    /**
     * Get cached active monitoring regions.
     *
     * @return array<int, string>
     */
    protected function getActiveRegionNames(): array
    {
        return Cache::remember('monitoring_active_regions', 60, function () {
            return MonitoringRegion::where('is_active', true)->pluck('aws_region')->toArray();
        });
    }

    /**
     * Resolve a MonitorTarget from either monitor_target_id or legacy website_id.
     */
    protected function resolveTarget(?int $targetId, ?int $websiteId): ?MonitorTarget
    {
        if ($targetId) {
            $target = MonitorTarget::find($targetId);
            if ($target) {
                return $target;
            }
        }

        if ($websiteId) {
            $target = MonitorTarget::find($websiteId);
            if ($target) {
                return $target;
            }

            // Legacy fallback if a caller passed a Domain ID
            $domain = Domain::with('monitorTarget')->find($websiteId);
            if ($domain?->monitorTarget) {
                return $domain->monitorTarget;
            }
        }

        return null;
    }

    /**
     * Store a monitoring result for a deduplicated MonitorTarget and fan out to active subscribers.
     */
    public function storeResult(array $data): void
    {
        Log::info('Storing monitoring result', ['data' => $data]);

        DB::transaction(function () use ($data) {
            $checkedAt = Carbon::parse($data['checked_at'])->format('Y-m-d H:i:s');
            $target = $this->resolveTarget(
                isset($data['monitor_target_id']) ? (int) $data['monitor_target_id'] : null,
                isset($data['website_id']) ? (int) $data['website_id'] : null
            );

            if (!$target || !$target->is_active) {
                Log::info('Skipping monitoring result for missing or inactive target', [
                    'monitor_target_id' => $data['monitor_target_id'] ?? null,
                    'website_id' => $data['website_id'] ?? null,
                ]);
                return;
            }

            $region = $data['region'] ?? 'default';
            $location = $data['location'] ?? self::getLocationFromRegion($region);

            $httpStatus = $data['status'] ?? null;
            $eventStatus = ($httpStatus !== null && $httpStatus >= 200 && $httpStatus < 400) ? 'up' : 'down';

            // Idempotency: skip if this exact check was already recorded for this target
            $alreadyRecorded = DomainStatusEvent::where('monitor_target_id', $target->id)
                ->where('region', $region)
                ->where('checked_at', $checkedAt)
                ->exists();

            if ($alreadyRecorded) {
                Log::info('Skipping duplicate monitoring result', [
                    'monitor_target_id' => $target->id,
                    'region' => $region,
                    'checked_at' => $checkedAt,
                ]);
                return;
            }

            $event = DomainStatusEvent::create([
                'domain_id' => null,
                'monitor_target_id' => $target->id,
                'status' => $eventStatus,
                'response_time_ms' => $data['response_time'] ?? null,
                'dns_ms' => $data['dns_ms'] ?? null,
                'tcp_ms' => $data['tcp_ms'] ?? null,
                'tls_ms' => $data['tls_ms'] ?? null,
                'ttfb_ms' => $data['ttfb_ms'] ?? null,
                'region' => $region,
                'location' => $location,
                'checked_at' => $checkedAt,
                'check_source' => $data['source'] ?? 'lambda',
                'http_status' => $httpStatus,
            ]);

            $targetLastStatus = ($eventStatus === 'down' && isset($data['error']))
                ? $data['error']
                : $httpStatus;

            Log::info('Created shared DomainStatusEvent', [
                'event_id' => $event->id,
                'monitor_target_id' => $target->id,
                'region' => $region,
                'source' => $data['source'] ?? 'lambda',
            ]);

            // Aggregate status across active regions for this MonitorTarget
            $activeRegions = $target->use_lambda ? $this->getActiveRegionNames() : [];
            $freshnessWindowMinutes = (int) config('monitoring.freshness_window_minutes', 3);
            $freshnessThreshold = now()->subMinutes($freshnessWindowMinutes);

            $latestEvents = [];
            if (!empty($activeRegions)) {
                $recentRegionEvents = DomainStatusEvent::where('monitor_target_id', $target->id)
                    ->whereIn('region', $activeRegions)
                    ->where('checked_at', '>=', $freshnessThreshold)
                    ->orderByDesc('checked_at')
                    ->orderByDesc('id')
                    ->get();

                foreach ($recentRegionEvents as $ev) {
                    if (!isset($latestEvents[$ev->region])) {
                        $latestEvents[$ev->region] = $ev;
                    }
                }
            }

            if (empty($latestEvents)) {
                $latestEvents[] = (object) [
                    'status' => $eventStatus,
                    'response_time_ms' => $data['response_time'] ?? null,
                    'checked_at' => $checkedAt,
                ];
            }

            [$newStatus, $medianMs] = $this->aggregateEvents($latestEvents);
            $isUp = ($newStatus === 'up');
            $failureReason = $isUp
                ? null
                : ($data['error'] ?? ($httpStatus ? sprintf('HTTP %s', $httpStatus) : 'Domain unreachable'));

            // Update canonical MonitorTarget snapshot
            $target->status = $newStatus;
            $target->last_response_status = $targetLastStatus;
            $target->last_response_time_ms = $isUp ? $medianMs : null;
            $target->last_checked_at = now();
            $target->save();

            // Fan out to all active subscribers of this MonitorTarget
            $this->fanOutTargetResult(
                $target,
                $newStatus,
                $httpStatus,
                $failureReason,
                $medianMs,
                $region,
                $location
            );
        });
    }

    /**
     * Aggregate regional events into overall status and median response time.
     *
     * @param iterable<object> $events
     * @return array{0: string, 1: ?int}
     */
    protected function aggregateEvents(iterable $events): array
    {
        $upCount = 0;
        $upResponseTimes = [];

        foreach ($events as $event) {
            if ($event->status === 'up') {
                $upCount++;
                if ($event->response_time_ms !== null) {
                    $upResponseTimes[] = $event->response_time_ms;
                }
            }
        }

        $minHealthyRegions = (int) config('monitoring.min_healthy_regions', 1);
        $isUp = $upCount >= $minHealthyRegions;
        $newStatus = $isUp ? 'up' : 'down';
        $medianMs = null;

        if ($isUp && count($upResponseTimes) > 0) {
            sort($upResponseTimes);
            $count = count($upResponseTimes);
            $middleVal = (int) floor(($count - 1) / 2);

            if ($count % 2) {
                $median = $upResponseTimes[$middleVal];
            } else {
                $median = ($upResponseTimes[$middleVal] + $upResponseTimes[$middleVal + 1]) / 2;
            }
            $medianMs = (int) round($median);
        }

        return [$newStatus, $medianMs];
    }

    /**
     * Fan out a MonitorTarget's aggregated status to all active Domain subscribers.
     */
    protected function fanOutTargetResult(
        MonitorTarget $target,
        string $newStatus,
        ?int $httpStatus,
        ?string $failureReason,
        ?int $medianMs,
        string $region,
        string $location
    ): void {
        $subscribers = $target->activeDomains()->get();
        if ($subscribers->isEmpty()) {
            return;
        }

        $stableDomainIds = [];
        $now = now();

        foreach ($subscribers as $domain) {
            $isStatusChanged = $domain->status !== $newStatus;
            $isCurrentlyDown = $domain->status === 'down';
            $isInitialCheck = empty($domain->status) || $domain->status === 'unknown';

            // Respect subscriber's own plan cadence for alert/failure evaluation when not transitioning
            $evalDue = $domain->next_alert_eval_at === null || $domain->next_alert_eval_at->lte($now);

            if ($isStatusChanged || $isInitialCheck || ($isCurrentlyDown && $evalDue)) {
                $domain->next_alert_eval_at = $now->copy()->addMinutes($domain->getEffectiveCheckInterval());
                $domain->save();

                ProcessExternalUptimeResultJob::dispatch(
                    $domain->id,
                    $newStatus,
                    $httpStatus,
                    $failureReason,
                    $medianMs,
                    $region,
                    $location
                );
            } else {
                $stableDomainIds[] = $domain->id;
            }
        }

        if (!empty($stableDomainIds)) {
            $updateData = [
                'last_checked_at' => $now,
                'last_response_status' => $target->last_response_status,
            ];
            if ($newStatus === 'up') {
                $updateData['last_response_time_ms'] = $medianMs;
            }
            Domain::whereIn('id', $stableDomainIds)->update($updateData);
        }
    }

    public static function getLocationFromRegion(string $region): string
    {
        $locations = [
            'ap-south-1' => 'Mumbai',
            'us-east-1' => 'N. Virginia',
            'us-east-2' => 'Ohio',
            'us-west-1' => 'N. California',
            'us-west-2' => 'Oregon',
            'af-south-1' => 'Cape Town',
            'ap-east-1' => 'Hong Kong',
            'ap-southeast-1' => 'Singapore',
            'ap-southeast-2' => 'Sydney',
            'ap-southeast-3' => 'Jakarta',
            'ap-northeast-1' => 'Tokyo',
            'ap-northeast-2' => 'Seoul',
            'ap-northeast-3' => 'Osaka',
            'ca-central-1' => 'Central',
            'eu-central-1' => 'Frankfurt',
            'eu-west-1' => 'Ireland',
            'eu-west-2' => 'London',
            'eu-west-3' => 'Paris',
            'eu-south-1' => 'Milan',
            'eu-north-1' => 'Stockholm',
            'me-south-1' => 'Bahrain',
            'sa-east-1' => 'São Paulo',
        ];

        return $locations[$region] ?? $region;
    }

    /**
     * Store a batch of monitoring results asynchronously.
     */
    public function storeBatchResults(array $batchData): void
    {
        Log::info('Dispatching batch monitoring results to queue', ['count' => count($batchData['results'] ?? [])]);
        \App\Jobs\ProcessBatchUptimeResultsJob::dispatch($batchData);
    }

    /**
     * Synchronously process a batch of monitoring results for deduplicated MonitorTargets.
     */
    public function processBatchResultsSync(array $batchData): void
    {
        Log::info('Processing batch monitoring results sync', ['count' => count($batchData['results'] ?? [])]);

        DB::transaction(function () use ($batchData) {
            $region = $batchData['region'] ?? 'default';
            $location = $batchData['location'] ?? self::getLocationFromRegion($region);
            $source = $batchData['source'] ?? 'lambda';

            $requestedIds = [];
            foreach ($batchData['results'] ?? [] as $res) {
                $id = $res['monitor_target_id'] ?? $res['website_id'] ?? null;
                if ($id !== null) {
                    $requestedIds[] = (int) $id;
                }
            }
            $requestedIds = array_unique($requestedIds);

            $targets = MonitorTarget::whereIn('id', $requestedIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id');

            $targetIds = [];
            $eventsToInsert = [];
            $targetUpdates = [];

            foreach ($batchData['results'] ?? [] as $result) {
                $targetId = (int) ($result['monitor_target_id'] ?? $result['website_id'] ?? 0);
                if (!isset($targets[$targetId])) {
                    continue;
                }

                $targetIds[] = $targetId;
                $checkedAt = Carbon::parse($result['checked_at'])->format('Y-m-d H:i:s');
                $httpStatus = $result['status'] ?? null;
                $eventStatus = ($httpStatus !== null && $httpStatus >= 200 && $httpStatus < 400) ? 'up' : 'down';

                $eventsToInsert[] = [
                    'domain_id' => null,
                    'monitor_target_id' => $targetId,
                    'status' => $eventStatus,
                    'response_time_ms' => $result['response_time'] ?? null,
                    'dns_ms' => $result['dns_ms'] ?? null,
                    'tcp_ms' => $result['tcp_ms'] ?? null,
                    'tls_ms' => $result['tls_ms'] ?? null,
                    'ttfb_ms' => $result['ttfb_ms'] ?? null,
                    'region' => $region,
                    'location' => $location,
                    'checked_at' => $checkedAt,
                    'check_source' => $source,
                    'http_status' => $httpStatus,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $targetUpdates[$targetId] = [
                    'last_response_status' => ($eventStatus === 'down' && isset($result['error'])) ? $result['error'] : $httpStatus,
                    'checked_at' => $checkedAt,
                    'status' => $eventStatus,
                    'response_time_ms' => $result['response_time'] ?? null,
                ];
            }

            if (empty($eventsToInsert)) {
                return;
            }

            $uniqueTargetIds = array_unique($targetIds);

            $existingKeys = DomainStatusEvent::whereIn('monitor_target_id', $uniqueTargetIds)
                ->where('region', $region)
                ->where('checked_at', '>=', now()->subMinutes(10))
                ->get(['monitor_target_id', 'checked_at'])
                ->mapWithKeys(fn($e) => ["{$e->monitor_target_id}_{$e->checked_at->format('Y-m-d H:i:s')}" => true]);

            $filteredEventsToInsert = [];
            foreach ($eventsToInsert as $event) {
                $key = "{$event['monitor_target_id']}_{$event['checked_at']}";
                if (!isset($existingKeys[$key])) {
                    $filteredEventsToInsert[] = $event;
                }
            }

            if (!empty($filteredEventsToInsert)) {
                DomainStatusEvent::insert($filteredEventsToInsert);
            }

            $activeRegions = $this->getActiveRegionNames();
            $freshnessWindowMinutes = (int) config('monitoring.freshness_window_minutes', 3);
            $freshnessThreshold = now()->subMinutes($freshnessWindowMinutes);

            $recentEvents = DomainStatusEvent::whereIn('monitor_target_id', $uniqueTargetIds)
                ->whereIn('region', $activeRegions ?: [$region])
                ->where('checked_at', '>=', $freshnessThreshold)
                ->orderByDesc('checked_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('monitor_target_id');

            foreach ($targets as $targetId => $target) {
                $targetEvents = $recentEvents->get($targetId, collect());
                $latestEventsByRegion = [];

                foreach ($targetEvents as $event) {
                    if (!isset($latestEventsByRegion[$event->region])) {
                        $latestEventsByRegion[$event->region] = $event;
                    }
                }

                if (empty($latestEventsByRegion) && isset($targetUpdates[$targetId])) {
                    $latestEventsByRegion[] = (object) [
                        'status' => $targetUpdates[$targetId]['status'],
                        'response_time_ms' => $targetUpdates[$targetId]['response_time_ms'],
                        'checked_at' => $targetUpdates[$targetId]['checked_at'],
                    ];
                }

                [$newStatus, $medianMs] = $this->aggregateEvents($latestEventsByRegion);
                $isUp = ($newStatus === 'up');

                $lastStatus = $targetUpdates[$targetId]['last_response_status'] ?? null;
                $httpStatus = is_numeric($lastStatus) ? (int) $lastStatus : null;
                $failureReason = $isUp
                    ? null
                    : (is_string($lastStatus) ? $lastStatus : ($httpStatus ? sprintf('HTTP %s', $httpStatus) : 'Domain unreachable'));

                $target->status = $newStatus;
                $target->last_response_status = $lastStatus;
                $target->last_response_time_ms = $isUp ? $medianMs : null;
                $target->last_checked_at = now();
                $target->save();

                $this->fanOutTargetResult(
                    $target,
                    $newStatus,
                    $httpStatus,
                    $failureReason,
                    $medianMs,
                    $region,
                    $location
                );
            }
        });
    }
}
