<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\MonitorTarget;
use App\Services\WhoisService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RunWhoisChecks extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'monitor:run-whois-checks';
    protected $description = 'Check WHOIS expiration info once per unique registrable domain and sync to subscribers.';

    public function __construct(private WhoisService $whoisService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $targets = MonitorTarget::where('is_active', true)
            ->whereNotNull('registrable_domain')
            ->get()
            ->unique('registrable_domain');

        if ($targets->isEmpty()) {
            $this->warn('No active monitor targets.');
            return self::SUCCESS;
        }

        foreach ($targets as $target) {
            $representativeDomain = $target->activeDomains()->first();
            if (!$representativeDomain) {
                continue;
            }

            $this->line("Checking WHOIS for {$target->registrable_domain}...");
            try {
                $this->whoisService->updateDomainExpiration($representativeDomain);
                $representativeDomain->refresh();

                $whoisData = [
                    'domain_expires_at' => $representativeDomain->domain_expires_at,
                    'domain_days_remaining' => $representativeDomain->domain_days_remaining,
                    'domain_last_checked_at' => $representativeDomain->domain_last_checked_at,
                ];

                $siblingTargetIds = MonitorTarget::where('registrable_domain', $target->registrable_domain)->pluck('id');
                MonitorTarget::whereIn('id', $siblingTargetIds)->update($whoisData);
                Domain::whereIn('monitor_target_id', $siblingTargetIds)
                    ->where('id', '!=', $representativeDomain->id)
                    ->update($whoisData);
            } catch (\Throwable $e) {
                Log::error("WHOIS check error for {$target->registrable_domain}", ['error' => $e->getMessage()]);
            }
        }

        return self::SUCCESS;
    }
}
