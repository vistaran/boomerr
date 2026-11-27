<?php

namespace App\Console\Commands;

use App\Jobs\ProcessUptimeCheckJob;
use App\Models\MonitoringRegion;
use App\Models\MonitorTarget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RunUptimeChecks extends Command
{
    /**
     * The name and signature of the console command.
     *
     * php artisan monitor:run-uptime-checks
     */
    protected $signature = 'monitor:run-uptime-checks';

    /**
     * The console command description.
     */
    protected $description = 'Check uptime for active local-assigned deduplicated monitor targets due for verification.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Starting local system uptime checks...');
        Log::info('Starting local system uptime checks...');

        $now = now();
        $isLambdaEnabled = (bool) config('monitoring.lambda_enabled', false) && !app()->environment('local', 'testing');
        $hasActiveRegions = $isLambdaEnabled && MonitoringRegion::where('is_active', true)->exists();

        $query = MonitorTarget::where('is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('next_check_at')
                    ->orWhere('next_check_at', '<=', $now);
            });

        if ($hasActiveRegions) {
            $query->where('use_lambda', false);
        }

        $dispatchedCount = 0;

        $query->chunkById(200, function ($targets) use (&$dispatchedCount) {
            foreach ($targets as $target) {
                $lockKey = "uptime_check_dispatch_target_{$target->id}";
                $lock = Cache::lock($lockKey, 60);

                if (!$lock->get()) {
                    Log::debug("Skipping dispatch for target #{$target->id} ({$target->normalized_url}) - check already in progress");
                    continue;
                }

                try {
                    $this->line("Dispatching [Local] {$target->normalized_url} (target #{$target->id}) to queue...");
                    ProcessUptimeCheckJob::dispatch($target->id);

                    $target->scheduleNextCheck();
                    $target->save();

                    $dispatchedCount++;
                } catch (\Throwable $e) {
                    try {
                        $lock->release();
                    } catch (\Throwable) {
                    }

                    Log::error("Failed to dispatch local uptime check for target #{$target->id} ({$target->normalized_url}): {$e->getMessage()}", [
                        'monitor_target_id' => $target->id,
                        'exception' => $e,
                    ]);
                }
            }
        });

        if ($dispatchedCount === 0) {
            $this->info('No local monitor targets due for check.');
        } else {
            $this->info("Dispatched {$dispatchedCount} local uptime check jobs ✔");
        }

        return self::SUCCESS;
    }
}
