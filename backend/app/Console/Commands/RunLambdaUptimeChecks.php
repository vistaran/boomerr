<?php

namespace App\Console\Commands;

use App\Models\MonitoringRegion;
use App\Models\MonitorTarget;
use App\Services\MonitoringDispatcherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RunLambdaUptimeChecks extends Command
{
    /**
     * The name and signature of the console command.
     *
     * php artisan monitor:run-lambda-checks
     */
    protected $signature = 'monitor:run-lambda-checks';

    /**
     * The console command description.
     */
    protected $description = 'Dispatch uptime checks to AWS Lambda for deduplicated multi-region monitor targets due for verification.';

    public function __construct(private MonitoringDispatcherService $dispatcherService)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Starting Lambda uptime checks dispatcher...');
        Log::info('Starting Lambda uptime checks dispatcher...');

        $isLambdaEnabled = (bool) config('monitoring.lambda_enabled', false) && !app()->environment('local', 'testing');
        if (!$isLambdaEnabled) {
            $this->info('Lambda monitoring is disabled for this environment. Skipping Lambda dispatch.');
            return self::SUCCESS;
        }

        $activeRegions = MonitoringRegion::where('is_active', true)->get();
        if ($activeRegions->isEmpty()) {
            $this->warn('No active monitoring regions configured. Skipping Lambda dispatch.');
            return self::SUCCESS;
        }

        $now = now();
        $totalDispatched = 0;

        MonitorTarget::where('is_active', true)
            ->where('use_lambda', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('next_check_at')
                    ->orWhere('next_check_at', '<=', $now);
            })
            ->chunkById(50, function ($targets) use (&$totalDispatched) {
                $acquiredLocks = [];
                $targetsToDispatch = collect();

                foreach ($targets as $target) {
                    $lockKey = "lambda_check_dispatch_target_{$target->id}";
                    $lock = Cache::lock($lockKey, 60);

                    if (!$lock->get()) {
                        continue;
                    }

                    $acquiredLocks[$target->id] = $lock;
                    $targetsToDispatch->push($target);
                }

                if ($targetsToDispatch->isEmpty()) {
                    return;
                }

                try {
                    $this->dispatcherService->dispatchBatchToLambda($targetsToDispatch);

                    foreach ($targetsToDispatch as $target) {
                        $target->scheduleNextCheck();
                        $target->save();
                        $totalDispatched++;
                    }
                } catch (\Throwable $e) {
                    foreach ($targetsToDispatch as $target) {
                        if (isset($acquiredLocks[$target->id])) {
                            try {
                                $acquiredLocks[$target->id]->release();
                            } catch (\Throwable) {
                            }
                        }
                    }

                    Log::error("Failed to dispatch batch to Lambda: {$e->getMessage()}", [
                        'exception' => $e,
                    ]);
                }
            });

        if ($totalDispatched === 0) {
            $this->info('No multi-region monitor targets due for Lambda check.');
        } else {
            $this->info("Dispatched {$totalDispatched} deduplicated targets to Lambda across {$activeRegions->count()} regions ✔");
        }

        return self::SUCCESS;
    }
}
