<?php

namespace App\Models;

use App\Services\UrlNormalizer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MonitorTarget extends Model
{
    use HasFactory;

    protected $fillable = [
        'url_hash',
        'normalized_url',
        'host',
        'registrable_domain',
        'effective_interval',
        'use_lambda',
        'is_active',
        'status',
        'last_response_time_ms',
        'last_response_status',
        'last_checked_at',
        'next_check_at',
        'ssl_issuer',
        'ssl_valid_from',
        'ssl_valid_to',
        'ssl_days_remaining',
        'ssl_last_checked_at',
        'domain_expires_at',
        'domain_days_remaining',
        'domain_last_checked_at',
    ];

    protected $casts = [
        'effective_interval' => 'integer',
        'use_lambda' => 'boolean',
        'is_active' => 'boolean',
        'last_response_time_ms' => 'integer',
        'last_checked_at' => 'datetime',
        'next_check_at' => 'datetime',
        'ssl_valid_from' => 'datetime',
        'ssl_valid_to' => 'datetime',
        'ssl_days_remaining' => 'integer',
        'ssl_last_checked_at' => 'datetime',
        'domain_expires_at' => 'datetime',
        'domain_days_remaining' => 'integer',
        'domain_last_checked_at' => 'datetime',
    ];

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class, 'monitor_target_id');
    }

    public function activeDomains(): HasMany
    {
        return $this->hasMany(Domain::class, 'monitor_target_id')
            ->where('is_active', true)
            ->whereNull('paused_reason');
    }

    public function statusEvents(): HasMany
    {
        return $this->hasMany(DomainStatusEvent::class, 'monitor_target_id');
    }

    /**
     * Find or create a canonical MonitorTarget for the given URL.
     */
    public static function findOrCreateForUrl(string $url, int $defaultInterval = 5, bool $useLambda = false): self
    {
        $info = UrlNormalizer::normalize($url);

        return self::firstOrCreate(
            ['url_hash' => $info['url_hash']],
            [
                'normalized_url' => $info['normalized_url'],
                'host' => $info['host'],
                'registrable_domain' => $info['registrable_domain'],
                'effective_interval' => max(1, $defaultInterval),
                'use_lambda' => $useLambda,
                'is_active' => true,
                'status' => 'unknown',
                'next_check_at' => now(),
            ]
        );
    }

    /**
     * Recompute effective_interval, use_lambda, and is_active from active subscribers.
     */
    public function recomputeFromSubscribers(): void
    {
        $subscribers = $this->activeDomains()->with('company')->get();

        if ($subscribers->isEmpty()) {
            $this->is_active = false;
            $this->next_check_at = null;
            $this->save();
            return;
        }

        $minInterval = PHP_INT_MAX;
        $needsLambda = false;

        foreach ($subscribers as $domain) {
            $interval = $domain->getEffectiveCheckInterval();
            if ($interval < $minInterval) {
                $minInterval = $interval;
            }

            if ($domain->company && $domain->company->hasFeature('multi_region_monitoring')) {
                $needsLambda = true;
            }
        }

        $this->is_active = true;
        $this->effective_interval = $minInterval === PHP_INT_MAX ? 5 : max(1, $minInterval);
        $this->use_lambda = $needsLambda;

        if ($this->next_check_at === null) {
            $this->scheduleNextCheck();
        }

        $this->save();
    }

    /**
     * Schedule the next check with a small +/-5s jitter to prevent thundering herds.
     */
    public function scheduleNextCheck(?int $intervalMinutes = null): void
    {
        $interval = max(1, $intervalMinutes ?? $this->effective_interval ?? 5);
        $jitterSeconds = random_int(-5, 5);
        $this->next_check_at = now()->addMinutes($interval)->addSeconds($jitterSeconds);
    }

    /**
     * Check if the target already has a fresh result within its effective interval.
     */
    public function hasFreshResult(): bool
    {
        if ($this->last_checked_at === null || $this->status === 'unknown') {
            return false;
        }

        $interval = max(1, $this->effective_interval ?? 5);
        return $this->last_checked_at->greaterThanOrEqualTo(now()->subMinutes($interval));
    }
}
