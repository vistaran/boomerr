<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DomainStatusEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'domain_id',
        'monitor_target_id',
        'incident_id',
        'status',
        'response_time_ms',
        'dns_ms',
        'tcp_ms',
        'tls_ms',
        'ttfb_ms',
        'region',
        'location',
        'checked_at',
        'check_source',
        'http_status',
    ];

    protected $casts = [
        'checked_at' => 'datetime',
        'dns_ms' => 'integer',
        'tcp_ms' => 'integer',
        'tls_ms' => 'integer',
        'ttfb_ms' => 'integer',
    ];

    public function domain()
    {
        return $this->belongsTo(Domain::class);
    }

    public function monitorTarget()
    {
        return $this->belongsTo(MonitorTarget::class, 'monitor_target_id');
    }

    public function incident()
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * Scope events visible to a specific Domain subscription, respecting its monitoring_started_at boundary.
     */
    public function scopeForDomain($query, Domain $domain)
    {
        return $query->where(function ($q) use ($domain) {
            if ($domain->monitor_target_id) {
                $q->where('monitor_target_id', $domain->monitor_target_id);
            } else {
                $q->where('domain_id', $domain->id);
            }
        })->when($domain->monitoring_started_at, function ($q, $startedAt) {
            $q->where('checked_at', '>=', $startedAt);
        });
    }
}
