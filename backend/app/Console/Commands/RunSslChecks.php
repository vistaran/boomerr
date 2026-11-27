<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\MonitorTarget;
use App\Services\DomainHealthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RunSslChecks extends Command
{
    /**
     * Command name: php artisan monitor:run-ssl-checks
     */
    protected $signature = 'monitor:run-ssl-checks';

    protected $description = 'Check SSL certificate info once per unique host for HTTPS monitor targets due for verification.';

    public function __construct(private DomainHealthService $healthService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $now = now();
        $sixHoursAgo = $now->copy()->subHours(6);
        $oneHourAgo = $now->copy()->subHour();

        // Deduplicate by host across active monitor targets
        $dueTargets = MonitorTarget::where('is_active', true)
            ->where('normalized_url', 'like', 'https://%')
            ->where(function ($query) use ($sixHoursAgo, $oneHourAgo) {
                $query->whereNull('ssl_last_checked_at')
                    ->orWhere('ssl_last_checked_at', '<=', $sixHoursAgo)
                    ->orWhere(function ($q) use ($oneHourAgo) {
                        $q->where('ssl_days_remaining', '<=', 3)
                            ->where('ssl_last_checked_at', '<=', $oneHourAgo);
                    });
            })
            ->get()
            ->unique('host');

        if ($dueTargets->isEmpty()) {
            return self::SUCCESS;
        }

        $this->info("Checking SSL for {$dueTargets->count()} unique due hosts...");

        foreach ($dueTargets as $target) {
            $representativeDomain = $target->activeDomains()->first();
            if (!$representativeDomain) {
                continue;
            }

            $this->line("Checking SSL for host {$target->host}...");
            try {
                $this->healthService->runSslCheck($representativeDomain);
                $representativeDomain->refresh();

                $sslData = [
                    'ssl_issuer' => $representativeDomain->ssl_issuer,
                    'ssl_valid_from' => $representativeDomain->ssl_valid_from,
                    'ssl_valid_to' => $representativeDomain->ssl_valid_to,
                    'ssl_days_remaining' => $representativeDomain->ssl_days_remaining,
                    'ssl_last_checked_at' => $representativeDomain->ssl_last_checked_at,
                ];

                // Sync SSL metadata to all targets and domains sharing this host
                $siblingTargetIds = MonitorTarget::where('host', $target->host)->pluck('id');
                MonitorTarget::whereIn('id', $siblingTargetIds)->update($sslData);
                Domain::whereIn('monitor_target_id', $siblingTargetIds)
                    ->where('id', '!=', $representativeDomain->id)
                    ->update($sslData);
            } catch (\Throwable $e) {
                Log::error("SSL check error for host {$target->host}", ['error' => $e->getMessage()]);
            }
        }

        return self::SUCCESS;
    }
}
