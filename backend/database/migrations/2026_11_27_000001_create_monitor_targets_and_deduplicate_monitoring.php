<?php

use App\Services\UrlNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitor_targets', function (Blueprint $table) {
            $table->id();
            $table->char('url_hash', 64)->unique();
            $table->string('normalized_url', 2048);
            $table->string('host', 255)->index();
            $table->string('registrable_domain', 255)->nullable()->index();
            $table->unsignedInteger('effective_interval')->default(5);
            $table->boolean('use_lambda')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->string('status', 16)->default('unknown');
            $table->integer('last_response_time_ms')->nullable();
            $table->string('last_response_status', 255)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable()->index();

            // Shared SSL metadata (keyed per host)
            $table->string('ssl_issuer')->nullable();
            $table->timestamp('ssl_valid_from')->nullable();
            $table->timestamp('ssl_valid_to')->nullable();
            $table->integer('ssl_days_remaining')->nullable();
            $table->timestamp('ssl_last_checked_at')->nullable();

            // Shared WHOIS metadata (keyed per registrable_domain)
            $table->timestamp('domain_expires_at')->nullable();
            $table->integer('domain_days_remaining')->nullable();
            $table->timestamp('domain_last_checked_at')->nullable();

            $table->timestamps();

            $table->index(['is_active', 'use_lambda', 'next_check_at'], 'mt_dispatch_idx');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->foreignId('monitor_target_id')
                ->nullable()
                ->after('workspace_id')
                ->constrained('monitor_targets')
                ->nullOnDelete();
            $table->timestamp('monitoring_started_at')->nullable()->after('next_check_at')->index();
            $table->timestamp('next_alert_eval_at')->nullable()->after('monitoring_started_at');
        });

        Schema::table('domain_status_events', function (Blueprint $table) {
            if (Schema::hasColumn('domain_status_events', 'domain_id')) {
                $table->unsignedBigInteger('domain_id')->nullable()->change();
            }
            $table->foreignId('monitor_target_id')
                ->nullable()
                ->after('domain_id')
                ->constrained('monitor_targets')
                ->cascadeOnDelete();
            $table->unsignedInteger('dns_ms')->nullable()->after('response_time_ms');
            $table->unsignedInteger('tcp_ms')->nullable()->after('dns_ms');
            $table->unsignedInteger('tls_ms')->nullable()->after('tcp_ms');
            $table->unsignedInteger('ttfb_ms')->nullable()->after('tls_ms');

            $table->index(['monitor_target_id', 'checked_at'], 'dse_target_checked_idx');
            $table->index(['monitor_target_id', 'region', 'checked_at'], 'dse_target_region_checked_idx');
        });

        // Backfill monitor_targets from existing domains
        $domains = DB::table('domains')->orderBy('id')->get();
        $targetCache = [];

        foreach ($domains as $domain) {
            $info = UrlNormalizer::normalize((string) $domain->url);
            $hash = $info['url_hash'];

            if (!isset($targetCache[$hash])) {
                $existing = DB::table('monitor_targets')->where('url_hash', $hash)->first();
                if ($existing) {
                    $targetId = $existing->id;
                } else {
                    $targetId = DB::table('monitor_targets')->insertGetId([
                        'url_hash' => $hash,
                        'normalized_url' => $info['normalized_url'],
                        'host' => $info['host'],
                        'registrable_domain' => $info['registrable_domain'],
                        'effective_interval' => max(1, (int) ($domain->check_interval ?? 5)),
                        'use_lambda' => false,
                        'is_active' => (bool) ($domain->is_active && $domain->paused_reason === null),
                        'status' => $domain->status ?? 'unknown',
                        'last_response_time_ms' => $domain->last_response_time_ms,
                        'last_response_status' => $domain->last_response_status ?? null,
                        'last_checked_at' => $domain->last_checked_at,
                        'next_check_at' => $domain->next_check_at,
                        'ssl_issuer' => $domain->ssl_issuer ?? null,
                        'ssl_valid_from' => $domain->ssl_valid_from ?? null,
                        'ssl_valid_to' => $domain->ssl_valid_to ?? null,
                        'ssl_days_remaining' => $domain->ssl_days_remaining ?? null,
                        'ssl_last_checked_at' => $domain->ssl_last_checked_at ?? null,
                        'domain_expires_at' => $domain->domain_expires_at ?? null,
                        'domain_days_remaining' => $domain->domain_days_remaining ?? null,
                        'domain_last_checked_at' => $domain->domain_last_checked_at ?? null,
                        'created_at' => $domain->created_at ?? now(),
                        'updated_at' => now(),
                    ]);
                }
                $targetCache[$hash] = $targetId;
            }

            $targetId = $targetCache[$hash];

            DB::table('domains')
                ->where('id', $domain->id)
                ->update([
                    'monitor_target_id' => $targetId,
                    'monitoring_started_at' => $domain->created_at ?? now(),
                ]);

            DB::table('domain_status_events')
                ->where('domain_id', $domain->id)
                ->whereNull('monitor_target_id')
                ->update(['monitor_target_id' => $targetId]);
        }
    }

    public function down(): void
    {
        Schema::table('domain_status_events', function (Blueprint $table) {
            $table->dropIndex('dse_target_checked_idx');
            $table->dropIndex('dse_target_region_checked_idx');
            $table->dropConstrainedForeignId('monitor_target_id');
            $table->dropColumn(['dns_ms', 'tcp_ms', 'tls_ms', 'ttfb_ms']);
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->dropConstrainedForeignId('monitor_target_id');
            $table->dropColumn(['monitoring_started_at', 'next_alert_eval_at']);
        });

        Schema::dropIfExists('monitor_targets');
    }
};
