<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\MonitorTarget;
use Aws\Lambda\LambdaClient;
use Illuminate\Support\Facades\Log;
use Throwable;

class MonitoringDispatcherService
{
    /**
     * Cache of lambda clients keyed by AWS region.
     * @var array<string, LambdaClient>
     */
    protected array $lambdaClients = [];

    /**
     * Cache of active monitoring regions.
     * @var \Illuminate\Database\Eloquent\Collection|null
     */
    protected $activeRegions = null;

    public function __construct()
    {
    }

    /**
     * Get or initialize a LambdaClient for a specific AWS region.
     */
    protected function getLambdaClient(string $region): LambdaClient
    {
        if (!isset($this->lambdaClients[$region])) {
            $this->lambdaClients[$region] = new LambdaClient([
                'version' => 'latest',
                'region' => $region,
                'credentials' => [
                    'key' => config('services.ses.key', env('AWS_ACCESS_KEY_ID')),
                    'secret' => config('services.ses.secret', env('AWS_SECRET_ACCESS_KEY')),
                ],
            ]);
        }

        return $this->lambdaClients[$region];
    }

    /**
     * Get all active monitoring regions.
     */
    protected function getActiveRegions()
    {
        if ($this->activeRegions === null) {
            $this->activeRegions = \App\Models\MonitoringRegion::where('is_active', true)->get();
        }

        return $this->activeRegions;
    }

    /**
     * Dispatch a website monitoring job to AWS Lambda asynchronously across all active regions.
     *
     * @param Domain|MonitorTarget $target
     * @return void
     */
    public function dispatchToLambda(Domain|MonitorTarget $target): void
    {
        $regions = $this->getActiveRegions();
        $targetUrl = $target instanceof MonitorTarget ? $target->normalized_url : $target->url;

        if ($regions->isEmpty()) {
            Log::warning('No active monitoring regions found. Cannot dispatch lambda monitoring job.', [
                'target_id' => $target->id,
                'url' => $targetUrl,
            ]);
            return;
        }

        Log::info("Dispatching Lambda checks across all active regions", ['target_id' => $target->id]);

        $promises = [];

        foreach ($regions as $region) {
            try {
                $payload = json_encode([
                    'website_id' => $target->id,
                    'monitor_target_id' => $target instanceof MonitorTarget ? $target->id : $target->monitor_target_id,
                    'url' => $targetUrl,
                ]);

                Log::info("Invoking Lambda", [
                    'target_id' => $target->id,
                    'aws_region' => $region->aws_region,
                    'function_name' => $region->lambda_function_name,
                    'payload' => $payload
                ]);

                $client = $this->getLambdaClient($region->aws_region);
                $promises[] = $client->invokeAsync([
                    'FunctionName' => $region->lambda_function_name,
                    'InvocationType' => 'Event', // Asynchronous invocation
                    'Payload' => $payload,
                ]);
            } catch (Throwable $e) {
                Log::error("Failed to dispatch monitoring job to Lambda in region {$region->aws_region}", [
                    'target_id' => $target->id,
                    'url' => $targetUrl,
                    'lambda_function' => $region->lambda_function_name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            \GuzzleHttp\Promise\Utils::settle($promises)->wait();
        } catch (Throwable $e) {
            Log::error("Failed waiting for async Lambda dispatches (single target)", ['target_id' => $target->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Dispatch a batch of website monitoring jobs to AWS Lambda asynchronously across all active regions.
     *
     * @param \Illuminate\Support\Collection $targetsChunk
     * @return void
     */
    public function dispatchBatchToLambda(\Illuminate\Support\Collection $targetsChunk): void
    {
        $regions = $this->getActiveRegions();

        if ($regions->isEmpty()) {
            Log::warning('No active monitoring regions found. Cannot dispatch batch lambda monitoring job.');
            return;
        }

        Log::info("Dispatching Lambda batch checks across all active regions", ['batch_size' => $targetsChunk->count()]);

        $batchPayloadData = $targetsChunk->map(function ($target) {
            $isMonitorTarget = $target instanceof MonitorTarget;
            return [
                'website_id' => $target->id,
                'monitor_target_id' => $isMonitorTarget ? $target->id : $target->monitor_target_id,
                'url' => $isMonitorTarget ? $target->normalized_url : $target->url,
            ];
        })->values()->toArray();

        $promises = [];

        foreach ($regions as $region) {
            try {
                $payload = json_encode([
                    'batch' => $batchPayloadData,
                ]);

                Log::info("Invoking Lambda Batch", [
                    'aws_region' => $region->aws_region, 
                    'function_name' => $region->lambda_function_name,
                    'batch_size' => count($batchPayloadData)
                ]);

                $client = $this->getLambdaClient($region->aws_region);
                $promises[] = $client->invokeAsync([
                    'FunctionName' => $region->lambda_function_name,
                    'InvocationType' => 'Event', // Asynchronous invocation
                    'Payload' => $payload,
                ]);
            } catch (Throwable $e) {
                Log::error("Failed to dispatch monitoring batch to Lambda in region {$region->aws_region}", [
                    'lambda_function' => $region->lambda_function_name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            \GuzzleHttp\Promise\Utils::settle($promises)->wait();
        } catch (Throwable $e) {
            Log::error("Failed waiting for async Lambda batch dispatches", ['error' => $e->getMessage()]);
        }
    }
}
