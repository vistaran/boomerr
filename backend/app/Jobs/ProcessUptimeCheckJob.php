<?php

namespace App\Jobs;

use App\Helpers\SecurityHelper;
use App\Models\MonitorTarget;
use App\Services\MonitoringService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessUptimeCheckJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;
    public int $tries = 1;
    public int $uniqueFor = 120;

    public function __construct(public int $targetId)
    {
        $this->queue = 'monitoring';
    }

    public function uniqueId(): string
    {
        return 'target_' . $this->targetId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('target_' . $this->targetId))->dontRelease()];
    }

    public function handle(MonitoringService $monitoringService): void
    {
        $target = MonitorTarget::find($this->targetId);

        if (!$target || !$target->is_active || !$target->activeDomains()->exists()) {
            return;
        }

        $region = (string) config('monitoring.local_region', env('AWS_DEFAULT_REGION', 'ap-south-1'));
        $location = MonitoringService::getLocationFromRegion($region);
        $checkedAt = now()->toDateTimeString();

        $ssrfReason = null;
        if (!SecurityHelper::isSafeUrl($target->normalized_url, $ssrfReason)) {
            Log::warning("SSRF Protection: Target #{$target->id} check aborted", [
                'monitor_target_id' => $target->id,
                'url' => $target->normalized_url,
                'reason' => $ssrfReason,
            ]);

            $monitoringService->storeResult([
                'monitor_target_id' => $target->id,
                'status' => 0,
                'response_time' => null,
                'checked_at' => $checkedAt,
                'region' => $region,
                'location' => $location,
                'source' => 'system',
                'error' => 'Blocked: Private/Reserved Address',
            ]);
            return;
        }

        $httpStatus = null;
        $durationMs = null;
        $error = null;

        try {
            $timeout = (int) config('monitoring.http_timeout', 20);
            $safeResult = SecurityHelper::executeSafeRequest($target->normalized_url, [
                'method' => 'GET',
                'timeout' => $timeout,
                'max_redirects' => 5,
                'verify_ssl' => false,
            ]);

            $httpStatus = $safeResult['http_code'] ?? null;
            $durationMs = $safeResult['total_time_ms'] ?? null;

            if ($httpStatus === null || $httpStatus < 200 || $httpStatus >= 400) {
                $error = $safeResult['error'] ?? ($httpStatus ? "HTTP {$httpStatus}" : 'Connection Failed');
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            Log::error("Local target check failed for target #{$target->id}", [
                'monitor_target_id' => $target->id,
                'error' => $e->getMessage(),
            ]);
        }

        $monitoringService->storeResult([
            'monitor_target_id' => $target->id,
            'status' => $httpStatus,
            'response_time' => ($error === null) ? $durationMs : null,
            'checked_at' => $checkedAt,
            'region' => $region,
            'location' => $location,
            'source' => 'system',
            'error' => $error,
        ]);
    }
}
